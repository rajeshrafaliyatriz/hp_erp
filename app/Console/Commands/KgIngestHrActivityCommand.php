<?php

namespace App\Console\Commands;

use App\Services\Integrations\EbEnrichmentIngestClient;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Phase 2 (G2G side) of the Shared Graph Intelligence gap-closure plan: pushes real G2G HR
 * events into the Enterprise Brain Knowledge Graph as `Person` activities, via
 * EbEnrichmentIngestClient::ingestActivity() (/ingest/activity — these are events, not
 * documents).
 *
 * --source=leave   hrms_emp_leaves. NOT hrms_leave_allocation, which is a per-department
 *                  annual allotment *setting*, not an event that happened.
 * --source=payroll employee_monthly_salary_data.
 *
 * Every entity pushed uses entity_type "Person" — EB's GraphVocabulary::LABEL_FAMILY has
 * no "Employee"/"StaffDetail" label, and an unrecognised label is silently dropped on EB's
 * side, so there is no fallback worth inventing here.
 *
 * Chunked by id (chunkById, following this repo's DocumentsPurgeTrash/PurgeIdmsTrash/
 * KgIngestConnectorSourcesCommand convention). A per-row failure is logged and counted,
 * never aborts the batch.
 */
class KgIngestHrActivityCommand extends Command
{
    protected $signature = 'kg:ingest-hr-activity
                            {--source= : leave|payroll (required)}
                            {--tenant= : Only this sub_institute_id (default: every tenant, each row under its own)}
                            {--batch=500 : chunkById page size}
                            {--limit=0 : Stop after this many rows total (0 = no limit)}
                            {--dry-run : Print the mapped Enterprise Brain payloads; make no HTTP calls}';

    protected $description = 'Ingest hrms_emp_leaves (--source=leave) or employee_monthly_salary_data (--source=payroll) rows into the Enterprise Brain Knowledge Graph as Person activities';

    public function handle(EbEnrichmentIngestClient $client): int
    {
        $source = (string) $this->option('source');
        if (! in_array($source, ['leave', 'payroll'], true)) {
            $this->error('--source must be "leave" or "payroll".');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $client->isConfigured()) {
            $this->error('CROSS_PRODUCT_JWT_SECRET and/or HPBRAIN_API_URL are not configured; refusing to run for real. Use --dry-run, or configure them first.');

            return self::FAILURE;
        }

        return $source === 'leave'
            ? $this->ingestLeave($client, $dryRun)
            : $this->ingestPayroll($client, $dryRun);
    }

