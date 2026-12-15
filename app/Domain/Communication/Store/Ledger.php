<?php

namespace App\Domain\Communication\Store;

use App\Domain\Communication\Core\MessageState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Writes the ledger (`g2g_comm_message`, `g2g_comm_event`, `g2g_comm_account_health`). Every write goes through here so the three rules live in one place:
 *
 *   1. A repeat is harmless because the UNIQUE key says so, and the duplicate-key error is CAUGHT AND READ, never silenced. `INSERT IGNORE` is banned: on live
 *      (MariaDB 10.1, non-strict) it also swallows a truncated value, so two different messages could quietly become one.
 *   2. A state change is a compare-and-set (`UPDATE ... WHERE id = ? AND state = <the state I just read>`), checked by MessageState::canMove first. Two workers
 *      cannot both win, and a late or duplicated provider callback cannot move a message backwards.
 *   3. Nothing here may break a send. A caller that is a mail listener wraps these calls itself; a host where the tables do not exist yet answers ready() = false
 *      and the seam simply does not record.
 *
 * Times are UTC strings (the application's zone is UTC; the ledger never stores a local time).
 */
final class Ledger
{
    public const MESSAGE = 'g2g_comm_message';

    public const EVENT = 'g2g_comm_event';

    public const HEALTH = 'g2g_comm_account_health';

    private static ?bool $ready = null;

    /** Do the ledger tables exist on THIS host? (A migration is not a schema: checked once per process.) */
    public static function ready(): bool
    {
        return self::$ready ??= (Schema::hasTable(self::MESSAGE) && Schema::hasTable(self::EVENT) && Schema::hasTable(self::HEALTH));
    }

    public static function forgetReady(): void
    {
        self::$ready = null;
    }

    public static function nowUtc(): string
    {
        return now('UTC')->format('Y-m-d H:i:s');
    }

    public static function nowUtcMs(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.v');
    }

    /** True for a UNIQUE-key violation on MariaDB (1062) and on SQLite (UNIQUE constraint failed). */
    public static function isDuplicate(QueryException $e): bool
    {
        $info = $e->errorInfo ?? [];

        return ($info[0] ?? null) === '23000' && (($info[1] ?? null) === 1062 || str_contains((string) $e->getMessage(), 'UNIQUE constraint failed') || str_contains((string) $e->getMessage(), 'Duplicate entry'));
    }

    /**
     * Opens a message. A second call with the same (organisation, idempotency key) returns the FIRST row and `created = false`: that is the exactly-once rule.
     *
     * @param  array<string, mixed>  $row  must carry sub_institute_id, idempotency_key, channel, state
     * @return array{id: int, created: bool}
     */
    public function open(array $row): array
    {
        $now = self::nowUtc();
        $row += ['source' => 'communicator', 'attempt' => 0, 'created_at' => $now, 'updated_at' => $now];

        try {
            return ['id' => (int) DB::table(self::MESSAGE)->insertGetId($row), 'created' => true];
        } catch (QueryException $e) {
            if (! self::isDuplicate($e)) {
                throw $e;
            }

            $id = (int) DB::table(self::MESSAGE)
                ->where('sub_institute_id', $row['sub_institute_id'])
                ->where('idempotency_key', $row['idempotency_key'])
                ->value('id');

            return ['id' => $id, 'created' => false];
        }
    }

    /**
     * Moves a message to `$to` if the rank rule allows it and nobody else moved it first. Returns whether THIS call moved it.
     *
     * @param  array<string, mixed>  $patch  extra columns written in the same statement (provider_message_id, reason, sent_at ...)
     */
    public function move(int $id, string $to, string $by, array $patch = [], ?string $eventKey = null, ?string $detail = null): bool
    {
        $row = DB::table(self::MESSAGE)->where('id', $id)->first(['sub_institute_id', 'state', 'attempt']);

        if (! $row || ! MessageState::canMove((string) $row->state, $to, $by, (int) $row->attempt)) {
            return false;
        }

        $moved = DB::table(self::MESSAGE)
            ->where('id', $id)
            ->where('state', $row->state)
            ->update($patch + ['state' => $to, 'updated_at' => self::nowUtc()]);

        if ($moved !== 1) {
            return false;
        }

        $this->event($id, (int) $row->sub_institute_id, $eventKey ?? ($to . ':' . (int) $row->attempt), $to, $by, $detail);

        return true;
    }

    /** Appends an event. A repeated (message, event key) is the duplicated callback it is: ignored by reading the error, not by hiding it. */
    public function event(int $messageId, int $tenantId, string $eventKey, string $state, string $source, ?string $detail = null): bool
    {
        try {
            DB::table(self::EVENT)->insert([
                'sub_institute_id' => $tenantId,
                'message_id' => $messageId,
                'event_key' => mb_substr($eventKey, 0, 191),
                'state' => $state,
                'source' => $source,
                'detail' => $detail === null ? null : mb_substr($detail, 0, 500),
                'at' => self::nowUtcMs(),
            ]);

            return true;
        } catch (QueryException $e) {
            if (self::isDuplicate($e)) {
                return false;
            }

            throw $e;
        }
    }

    /** What really happened with an account: written by the seam on each outcome and by every Test. `$error` must already be free of addresses, numbers and keys. */
    public function health(int $tenantId, string $accountKey, bool $ok, ?string $error = null, bool $tested = false): void
    {
        $now = self::nowUtc();
        $set = $ok
            ? ['last_ok_at' => $now]
            : ['last_error_at' => $now, 'last_error' => $error === null ? null : mb_substr($error, 0, 255)];

        if ($tested) {
            $set['last_tested_at'] = $now;
        }

        $set['updated_at'] = $now;

        $touched = DB::table(self::HEALTH)->where('sub_institute_id', $tenantId)->where('account_key', $accountKey)->update($set);

        if ($touched > 0) {
            return;
        }

        try {
            DB::table(self::HEALTH)->insert($set + ['sub_institute_id' => $tenantId, 'account_key' => $accountKey]);
        } catch (QueryException $e) {
            if (! self::isDuplicate($e)) {
                throw $e;
            }

            // another request created the row between our update and our insert: update it
            DB::table(self::HEALTH)->where('sub_institute_id', $tenantId)->where('account_key', $accountKey)->update($set);
        }
    }
}
