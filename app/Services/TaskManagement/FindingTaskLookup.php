<?php

namespace App\Services\TaskManagement;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * For each finding of the "Needs your attention" card: the key its "Create task" must use, and the task that key already made, if there is one (30 Dec 2026).
 *
 * The answer is read from `task_management_idempotency_keys`, the table the create route (front_desk\taskController::store) writes AFTER a create, joined to `task`. Nothing is written
 * here and nothing is kept: the card asks, the table answers. The organisation and the person are arguments; the controller takes both from the token, never from the request.
 *
 *   - no row for the key               -> {key, task: null}: the button is offered and the create will use this key
 *   - a row whose task is alive         -> {key, task}: "Task created" (or "Task completed")
 *   - a row whose task was deleted      -> the NEXT key is returned, task null. The create route answers a key it has seen with its first task WITHOUT checking that the task is
 *     still there ("Task already created"), so handing out the old key again would make the button do nothing. The deleted task's row is left as it is.
 *
 * A finding goes through at most MAX_ATTEMPTS keys in a week. After that the next key is returned unchecked; six deleted tasks for one finding in one week is not a case worth a table.
 *
 * Portable SQL on purpose (the live server is MariaDB 10.1): one LEFT JOIN, one IN list of at most MAX_ATTEMPTS keys for each of at most ten findings, no window function, no CTE.
 */
final class FindingTaskLookup
{
    public const MAX_ATTEMPTS = 6;

    /**
     * @param  list<string>  $fingerprints  distinct, already checked by the controller
     * @return array<string, array{key: string, task: array{id: string, title: string, status: string, due_date: ?string}|null}>
     */
    public function forFingerprints(int $tenantId, int $userId, array $fingerprints, DateTimeInterface $now): array
    {
        $candidates = [];
        $every = [];
        foreach ($fingerprints as $fingerprint) {
            for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
                $key = FindingTaskKey::for($tenantId, $userId, $fingerprint, $now, $attempt);
                $candidates[$fingerprint][] = $key;
                $every[] = $key;
            }
        }

        $rows = [];
        if ($every !== []) {
            $found = DB::table('task_management_idempotency_keys as k')
                ->leftJoin('task as t', function ($join) {
                    // The task has to be this organisation's own and not deleted: a key row can outlive its task.
                    $join->on('t.id', '=', 'k.task_id')->on('t.sub_institute_id', '=', 'k.sub_institute_id')->whereNull('t.deleted_at');
                })
                ->where('k.sub_institute_id', $tenantId)
                ->whereIn('k.idempotency_key', $every)
                ->get(['k.idempotency_key as idem_key', 't.id as live_id', 't.task_title as live_title', 't.status as live_status', 't.task_date as live_date']);

            foreach ($found as $row) {
                $rows[(string) $row->idem_key] = $row;
            }
        }

        $items = [];
        foreach ($candidates as $fingerprint => $keys) {
            $chosen = FindingTaskKey::for($tenantId, $userId, (string) $fingerprint, $now, self::MAX_ATTEMPTS + 1);
            $task = null;

            foreach ($keys as $key) {
                $row = $rows[$key] ?? null;

                if ($row === null) {
                    $chosen = $key;     // never used: the next create can use it
                    break;
                }

                if ($row->live_id !== null) {
                    $chosen = $key;
                    $task = [
                        'id' => (string) $row->live_id,
                        'title' => (string) $row->live_title,
                        'status' => (string) $row->live_status,
                        'due_date' => $row->live_date !== null ? substr((string) $row->live_date, 0, 10) : null,
                    ];
                    break;
                }
                // used, and its task is gone: look at the next key
            }

            $items[(string) $fingerprint] = ['key' => $chosen, 'task' => $task];
        }

        return $items;
    }
}
