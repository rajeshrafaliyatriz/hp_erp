<?php

namespace App\Services\Platform;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The guards `routes/console.php` puts in front of a scheduled job, and the words the run ledger and the Scheduler screen use when one of them stops a job.
 *
 * ── THE HOLD ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 * `config('platform_services.scheduler_hold')` (env `SCHEDULER_HOLD`) lists catalogue task keys that stay in the schedule but do not start. It exists because a first clock start
 * on a server where the scheduler has never run points every job at months of backlog, and two jobs act on that backlog for good: `leave.escalate` (permanent escalations) and
 * `documents.purge_trash` (permanent deletion). Both are held by default; the owner releases one by changing one env line.
 *
 * ── THE TABLE GUARD ───────────────────────────────────────────────────────────────────────────────────────────────────────────────
 * A job whose table is missing on a host (the graph outbox on live) is skipped, not failed every minute. The check reads `information_schema` directly: `Schema::hasTable()` is not
 * used because some connections run MariaDB 10.1, where it has been seen to throw (see CommandCenterService::tableExists). A check that cannot be made answers "unknown", and
 * unknown never blocks a job: a failing job is visible, a job silently never running is not.
 *
 * Nothing here writes anything.
 */
final class SchedulerGuards
{
    public const GRAPH_OUTBOX = 'g2g_graph_outbox';

    /** Why a task is held, in the words the ledger and the Scheduler screen show. Keys not listed here get the generic reason. */
    private const HOLD_REASONS = [
        'leave.escalate' => 'escalating a waiting leave step is permanent, and a backlog of waiting steps exists, so the first start of the clock must not act on it',
        'documents.purge_trash' => 'it deletes trashed documents and their files for good, and a backlog of them is waiting, so the first start of the clock must not act on it',
    ];

    /** @return array<int, string> the task keys held right now */
    public static function heldKeys(): array
    {
        return array_values(array_filter(array_map(
            static fn ($key) => strtolower(trim((string) $key)),
            (array) config('platform_services.scheduler_hold', [])
        ), static fn ($key) => $key !== ''));
    }

    public static function isHeld(string $taskKey): bool
    {
        return in_array(strtolower(trim($taskKey)), self::heldKeys(), true);
    }

    /**
     * Why a task is held, as a clause with nothing about how to release it: what a person pressing "Run now" is told (WS-012). `heldNote()` is the same reason followed by the
     * operator's instructions, which an organisation's administrator has no use for.
     */
    public static function heldReason(string $taskKey): string
    {
        return self::HOLD_REASONS[$taskKey] ?? 'it was held back on purpose until its backlog has been looked at';
    }

    /** The sentence the ledger and the Scheduler screen show for a held task. */
    public static function heldNote(string $taskKey): string
    {
        $why = self::heldReason($taskKey);

        return "HELD: {$why}. Release it by removing its key from SCHEDULER_HOLD in the environment file (then clear the configuration cache); read `php artisan scheduler:preflight` first.";
    }

    /** The task's own description, with the held note in front when it is held. Called while the schedule is built, so the screen reads it without asking anything else. */
    public static function describe(string $taskKey, string $description): string
    {
        return self::isHeld($taskKey) ? trim(self::heldNote($taskKey) . ' ' . $description) : $description;
    }

    /**
     * The catalogue key of the task whose artisan command this is (`leave:escalate` -> `leave.escalate`), or null when the catalogue does not describe it.
     */
    public static function taskKeyForCommand(string $command): ?string
    {
        foreach ((array) config('platform_services.tasks', []) as $key => $task) {
            if (($task['command'] ?? null) === $command) {
                return (string) $key;
            }
        }

        return null;
    }

    /**
     * Why a job that the schedule skipped was skipped ON PURPOSE, in words for the ledger, or null when it was something else (an overlapping run). Used by the run ledger so a
     * held or guarded job is not recorded as "the previous run had not finished".
     */
    public static function skipReason(string $command): ?string
    {
        $taskKey = self::taskKeyForCommand($command);

        if ($taskKey !== null && self::isHeld($taskKey)) {
            return self::heldNote($taskKey);
        }

        if ($command === 'g2g:graph-drain' && ! self::graphOutboxReady()) {
            return 'Waiting: the table ' . self::GRAPH_OUTBOX . ' does not exist on this database, so the graph drain is skipped until the migration that creates it has been run here.';
        }

        return null;
    }

    /** False only when the outbox table is KNOWN to be missing on the default connection. */
    public static function graphOutboxReady(): bool
    {
        return self::tableExists(self::GRAPH_OUTBOX) !== false;
    }

    /**
     * Does this table exist on the default connection? true / false, or null when the question could not be answered.
     * information_schema (or sqlite_master under the test database), never `Schema::hasTable()`.
     */
    public static function tableExists(string $table, ?string $connection = null): ?bool
    {
        try {
            $db = DB::connection($connection);

            if ($db->getDriverName() === 'sqlite') {
                return $db->selectOne("SELECT 1 AS present FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1", [$table]) !== null;
            }

            return $db->selectOne('SELECT 1 AS present FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== null;
        } catch (Throwable) {
            return null;
        }
    }

    /** For the two daily jobs that only make sense where their table exists: true only when the table is known to exist. */
    public static function tableIsThere(string $table): bool
    {
        return self::tableExists($table) === true;
    }
}
