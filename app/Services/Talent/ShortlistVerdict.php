<?php

namespace App\Services\Talent;

use App\Domain\Audit\Audit;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Models\talent\talent_jobapplication;
use Illuminate\Support\Facades\DB;

/**
 * THE SHORTLIST DECISION of a candidate (Talent interviewer programme, wave 1, 26 Dec 2026): what a person decided AFTER the tests.
 *
 * Three different things were all called "shortlisted" and they stay three things (plan, "Pillar 1"):
 *   - the BOARD PLACE of the application (`status`, nine words), which a person moves and which this class moves only in the one case below;
 *   - one TEST's pass or fail against its bar (`talent_candidate_assessments.qualified`);
 *   - the DECISION after the tests (this class): `advance` (Move to interview), `hold` (Hold), `decline` (Do not move forward); NULL = no decision yet.
 *
 * WHAT A DECISION DOES
 *   - It writes five columns of `talent_job_applications` (the migration `2027_02_04_090000`): the decision, who (a person, or the rule), the person, when, and the reason. A NULL decision CLEARS
 *     all five: the application is back to "no decision yet".
 *   - `advance` on an application that is at the Assessment stage moves it to Interview Scheduled, through `talent_jobapplication::advanceTo()` and nothing else (it only moves forward, it
 *     compares before it writes, and it records the stage-change event). `hold` and `decline` NEVER move an application and never reject anybody: Reject stays a button on the board.
 *   - It writes ONE audit event ("recruitment.shortlist_decided"), inside the same transaction as the change, so the trail and the decision stand or fall together. The reason is free text about
 *     a person: the log says THAT it changed, never what it said. Saying the same thing again changes nothing and writes nothing.
 *
 * A HOST THAT HAS NOT RUN THE MIGRATION answers `code: not_ready` (the controller turns it into 409 with the plain sentence the other tolerant writers use) and writes nothing.
 *
 * Plan: docs/talent-management/_evidence/2026-12-26-interviewer/PLAN-approved-2026-12-26.md, "Pillar 1".
 */
class ShortlistVerdict
{
    public const ADVANCE = 'advance';

    public const HOLD = 'hold';

    public const DECLINE = 'decline';

    /** The three values a decision can take. NULL in the column is "no decision yet" (pending), never a fourth word. */
    public const DECISIONS = [self::ADVANCE, self::HOLD, self::DECLINE];

    /** What each decision is called on every screen (the contract's words). */
    public const LABELS = [
        self::ADVANCE => 'Move to interview',
        self::HOLD => 'Hold',
        self::DECLINE => 'Do not move forward',
    ];

    /** What a pending decision (NULL) is called. */
    public const PENDING_LABEL = 'No decision yet';

    /** Who made a decision: a person at a screen, or (a later slice) the tests' own rule. */
    public const SOURCE_PERSON = 'person';

    public const SOURCE_RULE = 'rule';

    /** The longest reason, in characters (the column is VARCHAR(500)). */
    public const REASON_LIMIT = 500;

    /** The table the five columns live on. */
    public const TABLE = 'talent_job_applications';

    /** The five columns `2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications` adds, in the order it adds them. */
    public const COLUMNS = ['shortlist_verdict', 'shortlist_source', 'shortlist_by', 'shortlist_at', 'shortlist_reason'];

    /** The audit type of a decision (app/Domain/Audit/Catalogue/Recruitment.php). */
    public const AUDIT_TYPE = 'recruitment.shortlist_decided';

    /** The word of a stored decision; the pending word for NULL or anything the list does not know. */
    public static function label(?string $decision): string
    {
        return self::LABELS[(string) $decision] ?? self::PENDING_LABEL;
    }

