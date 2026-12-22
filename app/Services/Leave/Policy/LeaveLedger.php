<?php

namespace App\Services\Leave\Policy;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE ONLY READER AND WRITER OF `hrms_leave_ledger`.
 *
 * The ledger holds the few facts of a person's leave balance that are not a function of the policy: the OPENING balance the engine started the person with, a manual ADJUST, and an
 * ENCASH. Grants are never stored; the engine recomputes them from the policy versions every time. Every amount is a signed whole number of HUNDREDTHS of a day.
 *
 * Append-only by construction: this class has no method that changes or removes a row, and `LeaveLedgerTest` fails if one appears here or in the migration. A write is repeatable: the same
 * (organisation, person, leave type, kind, `ref_key`) is the same fact, so writing it a second time returns the row already there and stores nothing (it never overwrites, whatever the new amount).
 *
 * Every method takes the organisation first and puts it in every query: nothing here can read or write another organisation's rows.
 */
final class LeaveLedger
{
    public const TABLE = 'hrms_leave_ledger';

    /** The balance a person starts the engine with: written once, at turn-on. */
    public const OPENING = 'opening';

    /** A manual correction, positive or negative. Reserved: written by code, no screen yet. */
    public const ADJUST = 'adjust';

    /** Days given up for pay, written as a negative number. Reserved for encashment: written by code, no screen yet. */
    public const ENCASH = 'encash';

    public const KINDS = [self::OPENING, self::ADJUST, self::ENCASH];

    private const CHUNK = 500;

    /** Rows of a bulk insert per statement (11 bound values each stays far below every driver's limit). */
    private const INSERT_CHUNK = 200;

    /**
     * The person's LATEST opening row for one leave type (the newest `effective_on`; the engine can be turned off and on again, and the last turn-on is the one that counts), or null.
     *
     * @return array{date: string, hundredths: int}|null
     */
    public function openingFor(int $tenant, int $userId, int $leaveTypeId): ?array
    {
        $row = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)
            ->where('user_id', $userId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('kind', self::OPENING)
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->first(['effective_on', 'hundredths']);

        return $row === null ? null : ['date' => substr((string) $row->effective_on, 0, 10), 'hundredths' => (int) $row->hundredths];
    }

    /**
     * The latest opening of every leave type of many people, in as many queries as there are 500-person chunks (two for 1,000 people), never one per person.
     *
     * @param  list<int>  $userIds
     * @return array<int, array<int, array{date: string, hundredths: int}>>  [user id][leave type id] => opening
     */
    public function openingsFor(int $tenant, array $userIds): array
    {
        $out = [];
        foreach (array_chunk(self::ids($userIds), self::CHUNK) as $chunk) {
            $rows = DB::table(self::TABLE)
                ->where('sub_institute_id', $tenant)
                ->where('kind', self::OPENING)
                ->whereIn('user_id', $chunk)
                ->orderBy('effective_on')
                ->orderBy('id')
                ->get(['user_id', 'leave_type_id', 'effective_on', 'hundredths']);

            foreach ($rows as $row) {
                // ascending: a later row of the same person and type replaces the earlier one
                $out[(int) $row->user_id][(int) $row->leave_type_id] = ['date' => substr((string) $row->effective_on, 0, 10), 'hundredths' => (int) $row->hundredths];
            }
        }

        return $out;
    }

    /**
     * Write one fact. Repeatable: a second write of the same (person, leave type, kind, `ref_key`) stores nothing and returns the row that is already there.
     *
     * @return array{created: bool, row: array<string, mixed>}
     *
     * @throws InvalidArgumentException when the input is not a fact the ledger can hold
     */
    public function append(
        int $tenant,
        int $userId,
        int $leaveTypeId,
        string $kind,
        string $effectiveOn,
        int $hundredths,
        string $refKey,
        ?int $policyVersionId = null,
        ?string $note = null,
        ?int $actorId = null,
    ): array {
        $row = $this->clean($tenant, $userId, $leaveTypeId, $kind, $effectiveOn, $hundredths, $refKey, $policyVersionId, $note, $actorId);

        $existing = $this->find($tenant, $userId, $leaveTypeId, $kind, $refKey);
        if ($existing !== null) {
            return ['created' => false, 'row' => $existing];
        }

        try {
            DB::table(self::TABLE)->insert($row);
        } catch (QueryException $e) {
            // Two writers of the same fact at the same moment: one wins, the other reads what the winner wrote.
            $winner = self::isDuplicateKey($e) ? $this->find($tenant, $userId, $leaveTypeId, $kind, $refKey) : null;
            if ($winner === null) {
                throw $e;
            }

            return ['created' => false, 'row' => $winner];
        }

        return ['created' => true, 'row' => $this->find($tenant, $userId, $leaveTypeId, $kind, $refKey) ?? []];
    }

