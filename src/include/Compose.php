<?php
declare(strict_types=1);
namespace DS;

/** Wykrywanie i obsługa stosów Docker Compose (z `docker compose ls`, etykiet kontenerów i katalogów Compose Managera). */
final class Compose
{
    private const FILE_NAMES = ['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'];
    private const OVERRIDES  = ['docker-compose.override.yml', 'docker-compose.override.yaml', 'compose.override.yml', 'compose.override.yaml'];

    /** Parser `docker compose ls -a --format json` → [nazwa => [status, config_files[]]]. */
    public static function parseLs(string $json): array
    {
        $arr = json_decode($json, true);
        $out = [];
        if (!is_array($arr)) return $out;
        foreach ($arr as $p) {
            $n = (string)($p['Name'] ?? '');
            if (!Util::validProjectName($n)) continue;
            $out[$n] = [
                'status' => (string)($p['Status'] ?? ''),
                'files' => array_values(array_filter(explode(',', (string)($p['ConfigFiles'] ?? '')), 'strlen')),
            ];
        }
        return $out;
    }

    /** Katalog projektów Compose Managera z jego pliku cfg (jeśli wtyczka jest zainstalowana). */
    public static function managerRoot(): ?string
    {
        $cfg = getenv('DS_COMPOSE_MANAGER_CFG') ?: '/boot/config/plugins/compose.manager/compose.manager.cfg';
        $ini = @parse_ini_file($cfg, false, INI_SCANNER_RAW);
        if (!is_array($ini)) $ini = [];
        // Compose Manager zapisuje PROJECTS_FOLDER dopiero po zmianie ustawień — wcześniej obowiązuje katalog domyślny
        $root = trim((string)($ini['PROJECTS_FOLDER'] ?? ''), "\"' ") ?: dirname($cfg) . '/projects';
        return ($root !== '' && is_dir($root)) ? rtrim($root, '/') : null;
    }

    /** Odczyt projektów z katalogu Compose Managera. @return array<string,array> nazwa projektu → info */
    public static function scanManagerProjects(string $root): array
    {
        $out = [];
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $base = basename($dir);
            $read = static fn(string $f) => is_file("$dir/$f") ? trim((string)@file_get_contents("$dir/$f")) : '';
            $project = $read('project_name');
            $legacy = ltrim($project !== '' ? $project : strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', $base) ?? ''), '_-'); // nazwa z wersji ≤ 0.3.3
            // Tak nazywa projekt sam Compose Manager (sanitizeStr); inna nazwa = drugi, zdublowany stos
            if ($project === '') $project = strtolower(strtr($read('name') ?: $base, '. -', '___'));
            if (!Util::validProjectName($project)) $project = $legacy;
            if (!Util::validProjectName($project)) continue;
            $workDir = $dir;
            $indirect = $read('indirect');
            if ($indirect !== '' && is_dir($indirect) && $indirect[0] === '/') $workDir = rtrim($indirect, '/');
            $files = self::findFiles($workDir);
            if (!$files && $workDir !== $dir) $files = self::findFiles($dir);
            if (!$files) continue; // bez plików compose nie da się uruchomić stosu od zera
            $out[$project] = ['display' => $read('name') ?: $base, 'dir' => $workDir, 'files' => $files,
                'env' => is_file($read('envpath')) ? $read('envpath') : '', 'alias' => $legacy];
        }
        return $out;
    }

    /** @return string[] */
    public static function findFiles(string $dir): array
    {
        foreach (self::FILE_NAMES as $f) {
            if (is_file("$dir/$f")) {
                $files = ["$dir/$f"];
                foreach (self::OVERRIDES as $o) if (is_file("$dir/$o")) { $files[] = "$dir/$o"; break; }
                return $files;
            }
        }
        return [];
    }

    /** Stos z Compose Managera, który już istnieje w Dockerze pod inną nazwą, dostaje tę nazwę (po ścieżce pliku compose lub dawnej nazwie). */
    private static function matchRunning(array $containers, array $ls, array $mgr): array
    {
        $known = array_flip(array_filter(array_column($containers, 'project'), 'strlen')) + $ls;
        $out = [];
        foreach ($mgr as $name => $m) {
            if (!isset($known[$name])) {
                $hit = null;
                foreach ($ls as $p => $x) if (in_array($m['files'][0] ?? '', $x['files'], true)) { $hit = $p; break; }
                if ($hit === null && isset($known[$m['alias'] ?? '']) && !isset($mgr[$m['alias']])) $hit = $m['alias'];
                if ($hit !== null && !isset($mgr[$hit])) $name = $hit;
            }
            $out[$name] = $m;
        }
        return $out;
    }

