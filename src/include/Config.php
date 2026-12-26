<?php
declare(strict_types=1);
namespace DS;

/** Konfiguracja trwała (flash). Zapis tylko przy zmianie. Wszystko, co wchodzi z UI/importu, przechodzi przez sanitize(). */
final class Config
{
    public const ACTIONS = ['start', 'stop', 'restart', 'run_window', 'off_window'];
    public const WINDOW_ACTIONS = ['run_window', 'off_window'];
    public const LOG_LEVELS = ['error', 'info', 'debug'];
    public const MAX_SCHEDULES = 500;
    public const MAX_GROUPS = 100;
    public const MAX_DEPENDENCIES = 300;

    public static function path(): string { return Util::flashDir() . '/config.json'; }

    public static function defaults(): array
    {
        return [
            'version' => Version::CONFIG_SCHEMA,
            'settings' => [
                'enabled' => true,
                'dry_run' => false,
                'default_delay' => 5,
                'stop_timeout' => 30,
                'log_level' => 'info',
                'history_limit' => 300,
                'notify_success' => false,
                'notify_error' => true,
                'reconcile_on_start' => false,
                'boot_delay' => 90,
            ],
            'protected' => [],
            'groups' => [],
            'dependencies' => [],
            'schedules' => [],
        ];
    }

    public static function load(): array
    {
        $raw = Util::readJson(self::path());
        if ($raw === null && is_file(self::path())) $raw = Util::readJson(self::path() . '.bak'); // plik uszkodzony (np. zanik prądu)
        if ($raw === null) return self::defaults();
        [$cfg] = self::sanitize($raw);
        return $cfg;
    }

    public static function save(array $cfg): bool
    {
        $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $old = @file_get_contents(self::path());
        if (is_string($old) && is_array(json_decode($old, true)) && $old !== $json . "\n") Util::atomicWrite(self::path() . '.bak', $old);
        return $json !== false && Util::atomicWrite(self::path(), $json . "\n");
    }

