<?php

namespace App\Services\Tasks;

use Illuminate\Support\Facades\DB;

/**
 * The one place an automated feature raises a `task` row.
 *
 * Extracted from Platform\ProcessController::raiseTask() rather than
 * duplicated for the Department Process run engine (DepartmentProcessRunController),
 * which needs the exact same thing: a task that is indistinguishable from one
 * raised by the Task screen itself, created at most once no matter how many
 * times the caller asks.
 *
 * Column names and defaults are copied from LegacyTaskController::payload() -
 * getting these wrong produces rows that exist and never appear in anybody's
 * list, which is the worst outcome available here: the caller reports success
 * and the work is invisible.
 */
class TaskPublisher
{
    /**
     * `$syear` is the school year the task must carry to be seen in My Tasks (a string such as "2025", or the int it is often held as). Left out, it falls back
     * to the calendar year, which is WRONG for an organisation whose school year differs (tenant 6 runs on "2025"): a caller that has no request should ask
     * `CrmMirror\TenantSyear::for($tenant)`.
     *
     * Idempotent: a second call with the same $idempotencyKey returns the
     * same task id rather than raising a duplicate - the guard a retried
     * request (a timeout where the row was written and the response lost)
     * needs. Pass null to skip the guard for a caller that never retries.
     */
    public function publish(
        string $title,
        string $description,
        \DateTimeInterface $dueDate,
        int $assigneeId,
        int $allocatedBy,
        int $subInstituteId,
        int|string|null $syear = null,
        ?string $idempotencyKey = null,
        string $priority = 'Medium',
        ?string $kra = null,
        ?string $kpa = null,
    ): int {
        return DB::transaction(function () use (
            $title, $description, $dueDate, $assigneeId, $allocatedBy, $subInstituteId, $syear, $idempotencyKey, $priority, $kra, $kpa
        ) {
            if ($idempotencyKey !== null) {
                $existing = DB::table('task_management_idempotency_keys')
                    ->where('sub_institute_id', $subInstituteId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->value('task_id');

                if ($existing) {
                    return (int) $existing;
                }
            }

            $taskId = DB::table('task')->insertGetId([
                'task_title'        => mb_substr($title, 0, 191),   // the column is varchar(191): 255 failed on strict dev and was cut silently on live
                'task_description'  => mb_substr($description, 0, 65535),
                'task_date'         => $dueDate->format('Y-m-d'),
                'task_type'         => $priority,
                'kra'               => $kra !== null ? mb_substr($kra, 0, 50) : null,
                'kpa'               => $kpa !== null ? mb_substr($kpa, 0, 50) : null,
                'task_allocated_to' => $assigneeId,
                'task_allocated'    => $allocatedBy,
                'status'            => 'PENDING',
                'sub_institute_id'  => $subInstituteId,
                'SYEAR'             => $syear ?? now()->year,
                'created_by'        => $allocatedBy,
                'created_at'        => now(),
                'updated_at'        => now(),
            ]);

            if ($idempotencyKey !== null) {
                DB::table('task_management_idempotency_keys')->insert([
                    'sub_institute_id'  => $subInstituteId,
                    'idempotency_key'   => $idempotencyKey,
                    'task_id'           => $taskId,
                    'created_at'        => now(),
                ]);
            }

            return (int) $taskId;
        });
    }
}
