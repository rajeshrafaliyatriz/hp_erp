<?php

namespace App\Services\TaskManagement;

use Illuminate\Support\Carbon;

/**
 * WHAT A DEPENDENCY'S TYPE AND LAG IMPLY, from the dates the two tasks have RIGHT NOW (Docs/support-projects/CONTRACT.md D6).
 *
 * Two answers come from the same arithmetic, so they live in one place and cannot disagree:
 *
 *   schedule()  the date the successor SHOULD have, and whether it breaks it. This is what DependencyController::schedule() has always returned, moved here unchanged: the Dependencies
 *               screen reads its exact JSON, and a test pins it (tests/Feature/SupportProjects/DependencySchedulePinTest.php).
 *   state()     ok | violated | incomplete, for the Gantt's dependency lines.
 *
 *     FS  predecessor DUE + lag + 1 day  -> successor START      (starts AFTER it finishes: the next day)
 *     SS  predecessor START + lag        -> successor START
 *     FF  predecessor DUE + lag          -> successor DUE
 *     SF  predecessor START + lag        -> successor DUE
 *
 * NOTHING IS EVER MOVED BY THIS. A date that is wrong is reported as violated and the person decides ("Move dependents" shows a preview and sends one batch); the state is computed from
 * the current dates on every read, never stored, because task dates have ten writers (SP-24) and a stored verdict would be wrong the moment one of them ran.
 *
 * THE REAL DATA DECIDES THE HARD CASE (SP-13, SP-17). 93.5% of live tasks have a due date and NO start date, and 19 of the 22 real FS edges join two tasks with the SAME due date and no
 * start dates at all. Read naively ("the successor's start must be after the predecessor's finish"), 20 of those 22 would be violations. They are not: people used FS to say "this follows
 * that". So when a date an edge needs is missing the edge is `incomplete` ("dates incomplete", a dotted grey line), with exactly one exception, which is a contradiction whatever the
 * missing date is:
 *   a task cannot START later than it is DUE, so a successor that has a due date but no start, and whose DUE date is already earlier than the date its start is required to reach,
 *   violates. For FS that required date is the predecessor's due date + lag (the one day of "after" is not charged to a task whose start nobody wrote down: the same-day edge stays
 *   `incomplete`); for SS it is the predecessor's start + lag. FF and SF need no exception: FF has both its dates in the due columns, and SF's missing date is the predecessor's start,
 *   which no due date can contradict.
 */
final class DependencyScheduleRules
{
    public const OK = 'ok';

    public const VIOLATED = 'violated';

    public const INCOMPLETE = 'incomplete';

    /**
     * @return array{type: string, lag_days: int, target_field: ?string, implied_date: ?string, current_date: ?string, violates: bool, reason: ?string}
     */
    public static function schedule(?string $type, int $lag, ?string $predecessorStart, ?string $predecessorDue, ?string $successorStart, ?string $successorDue): array
    {
        $type = strtoupper((string) $type) ?: 'FS';

        $anchorsOnStart = in_array($type, ['SS', 'SF'], true);
        $anchor = $anchorsOnStart ? $predecessorStart : $predecessorDue;

        if (! $anchor) {
            return [
                'type' => $type, 'lag_days' => $lag, 'target_field' => null,
                'implied_date' => null, 'current_date' => null, 'violates' => false,
                'reason' => $anchorsOnStart
                    ? 'This relationship is measured from the predecessor\'s planned start date, which has not been set.'
                    : 'The predecessor has no due date, so no date can be implied.',
            ];
        }

        // FS is the only one with an implicit +1: "starts after it finishes" means the next day, not the same day.
        $offset = $lag + ($type === 'FS' ? 1 : 0);
        $implied = Carbon::parse($anchor)->addDays($offset)->toDateString();

        // FS and SS drive the successor's START; FF and SF drive its DUE date.
        $targetField = in_array($type, ['FS', 'SS'], true) ? 'planned_start_date' : 'due_date';
        $current = $targetField === 'due_date' ? $successorDue : $successorStart;

        return [
            'type' => $type,
            'lag_days' => $lag,
            'target_field' => $targetField,
            'implied_date' => $implied,
            'current_date' => $current,
            // Only a date EARLIER than implied breaks the relationship. Starting later than required is a delay, not a contradiction.
            'violates' => $current !== null && $current < $implied,
            'reason' => $current === null
                ? 'The successor has no ' . ($targetField === 'due_date' ? 'due date' : 'planned start date') . ' set yet.'
                : null,
        ];
    }

    /**
     * ok | violated | incomplete, from the four dates (null = not set). See the class comment for the one case where a missing date does not make an edge incomplete.
     */
    public static function state(?string $type, int $lag, ?string $predecessorStart, ?string $predecessorDue, ?string $successorStart, ?string $successorDue): string
    {
        $schedule = self::schedule($type, $lag, $predecessorStart, $predecessorDue, $successorStart, $successorDue);

        // No anchor: the predecessor lacks the date this kind of edge is measured from.
        if ($schedule['implied_date'] === null) {
            return self::INCOMPLETE;
        }

        // Both dates are there: the arithmetic decides.
        if ($schedule['current_date'] !== null) {
            return $schedule['violates'] ? self::VIOLATED : self::OK;
        }

        // The successor's start (FS, SS) is missing but its due date is known: a start cannot be after the due date, so a due date before the required start is a plain contradiction.
        if (in_array($schedule['type'], ['FS', 'SS'], true) && $successorDue !== null) {
            $anchor = $schedule['type'] === 'SS' ? $predecessorStart : $predecessorDue;
            $required = Carbon::parse((string) $anchor)->addDays($lag)->toDateString();

            return substr($successorDue, 0, 10) < $required ? self::VIOLATED : self::INCOMPLETE;
        }

        return self::INCOMPLETE;
    }
}
