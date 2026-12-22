<?php

namespace App\Services\Leave\Policy;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE ONLY READER AND WRITER OF `g2g_ms_leave_stamp`.
 *
 * A leave request decided under an engine organisation's policy is stamped once with the policy version it was decided under and how it was paid: so many hundredths of a day paid, so many
 * unpaid (loss of pay). The stamp is what makes history stable: a later change of policy can never change what an old decision was, because nothing is ever replayed to find out.
 *
 * Append-only and repeatable: the first stamp of a request is the stamp; stamping the same request again returns it and stores nothing, whatever the new numbers. Every method puts the
 * organisation in every query.
 */
final class LeaveStamps
{
    public const TABLE = 'g2g_ms_leave_stamp';

    private const CHUNK = 500;

    /**
     * Stamp a decision. `$paidHundredths` and `$lopHundredths` are hundredths of a day, zero or more.
     *
     * @return array{created: bool, row: array{id: int, leave_id: int, policy_version_id: ?int, paid_hundredths: int, lop_hundredths: int, created_at: ?string}}
     *
     * @throws InvalidArgumentException when the numbers cannot be a split of a request
     */
    public function stamp(int $tenant, int $leaveId, ?int $versionId, int $paidHundredths, int $lopHundredths): array
    {
        if ($tenant <= 0 || $leaveId <= 0) {
            throw new InvalidArgumentException('A stamp needs an organisation and a leave request.');
        }
        if ($paidHundredths < 0 || $lopHundredths < 0) {
            throw new InvalidArgumentException('The paid and unpaid days of a request cannot be negative.');
        }

        $existing = $this->for($tenant, $leaveId);
        if ($existing !== null) {
            return ['created' => false, 'row' => $existing];
        }

        try {
            DB::table(self::TABLE)->insert([
                'sub_institute_id' => $tenant,
                'leave_id' => $leaveId,
                'policy_version_id' => $versionId,
                'paid_hundredths' => $paidHundredths,
                'lop_hundredths' => $lopHundredths,
                'created_at' => now()->format('Y-m-d H:i:s'),
            ]);
        } catch (QueryException $e) {
            // Two decisions of the same request at the same moment: the first stamp wins.
            $winner = self::isDuplicateKey($e) ? $this->for($tenant, $leaveId) : null;
            if ($winner === null) {
                throw $e;
            }

            return ['created' => false, 'row' => $winner];
        }

        return ['created' => true, 'row' => $this->for($tenant, $leaveId) ?? []];
    }

    /**
     * The stamp of one request, or null (it was decided before the engine, or has not been decided).
     *
     * @return array{id: int, leave_id: int, policy_version_id: ?int, paid_hundredths: int, lop_hundredths: int, created_at: ?string}|null
     */
    public function for(int $tenant, int $leaveId): ?array
    {
        $row = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('leave_id', $leaveId)->first();

        return $row === null ? null : self::shape($row);
    }

    /**
     * The stamps of many requests, in one query per 500.
     *
     * @param  list<int>  $leaveIds
     * @return array<int, array{id: int, leave_id: int, policy_version_id: ?int, paid_hundredths: int, lop_hundredths: int, created_at: ?string}>  keyed by leave id
     */
    public function forMany(int $tenant, array $leaveIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $leaveIds), static fn (int $id): bool => $id > 0)));
        $out = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach (DB::table(self::TABLE)->where('sub_institute_id', $tenant)->whereIn('leave_id', $chunk)->get() as $row) {
                $out[(int) $row->leave_id] = self::shape($row);
            }
        }

        return $out;
    }

    /** @return array{id: int, leave_id: int, policy_version_id: ?int, paid_hundredths: int, lop_hundredths: int, created_at: ?string} */
    private static function shape(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'leave_id' => (int) $row->leave_id,
            'policy_version_id' => $row->policy_version_id !== null ? (int) $row->policy_version_id : null,
            'paid_hundredths' => (int) $row->paid_hundredths,
            'lop_hundredths' => (int) $row->lop_hundredths,
            'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
        ];
    }

    /** MySQL / MariaDB 1062, sqlite 19 (UNIQUE constraint failed). */
    private static function isDuplicateKey(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[1] ?? '');

        return $code === '1062' || $code === '19' || str_contains($e->getMessage(), 'UNIQUE constraint failed') || str_contains($e->getMessage(), 'Duplicate entry');
    }
}
