<?php
declare(strict_types=1);
namespace DS;

/** Powiadomienia przez mechanizm Unraid (/usr/local/emhttp/webGui/scripts/notify). */
final class Notifier
{
    public static function send(string $subject, string $description, string $importance = 'normal'): bool
    {
        $bin = Util::notifyBin();
        if (!is_executable($bin)) return false;
        if (!in_array($importance, ['normal', 'warning', 'alert'], true)) $importance = 'normal';
        $r = Proc::run([$bin, '-e', 'Docker Scheduler', '-s', mb_substr($subject, 0, 120), '-d', mb_substr($description, 0, 300), '-i', $importance], 20);
        return $r['code'] === 0;
    }
}
