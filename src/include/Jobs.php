<?php
declare(strict_types=1);
namespace DS;

/**
 * Ręczne akcje w tle. nginx webGUI Unraid przerywa żądanie PHP po 60 s (domyślny fastcgi_read_timeout), a zatrzymanie grupy trwa
 * nieraz kilka minut — dlatego żądanie tylko uruchamia bin/ds-job, a panel odpytuje o wynik.
 */
final class Jobs
{
    private const KEEP = 3600;

    private static function file(string $id): string { return Util::ramDir() . "/job-$id.json"; }

    /** Uruchamia akcję w osobnym procesie. @return string|null identyfikator zadania albo null, gdy proces nie wystartował */
    public static function start(array $units, string $action): ?string
    {
        if (!Util::ensureDir(Util::ramDir(), 0700)) return null;
        foreach (glob(self::file('*')) ?: [] as $f) if (Util::now() - (int)@filemtime($f) > self::KEEP) @unlink($f);
        $id = Util::newId();
        if (!Util::atomicWrite(self::file($id), json_encode(['status' => 'queued', 'ts' => Util::now(), 'action' => $action, 'units' => $units]))) return null;
        // Powłoka tylko odłącza proces (setsid, &); ścieżki trafiają jako argumenty, nie jako tekst polecenia.
        $r = Proc::run(['/bin/bash', '-c', 'setsid "$@" </dev/null >/dev/null 2>&1 &', 'ds-job', self::php(), Util::pluginDir() . '/bin/ds-job', $id], 10);
        if ($r['code'] !== 0) { @unlink(self::file($id)); return null; }
        return $id;
    }

    /** php-fpm ma w PHP_BINARY ścieżkę do fpm, więc używamy PHP z wiersza poleceń (jak skrypty w bin/). */
    private static function php(): string { return is_executable('/usr/bin/php') ? '/usr/bin/php' : PHP_BINARY; }

    /** Wywoływane przez bin/ds-job. */
    public static function work(string $id): void
    {
        $job = Util::readJson(self::file($id));
        if (!$job || ($job['status'] ?? '') !== 'queued') return;
        $lock = fopen(self::file($id) . '.lock', 'c'); // blokada znika razem z procesem — po niej poznajemy, że zadanie żyje
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
        $save = static fn(array $d) => Util::atomicWrite(self::file($id), json_encode($d + ['ts' => Util::now()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $save(['status' => 'running']);
        try {
            $cfg = Config::load();
            $res = (new Executor($cfg))->runMany($job['units'], (string)$job['action'], 'manual');
            $save(['status' => 'done', 'results' => $res, 'dry_run' => !empty($cfg['settings']['dry_run'])]);
        } catch (\Throwable $e) {
            $save(['status' => 'failed', 'error' => $e->getMessage()]);
        } finally {
            @unlink(self::file($id) . '.lock');
        }
    }

    /** @return array{status:string}|null stan zadania: queued | running | done | failed; null = nieznane */
    public static function get(string $id): ?array
    {
        $job = Util::readJson(self::file($id));
        if ($job === null) return null;
        $status = $job['status'] ?? '';
        $dead = $status === 'queued' && Util::now() - (int)($job['ts'] ?? 0) > 20;
        if ($status === 'running') {
            $lock = @fopen(self::file($id) . '.lock', 'r');
            $dead = !$lock || flock($lock, LOCK_SH | LOCK_NB);
            if ($dead) { // proces mógł właśnie skończyć — sprawdź jeszcze raz
                $job = Util::readJson(self::file($id)) ?? $job;
                $dead = ($job['status'] ?? '') === 'running';
            }
        }
        if ($dead) return ['status' => 'failed', 'error' => 'Akcja została przerwana — sprawdź Historię, co zdążyło się wykonać.'];
        unset($job['units']);
        return $job;
    }
}
