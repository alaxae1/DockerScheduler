<?php
declare(strict_types=1);
namespace DS;

/** Warstwa wykonawcza: rozwiązuje cele (kontener/stos/grupa), pilnuje ochrony, symulacji, logów i powiadomień. */
final class Executor
{
    private array $cfg;
    private bool $forceDry;

    public function __construct(array $cfg, bool $forceDry = false)
    {
        $this->cfg = $cfg;
        $this->forceDry = $forceDry;
    }

    public function isProtected(string $type, string $name): bool
    {
        foreach ($this->cfg['protected'] as $p) if ($p['type'] === $type && $p['name'] === $name) return true;
        if ($type === 'stack') {
            $st = Compose::find($name);
            foreach ($st['containers'] ?? [] as $c) if ($this->isProtected('container', $c)) return true;
        }
        return false;
    }

    /** @return array<int,array{type:string,name:string,delay:?int}> */
    public function resolve(array $target, string $action = 'start'): array
    {
        if ($target['type'] !== 'group') return [['type' => $target['type'], 'name' => $target['name'], 'delay' => null]];
        foreach ($this->cfg['groups'] as $g) {
            if ($g['id'] !== $target['id']) continue;
            $units = array_map(static fn($m) => ['type' => $m['type'], 'name' => $m['name'], 'delay' => $g['delay']], $g['members']);
            return $action === 'stop' ? array_reverse($units) : $units; // zatrzymanie w odwrotnej kolejności niż start
        }
        return [];
    }

    public function targetLabel(array $target): string
    {
        if ($target['type'] === 'group') {
            foreach ($this->cfg['groups'] as $g) if ($g['id'] === $target['id']) return 'grupa „' . $g['name'] . '”';
            return 'grupa (usunięta)';
        }
        return ($target['type'] === 'stack' ? 'stos ' : '') . $target['name'];
    }

    /** Nazwy kontenerów, z których składa się jednostka. @return string[] */
    private function containersOf(array $unit): array
    {
        return $unit['type'] === 'container' ? [$unit['name']] : (Compose::find($unit['name'])['containers'] ?? []);
    }

    /**
     * Działające pozycje, które potrzebują tej jednostki: wykryte w Dockerze oraz ustawione w „Grupy i ochrona”.
     * @param array $ignore jednostki pomijane (np. zatrzymywane w tej samej akcji)
     * @return array<string,string[]> potrzebny kontener lub stos → nazwy zależnych
     */
    private function runningDependents(array $unit, array $ignore = []): array
    {
        $running = $skipName = $skipKey = [];
        foreach (Docker::containers()['list'] as $c) if ($c['state'] === 'running') $running[$c['name']] = true;
        foreach (array_merge([$unit], $ignore) as $u) {
            $skipKey[Config::key($u)] = true;
            foreach ($this->containersOf($u) as $n) $skipName[$n] = $skipKey["container:$n"] = true;
        }
        $names = $this->containersOf($unit);
        $docker = Docker::dependents();
        $out = [];
        foreach ($names as $n) foreach ($docker[$n] ?? [] as $d) if (isset($running[$d]) && !isset($skipName[$d])) $out[$n][$d] = $d;
        $mine = array_flip(array_merge([Config::key($unit)], array_map(static fn($n) => "container:$n", $names)));
        foreach ($this->cfg['dependencies'] ?? [] as $dp) {
            if (isset($skipKey[Config::key($dp['target'])]) || !$this->isUp($dp['target'], true)) continue;
            foreach ($dp['needs'] as $n) if (isset($mine[Config::key($n)])) $out[$n['name']][$dp['target']['name']] = $dp['target']['name'];
        }
        return array_map('array_values', $out);
    }

    /** Ostrzeżenia o zależnościach: działające pozycje zależne od jednostki. @return string[] */
    public function dependentWarnings(array $unit, array $ignore = []): array
    {
        $out = [];
        foreach ($this->runningDependents($unit, $ignore) as $n => $users) $out[] = "$n ← " . implode(', ', $users);
        return $out;
    }

    /** Czy pozycja działa. $partial: liczy się też stos działający częściowo i kontener wstrzymany. */
    private function isUp(array $unit, bool $partial = false): bool
    {
        if ($unit['type'] === 'stack') {
            $state = Compose::find($unit['name'])['state'] ?? '';
            return $state === 'running' || ($partial && $state === 'partial');
        }
        foreach (Docker::containers()['list'] as $c) if ($c['name'] === $unit['name']) return in_array($c['state'], ['running', 'restarting'], true) || ($partial && $c['state'] === 'paused');
        return false;
    }

    /** Reguły zależności dotyczące jednostki; dla stosu także reguły jego kontenerów. @return array<int,array> */
    private function rulesFor(array $unit): array
    {
        $keys = [Config::key($unit) => true];
        if ($unit['type'] === 'stack') foreach ($this->containersOf($unit) as $n) $keys["container:$n"] = true;
        return array_values(array_filter($this->cfg['dependencies'] ?? [], static fn($dp) => isset($keys[Config::key($dp['target'])])));
    }

