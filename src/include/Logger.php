<?php
declare(strict_types=1);
namespace DS;

/** Historia akcji w RAM (/tmp) z limitem wpisów — brak zapisów na pendrive. */
final class Logger
{
    private const RANK = ['error' => 0, 'info' => 1, 'debug' => 2];

    public static function file(): string { return Util::ramDir() . '/history.jsonl'; }

    /**
     * @param array{source?:string,target?:string,action?:string,result?:string,message?:string,schedule_id?:string,ms?:int} $e
     * result: ok | error | skipped | dry-run | info
     */
    public static function add(array $e, string $level, int $limit, string $configLevel): void
    {
        if ((self::RANK[$level] ?? 1) > (self::RANK[$configLevel] ?? 1)) return;
        $e['ts'] = Util::now();
        $e['level'] = $level;
        $e['message'] = mb_substr((string)($e['message'] ?? ''), 0, 600);
        Util::ensureDir(Util::ramDir(), 0700);
        $f = self::file();
        $fh = @fopen($f, 'c+');
        if (!$fh) return;
        flock($fh, LOCK_EX);
        fseek($fh, 0, SEEK_END);
        fwrite($fh, json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        if (ftell($fh) > 262144 || mt_rand(1, 20) === 1) { // tanie przycinanie: czasem lub gdy plik rośnie
            rewind($fh);
            $lines = array_filter(explode("\n", (string)stream_get_contents($fh)), 'strlen');
            if (count($lines) > $limit) {
                $lines = array_slice($lines, -$limit);
                ftruncate($fh, 0); rewind($fh);
                fwrite($fh, implode("\n", $lines) . "\n");
            }
        }
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    /** @return array<int,array> najnowsze pierwsze */
    public static function read(int $max = 300): array
    {
        $raw = @file_get_contents(self::file());
        if (!$raw) return [];
        $out = [];
        foreach (array_reverse(array_filter(explode("\n", $raw), 'strlen')) as $l) {
            $d = json_decode($l, true);
            if (is_array($d)) $out[] = $d;
            if (count($out) >= $max) break;
        }
        return $out;
    }

    public static function clear(): void { @unlink(self::file()); }
}