    /** @return array{0:array,1:string[]} [config, errors] — niepoprawne elementy są odrzucane z komunikatem. */
    public static function sanitize(array $in): array
    {
        $cfg = self::defaults();
        $errors = [];
        $d = $cfg['settings'];

        $s = is_array($in['settings'] ?? null) ? $in['settings'] : [];
        foreach (['enabled', 'dry_run', 'notify_success', 'notify_error', 'reconcile_on_start'] as $k) {
            if (array_key_exists($k, $s)) $cfg['settings'][$k] = filter_var($s[$k], FILTER_VALIDATE_BOOLEAN);
        }
        foreach ([['default_delay', 0, 3600], ['stop_timeout', 1, 600], ['history_limit', 20, 5000], ['boot_delay', 0, 900]] as [$k, $lo, $hi]) {
            if (array_key_exists($k, $s)) {
                $v = filter_var($s[$k], FILTER_VALIDATE_INT);
                if ($v === false || $v < $lo || $v > $hi) $errors[] = "settings.{$k}: dozwolone {$lo}–{$hi}";
                else $cfg['settings'][$k] = $v;
            }
        }
        if (isset($s['log_level'])) {
            if (in_array($s['log_level'], self::LOG_LEVELS, true)) $cfg['settings']['log_level'] = $s['log_level'];
            else $errors[] = 'settings.log_level: nieznany poziom';
        }

        // chronione
        $seen = [];
        foreach ((array)($in['protected'] ?? []) as $p) {
            $t = is_array($p) ? self::target($p) : null;
            if ($t === null || $t['type'] === 'group') { $errors[] = 'protected: niepoprawny wpis'; continue; }
            $key = $t['type'] . ':' . $t['name'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $cfg['protected'][] = $t;
        }

        // grupy
        $groupIds = [];
        foreach (array_slice((array)($in['groups'] ?? []), 0, self::MAX_GROUPS) as $g) {
            if (!is_array($g)) continue;
            $name = Util::cleanText($g['name'] ?? '', 60);
            if ($name === '') { $errors[] = 'grupa: brak nazwy'; continue; }
            $id = (isset($g['id']) && is_string($g['id']) && Util::validId($g['id'])) ? $g['id'] : Util::newId();
            if (isset($groupIds[$id])) $id = Util::newId();
            $members = [];
            foreach ((array)($g['members'] ?? []) as $m) {
                $t = is_array($m) ? self::target($m) : null;
                if ($t === null || $t['type'] === 'group') { $errors[] = "grupa $name: niepoprawny element"; continue; }
                $members[] = $t;
            }
            $delay = null;
            if (isset($g['delay']) && $g['delay'] !== '' && $g['delay'] !== null) {
                $dv = filter_var($g['delay'], FILTER_VALIDATE_INT);
                if ($dv === false || $dv < 0 || $dv > 3600) $errors[] = "grupa $name: opóźnienie 0–3600 s";
                else $delay = $dv;
            }
            $groupIds[$id] = true;
            $cfg['groups'][] = ['id' => $id, 'name' => $name, 'members' => $members, 'delay' => $delay];
        }

        // zależności: „target” potrzebuje „needs” (kontenery lub stosy)
        $graph = [];
        foreach (array_slice((array)($in['dependencies'] ?? []), 0, self::MAX_DEPENDENCIES) as $dp) {
            $t = is_array($dp) && is_array($dp['target'] ?? null) ? self::target($dp['target']) : null;
            if ($t === null || $t['type'] === 'group') { $errors[] = 'zależność: niepoprawna pozycja'; continue; }
            $key = self::key($t);
            if (isset($graph[$key])) { $errors[] = "zależność {$t['name']}: powtórzony wpis"; continue; }
            $needs = [];
            foreach ((array)($dp['needs'] ?? []) as $nd) {
                $n = is_array($nd) ? self::target($nd) : null;
                if ($n === null || $n['type'] === 'group') { $errors[] = "zależność {$t['name']}: niepoprawny element"; continue; }
                $nk = self::key($n);
                if (isset($needs[$nk])) continue;
                if ($nk === $key || self::reaches($graph, $nk, $key)) {
                    $errors[] = "zależność {$t['name']} → {$n['name']}: powstałaby pętla (pozycje wymagałyby siebie nawzajem)";
                    continue;
                }
                $needs[$nk] = $n;
            }
            if (!$needs) continue;
            $graph[$key] = array_keys($needs);
            $cfg['dependencies'][] = ['target' => $t, 'needs' => array_values($needs), 'stop_with' => filter_var($dp['stop_with'] ?? false, FILTER_VALIDATE_BOOLEAN)];
        }

        // harmonogramy
        $schedIds = [];
        foreach (array_slice((array)($in['schedules'] ?? []), 0, self::MAX_SCHEDULES) as $i => $sc) {
            if (!is_array($sc)) continue;
            [$clean, $errs] = self::sanitizeSchedule($sc, $groupIds);
            foreach ($errs as $e) $errors[] = 'harmonogram #' . ($i + 1) . ': ' . $e;
            if ($clean === null) continue;
            if (isset($schedIds[$clean['id']])) $clean['id'] = Util::newId();
            $schedIds[$clean['id']] = true;
            $cfg['schedules'][] = $clean;
        }
        return [$cfg, $errors];
    }

    /** Klucz pozycji, np. „container:searxng”. */
    public static function key(array $t): string { return $t['type'] . ':' . ($t['name'] ?? $t['id'] ?? ''); }

    /** Czy w grafie zależności (klucz → klucze wymaganych) da się dojść z $from do $to. */
    private static function reaches(array $graph, string $from, string $to): bool
    {
        $stack = [$from];
        $seen = [];
        while ($stack) {
            $k = array_pop($stack);
            if ($k === $to) return true;
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            foreach ($graph[$k] ?? [] as $n) $stack[] = $n;
        }
        return false;
    }

    /** @return array{type:string,name?:string,id?:string}|null */
    public static function target(array $t): ?array
    {
        $type = $t['type'] ?? '';
        if ($type === 'container' && is_string($t['name'] ?? null) && Util::validContainerName($t['name'])) return ['type' => 'container', 'name' => $t['name']];
        if ($type === 'stack' && is_string($t['name'] ?? null) && Util::validProjectName($t['name'])) return ['type' => 'stack', 'name' => $t['name']];
        if ($type === 'group' && is_string($t['id'] ?? null) && Util::validId($t['id'])) return ['type' => 'group', 'id' => $t['id']];
        return null;
    }

    /** @return array{0:?array,1:string[]} */
    public static function sanitizeSchedule(array $sc, array $groupIds): array
    {
        $e = [];
        $target = is_array($sc['target'] ?? null) ? self::target($sc['target']) : null;
        if ($target === null) $e[] = 'niepoprawny cel';
        elseif ($target['type'] === 'group' && !isset($groupIds[$target['id']])) $e[] = 'grupa nie istnieje';

        $action = $sc['action'] ?? '';
        if (!in_array($action, self::ACTIONS, true)) $e[] = 'nieznana akcja';

        $days = [];
        foreach ((array)($sc['days'] ?? []) as $dv) {
            $n = filter_var($dv, FILTER_VALIDATE_INT);
            if ($n !== false && $n >= 1 && $n <= 7) $days[$n] = $n;
        }
        ksort($days);
        $days = array_values($days);
        if (!$days) $e[] = 'wybierz co najmniej jeden dzień';

        $time = is_string($sc['time'] ?? null) ? $sc['time'] : '';
        if (!Util::validTime($time)) $e[] = 'niepoprawna godzina (HH:MM)';

        $isWindow = in_array($action, self::WINDOW_ACTIONS, true);
        $end = null; $off = 0;
        if ($isWindow) {
            $end = is_string($sc['end_time'] ?? null) ? $sc['end_time'] : '';
            if (!Util::validTime($end)) { $e[] = 'niepoprawna godzina końca (HH:MM)'; $end = null; }
            $off = filter_var($sc['end_day_offset'] ?? 0, FILTER_VALIDATE_INT);
            if ($off === false || $off < 0 || $off > 6) { $e[] = 'przesunięcie dnia końca 0–6'; $off = 0; }
            if ($end !== null && Util::validTime($time) && $off === 0 && $end <= $time) $e[] = 'koniec musi być po początku (albo wybierz „następnego dnia”)';
        }

        $from = $to = null;
        foreach (['date_from' => &$from, 'date_to' => &$to] as $k => &$ref) {
            $v = $sc[$k] ?? null;
            if ($v === null || $v === '') continue;
            if (is_string($v) && Util::validDate($v)) $ref = $v; else $e[] = "$k: niepoprawna data";
        }
        unset($ref);
        if ($from !== null && $to !== null && $from > $to) $e[] = 'zakres dat: „od” po „do”';

        if ($e) return [null, $e];
        $id = (isset($sc['id']) && is_string($sc['id']) && Util::validId($sc['id'])) ? $sc['id'] : Util::newId();
        return [[
            'id' => $id,
            'label' => Util::cleanText($sc['label'] ?? '', 80),
            'enabled' => array_key_exists('enabled', $sc) ? filter_var($sc['enabled'], FILTER_VALIDATE_BOOLEAN) : true,
            'target' => $target,
            'action' => $action,
            'days' => $days,
            'time' => $time,
            'end_time' => $end,
            'end_day_offset' => $off,
            'date_from' => $from,
            'date_to' => $to,
        ], []];
    }
}
