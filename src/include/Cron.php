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

    /** @return bool true, jeśli zawartość crona się zmieniła */
    public static function sync(array $cfg): bool
    {
        $want = self::desired($cfg);
        $f = self::file();
        $have = is_file($f) ? (string)@file_get_contents($f) : '';
        if ($want === $have) return false;
        if ($want === '') @unlink($f); else Util::atomicWrite($f, $want);
        self::reload();
        return true;
    }

    /** Wymusza ponowne wczytanie crona (także gdy treść pliku się nie zmieniła — np. po restarcie). */
    public static function reload(): void
    {
        $bin = getenv('DS_UPDATE_CRON') ?: '/usr/local/sbin/update_cron';
        // update_cron w Unraid zaczyna się od „#/bin/bash” (bez „!”) — execve bez powłoki go NIE uruchomi.
        // Dlatego jawnie przez bash (nadal bez interpretacji argumentów przez powłokę).
        if (is_file($bin)) Proc::run(['/bin/bash', $bin], 20);
    }

    public static function installed(): bool { return is_file(self::file()); }

    /** Czy wpis faktycznie trafił do systemowego crontaba (a nie tylko leży na pendrive). */
    public static function registered(): bool
    {
        $tab = getenv('DS_CRONTAB') ?: '/etc/cron.d/root';
        $c = @file_get_contents($tab);
        return $c !== false && str_contains($c, '/bin/ds-tick');
    }

    /** Czas ostatniego ticka (z RAM) albo null, jeśli jeszcze nie było. */
    public static function lastTick(): ?int
    {
        $s = Util::readJson(Util::ramDir() . '/state.json');
        return isset($s['last_tick']) ? (int)$s['last_tick'] : null;
    }
}