    /**
     * Dołącza zależności: przy starcie i restarcie wymagane pozycje idą PRZED jednostką (tylko te, które nie działają),
     * przy zatrzymaniu — PO wszystkich (gdy reguła ma „stop_with” i nikt inny ich nie potrzebuje; chronione zostają).
     * @return array<int,array> jednostki; dołączone mają pola auto, op i via
     */
    public function withDependencies(array $units, string $action, string $source): array
    {
        $asked = [];
        foreach ($units as $u) $asked[Config::key($u)] = $u;
        if ($action === 'stop') return $this->withReleased($units, $source);

        $out = $done = [];
        $visit = function (array $u) use (&$visit, &$out, &$done, $asked): void {
            $k = Config::key($u);
            if (isset($done[$k])) return;
            $done[$k] = true;
            $inside = $u['type'] === 'stack' ? array_flip($this->containersOf($u)) : [];
            foreach ($this->rulesFor($u) as $dp) {
                foreach ($dp['needs'] as $n) {
                    $nk = Config::key($n);
                    if ($n['type'] === 'container' && isset($inside[$n['name']])) continue; // wystartuje razem ze stosem
                    if (isset($asked[$nk])) $visit($asked[$nk]);
                    elseif (!$this->isUp($n)) $visit($n + ['delay' => 0, 'auto' => true, 'op' => 'start', 'via' => $dp['target']['name']]);
                }
            }
            $out[] = $u;
        };
        foreach ($units as $u) $visit($u);
        return $out;
    }

    private function withReleased(array $units, string $source): array
    {
        $stopping = array_values(array_filter($units, fn($u) => $this->isUp($u, true) && ($source === 'manual' || !$this->isProtected($u['type'], $u['name']))));
        $known = [];
        foreach ($units as $u) $known[Config::key($u)] = true;
        do {
            $added = false;
            foreach ($stopping as $u) {
                foreach ($this->rulesFor($u) as $dp) {
                    if (empty($dp['stop_with'])) continue;
                    foreach ($dp['needs'] as $n) {
                        $k = Config::key($n);
                        if (isset($known[$k]) || !$this->isUp($n, true) || $this->isProtected($n['type'], $n['name']) || $this->runningDependents($n, $stopping)) continue;
                        $known[$k] = $added = true;
                        $units[] = $stopping[] = $n + ['delay' => 0, 'auto' => true, 'op' => 'stop', 'via' => $dp['target']['name']];
                    }
                }
            }
        } while ($added);
        return $units;
    }

    private function log(array $e, string $level): void
    {
        Logger::add($e, $level, (int)$this->cfg['settings']['history_limit'], (string)$this->cfg['settings']['log_level']);
    }

    /** Wykonuje jedną akcję na jednej jednostce. @return array{target:string,action:string,result:string,message:string} */
    public function runUnit(array $unit, string $action, string $source, string $scheduleId = ''): array
    {
        $t0 = microtime(true);
        $label = ($unit['type'] === 'stack' ? 'stos ' : '') . $unit['name'];
        $res = fn(string $r, string $m) => ['target' => $label, 'action' => $action, 'result' => $r, 'message' => $m];

        if ($unit['type'] === 'container') {
            $found = null;
            foreach (Docker::containers()['list'] as $c) if ($c['name'] === $unit['name']) { $found = $c; break; }
            if (!$found) return $this->finish($res('error', 'Kontener nie istnieje'), $source, $scheduleId, $t0);
            $running = in_array($found['state'], ['running', 'restarting'], true);
        } else {
            $found = Compose::find($unit['name']);
            if (!$found) return $this->finish($res('error', 'Stos nie istnieje'), $source, $scheduleId, $t0);
            $running = $found['state'] === 'running';
        }

        /* Ochrona dotyczy tylko automatów (harmonogram/start systemu). Ręczne kliknięcie użytkownika jest jawną decyzją — wymaga potwierdzenia w UI. */
        if ($source !== 'manual' && in_array($action, ['stop', 'restart'], true) && $this->isProtected($unit['type'], $unit['name'])) {
            return $this->finish($res('skipped', 'Chroniony — harmonogram nie może go zatrzymać'), $source, $scheduleId, $t0);
        }
        if ($action === 'start' && $running) return $this->finish($res('skipped', 'Już działa'), $source, $scheduleId, $t0);
        if ($action === 'stop' && !$running && $found['state'] !== 'paused' && ($unit['type'] === 'container' || $found['state'] !== 'partial')) {
            return $this->finish($res('skipped', 'Już zatrzymany'), $source, $scheduleId, $t0);
        }

        $warn = in_array($action, ['stop', 'restart'], true) ? $this->dependentWarnings($unit) : [];
        $suffix = $warn ? ' · uwaga, zależne: ' . implode('; ', $warn) : '';
        if (!empty($unit['auto'])) $suffix .= $action === 'start' ? " · wymagany przez {$unit['via']}" : " · razem z {$unit['via']}, nikt inny go nie używa";

        if ($this->forceDry || !empty($this->cfg['settings']['dry_run'])) {
            return $this->finish($res('dry-run', "Symulacja: wykonano by „{$action}”{$suffix}"), $source, $scheduleId, $t0);
        }

        $timeout = (int)$this->cfg['settings']['stop_timeout'];
        $r = $unit['type'] === 'container' ? Docker::act($unit['name'], $action, $timeout) : Compose::act($unit['name'], $action, $timeout);
        return $this->finish($res($r['ok'] ? 'ok' : 'error', $r['message'] . $suffix), $source, $scheduleId, $t0);
    }

