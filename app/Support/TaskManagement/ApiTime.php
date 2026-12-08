<?php

namespace App\Support\TaskManagement;

use Carbon\Carbon;
use DateTimeInterface;
use Throwable;

/**
 * A stored time as the task API sends it: ISO-8601 WITH its offset ("2026-12-08T07:54:49+00:00").
 *
 * Task times are kept as the app's wall clock with no zone attached ("2026-12-08 07:54:49"). Sent bare, every client had to guess the zone, and the browser guessed its
 * own: a task created a moment ago read "6 h ago" in Kolkata and "just now" in Los Angeles. A zone-less value is read in `config('app.timezone')`, the zone it was
 * written in, and the offset is printed; a value that already names an offset keeps it. Same pattern as TravelVisitController::iso().
 */
final class ApiTime
{
    /**
     * @param  string|DateTimeInterface|null  $value  a stored datetime, a Carbon, or nothing
     * @return string|null null for nothing, for MariaDB's zero date and for text that is not a time: no moment is invented
     */
    public static function iso($value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->toIso8601String();
        }

        if (! is_string($value)) {
            return null;
        }

        $text = trim($value);
        if ($text === '' || str_starts_with($text, '0000-00-00')) {
            return null;
        }

        try {
            return Carbon::parse($text, config('app.timezone'))->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }
}
