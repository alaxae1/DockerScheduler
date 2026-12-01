<?php
declare(strict_types=1);
namespace DS;

/** Uruchamianie poleceń BEZ powłoki: argumenty trafiają do execve jako tablica. */
final class Proc
{
    private const MAX_OUT = 4194304;

    /** @param string[] $cmd @return array{code:int,out:string,err:string,timeout:bool} */
    public static function run(array $cmd, int $timeout = 60): array
    {
        foreach ($cmd as $a) {
            if (!is_string($a) || strpos($a, "\0") !== false) {
                return ['code' => -1, 'out' => '', 'err' => 'invalid argument', 'timeout' => false];
            }
        }
        $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) return ['code' => -1, 'out' => '', 'err' => 'cannot execute ' . ($cmd[0] ?? '?'), 'timeout' => false];
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = $err = '';
        $start = microtime(true);
        $timedOut = false;
        $code = -1;
        while (true) {
            $st = proc_get_status($p);
            $r = [$pipes[1], $pipes[2]]; $w = null; $e = null;
            if (@stream_select($r, $w, $e, 0, 200000) > 0) {
                foreach ($r as $s) {
                    $d = fread($s, 65536);
                    if ($d === false || $d === '') continue;
                    if ($s === $pipes[1]) { if (strlen($out) < self::MAX_OUT) $out .= $d; }
                    else { if (strlen($err) < self::MAX_OUT) $err .= $d; }
                }
            }
            if (!$st['running']) { $code = (int)$st['exitcode']; break; }
            if (microtime(true) - $start > $timeout) {
                $timedOut = true;
                proc_terminate($p, 9);
                break;
            }
        }
        $out .= (string)stream_get_contents($pipes[1]);
        $err .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $rc = proc_close($p);
        if ($timedOut) $code = -1; elseif ($code === -1 && $rc !== -1) $code = $rc;
        return ['code' => $code, 'out' => $out, 'err' => $err, 'timeout' => $timedOut];
    }
}
