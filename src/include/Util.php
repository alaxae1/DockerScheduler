<?php
declare(strict_types=1);
namespace DS;

/** Ścieżki, walidacja nazw, zapis atomowy. Ścieżki można nadpisać zmiennymi środowiskowymi (testy). */
final class Util
{
    public static function flashDir(): string { return rtrim(getenv('DS_FLASH_DIR') ?: '/boot/config/plugins/DockerScheduler', '/'); }
    public static function ramDir(): string   { return rtrim(getenv('DS_RAM_DIR') ?: '/tmp/DockerScheduler', '/'); }
    public static function dockerBin(): string { return getenv('DS_DOCKER_BIN') ?: 'docker'; }
    public static function notifyBin(): string { return getenv('DS_NOTIFY_BIN') ?: '/usr/local/emhttp/webGui/scripts/notify'; }
    public static function pluginDir(): string { return dirname(__DIR__); }

    /** Strefa czasowa systemu (tak jak robi to webGUI Unraid) — nigdy zapisana na sztywno. */
    public static function tzName(): string
    {
        $env = getenv('DS_TZ');
        if ($env) return $env;
        $link = @readlink('/etc/localtime');
        if ($link !== false && preg_match('#zoneinfo/(.+)$#', $link, $m) && @timezone_open($m[1]) !== false) {
            return $m[1];
        }
        return date_default_timezone_get() ?: 'UTC';
    }
    public static function tz(): \DateTimeZone { return new \DateTimeZone(self::tzName()); }

    public static function validContainerName(string $s): bool { return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/', $s); }
    public static function validProjectName(string $s): bool   { return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $s); }
    public static function validId(string $s): bool            { return (bool)preg_match('/^[a-f0-9]{8}$/', $s); }
    public static function validTime(string $s): bool          { return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s); }
    public static function validDate(string $s): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) return false;
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }
    public static function newId(): string { return bin2hex(random_bytes(4)); }

    /** Usuwa znaki sterujące i przycina tekst (etykiety, nazwy grup). */
    public static function cleanText($v, int $max): string
    {
        $s = is_scalar($v) ? (string)$v : '';
        $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s) ?? '';
        return trim(mb_substr($s, 0, $max));
    }

    public static function ensureDir(string $dir, int $mode = 0755): bool
    {
        return is_dir($dir) || @mkdir($dir, $mode, true) || is_dir($dir);
    }

    /** Zapis atomowy (plik tymczasowy w tym samym katalogu + rename). Nie zapisuje, jeśli treść się nie zmieniła. */
    public static function atomicWrite(string $path, string $data): bool
    {
        if (is_file($path) && @file_get_contents($path) === $data) return true;
        if (!self::ensureDir(dirname($path))) return false;
        $tmp = $path . '.tmp' . getmypid();
        $fh = @fopen($tmp, 'w');
        if (!$fh) return false;
        $ok = fwrite($fh, $data) === strlen($data) && fflush($fh);
        if ($ok) @fsync($fh); // pendrive (FAT): bez tego nagłe wyłączenie zostawia pusty plik
        fclose($fh);
        if (!$ok) { @unlink($tmp); return false; }
        if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
        return true;
    }

    public static function readJson(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') return null;
        $d = json_decode($raw, true);
        return is_array($d) ? $d : null;
    }

    public static function now(): int { return (int)(getenv('DS_NOW') ?: time()); }
}
