<?php
declare(strict_types=1);
namespace DS;

/** Jedna linia crona (co minutę) — tylko gdy wtyczka jest włączona i są aktywne harmonogramy. Zapis na flash tylko przy zmianie. */
final class Cron
{
    public static function file(): string { return Util::flashDir() . '/DockerScheduler.cron'; }

    public static function desired(array $cfg): string
    {
        $active = !empty($cfg['settings']['enabled']);
        if ($active) {
            $active = false;
            foreach ($cfg['schedules'] as $s) if (!empty($s['enabled'])) { $active = true; break; }
        }
        if (!$active) return '';
        return "# Docker Scheduler — jeden tick na minutę (liczy zdarzenia z konfiguracji)\n"
             . '* * * * * ' . Util::pluginDir() . "/bin/ds-tick >/dev/null 2>&1\n";
    }

    /** @return bool true, jeśli zawartość crona się zmieniła. Gdy plik jest aktualny, ale cron go nie widzi — rejestruje ponownie. */
    public static function sync(array $cfg): bool
    {
        $want = self::desired($cfg);
        $f = self::file();
        $have = is_file($f) ? (string)@file_get_contents($f) : '';
        if ($want === $have) {
            if ($want !== '' && !self::registered()) self::register($cfg); // plik jest na pendrive, ale system go nie wczytał
            return false;
        }
        if ($want === '') @unlink($f); else Util::atomicWrite($f, $want);
        self::reload();
        if ($want !== '' && !self::registered()) self::register($cfg); // update_cron zawiódł — plan B
        return true;
    }

    /**
     * Wymusza ponowne wczytanie crona (także gdy treść pliku się nie zmieniła — np. po restarcie).
     * @return array{code:int,err:string}
     */
    public static function reload(): array
    {
        $bin = getenv('DS_UPDATE_CRON') ?: '/usr/local/sbin/update_cron';
        // update_cron w Unraid zaczyna się od „#/bin/bash” (bez „!”) — execve bez powłoki go NIE uruchomi.
        // Dlatego jawnie przez bash (nadal bez interpretacji argumentów przez powłokę).
        if (!is_file($bin)) return ['code' => -1, 'err' => 'Brak ' . $bin . ' (czy to na pewno Unraid?)'];
        $r = Proc::run(['/bin/bash', $bin], 20);
        return ['code' => $r['code'], 'err' => trim($r['err'])];
    }

    /**
     * Pełna (ręczna lub automatyczna) rejestracja: zapis pliku, update_cron, a gdy to nie pomoże — bezpośredni wpis do crontaba roota.
     * @return array{active:bool,error:string}
     */
    public static function register(array $cfg): array
    {
        $want = self::desired($cfg);
        if ($want === '') {
            self::sync($cfg);
            return ['active' => false, 'error' => 'Brak aktywnych harmonogramów lub wtyczka jest wyłączona — zegar nie jest potrzebny.'];
        }
        if (!Util::atomicWrite(self::file(), $want)) {
            return ['active' => false, 'error' => 'Nie można zapisać ' . self::file() . ' (czy /boot jest zapisywalny?)'];
        }
        $r = self::reload();
        if (self::registered()) return ['active' => true, 'error' => ''];
        $why = $r['code'] === 0 ? 'update_cron zakończył się bez błędu, ale wpisu nie ma w crontabie' : 'update_cron: kod ' . $r['code'] . ($r['err'] !== '' ? ' — ' . mb_substr($r['err'], -300) : '');
        // Plan B: dopisz wpis bezpośrednio (jak zrobiłby to update_cron) i wczytaj crontab.
        $tab = self::crontab();
        $c = @file_get_contents($tab);
        if (!str_contains((string)$c, '/bin/ds-tick')) {
            // Tak samo jak update_cron: przez „crontab -c /etc/cron.d”, bo tylko wtedy crond dowiaduje się o zmianie.
            $tmp = Util::ramDir() . '/crontab.new';
            Util::ensureDir(Util::ramDir(), 0700);
            @file_put_contents($tmp, ltrim(rtrim((string)$c, "\n") . "\n" . $want, "\n"));
            Proc::run([getenv('DS_CRONTAB_BIN') ?: 'crontab', '-c', dirname($tab), $tmp], 10);
            @unlink($tmp);
            if (self::registered()) return ['active' => true, 'error' => ''];
        }
        return ['active' => false, 'error' => $why . '. Spróbuj ponownie zainstalować wtyczkę lub uruchom w terminalu: bash /usr/local/sbin/update_cron'];
    }

    /**
     * Samonaprawa wywoływana przy każdym odczycie stanu: jeśli cron powinien działać, a nie jest zarejestrowany — próbuje go
     * zarejestrować (nie częściej niż raz na minutę). Ostatni błąd jest pamiętany w RAM.
     * @return array{active:bool,error:string}
     */
    public static function ensure(array $cfg): array
    {
        if (self::desired($cfg) === '') return ['active' => false, 'error' => ''];
        if (self::registered() || self::ticking()) return ['active' => true, 'error' => ''];
        $f = Util::ramDir() . '/cron-attempt.json';
        $st = Util::readJson($f) ?? [];
        if (Util::now() - (int)($st['ts'] ?? 0) < 60) return ['active' => false, 'error' => (string)($st['error'] ?? '')];
        Util::ensureDir(Util::ramDir(), 0700);
        $r = self::register($cfg);
        Util::atomicWrite($f, json_encode(['ts' => Util::now(), 'error' => $r['error']]));
        return $r;
    }

    private static function crontab(): string { return getenv('DS_CRONTAB') ?: '/etc/cron.d/root'; }

    /** Czy tick faktycznie działał w ostatnich minutach (najlepszy dowód, że cron pracuje). */
    public static function ticking(): bool
    {
        $t = self::lastTick();
        return $t !== null && Util::now() - $t <= 150;
    }

    public static function installed(): bool { return is_file(self::file()); }

    /** Czy wpis faktycznie trafił do systemowego crontaba (a nie tylko leży na pendrive). */
    public static function registered(): bool
    {
        $c = @file_get_contents(self::crontab());
        return $c !== false && str_contains($c, '/bin/ds-tick');
    }

    /** Czas ostatniego ticka (z RAM) albo null, jeśli jeszcze nie było. */
    public static function lastTick(): ?int
    {
        $s = Util::readJson(Util::ramDir() . '/state.json');
        return isset($s['last_tick']) ? (int)$s['last_tick'] : null;
    }
}
