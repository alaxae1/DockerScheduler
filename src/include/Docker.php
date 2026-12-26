<?php
declare(strict_types=1);
namespace DS;

/** Warstwa pobierania stanu kontenerów i wykonywania akcji na pojedynczych kontenerach. */
final class Docker
{
    private const TTL = 5;

    /** Wartość etykiety z płaskiego ciągu „k=v,k=v” z `docker ps` (wartości z przecinkami są ucinane — używamy tylko prostych). */
    public static function label(string $labels, string $key): string
    {
        return preg_match('/(?:^|,)' . preg_quote($key, '/') . '=([^,]*)/', $labels, $m) ? $m[1] : '';
    }

    public static function normState(string $state): string
    {
        return match (strtolower($state)) {
            'running' => 'running',
            'paused' => 'paused',
            'restarting' => 'restarting',
            'exited', 'dead' => 'stopped',
            'created' => 'created',
            default => 'other',
        };
    }

    /** Parser wyjścia `docker ps -a --format '{{json .}}'` (jedna linia JSON na kontener). */
    public static function parsePs(string $out): array
    {
        $list = [];
        foreach (preg_split('/\R/', trim($out)) ?: [] as $line) {
            if ($line === '') continue;
            $r = json_decode($line, true);
            if (!is_array($r) || !isset($r['Names'])) continue;
            $name = explode(',', (string)$r['Names'])[0];
            if (!Util::validContainerName($name)) continue;
            $labels = (string)($r['Labels'] ?? '');
            $icon = self::label($labels, 'net.unraid.docker.icon');
            $list[] = [
                'id' => (string)($r['ID'] ?? ''),
                'name' => $name,
                'image' => (string)($r['Image'] ?? ''),
                'state' => self::normState((string)($r['State'] ?? '')),
                'status' => (string)($r['Status'] ?? ''),
                'icon' => preg_match('#^https?://#i', $icon) ? $icon : '',
                'project' => self::label($labels, 'com.docker.compose.project'),
                'service' => self::label($labels, 'com.docker.compose.service'),
            ];
        }
        usort($list, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $list;
    }

    private static function cacheFile(string $k): string { return Util::ramDir() . "/cache-$k.json"; }

    public static function cached(string $key, callable $fn): array
    {
        $f = self::cacheFile($key);
        clearstatcache(true, $f);
        if (is_file($f) && Util::now() - (int)@filemtime($f) < self::TTL) {
            $d = Util::readJson($f);
            if ($d !== null && array_key_exists('v', $d)) return $d['v'];
        }
        $gen = self::generation();
        $v = $fn();
        // null = odczyt się nie udał; inna generacja = w trakcie odczytu ktoś wykonał akcję, więc wynik może być nieaktualny
        if ($v === null) return [];
        Util::ensureDir(Util::ramDir(), 0700);
        if ($gen === self::generation()) Util::atomicWrite($f, json_encode(['v' => $v, 'at' => microtime(true)], JSON_INVALID_UTF8_SUBSTITUTE));
        return $v;
    }

    private static function generation(): string { return (string)@file_get_contents(Util::ramDir() . '/generation'); }

    public static function invalidate(): void
    {
        Util::ensureDir(Util::ramDir(), 0700);
        @file_put_contents(Util::ramDir() . '/generation', bin2hex(random_bytes(6)));
        foreach (glob(Util::ramDir() . '/cache-*.json') ?: [] as $f) @unlink($f);
    }

    /** @return array{ok:bool,list:array,error:string} */
    public static function containers(): array
    {
        $res = ['ok' => true, 'list' => [], 'error' => ''];
        $list = self::cached('containers', static function () use (&$res) {
            $r = Proc::run([Util::dockerBin(), 'ps', '-a', '--format', '{{json .}}'], 20);
            if ($r['code'] !== 0) { $res['ok'] = false; $res['error'] = trim($r['err']) ?: 'docker ps failed'; return null; }
            return self::parsePs($r['out']);
        });
        $res['list'] = $list;
        return $res;
    }

    /**
     * Mapa zależności: nazwa → lista kontenerów, które od niej zależą (z `docker inspect`).
     * Źródła: --network container:X, --link, compose depends_on.
     * @return array<string,string[]>
     */
    public static function parseDependents(string $inspectJson): array
    {
        $arr = json_decode($inspectJson, true);
        if (!is_array($arr)) return [];
        $byId = $bySvc = [];
        foreach ($arr as $c) {
            $n = ltrim((string)($c['Name'] ?? ''), '/');
            $byId[(string)($c['Id'] ?? '')] = $n;
            $l = $c['Config']['Labels'] ?? [];
            if (!empty($l['com.docker.compose.project']) && !empty($l['com.docker.compose.service'])) {
                $bySvc[$l['com.docker.compose.project'] . '/' . $l['com.docker.compose.service']][] = $n;
            }
        }
        $names = array_flip(array_values($byId));
        $dep = [];
        foreach ($arr as $c) {
            $me = ltrim((string)($c['Name'] ?? ''), '/');
            $needs = [];
            $nm = (string)($c['HostConfig']['NetworkMode'] ?? '');
            if (str_starts_with($nm, 'container:')) {
                $ref = substr($nm, 10);
                $needs[] = $byId[$ref] ?? (isset($names[$ref]) ? $ref : '');
            }
            foreach ((array)($c['HostConfig']['Links'] ?? []) as $lnk) {
                $needs[] = ltrim(explode(':', (string)$lnk)[0], '/');
            }
            $l = $c['Config']['Labels'] ?? [];
            $proj = $l['com.docker.compose.project'] ?? '';
            foreach (array_filter(explode(',', (string)($l['com.docker.compose.depends_on'] ?? ''))) as $d) {
                $svc = explode(':', $d)[0];
                foreach ($bySvc["$proj/$svc"] ?? [] as $n) $needs[] = $n;
            }
            foreach (array_unique(array_filter($needs)) as $n) {
                if ($n !== $me) $dep[$n][] = $me;
            }
        }
        return $dep;
    }

    public static function dependents(): array
    {
        return self::cached('deps', static function () {
            $names = array_column(self::containers()['list'], 'name');
            if (!$names) return [];
            $r = Proc::run(array_merge([Util::dockerBin(), 'inspect'], $names), 30);
            return $r['code'] === 0 ? self::parseDependents($r['out']) : [];
        });
    }

    /** @return array{ok:bool,message:string} */
    public static function act(string $name, string $action, int $stopTimeout = 30): array
    {
        if (!Util::validContainerName($name) || !in_array($action, ['start', 'stop', 'restart'], true)) {
            return ['ok' => false, 'message' => 'Niepoprawny kontener lub akcja'];
        }
        $cmd = [Util::dockerBin(), $action];
        if ($action !== 'start') { $cmd[] = '-t'; $cmd[] = (string)$stopTimeout; }
        $cmd[] = $name;
        $r = Proc::run($cmd, $stopTimeout + 60);
        // Wstrzymanego (Pause) kontenera nie da się uruchomić przez „start” — trzeba go wznowić
        if ($action === 'start' && $r['code'] !== 0 && str_contains($r['err'], 'paused')) $r = Proc::run([Util::dockerBin(), 'unpause', $name], 60);
        self::invalidate();
        if ($r['timeout']) return ['ok' => false, 'message' => 'Przekroczono limit czasu'];
        return $r['code'] === 0 ? ['ok' => true, 'message' => 'OK'] : ['ok' => false, 'message' => trim($r['err']) ?: "kod wyjścia {$r['code']}"];
    }
}
