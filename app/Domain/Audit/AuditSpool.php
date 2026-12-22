<?php

namespace App\Domain\Audit;

/**
 * WHERE AN EVENT WAITS WHEN THE DATABASE REFUSED IT AND THE TYPE FAILS OPEN.
 *
 * The business action went on, so the fact must not be lost. One JSON line per event in `pending.jsonl`, and a one-line note per failure in `failures.log` (the audit health
 * panel counts them). `php artisan audit:spool-drain` writes them back with their ORIGINAL time. If even the file cannot be written, the failure is reported to the normal log.
 */
final class AuditSpool
{
    public static function dir(): string
    {
        return (string) config('audit.spool_path');
    }

    /** @param array<string,mixed> $record */
    public static function push(array $record, \Throwable $reason): void
    {
        try {
            $dir = self::dir();

            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }

            file_put_contents(
                $dir . DIRECTORY_SEPARATOR . 'pending.jsonl',
                json_encode($record + ['spooled_at' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
            file_put_contents(
                $dir . DIRECTORY_SEPARATOR . 'failures.log',
                now()->toIso8601String() . ' ' . ($record['type'] ?? '?') . ' ' . get_class($reason) . ' ' . mb_substr(str_replace(["\r", "\n"], ' ', $reason->getMessage()), 0, 200) . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable) {
            // nothing left to try
        }

        report($reason);
    }

    public static function depth(): int
    {
        $file = self::dir() . DIRECTORY_SEPARATOR . 'pending.jsonl';

        return is_file($file) ? count(file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : 0;
    }

    /** Failures noted in the last `$hours` hours. */
    public static function failuresSince(int $hours = 24): int
    {
        $file = self::dir() . DIRECTORY_SEPARATOR . 'failures.log';

        if (! is_file($file)) {
            return 0;
        }

        $since = now()->subHours($hours)->getTimestamp();
        $count = 0;

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $stamp = strtotime(substr($line, 0, 25));

            if ($stamp !== false && $stamp >= $since) {
                $count++;
            }
        }

        return $count;
    }
}
