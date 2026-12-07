<?php

namespace App\Services\Competency;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE WRITER OF COMPETENCY EVIDENCE (Track EV-A, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md section 2).
 *
 * A fact - "this attempt was passed", "this certificate was issued", "this task was verified" - becomes ONE row in `competency_evidence` per (organisation, person, source, competency).
 * Writing the same fact again updates that row and never adds a second: the unique key `uq_ce_fact` is the strong guard and the lookup below is the one that also works on a database
 * where the draft migration has not run yet.
 *
 * WHAT IT NEVER DOES
 *   - It never changes a level. Whether a fact may move a level is EvidenceRules' decision and the move itself is RatingWriter's; this class only records what happened and what the
 *     rule allowed (`level_allowed`, `rule_key`, `applied_note`).
 *   - It never touches the HR dismissal columns (`dismissed_*`): a row HR dismissed stays dismissed when its fact is written again.
 *   - It never writes a row without a competency: a fact with no mapped competency is not competency evidence (the certificate and the attempt are already on record elsewhere).
 *   - It never reads the organisation, the person or the verifier from a request: the caller passes them from a resolved identity or from a stored row.
 *
 * Columns the table does not have yet (the migration has not run) are simply left out of the write, so the old shape keeps working; a missing table writes nothing.
 */
final class EvidenceRecorder
{
    public const TABLE = 'competency_evidence';

    /** Verification states of a row. `system` = recorded by the platform with no person checking (assessments, certificates). */
    public const VERIFICATION = ['system', 'recorded', 'verified', 'rejected', 'withdrawn'];

    /** Columns a caller may set (the key columns and the timestamps are handled here). */
    private const WRITABLE = [
        'kasba_type', 'item_id', 'course_id', 'task_id', 'outcome', 'direction', 'verification', 'verified_by', 'verified_at',
        'level_allowed', 'rule_key', 'applied_note', 'note', 'recorded_by',
    ];

    /**
     * Record one fact for one competency. Idempotent.
     *
     * @param  array{tenant:int, user_id:int, competency_id:int, source_type:string, source_id:int}&array<string, mixed>  $fact  the key, plus any WRITABLE column
     * @return array{status:string, id:?int, reason:?string}  status: created | updated | unchanged | skipped
     */
    public function record(array $fact, string $table = self::TABLE): array
    {
        $tenant = (int) ($fact['tenant'] ?? 0);
        $userId = (int) ($fact['user_id'] ?? 0);
        $competencyId = (int) ($fact['competency_id'] ?? 0);
        $sourceType = trim((string) ($fact['source_type'] ?? ''));
        $sourceId = isset($fact['source_id']) ? (int) $fact['source_id'] : 0;

        if ($tenant <= 0 || $userId <= 0 || $competencyId <= 0 || $sourceType === '' || $sourceId <= 0) {
            return ['status' => 'skipped', 'id' => null, 'reason' => 'the fact has no organisation, person, competency or source'];
        }

        $columns = EvidenceSchema::columns($table);
        if ($columns === []) {
            return ['status' => 'skipped', 'id' => null, 'reason' => 'the evidence table is not there'];
        }

        $key = [
            'sub_institute_id' => $tenant,
            'user_id' => $userId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'competency_id' => $competencyId,
        ];

        $values = [];
        foreach (self::WRITABLE as $column) {
            if (array_key_exists($column, $fact) && in_array($column, $columns, true)) {
                $values[$column] = $fact[$column];
            }
        }

        if (isset($values['direction']) && ! in_array($values['direction'], ['positive', 'negative', 'neutral'], true)) {
            $values['direction'] = 'neutral';
        }
        if (isset($values['verification']) && ! in_array($values['verification'], self::VERIFICATION, true)) {
            unset($values['verification']);
        }
        // the two sentence columns are short on purpose; a longer one is cut, never refused
        foreach (['applied_note' => 191, 'rule_key' => 40] as $column => $max) {
            if (isset($values[$column])) {
                $values[$column] = mb_substr((string) $values[$column], 0, $max);
            }
        }

        $existing = DB::table($table)->where($key)->first();

        if ($existing) {
            return $this->update($table, $existing, $values);
        }

        $now = now();
        $insert = $key + $values + ['created_at' => $fact['occurred_at'] ?? $now, 'updated_at' => $now];

        try {
            $id = (int) DB::table($table)->insertGetId($this->only($insert, $columns));
        } catch (UniqueConstraintViolationException) {
            // two writers raced on the same fact: the other one won, so this one updates its row
            $row = DB::table($table)->where($key)->first();

            return $row ? $this->update($table, $row, $values) : ['status' => 'skipped', 'id' => null, 'reason' => 'the row could not be read after a duplicate'];
        }

        return ['status' => 'created', 'id' => $id, 'reason' => null];
    }

    /**
     * A task was reopened or rejected: the positive rows of that task (recorded or verified) become `withdrawn`. Nothing is deleted; the negative rows stay as the history.
     *
     * @return int rows changed
     */
    public function withdraw(int $tenant, string $sourceType, int $sourceId, ?int $userId = null, ?string $note = null, string $table = self::TABLE): int
    {
        $columns = EvidenceSchema::columns($table);
        if (! in_array('verification', $columns, true)) {
            return 0;
        }

        $update = ['verification' => 'withdrawn', 'updated_at' => now()];
        if ($note !== null && in_array('applied_note', $columns, true)) {
            $update['applied_note'] = mb_substr($note, 0, 191);
        }

        return DB::table($table)
            ->where('sub_institute_id', $tenant)
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->whereIn('verification', ['recorded', 'verified'])
            ->update($update);
    }

    /** @return array{status:string, id:?int, reason:?string} */
    private function update(string $table, object $existing, array $values): array
    {
        $changed = [];
        foreach ($values as $column => $value) {
            $old = $existing->{$column} ?? null;
            if ((string) $old !== (string) $value || ($old === null) !== ($value === null)) {
                $changed[$column] = $value;
            }
        }

        if ($changed === []) {
            return ['status' => 'unchanged', 'id' => (int) $existing->id, 'reason' => null];
        }

        DB::table($table)->where('id', $existing->id)->update($changed + ['updated_at' => now()]);

        return ['status' => 'updated', 'id' => (int) $existing->id, 'reason' => null];
    }

    /** @param list<string> $columns */
    private function only(array $row, array $columns): array
    {
        return array_intersect_key($row, array_flip($columns));
    }
}