    private function finish(array $r, string $source, string $scheduleId, float $t0): array
    {
        $r['ms'] = (int)((microtime(true) - $t0) * 1000);
        $this->log($r + ['source' => $source, 'schedule_id' => $scheduleId], $r['result'] === 'error' ? 'error' : 'info');
        return $r;
    }

    /**
     * Wykonuje akcję na liście jednostek po kolei, z opóźnieniem między nimi; wysyła zbiorcze powiadomienie.
     * @return array<int,array>
     */
    public function runMany(array $units, string $action, string $source, string $scheduleId = '', string $title = ''): array
    {
        $results = [];
        $dry = $this->forceDry || !empty($this->cfg['settings']['dry_run']);
        $units = $this->withDependencies($units, $action, $source);
        $n = count($units);
        foreach ($units as $i => $u) {
            $op = $u['op'] ?? $action;
            /* Zależność zatrzymujemy tylko wtedy, gdy zależne naprawdę się zatrzymały (mogły zgłosić błąd). */
            if ($op === 'stop' && !empty($u['auto']) && !$dry && $this->runningDependents($u)) {
                $results[$i] = ['target' => $u['name'], 'action' => $op, 'result' => 'skipped', 'message' => 'Zostaje włączony — nadal jest używany', 'ms' => 0];
                continue;
            }
            $results[$i] = $this->runUnit($u, $op, $source, $scheduleId);
            $delay = $u['delay'] ?? (int)$this->cfg['settings']['default_delay'];
            if ($i < $n - 1 && $delay > 0 && !$dry && $results[$i]['result'] === 'ok') sleep($delay);
        }
        $this->notify($results, $action, $source, $title);
        return $results;
    }

    private function notify(array $results, string $action, string $source, string $title): void
    {
        if ($this->forceDry || !empty($this->cfg['settings']['dry_run']) || $source === 'manual') return;
        $err = array_filter($results, static fn($r) => $r['result'] === 'error');
        $ok = array_filter($results, static fn($r) => $r['result'] === 'ok');
        $s = $this->cfg['settings'];
        $what = $title !== '' ? $title : implode(', ', array_column($results, 'target'));
        if ($err && $s['notify_error']) {
            Notifier::send("Błąd: $action — $what", implode('; ', array_map(static fn($r) => $r['target'] . ': ' . $r['message'], $err)), 'alert');
        } elseif (!$err && $ok && $s['notify_success']) {
            Notifier::send("Wykonano: $action — $what", count($ok) . ' z ' . count($results) . ' pozycji', 'normal');
        }
    }

    /** Wykonuje zdarzenia zegarowe (z ticka). @return int liczba wykonanych zdarzeń */
    public function runEvents(array $events): int
    {
        $byId = [];
        foreach ($this->cfg['schedules'] as $s) $byId[$s['id']] = $s;
        $n = 0;
        foreach ($events as $ev) {
            $s = $byId[$ev['schedule_id']] ?? null;
            if (!$s || empty($s['enabled'])) continue;
            $units = $this->resolve($s['target'], $ev['action']);
            if (!$units) {
                $this->log(['source' => 'schedule', 'schedule_id' => $s['id'], 'target' => $this->targetLabel($s['target']), 'action' => $ev['action'], 'result' => 'error', 'message' => 'Cel nie istnieje'], 'error');
                continue;
            }
            $this->runMany($units, $ev['action'], 'schedule', $s['id'], $this->targetLabel($s['target']));
            $n++;
        }
        return $n;
    }

    /** Po starcie Dockera: wymusza stan okien, w których właśnie jesteśmy (np. „wyłączony w weekend” po autostarcie Unraid). */
    public function reconcile(int $now, \DateTimeZone $tz): int
    {
        $n = 0;
        foreach ($this->cfg['schedules'] as $s) {
            if (empty($s['enabled'])) continue;
            $want = Schedule::insideWindow($s, $now, $tz);
            if ($want === null) continue;
            $this->runMany($this->resolve($s['target'], $want), $want, 'boot', $s['id'], $this->targetLabel($s['target']));
            $n++;
        }
        return $n;
    }
}