    /**
     * Scala źródła w listę stosów.
     * @param array $containers wynik Docker::parsePs
     * @param array $ls wynik parseLs
     * @param array $mgr wynik scanManagerProjects
     * @return array<int,array>
     */
    public static function merge(array $containers, array $ls, array $mgr): array
    {
        $stacks = [];
        $mgr = self::matchRunning($containers, $ls, $mgr);
        foreach ($containers as $c) {
            if ($c['project'] === '' || !Util::validProjectName($c['project'])) continue;
            $p = $c['project'];
            $stacks[$p] ??= ['containers' => [], 'services' => []];
            $stacks[$p]['containers'][] = ['name' => $c['name'], 'state' => $c['state'], 'service' => $c['service']];
            if ($c['service'] !== '') $stacks[$p]['services'][$c['service']] = true;
        }
        foreach (array_keys($ls) as $p) $stacks[$p] ??= ['containers' => [], 'services' => []];
        foreach (array_keys($mgr) as $p) $stacks[$p] ??= ['containers' => [], 'services' => []];

        $out = [];
        foreach ($stacks as $name => $st) {
            $total = count($st['containers']);
            $running = count(array_filter($st['containers'], static fn($c) => $c['state'] === 'running'));
            $state = $total === 0 ? 'down' : ($running === 0 ? 'stopped' : ($running === $total ? 'running' : 'partial'));
            $files = $mgr[$name]['files'] ?? ($ls[$name]['files'] ?? []);
            $out[] = [
                'name' => $name,
                'display' => $mgr[$name]['display'] ?? $name,
                'state' => $state,
                'services' => count($st['services']),
                'containers_total' => $total,
                'containers_running' => $running,
                'containers' => array_column($st['containers'], 'name'),
                'files' => $files,
                'env' => $mgr[$name]['env'] ?? '',
                'alias' => $mgr[$name]['alias'] ?? '',
                'dir' => $mgr[$name]['dir'] ?? ($files ? dirname($files[0]) : ''),
                'source' => isset($mgr[$name]) ? 'compose.manager' : 'docker',
                'can_create' => (bool)$files,
            ];
        }
        usort($out, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** Liczba usług stosu, który jeszcze nie ma kontenerów (z plików compose; wynik w cache RAM). */
    public static function countServices(array $files): int
    {
        if (!$files) return 0;
        $sig = '';
        foreach ($files as $f) $sig .= $f . '@' . (int)@filemtime($f) . "\n";
        $cache = Util::ramDir() . '/svc-' . sha1($sig) . '.txt';
        if (is_file($cache)) return (int)file_get_contents($cache);
        $cmd = [Util::dockerBin(), 'compose'];
        foreach ($files as $f) { $cmd[] = '-f'; $cmd[] = $f; }
        array_push($cmd, 'config', '--services');
        $r = Proc::run($cmd, 15);
        if ($r['code'] !== 0) return 0;
        $n = count(array_filter(explode("\n", trim($r['out'])), 'strlen'));
        Util::ensureDir(Util::ramDir(), 0700);
        @file_put_contents($cache, (string)$n);
        return $n;
    }

    /** @return array{ok:bool,list:array,error:string} */
    public static function stacks(): array
    {
        $cont = Docker::containers();
        $list = Docker::cached('stacks', static function () use ($cont) {
            $r = Proc::run([Util::dockerBin(), 'compose', 'ls', '-a', '--format', 'json'], 20);
            $ls = $r['code'] === 0 ? self::parseLs($r['out']) : [];
            $root = self::managerRoot();
            $mgr = $root ? self::scanManagerProjects($root) : [];
            if (!$cont['ok']) return null;
            $stacks = self::merge($cont['list'], $ls, $mgr);
            foreach ($stacks as &$s) {
                if ($s['services'] === 0 && $s['files']) $s['services'] = self::countServices($s['files']);
            }
            return $stacks;
        });
        return ['ok' => $cont['ok'], 'list' => $list, 'error' => $cont['error']];
    }

    public static function find(string $name): ?array
    {
        $list = self::stacks()['list'];
        foreach ($list as $s) if ($s['name'] === $name) return $s;
        foreach ($list as $s) if ($s['alias'] === $name) return $s; // harmonogram zapisany pod dawną nazwą
        return null;
    }

    /** Polecenie dla akcji na stosie (tablica argumentów — bez powłoki). Zwraca null, gdy akcja niemożliwa. */
    public static function buildCommand(array $stack, string $action, int $stopTimeout): ?array
    {
        $bin = Util::dockerBin();
        $name = $stack['name'];
        if (!Util::validProjectName($name)) return null;
        $hasContainers = ($stack['containers_total'] ?? 0) > 0;
        if ($action === 'restart' && !$hasContainers) $action = 'start';
        switch ($action) {
            case 'start':
                if ($hasContainers) return [$bin, 'compose', '-p', $name, 'start'];
                if (empty($stack['files'])) return null;
                $cmd = [$bin, 'compose', '-p', $name];
                foreach ($stack['files'] as $f) { $cmd[] = '-f'; $cmd[] = $f; }
                if (!empty($stack['dir'])) { $cmd[] = '--project-directory'; $cmd[] = $stack['dir']; }
                if (!empty($stack['env'])) { $cmd[] = '--env-file'; $cmd[] = $stack['env']; }
                array_push($cmd, 'up', '-d');
                return $cmd;
            case 'stop':
                return $hasContainers ? [$bin, 'compose', '-p', $name, 'stop', '-t', (string)$stopTimeout] : null;
            case 'restart':
                return [$bin, 'compose', '-p', $name, 'restart', '-t', (string)$stopTimeout];
        }
        return null;
    }

    /** @return array{ok:bool,message:string,noop?:bool} */
    public static function act(string $name, string $action, int $stopTimeout = 30): array
    {
        $stack = self::find($name);
        if ($stack === null) return ['ok' => false, 'message' => 'Stos nie istnieje'];
        $cmd = self::buildCommand($stack, $action, $stopTimeout);
        if ($cmd === null) {
            return $action === 'stop'
                ? ['ok' => true, 'message' => 'Stos nie ma kontenerów — nic do zatrzymania', 'noop' => true]
                : ['ok' => false, 'message' => 'Brak plików compose — nie można uruchomić stosu'];
        }
        $r = Proc::run($cmd, $stopTimeout * max(1, $stack['containers_total']) + 180);
        Docker::invalidate();
        if ($r['timeout']) return ['ok' => false, 'message' => 'Przekroczono limit czasu'];
        return $r['code'] === 0 ? ['ok' => true, 'message' => 'OK'] : ['ok' => false, 'message' => trim(mb_substr($r['err'], -400)) ?: "kod wyjścia {$r['code']}"];
    }
}
