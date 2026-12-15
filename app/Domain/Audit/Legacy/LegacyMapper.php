<?php

namespace App\Domain\Audit\Legacy;

use App\Domain\Audit\LabelRegistry;
use Carbon\Carbon;

/**
 * ONE ROW OF AN OLD TRAIL BECOMES ONE ROW OF `g2g_audit_legacy`.
 *
 * All three old trails have the same shape (the writers `logCompetencyActivity`, `logPerformanceActivity` and `logOnboardingActivity` are the same code three times):
 *
 *   id, sub_institute_id, user_id (the actor, NULL for the system), actor_name (the actor's name AS IT WAS then), action ("created_competency"), description (a sentence, without the
 *   actor), subject_type + subject_id + subject_name (the record), changes (a JSON list of {field,label,old,new}, or NULL), created_at/updated_at, and one extra id column for the
 *   performance (review_id, cycle_id) and onboarding (journey_id) trails.
 *
 * Nothing is invented. The sentence is made of the old row's own words (its actor name, its description). Where the old trail did not record something, the new row says nothing:
 * the person a record is about (`subject_user_id`) is NULL, because the old trails name the record, not the person. The old row itself goes into `detail` untouched.
 *
 * Pure functions: no database access, so the unit tests need no database for the mapping.
 */
final class LegacyMapper
{
    /** @return array{skip: string}|array{row: array<string,mixed>, cut: bool, system: bool, cut_but_valid: bool} */
    public static function map(string $table, object $source, string $batchId, string $importedAt): array
    {
        $tenant = isset($source->sub_institute_id) ? (int) $source->sub_institute_id : 0;

        if ($tenant <= 0) {
            return ['skip' => 'no organisation (sub_institute_id is 0 or empty)'];
        }

        $when = trim((string) ($source->created_at ?? ''));
        $time = $when === '' ? null : self::time($when);

        if ($time === null) {
            return ['skip' => 'no readable time (created_at is empty)'];
        }

        $module = (string) config("audit_legacy.sources.{$table}.module", 'competency');
        $action = trim((string) ($source->action ?? ''));
        $description = trim((string) ($source->description ?? ''));
        $actorId = isset($source->user_id) && (int) $source->user_id > 0 ? (int) $source->user_id : null;
        $actorName = isset($source->actor_name) && trim((string) $source->actor_name) !== '' ? trim((string) $source->actor_name) : null;
        $changes = $source->changes ?? null;
        $cut = false;
        $cutButValid = false;

        if (is_string($changes) && mb_strlen($changes) === (int) config('audit_legacy.cut_length', 50)) {
            $valid = json_decode($changes, true) !== null;
            $cut = ! $valid;
            $cutButValid = $valid;
        }

        $subjectType = self::text($source->subject_type ?? null, 100);
        $summary = self::sentence($action, $description, $actorName, $actorId !== null, $cut);

        return [
            'row' => [
                'sub_institute_id' => $tenant,
                'source_table' => $table,
                'source_id' => (int) $source->id,
                'batch_id' => $batchId,
                'imported_at' => $importedAt,
                'occurred_at' => $time,
                'type' => mb_substr($module . '.' . ($action !== '' ? $action : 'unknown'), 0, 96),
                'module' => $module,
                'sub_module' => $subjectType !== null ? mb_substr(LabelRegistry::humanize($subjectType), 0, 60) : null,
                'tier' => self::tier($action),
                'outcome' => 'success', // the old trails write a row after the action happened (read in source: the three log*Activity writers)
                'actor_kind' => $actorId !== null ? 'user' : 'system',
                'actor_id' => $actorId,
                'actor_label' => $actorName !== null ? mb_substr($actorName, 0, 160) : null,
                'acting_for_id' => null,
                'acting_for_label' => null,
                'subject_label' => self::text($source->subject_name ?? null, 255),
                'subject_user_id' => null,
                'entity_type' => $subjectType,
                'entity_id' => isset($source->subject_id) && $source->subject_id !== null ? (int) $source->subject_id : null,
                'summary' => $summary,
                'data_quality' => 'legacy',
                'detail' => (string) json_encode((array) $source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ],
            'cut' => $cut,
            'cut_but_valid' => $cutButValid,
            'system' => $actorId === null,
        ];
    }

    /** "Asha Patel created competency "Teamwork"": the old description reads after a name when it starts with a verb; otherwise the action is named first. */
    public static function sentence(string $action, string $description, ?string $actorName, bool $hasActor, bool $cut): string
    {
        $description = trim((string) preg_replace('/\s+/u', ' ', $description));
        $mark = $cut ? ' (the old log stored only the first ' . (int) config('audit_legacy.cut_length', 50) . ' characters of this change)' : '';
        $verbFirst = self::startsWithVerb($description);
        $words = trim(str_replace('_', ' ', mb_strtolower($action)));

        if ($description === '') {
            $base = ($hasActor ? ($actorName ?? 'A person whose name the old log did not record') : 'The system') . ($words !== '' ? ' did this: ' . $words : ' made a change') . '.';
        } elseif (! $hasActor) {
            $base = $verbFirst ? 'The system ' . self::lowerFirst($description) : $description;
        } else {
            $who = $actorName ?? 'A person whose name the old log did not record';
            $base = $verbFirst ? $who . ' ' . self::lowerFirst($description) : $who . ' ' . ($words !== '' ? $words . ': ' : '') . $description;
        }

        $room = 500 - mb_strlen($mark);

        return (mb_strlen($base) > $room ? rtrim(mb_substr($base, 0, $room - 1)) . '…' : $base) . $mark;
    }

    /** activity (a comment, a reminder, an export, a saved view) or business (anything that changes a record). */
    public static function tier(string $action): string
    {
        foreach ((array) config('audit_legacy.activity_actions', []) as $prefix) {
            if ($action === $prefix || str_starts_with($action, $prefix . '_')) {
                return 'activity';
            }
        }

        return 'business';
    }

    /** Does the description start with a past-tense verb ("Created ...", "moved ...", "Set ...")? Then it reads naturally after a name. A noun phrase or free text does not. */
    private static function startsWithVerb(string $description): bool
    {
        $first = mb_strtolower((string) preg_replace('/[^\p{L}]+/u', '', explode(' ', $description)[0] ?? ''));

        if ($first === '') {
            return false;
        }

        return in_array($first, (array) config('audit_legacy.verb_exceptions', []), true)
            || (mb_strlen($first) >= 5 && str_ends_with($first, 'ed'));
    }

    private static function lowerFirst(string $text): string
    {
        return mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    private static function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** The old `created_at` is a timestamp the application wrote in UTC; the event store holds UTC too, so it is copied unchanged (to the millisecond column). */
    private static function time(string $value): ?string
    {
        if (str_starts_with($value, '0000-00-00')) {
            return null; // a zero date is "no time", not the year 0
        }

        try {
            return Carbon::parse($value, 'UTC')->format('Y-m-d H:i:s.v');
        } catch (\Throwable) {
            return null;
        }
    }
}