    /**
     * Write the same fact for many people in a few statements (turn-on writes one opening per person per leave type: hundreds of rows, never hundreds of round trips). Every item shares
     * `$kind` and `$refKey`; an item whose (person, leave type, kind, `ref_key`) already exists is skipped, so a repeat stores nothing.
     *
     * @param  list<array{user_id: int, leave_type_id: int, effective_on: string, hundredths: int, policy_version_id?: ?int, note?: ?string}>  $items
     * @return int the number of rows actually written
     *
     * @throws InvalidArgumentException when any item is not a fact the ledger can hold (nothing is written then)
     */
    public function appendMany(int $tenant, string $kind, string $refKey, array $items, ?int $actorId = null): int
    {
        $rows = [];
        foreach ($items as $item) {
            $row = $this->clean(
                $tenant, (int) $item['user_id'], (int) $item['leave_type_id'], $kind, (string) $item['effective_on'], (int) $item['hundredths'], $refKey,
                isset($item['policy_version_id']) ? (int) $item['policy_version_id'] : null, $item['note'] ?? null, $actorId,
            );
            $rows[$row['user_id'] . ':' . $row['leave_type_id']] = $row;   // the last item for a person and type wins within one call
        }
        if ($rows === []) {
            return 0;
        }

        $have = [];
        foreach (array_chunk(array_values(array_unique(array_column($rows, 'user_id'))), self::CHUNK) as $chunk) {
            foreach (DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('kind', $kind)->where('ref_key', $refKey)->whereIn('user_id', $chunk)->get(['user_id', 'leave_type_id']) as $found) {
                $have[(int) $found->user_id . ':' . (int) $found->leave_type_id] = true;
            }
        }

        $fresh = array_values(array_diff_key($rows, $have));
        foreach (array_chunk($fresh, self::INSERT_CHUNK) as $chunk) {
            DB::table(self::TABLE)->insert($chunk);
        }

        return count($fresh);
    }

    /**
     * The manual corrections and encashments of one person and leave type, oldest first. `$from` and `$to` (inclusive, `Y-m-d`) narrow by `effective_on`; each row says its `kind`.
     *
     * @return list<array{id: int, kind: string, date: string, hundredths: int, ref_key: string, note: ?string}>
     */
    public function adjustments(int $tenant, int $userId, int $leaveTypeId, ?string $from = null, ?string $to = null): array
    {
        $rows = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)
            ->where('user_id', $userId)
            ->where('leave_type_id', $leaveTypeId)
            ->whereIn('kind', [self::ADJUST, self::ENCASH])
            ->when($from !== null, fn ($q) => $q->where('effective_on', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('effective_on', '<=', $to))
            ->orderBy('effective_on')
            ->orderBy('id')
            ->get(['id', 'kind', 'effective_on', 'hundredths', 'ref_key', 'note']);

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'kind' => (string) $r->kind,
            'date' => substr((string) $r->effective_on, 0, 10),
            'hundredths' => (int) $r->hundredths,
            'ref_key' => (string) $r->ref_key,
            'note' => $r->note !== null ? (string) $r->note : null,
        ])->all();
    }

    // ── internals ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    /**
     * The days cashed in (`encash` rows, written once when a request is approved, negative in the ledger) of these people dated on or before `$asOf`, as positive days, oldest first.
     * The balance counts them as used days.
     *
     * @param  list<int>  $userIds
     * @return list<array{user_id: int, leave_type_id: int, date: string, hundredths: int}>
     */
    public function encashedUpTo(int $tenant, array $userIds, string $asOf): array
    {
        if ($userIds === []) {
            return [];
        }

        $out = [];
        $rows = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)
            ->whereIn('user_id', $userIds)
            ->where('kind', self::ENCASH)
            ->where('effective_on', '<=', $asOf)
            ->orderBy('effective_on')
            ->orderBy('id')
            ->get(['user_id', 'leave_type_id', 'effective_on', 'hundredths']);
        foreach ($rows as $row) {
            $days = abs((int) $row->hundredths);
            if ($days > 0) {
                $out[] = ['user_id' => (int) $row->user_id, 'leave_type_id' => (int) $row->leave_type_id, 'date' => substr((string) $row->effective_on, 0, 10), 'hundredths' => $days];
            }
        }

        return $out;
    }

    private function find(int $tenant, int $userId, int $leaveTypeId, string $kind, string $refKey): ?array
    {
        $row = DB::table(self::TABLE)
            ->where('sub_institute_id', $tenant)
            ->where('user_id', $userId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('kind', $kind)
            ->where('ref_key', $refKey)
            ->first();

        return $row === null ? null : (array) $row;
    }

    /** @return array<string, mixed> the row exactly as it will be stored */
    private function clean(int $tenant, int $userId, int $leaveTypeId, string $kind, string $effectiveOn, int $hundredths, string $refKey, ?int $policyVersionId, ?string $note, ?int $actorId): array
    {
        if ($tenant <= 0 || $userId <= 0 || $leaveTypeId <= 0) {
            throw new InvalidArgumentException('A ledger row needs an organisation, a person and a leave type.');
        }
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException("Unknown ledger kind '$kind'.");
        }
        if (! LeaveCycle::isDate($effectiveOn)) {
            throw new InvalidArgumentException("'$effectiveOn' is not a date (expected YYYY-MM-DD).");
        }
        // Over-long text is refused, never cut: live is not strict and would truncate silently.
        if ($refKey === '' || strlen($refKey) > 64) {
            throw new InvalidArgumentException('The reference key must be 1 to 64 characters.');
        }
        $note = $note === null ? null : mb_substr(trim(strip_tags($note)), 0, 255);

        return [
            'sub_institute_id' => $tenant,
            'user_id' => $userId,
            'leave_type_id' => $leaveTypeId,
            'kind' => $kind,
            'effective_on' => $effectiveOn,
            'hundredths' => $hundredths,
            'ref_key' => $refKey,
            'policy_version_id' => $policyVersionId,
            'note' => $note === '' ? null : $note,
            'created_by' => $actorId,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }

    /** MySQL / MariaDB 1062, sqlite 19 (UNIQUE constraint failed). */
    private static function isDuplicateKey(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[1] ?? '');

        return $code === '1062' || $code === '19' || str_contains($e->getMessage(), 'UNIQUE constraint failed') || str_contains($e->getMessage(), 'Duplicate entry');
    }
}
