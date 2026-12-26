<?php
declare(strict_types=1);
namespace DS;

/** Router akcji API. Każda akcja zwraca tablicę → JSON. Wejście jest zawsze walidowane. */
final class Api
{
    private const ACTIONS = ['state', 'save_schedule', 'delete_schedule', 'toggle_schedule', 'simulate_schedule', 'save_group', 'delete_group',
        'save_settings', 'save_protected', 'save_dependency', 'act', 'job', 'register_cron', 'preview', 'calendar', 'history', 'clear_history', 'export', 'import'];

    /** @return array<string,mixed> */
    public static function handle(string $action, array $in): array
    {
        if (!in_array($action, self::ACTIONS, true)) return self::err('Nieznana akcja', 404);
        try {
            return self::{'do' . str_replace('_', '', $action)}($in);
        } catch (\Throwable $e) {
            return self::err('Błąd wewnętrzny: ' . $e->getMessage(), 500);
        }
    }

    private static function err(string $m, int $code = 400, array $extra = []): array { return ['ok' => false, 'error' => $m, 'code' => $code] + $extra; }

    /** Blokada na cykl wczytaj→zmień→zapisz. */
    private static function mutate(callable $fn): array
    {
        Util::ensureDir(Util::ramDir(), 0700);
        $lock = fopen(Util::ramDir() . '/config.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $cfg = Config::load();
            $res = $fn($cfg);
            if (isset($res['_cfg'])) {
                $cfg = $res['_cfg']; unset($res['_cfg']);
                if (!Config::save($cfg)) return self::err('Nie udało się zapisać konfiguracji na pendrive (czy /boot jest zapisywalny?)', 500);
                Cron::sync($cfg);
            }
            return $res;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    private static function doState(array $in): array
    {
        $cfg = Config::load();
        $cron = Cron::ensure($cfg); // samonaprawa: jeśli cron nie jest zarejestrowany, spróbuj go zarejestrować (co najwyżej raz na minutę)
        $tz = Util::tz();
        $now = Util::now();
        $cont = Docker::containers();
        $stacks = Compose::stacks();
        $sched = [];
        foreach ($cfg['schedules'] as $s) {
            $s['description'] = Schedule::describe($s);
            $s['next'] = !empty($s['enabled']) ? Schedule::next($s, $now, $tz) : null;
            $sched[] = $s;
        }
        return [
            'ok' => true,
            'version' => Version::PLUGIN,
            'now' => $now, 'tz' => $tz->getName(),
            'docker_ok' => $cont['ok'], 'docker_error' => $cont['error'],
            'compose_manager' => Compose::managerRoot() !== null,
            'cron_file' => Cron::installed(),
            'cron_active' => $cron['active'],
            'cron_error' => $cron['error'],
            'last_tick' => Cron::lastTick(),
            'settings' => $cfg['settings'], 'protected' => $cfg['protected'], 'groups' => $cfg['groups'], 'dependencies' => $cfg['dependencies'],
            'schedules' => $sched,
            'containers' => $cont['list'], 'stacks' => $stacks['list'],
        ];
    }

    /** Ręczna rejestracja crona (przycisk w panelu) — zwraca diagnostykę, gdy się nie uda. */
    private static function doRegistercron(array $in): array
    {
        $cfg = Config::load();
        $r = Cron::register($cfg);
        return ['ok' => $r['active'], 'active' => $r['active'], 'error' => $r['error'], 'code' => $r['active'] ? 200 : 500];
    }

    private static function doSaveschedule(array $in): array
    {
        return self::mutate(static function (array $cfg) use ($in) {
            $groupIds = array_column($cfg['groups'], null, 'id');
            [$clean, $errs] = Config::sanitizeSchedule(is_array($in['schedule'] ?? null) ? $in['schedule'] : [], $groupIds);
            if ($clean === null) return self::err(implode('; ', $errs), 422, ['errors' => $errs]);
            $found = false;
            foreach ($cfg['schedules'] as $i => $s) if ($s['id'] === $clean['id']) { $cfg['schedules'][$i] = $clean; $found = true; }
            if (!$found) {
                if (count($cfg['schedules']) >= Config::MAX_SCHEDULES) return self::err('Osiągnięto limit harmonogramów', 422);
                $cfg['schedules'][] = $clean;
            }
            return ['ok' => true, 'id' => $clean['id'], '_cfg' => $cfg];
        });
    }

    private static function doDeleteschedule(array $in): array
    {
        $id = (string)($in['id'] ?? '');
        if (!Util::validId($id)) return self::err('Niepoprawny identyfikator', 422);
        return self::mutate(static function (array $cfg) use ($id) {
            $cfg['schedules'] = array_values(array_filter($cfg['schedules'], static fn($s) => $s['id'] !== $id));
            return ['ok' => true, '_cfg' => $cfg];
        });
    }

    private static function doToggleschedule(array $in): array
    {
        $id = (string)($in['id'] ?? '');
        if (!Util::validId($id)) return self::err('Niepoprawny identyfikator', 422);
        $on = filter_var($in['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return self::mutate(static function (array $cfg) use ($id, $on) {
            foreach ($cfg['schedules'] as &$s) if ($s['id'] === $id) $s['enabled'] = $on;
            return ['ok' => true, '_cfg' => $cfg];
        });
    }

    /** Wykonuje akcję harmonogramu w trybie symulacji (nic nie jest uruchamiane ani zatrzymywane). */
    private static function doSimulateschedule(array $in): array
    {
        $cfg = Config::load();
        [$s, $errs] = Config::sanitizeSchedule(is_array($in['schedule'] ?? null) ? $in['schedule'] : [], array_column($cfg['groups'], null, 'id'));
        if ($s === null) return self::err(implode('; ', $errs), 422);
        $ex = new Executor($cfg, true);
        $out = [];
        $steps = Schedule::isWindow($s) ? [$s['action'] === 'run_window' ? 'start' : 'stop', $s['action'] === 'run_window' ? 'stop' : 'start'] : [$s['action']];
        foreach ($steps as $a) $out[$a] = $ex->runMany($ex->resolve($s['target'], $a), $a, 'simulation', $s['id']);
        return ['ok' => true, 'results' => $out];
    }

    private static function doSavegroup(array $in): array
    {
        return self::mutate(static function (array $cfg) use ($in) {
            $g = is_array($in['group'] ?? null) ? $in['group'] : [];
            [$tmp, $errs] = Config::sanitize(['groups' => [$g]]);
            if (!$tmp['groups']) return self::err(implode('; ', $errs) ?: 'Niepoprawna grupa', 422);
            $new = $tmp['groups'][0];
            if ($errs) return self::err(implode('; ', $errs), 422);
            $found = false;
            foreach ($cfg['groups'] as $i => $x) if ($x['id'] === $new['id']) { $cfg['groups'][$i] = $new; $found = true; }
            if (!$found) {
                if (count($cfg['groups']) >= Config::MAX_GROUPS) return self::err('Osiągnięto limit grup', 422);
                $cfg['groups'][] = $new;
            }
            return ['ok' => true, 'id' => $new['id'], '_cfg' => $cfg];
        });
    }

    private static function doDeletegroup(array $in): array
    {
        $id = (string)($in['id'] ?? '');
        if (!Util::validId($id)) return self::err('Niepoprawny identyfikator', 422);
        return self::mutate(static function (array $cfg) use ($id) {
            $used = array_filter($cfg['schedules'], static fn($s) => $s['target']['type'] === 'group' && $s['target']['id'] === $id);
            if ($used) return self::err('Grupa jest używana przez ' . count($used) . ' harmonogram(ów) — najpierw je usuń lub zmień cel.', 409);
            $cfg['groups'] = array_values(array_filter($cfg['groups'], static fn($g) => $g['id'] !== $id));
            return ['ok' => true, '_cfg' => $cfg];
        });
    }

    private static function doSavesettings(array $in): array
    {
        return self::mutate(static function (array $cfg) use ($in) {
            $merged = array_merge($cfg['settings'], is_array($in['settings'] ?? null) ? $in['settings'] : []);
            [$tmp, $errs] = Config::sanitize(['settings' => $merged]);
            if ($errs) return self::err(implode('; ', $errs), 422);
            $cfg['settings'] = $tmp['settings'];
            return ['ok' => true, '_cfg' => $cfg];
        });
    }

    private static function doSaveprotected(array $in): array
    {
        return self::mutate(static function (array $cfg) use ($in) {
            [$tmp, $errs] = Config::sanitize(['protected' => is_array($in['protected'] ?? null) ? $in['protected'] : []]);
            if ($errs) return self::err(implode('; ', $errs), 422);
            $cfg['protected'] = $tmp['protected'];
            return ['ok' => true, '_cfg' => $cfg];
        });
    }

    /** Ustawia, czego potrzebuje jedna pozycja. Pusta lista „needs” usuwa zależność. */
    private static function doSavedependency(array $in): array
    {
        $dp = is_array($in['dependency'] ?? null) ? $in['dependency'] : [];
        $t = is_array($dp['target'] ?? null) ? Config::target($dp['target']) : null;
        if ($t === null || $t['type'] === 'group') return self::err('Niepoprawna pozycja', 422);
        return self::mutate(static function (array $cfg) use ($dp, $t) {
            $rest = array_values(array_filter($cfg['dependencies'], static fn($x) => Config::key($x['target']) !== Config::key($t)));
            if (!empty($dp['needs']) && count($rest) >= Config::MAX_DEPENDENCIES) return self::err('Osiągnięto limit zależności', 422);
            $rest[] = $dp;
            [$tmp, $errs] = Config::sanitize(['dependencies' => $rest]);
            if ($errs) return self::err(implode('; ', $errs), 422);
            $cfg['dependencies'] = $tmp['dependencies'];
            return ['ok' => true, '_cfg' => $cfg];
        });
    }

    /** Akcja natychmiastowa. Przy stop/restart wielu pozycji lub zależnościach wymaga potwierdzenia. */
    private static function doAct(array $in): array
    {
        // „action” to nazwa wywołania API („act”) — czasownik (start/stop/restart) przychodzi w polu „op”.
        $action = (string)($in['op'] ?? '');
        if (!in_array($action, ['start', 'stop', 'restart'], true)) return self::err('Niepoprawna akcja', 422);
        Docker::invalidate(); // decyzje („już działa”) na podstawie bieżącego stanu, nie pamięci podręcznej
        $cfg = Config::load();
        $units = [];
        $immediate = $action === 'start' && filter_var($in['immediate'] ?? false, FILTER_VALIDATE_BOOLEAN);
        foreach ((array)($in['targets'] ?? []) as $t) {
            $t = is_array($t) ? Config::target($t) : null;
            if ($t === null) return self::err('Niepoprawny cel', 422);
            if ($immediate && $t['type'] !== 'group') $immediate = false;
            $ex = new Executor($cfg);
            foreach ($ex->resolve($t, $action) as $u) $units[$u['type'] . ':' . $u['name']] = $u;
        }
        $units = array_values($units);
        if (!$units) return self::err('Nie wskazano żadnych pozycji', 422);
        if (count($units) > 50) return self::err('Zbyt wiele pozycji naraz (maks. 50)', 422);
        $ex = new Executor($cfg);
        if (in_array($action, ['stop', 'restart'], true) && !filter_var($in['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $warn = [];
            foreach ($units as $u) if ($ex->isProtected($u['type'], $u['name'])) $warn[] = $u['name'] . ' jest oznaczony jako chroniony przed harmonogramem — ręczna akcja go jednak wykona.';
            if (count($units) > 1) $warn[] = 'Zatrzymasz lub zrestartujesz ' . count($units) . ' pozycji naraz.';
            foreach ($units as $u) foreach ($ex->dependentWarnings($u, $action === 'stop' ? $units : []) as $w) $warn[] = 'Zależność: ' . $w . ' (zależne kontenery przestaną działać poprawnie)';
            $also = array_column(array_filter($ex->withDependencies($units, $action, 'manual'), static fn($u) => !empty($u['auto'])), 'name');
            if ($warn && $also) $warn[] = ($action === 'stop' ? 'Razem z tym zatrzyma się: ' : 'Najpierw uruchomi się: ') . implode(', ', $also) . '.';
            if ($warn) return ['ok' => true, 'needs_confirm' => true, 'warnings' => $warn];
        }
        foreach ($units as &$u) $u['delay'] = $immediate ? 0 : ($u['delay'] ?? 0);
        unset($u);
        if (filter_var($in['background'] ?? false, FILTER_VALIDATE_BOOLEAN) && ($job = Jobs::start($units, $action)) !== null) return ['ok' => true, 'job' => $job];
        $res = $ex->runMany($units, $action, 'manual');
        return ['ok' => true, 'results' => $res, 'dry_run' => !empty($cfg['settings']['dry_run'])];
    }

    /** Stan akcji uruchomionej w tle (act z background). */
    private static function doJob(array $in): array
    {
        $id = (string)($in['id'] ?? '');
        if (!Util::validId($id)) return self::err('Niepoprawny identyfikator', 422);
        $job = Jobs::get($id);
        if ($job === null) return self::err('Nie znaleziono zadania', 404);
        if ($job['status'] === 'failed') return self::err((string)$job['error'], 500);
        return ['ok' => true] + $job;
    }

    /** Podgląd zdarzeń szkicu harmonogramu w najbliższych N dniach (kreator). */
    private static function doPreview(array $in): array
    {
        $cfg = Config::load();
        [$s, $errs] = Config::sanitizeSchedule(is_array($in['schedule'] ?? null) ? $in['schedule'] : [], array_column($cfg['groups'], null, 'id'));
        if ($s === null) return ['ok' => true, 'valid' => false, 'errors' => $errs, 'occurrences' => []];
        $s['enabled'] = true;
        $days = max(1, min(31, (int)($in['days'] ?? 7)));
        $now = Util::now();
        return ['ok' => true, 'valid' => true, 'errors' => [], 'description' => Schedule::describe($s),
            'occurrences' => Schedule::occurrences($s, $now, $now + $days * 86400, Util::tz())];
    }

    /** Kalendarz tygodniowy: wystąpienia wszystkich aktywnych harmonogramów. */
    private static function doCalendar(array $in): array
    {
        $cfg = Config::load();
        $from = filter_var($in['from'] ?? Util::now(), FILTER_VALIDATE_INT);
        $from = $from === false ? Util::now() : $from;
        $to = $from + 7 * 86400;
        $ex = new Executor($cfg);
        $occ = Schedule::calendar($cfg['schedules'], $from, $to, Util::tz());
        $label = [];
        foreach ($cfg['schedules'] as $s) $label[$s['id']] = ['target' => $ex->targetLabel($s['target']), 'action' => $s['action']];
        foreach ($occ as &$o) $o += $label[$o['schedule_id']] ?? [];
        return ['ok' => true, 'from' => $from, 'to' => $to, 'tz' => Util::tzName(), 'occurrences' => $occ];
    }

    private static function doHistory(array $in): array { return ['ok' => true, 'entries' => Logger::read(500)]; }
    private static function doClearhistory(array $in): array { Logger::clear(); return ['ok' => true]; }

    private static function doExport(array $in): array
    {
        $cfg = Config::load();
        return ['ok' => true, 'filename' => 'DockerScheduler-' . date('Ymd-His', Util::now()) . '.json', 'config' => $cfg + ['exported_by' => 'DockerScheduler ' . Version::PLUGIN]];
    }

    /** mode: replace (domyślnie) | merge. Przy konflikcie identyfikatorów w trybie merge dane importu dostają nowe ID. */
    private static function doImport(array $in): array
    {
        $raw = $in['config'] ?? null;
        if (!is_array($raw)) return self::err('Plik nie zawiera poprawnej konfiguracji', 422);
        $mode = ($in['mode'] ?? 'replace') === 'merge' ? 'merge' : 'replace';
        [$imp, $errs] = Config::sanitize($raw);
        return self::mutate(static function (array $cfg) use ($imp, $errs, $mode) {
            if ($mode === 'replace') { $new = $imp; }
            else {
                $new = $cfg;
                $remap = [];
                $used = array_column($cfg['groups'], 'id');
                foreach ($imp['groups'] as $g) {
                    if (in_array($g['id'], $used, true)) { $old = $g['id']; $g['id'] = Util::newId(); $remap[$old] = $g['id']; }
                    $new['groups'][] = $g;
                }
                $usedS = array_column($cfg['schedules'], 'id');
                foreach ($imp['schedules'] as $s) {
                    if ($s['target']['type'] === 'group' && isset($remap[$s['target']['id']])) $s['target']['id'] = $remap[$s['target']['id']];
                    if (in_array($s['id'], $usedS, true)) $s['id'] = Util::newId();
                    $new['schedules'][] = $s;
                }
                $seen = [];
                foreach (array_merge($cfg['protected'], $imp['protected']) as $p) $seen[$p['type'] . ':' . $p['name']] = $p;
                $new['protected'] = array_values($seen);
                $deps = [];
                foreach (array_merge($cfg['dependencies'], $imp['dependencies']) as $dp) $deps[Config::key($dp['target'])] = $dp;
                [$tmp, $depErrs] = Config::sanitize(['dependencies' => array_values($deps)]); // połączenie dwóch list może utworzyć pętlę
                $new['dependencies'] = $tmp['dependencies'];
                $errs = array_merge($errs, $depErrs);
            }
            return ['ok' => true, 'warnings' => $errs, 'imported' => ['schedules' => count($imp['schedules']), 'groups' => count($imp['groups'])], '_cfg' => $new];
        });
    }
}