    /**
     * Has this host run the migration (are all five columns there)? A migration is not a schema: the code is deployed before the migration on some hosts, so every reader and
     * writer asks first. Asked through RecordSchema (information_schema on MariaDB, never Schema::hasColumn, which throws on live's 10.1).
     */
    public static function available(): bool
    {
        foreach (self::COLUMNS as $column) {
            if (! RecordSchema::hasColumn(self::TABLE, $column)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Record a decision (or clear it).
     *
     * @param  string|null  $decision  `advance`, `hold`, `decline`, or NULL to clear every one of the five columns
     * @param  string|null  $reason  at most 500 characters; ignored (stored as nothing) when the decision is cleared
     * @param  int  $actorId  the person who decided (the caller's resolved id, never the request's); 0 for the rule
     * @param  string  $source  `person` (default) or `rule`; the rule may write `advance` only
     * @return array{ok: bool, code: ?string, message: string, changed: bool, moved: bool, stage: ?string, verdict: ?array<string, mixed>}
     *         `code` is `invalid` (422), `not_found` (404: missing, deleted, or another organisation's: one answer) or `not_ready` (409: the migration has not run) when `ok` is false
     */
    public function decide(int $applicationId, int $tenantId, ?string $decision, ?string $reason, int $actorId, string $source = self::SOURCE_PERSON): array
    {
        $decision = $decision === null ? null : strtolower(trim($decision));
        $reason = $reason === null ? null : trim($reason);
        $reason = ($reason === '' || $decision === null) ? null : $reason;

        if ($decision !== null && ! in_array($decision, self::DECISIONS, true)) {
            return $this->refusal('invalid', 'The decision must be one of: Move to interview, Hold, Do not move forward.');
        }

        if (! in_array($source, [self::SOURCE_PERSON, self::SOURCE_RULE], true) || ($source === self::SOURCE_RULE && $decision !== self::ADVANCE)) {
            return $this->refusal('invalid', 'The tests\' rule can only move a candidate to interview.');
        }

        if ($reason !== null && mb_strlen($reason) > self::REASON_LIMIT) {
            return $this->refusal('invalid', 'The reason can be at most ' . self::REASON_LIMIT . ' characters.');
        }

        // one answer for "missing", "deleted" and "somebody else's": a 403 would say the row exists
        $exists = DB::table(self::TABLE)->where('id', $applicationId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->exists();

        if (! $exists) {
            return $this->refusal('not_found', 'Application not found.');
        }

        if (! self::available()) {
            return $this->refusal('not_ready', BulkRecruitingSchema::NOT_READY_MESSAGE);
        }

        $person = $source === self::SOURCE_PERSON;

        return DB::transaction(function () use ($applicationId, $tenantId, $decision, $reason, $actorId, $source, $person): array {
            // locked, so two people deciding at once are taken one after the other
            $row = DB::table(self::TABLE)->where('id', $applicationId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->lockForUpdate()->first();

            if ($row === null) {
                return $this->refusal('not_found', 'Application not found.');
            }

            $was = in_array($row->shortlist_verdict ?? null, self::DECISIONS, true) ? (string) $row->shortlist_verdict : null;
            $wasReason = $was === null ? null : $this->trimmed($row->shortlist_reason ?? null);
            $changed = $was !== $decision || $wasReason !== $reason;

            if ($changed) {
                $columns = $decision === null
                    ? ['shortlist_verdict' => null, 'shortlist_source' => null, 'shortlist_by' => null, 'shortlist_at' => null, 'shortlist_reason' => null]
                    : [
                        'shortlist_verdict' => $decision,
                        'shortlist_source' => $source,
                        'shortlist_by' => ($person && $actorId > 0) ? $actorId : null,
                        'shortlist_at' => now(),
                        'shortlist_reason' => $reason,
                    ];

                $columns['updated_at'] = now();
                if ($actorId > 0 && RecordSchema::hasColumn(self::TABLE, 'updated_by')) {
                    $columns['updated_by'] = $actorId;
                }

                DB::table(self::TABLE)->where('id', $applicationId)->where('sub_institute_id', $tenantId)->update($columns);
            }

            // ADVANCE moves an application that is waiting at the Assessment stage, and only that one: forward, compare-and-set, with its own stage event (never a raw update)
            $moved = false;
            if ($decision === self::ADVANCE && HiringStages::stageOf((string) ($row->status ?? '')) === 'assessment') {
                $application = talent_jobapplication::query()->where('id', $applicationId)->where('sub_institute_id', $tenantId)->first();
                $moved = $application !== null && $application->advanceTo('Interview Scheduled');
            }

            if ($changed || $moved) {
                $name = trim(trim((string) ($row->first_name ?? '')) . ' ' . trim((string) ($row->last_name ?? '')));
                $entry = Audit::event(self::AUDIT_TYPE)->tenant($tenantId)->subject('job_application', $applicationId, $name !== '' ? $name : null);
                $entry = $actorId > 0 && $person ? $entry->actor($actorId) : $entry->actor(null, 'workflow');

                $entry->change(
                    ['shortlist_verdict' => $was, 'shortlist_reason' => $wasReason],
                    ['shortlist_verdict' => $decision, 'shortlist_reason' => $reason],
                )->with(array_filter([
                    'source' => $source,
                    // the board place the decision caused, in the same line (the stage change has its own line too, from advanceTo)
                    'stage' => $moved ? 'Interview Scheduled' : null,
                ], static fn ($value): bool => $value !== null))->write();
            }

            $after = DB::table(self::TABLE)->where('id', $applicationId)->where('sub_institute_id', $tenantId)->first();

            return [
                'ok' => true,
                'code' => null,
                'message' => $this->saidAfter($decision, $changed, $moved),
                'changed' => $changed,
                'moved' => $moved,
                'stage' => $after === null ? null : (string) ($after->status ?? ''),
                'verdict' => $this->verdictOf($after, $tenantId),
            ];
        });
    }

    /**
     * The decision as a screen shows it: the value and its word, the reason, who and when.
     *
     * @return array{value: ?string, label: string, reason: ?string, source: ?string, by: ?string, at: ?string}|null NULL when there is no row
     */
    private function verdictOf(?object $row, int $tenantId): ?array
    {
        if ($row === null) {
            return null;
        }

        $value = in_array($row->shortlist_verdict ?? null, self::DECISIONS, true) ? (string) $row->shortlist_verdict : null;
        $by = ($value !== null && ! empty($row->shortlist_by)) ? (int) $row->shortlist_by : null;
        $name = null;

        if ($by !== null) {
            $user = DB::table('tbluser')->where('id', $by)->where('sub_institute_id', $tenantId)->first(['first_name', 'last_name']);
            $name = $user === null ? null : (trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name)) ?: null);
        }

        return [
            'value' => $value,
            'label' => self::label($value),
            'reason' => $value === null ? null : $this->trimmed($row->shortlist_reason ?? null),
            'source' => $value === null ? null : $this->trimmed($row->shortlist_source ?? null),
            'by' => $name,
            'at' => $value === null ? null : ($row->shortlist_at ?? null),
        ];
    }

    /** What the person is told, in plain words (the buttons' own labels), without an exclamation mark. */
    private function saidAfter(?string $decision, bool $changed, bool $moved): string
    {
        if ($decision === null) {
            return $changed ? 'The decision was cleared. There is no decision yet.' : 'There was no decision to clear.';
        }

        $word = self::label($decision);

        if ($moved) {
            return $word . ' was recorded and the candidate moved to Interview Scheduled.';
        }

        if ($decision === self::ADVANCE) {
            return $word . ($changed ? ' was recorded. The candidate was not in Assessment, so their stage was left alone.' : ' is already recorded.');
        }

        return $word . ($changed ? ' was recorded. Their stage was not changed.' : ' is already recorded.');
    }

    /** @return array{ok: false, code: string, message: string, changed: false, moved: false, stage: null, verdict: null} */
    private function refusal(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'changed' => false, 'moved' => false, 'stage' => null, 'verdict' => null];
    }

    private function trimmed(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