    /**
     * hrms_emp_leaves (confirmed live columns: id, sub_institute_id, department_id,
     * user_id, leave_type_id, day_type, slot, from_date, to_date, chargeable_days,
     * comment, hod_comment, hod_comment_date, hr_remarks, hr_remark_date, approved_by,
     * status, created_by, updated_by, deleted_by, created_at, updated_at, deleted_at).
     * sub_institute_id: 0 of 45 null. user_id -> tbluser.id: 0 unmatched on the live host
     * — a reliable FK, used directly with no lookup.
     *
     * `status`'s live enum is wider than the integration brief assumed (also carries
     * 'cancelled', 'approved_lwp', 'sent_back'), and the live host has 2 rows with a NULL
     * status; both are handled rather than assumed away (event becomes "leave_unknown").
     *
     * No entity_name: the leave entity attributes are non-PII by design per the
     * integration contract.
     */
    private function ingestLeave(EbEnrichmentIngestClient $client, bool $dryRun): int
    {
        $tenant = $this->option('tenant');
        $batchSize = max(1, (int) $this->option('batch'));
        $limit = max(0, (int) $this->option('limit'));

        $query = DB::table('hrms_emp_leaves')->whereNull('deleted_at');
        if ($tenant !== null && $tenant !== '') {
            $query->where('sub_institute_id', (int) $tenant);
        }

        $processed = 0;
        $succeeded = 0;
        $failed = 0;
        $stop = false;

        $query->orderBy('id')->chunkById($batchSize, function (Collection $rows) use (
            $client, $dryRun, $limit, &$processed, &$succeeded, &$failed, &$stop
        ) {
            foreach ($rows as $row) {
                if ($limit > 0 && $processed >= $limit) {
                    $stop = true;

                    return false;
                }

                $processed++;
                $tenantId = (string) $row->sub_institute_id;
                $activity = $this->mapLeaveActivity($row);
                $dedupKey = "hrms_emp_leaves:{$row->id}";

                if ($dryRun) {
                    $this->line((string) json_encode([
                        'tenant_id' => $tenantId,
                        'dedup_key' => $dedupKey,
                        'activity' => $activity,
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                    continue;
                }

                $result = $client->ingestActivity($tenantId, $dedupKey, $activity);

                if ($result['ok']) {
                    $succeeded++;
                } else {
                    $failed++;
                    Log::warning('kg.ingest_hr_activity.leave_row_failed', [
                        'hrms_emp_leaves_id' => $row->id,
                        'sub_institute_id' => $row->sub_institute_id,
                        'result' => $result,
                    ]);
                    $this->warn("Row {$row->id}: " . ($result['error'] ?? ('http_' . $result['status'])));
                }
            }

            return ! $stop;
        }, 'id');

        $this->info(($dryRun ? 'Dry run: ' : '') . "processed={$processed} succeeded={$succeeded} failed={$failed}");

        return self::SUCCESS;
    }

    private function mapLeaveActivity(object $row): array
    {
        $status = ($row->status !== null && $row->status !== '') ? $row->status : 'unknown';

        $occurredAt = null;
        if (! empty($row->from_date)) {
            try {
                $occurredAt = Carbon::parse($row->from_date)->toIso8601String();
            } catch (Throwable) {
                $occurredAt = null;
            }
        }

        return [
            'activity_id' => (string) $row->id,
            'event' => 'leave_' . $status,
            'occurred_at' => $occurredAt,
            'events' => [
                [
                    'entity_type' => 'Person',
                    'entity_id' => (string) $row->user_id,
                    'attributes' => [
                        'from_date' => $row->from_date,
                        'to_date' => $row->to_date,
                        'chargeable_days' => $row->chargeable_days,
                        'day_type' => $row->day_type,
                        'leave_type_id' => $row->leave_type_id,
                        'department_id' => $row->department_id,
                        'status' => $status,
                    ],
                ],
            ],
        ];
    }

    /**
     * employee_monthly_salary_data (confirmed live columns: id, sub_institute_id,
     * total_deduction, total_payment, employee_id, received_by, month, total_day, year,
     * employee_salary_data, salary_amount, created_by, updated_by, deleted_by,
     * created_at, updated_at, deleted_at). sub_institute_id: 0 of 100 null.
     *
     * Confirmed real dual-key trap, measured on the live host: employee_id -> tbluser.id
     * is unresolved for 93 of 94 rows under sub_institute_id=7 (orphaned/synthetic seed
     * data, no FK constraint enforced) and resolves for every row under every other
     * tenant (0 of 6 remaining rows unmatched). Resolution is validated per CHUNK (one
     * batched tbluser lookup per chunk, not one query per row) rather than assumed from
     * the FK declaration. An unresolved employee_id still gets its activity sent — the
     * payroll event itself is real — with entity_id as the bare id and no fabricated name;
     * a resolved one additionally carries tbluser.employee_no as a reference attribute.
     *
     * `month` is stored as a 3-letter abbreviation (e.g. "Aug"), matching the
     * Carbon::createFromFormat('M Y', ...) convention PayrollController already uses
     * elsewhere in this codebase; a row with a month/year that doesn't parse gets a null
     * occurred_at rather than aborting.
     */
    private function ingestPayroll(EbEnrichmentIngestClient $client, bool $dryRun): int
    {
        $tenant = $this->option('tenant');
        $batchSize = max(1, (int) $this->option('batch'));
        $limit = max(0, (int) $this->option('limit'));

        $query = DB::table('employee_monthly_salary_data')->whereNull('deleted_at');
        if ($tenant !== null && $tenant !== '') {
            $query->where('sub_institute_id', (int) $tenant);
        }

        $processed = 0;
        $succeeded = 0;
        $failed = 0;
        $stop = false;

        $query->orderBy('id')->chunkById($batchSize, function (Collection $rows) use (
            $client, $dryRun, $limit, &$processed, &$succeeded, &$failed, &$stop
        ) {
            $employeeIds = $rows->pluck('employee_id')->filter()->unique()->values();
            $employeeNumbers = DB::table('tbluser')
                ->whereIn('id', $employeeIds)
                ->pluck('employee_no', 'id');

            foreach ($rows as $row) {
                if ($limit > 0 && $processed >= $limit) {
                    $stop = true;

                    return false;
                }

                $processed++;
                $tenantId = (string) $row->sub_institute_id;
                $employeeResolved = $row->employee_id !== null && $employeeNumbers->has($row->employee_id);
                $activity = $this->mapPayrollActivity($row, $employeeResolved ? $employeeNumbers->get($row->employee_id) : null);
                $dedupKey = "employee_monthly_salary_data:{$row->id}";

                if ($dryRun) {
                    $this->line((string) json_encode([
                        'tenant_id' => $tenantId,
                        'dedup_key' => $dedupKey,
                        'activity' => $activity,
                        'employee_resolved' => $employeeResolved,
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                    continue;
                }

                $result = $client->ingestActivity($tenantId, $dedupKey, $activity);

                if ($result['ok']) {
                    $succeeded++;
                } else {
                    $failed++;
                    Log::warning('kg.ingest_hr_activity.payroll_row_failed', [
                        'employee_monthly_salary_data_id' => $row->id,
                        'sub_institute_id' => $row->sub_institute_id,
                        'employee_resolved' => $employeeResolved,
                        'result' => $result,
                    ]);
                    $this->warn("Row {$row->id}: " . ($result['error'] ?? ('http_' . $result['status'])));
                }
            }

            return ! $stop;
        }, 'id');

        $this->info(($dryRun ? 'Dry run: ' : '') . "processed={$processed} succeeded={$succeeded} failed={$failed}");

        return self::SUCCESS;
    }

    private function mapPayrollActivity(object $row, ?string $employeeNo): array
    {
        $occurredAt = null;
        if (! empty($row->month) && ! empty($row->year)) {
            try {
                $occurredAt = Carbon::createFromFormat('M Y', $row->month . ' ' . $row->year)
                    ->startOfMonth()
                    ->toIso8601String();
            } catch (Throwable) {
                $occurredAt = null;
            }
        }

        $attributes = [
            'total_payment' => $row->total_payment,
            'total_deduction' => $row->total_deduction,
            'salary_amount' => $row->salary_amount,
            'total_day' => $row->total_day,
            'month' => $row->month,
            'year' => $row->year,
        ];

        if ($employeeNo !== null && $employeeNo !== '') {
            $attributes['employee_no'] = $employeeNo;
        }

        return [
            'activity_id' => (string) $row->id,
            'event' => 'payroll_run',
            'occurred_at' => $occurredAt,
            'events' => [
                [
                    'entity_type' => 'Person',
                    'entity_id' => (string) $row->employee_id,
                    'attributes' => $attributes,
                ],
            ],
        ];
    }
}
