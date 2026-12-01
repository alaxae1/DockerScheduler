<?php
declare(strict_types=1);
namespace DS;

/**
 * Czysta logika czasu: bez I/O, bez Dockera. Wszystko w strefie podanej jawnie (testowalne).
 *
 * Wystąpienie (occurrence) = jeden „dzień startu” harmonogramu:
 *   point  : { begin_ts, begin_action }
 *   window : { begin_ts, begin_action, end_ts, end_action }
 * Dni tygodnia i zakres dat dotyczą dnia STARTU; koniec okna zawsze „dopina” rozpoczęte okno.
 */
final class Schedule
{
    private const BEGIN = ['start' => 'start', 'stop' => 'stop', 'restart' => 'restart', 'run_window' => 'start', 'off_window' => 'stop'];
    private const END   = ['run_window' => 'stop', 'off_window' => 'start'];

    public static function isWindow(array $s): bool { return isset(self::END[$s['action']]); }

    public static function localTs(string $date, string $time, \DateTimeZone $tz): int
    {
        // Luka DST (np. 02:30 w dniu zmiany) → PHP przesuwa na pierwszą istniejącą chwilę po luce;
        // nakładka DST (jesień) → pierwsze wystąpienie. Zdarzenie wykona się dokładnie raz.
        return (new \DateTimeImmutable("$date $time:00", $tz))->getTimestamp();
    }

    public static function addDays(string $date, int $n, \DateTimeZone $tz): string
    {
        return (new \DateTimeImmutable("$date 12:00:00", $tz))->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d');
    }

    /**
     * Wystąpienia, których zakres [begin, end|begin] przecina przedział (from, to].
     * @return array<int,array<string,mixed>> posortowane po begin_ts
     */
    public static function occurrences(array $s, int $from, int $to, \DateTimeZone $tz): array
    {
        $win = self::isWindow($s);
        $maxOffset = $win ? (int)($s['end_day_offset'] ?? 0) : 0;
        $firstDate = self::addDays((new \DateTimeImmutable('@' . $from))->setTimezone($tz)->format('Y-m-d'), -($maxOffset + 1), $tz);
        $lastDate  = self::addDays((new \DateTimeImmutable('@' . $to))->setTimezone($tz)->format('Y-m-d'), 1, $tz);
        $out = [];
        for ($d = $firstDate; $d <= $lastDate; $d = self::addDays($d, 1, $tz)) {
            $dow = (int)(new \DateTimeImmutable("$d 12:00:00", $tz))->format('N');
            if (!in_array($dow, $s['days'], true)) continue;
            if (!empty($s['date_from']) && $d < $s['date_from']) continue;
            if (!empty($s['date_to']) && $d > $s['date_to']) continue;
            $b = self::localTs($d, $s['time'], $tz);
            $o = ['schedule_id' => $s['id'], 'date' => $d, 'begin_ts' => $b, 'begin_action' => self::BEGIN[$s['action']], 'end_ts' => null, 'end_action' => null];
            if ($win) {
                $o['end_ts'] = self::localTs(self::addDays($d, $maxOffset, $tz), (string)$s['end_time'], $tz);
                if ($o['end_ts'] <= $b) $o['end_ts'] = $b + 60; // zabezpieczenie (np. luka DST) — okno nigdy ujemne
                $o['end_action'] = self::END[$s['action']];
            }
            $lastTs = $o['end_ts'] ?? $b;
            if ($b <= $to && $lastTs > $from) $out[] = $o;
        }
        usort($out, static fn($a, $b) => $a['begin_ts'] <=> $b['begin_ts']);
        return $out;
    }

    /**
     * Zdarzenia (akcje do wykonania) z ts w (from, to]. Klucz zapewnia deduplikację.
     * @return array<int,array{ts:int,action:string,schedule_id:string,key:string}>
     */
    public static function due(array $s, int $from, int $to, \DateTimeZone $tz): array
    {
        $ev = [];
        foreach (self::occurrences($s, $from, $to, $tz) as $o) {
            if ($o['begin_ts'] > $from && $o['begin_ts'] <= $to) {
                $ev[] = ['ts' => $o['begin_ts'], 'action' => $o['begin_action'], 'schedule_id' => $s['id'], 'key' => $s['id'] . '|' . $o['date'] . '|b'];
            }
            if ($o['end_ts'] !== null && $o['end_ts'] > $from && $o['end_ts'] <= $to) {
                $ev[] = ['ts' => $o['end_ts'], 'action' => $o['end_action'], 'schedule_id' => $s['id'], 'key' => $s['id'] . '|' . $o['date'] . '|e'];
            }
        }
        usort($ev, static fn($a, $b) => $a['ts'] <=> $b['ts']);
        return $ev;
    }

    /** Następne zdarzenie po $now (szukamy do 400 dni naprzód). */
    public static function next(array $s, int $now, \DateTimeZone $tz): ?array
    {
        for ($chunk = 0; $chunk < 14; $chunk++) {
            $from = $now + $chunk * 30 * 86400;
            $ev = self::due($s, $from, $from + 30 * 86400, $tz);
            if ($ev) return $ev[0];
        }
        return null;
    }

    /**
     * Stan „wewnątrz okna” w chwili $now: 'start' lub 'stop' (akcja, którą okno wymusza) albo null,
     * gdy $now jest poza oknem lub harmonogram nie jest oknem.
     */
    public static function insideWindow(array $s, int $now, \DateTimeZone $tz): ?string
    {
        if (!self::isWindow($s)) return null;
        foreach (array_reverse(self::occurrences($s, $now - 8 * 86400, $now, $tz)) as $o) {
            if ($o['begin_ts'] <= $now && $o['end_ts'] > $now) return $o['begin_action'];
        }
        return null;
    }

    /** Wszystkie harmonogramy aktywne → wystąpienia w przedziale (do kalendarza i podglądu). */
    public static function calendar(array $schedules, int $from, int $to, \DateTimeZone $tz): array
    {
        $out = [];
        foreach ($schedules as $s) {
            if (empty($s['enabled'])) continue;
            foreach (self::occurrences($s, $from, $to, $tz) as $o) $out[] = $o;
        }
        usort($out, static fn($a, $b) => $a['begin_ts'] <=> $b['begin_ts']);
        return $out;
    }

    /** Czytelny opis po polsku („Pn–Pt o 23:00 → zatrzymaj”). */
    public static function describe(array $s): string
    {
        $names = [1 => 'pn', 2 => 'wt', 3 => 'śr', 4 => 'cz', 5 => 'pt', 6 => 'sb', 7 => 'nd'];
        $d = $s['days'];
        if ($d === [1, 2, 3, 4, 5, 6, 7]) $days = 'codziennie';
        elseif ($d === [1, 2, 3, 4, 5]) $days = 'dni robocze';
        elseif ($d === [6, 7]) $days = 'weekend';
        else $days = implode(', ', array_map(static fn($n) => $names[$n], $d));
        $act = ['start' => 'uruchom', 'stop' => 'zatrzymaj', 'restart' => 'zrestartuj'];
        if (!self::isWindow($s)) return "$days o {$s['time']} → {$act[$s['action']]}";
        $what = $s['action'] === 'run_window' ? 'działa' : 'wyłączony';
        $off = (int)$s['end_day_offset'] > 0 ? " (+{$s['end_day_offset']} d)" : '';
        return "$days {$s['time']}–{$s['end_time']}$off → $what";
    }
}
