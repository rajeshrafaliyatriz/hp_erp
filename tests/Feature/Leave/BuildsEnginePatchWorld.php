<?php

namespace Tests\Feature\Leave;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\Api\Leave\LeaveRequestApiController;
use App\Models\auth\tbluserModel;
use App\Services\Leave\LeaveAnalyticsService;
use App\Services\Leave\LeaveApprovalWorkflow;
use App\Services\Leave\LeaveDayCounter;
use App\Services\Leave\LeaveNotifier;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use ReflectionMethod;
use Tests\Support\CreatesEventStore;
use Tests\Unit\MasterSetup\BuildsLeaveEngineWorld;

/**
 * The world the Track 1c tests run in (Master Setup, 21 Dec 2026): `BuildsLeaveEngineWorld`'s tables (organisation 10 = T with the engine, organisation 11 = T2 without), widened with the
 * columns the REAL leave controllers write and read, the weekly-off and holiday tables, departments and the token table, so the real controllers can be called on the in-memory database.
 *
 * Time is fixed with `atToday()` to 2027-06-10 (a Thursday), the day the hand-worked numbers are written for. `engineOn()` writes the two settings directly (`ms.leave.engine`, `ms.leave.engine_from`),
 * which is exactly what `LeaveEngineSwitch::turnOn` leaves behind, WITHOUT an opening balance: a person starts from the day before the first rule with nothing, so every number is the policy's alone.
 */
trait BuildsEnginePatchWorld
{
    use BuildsLeaveEngineWorld;
    use CreatesEventStore;

    protected function buildPatchWorld(): void
    {
        $this->buildLeaveEngineWorld();

        Schema::table('tbluser', function (Blueprint $t) {
            $t->string('user_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
        });
        Schema::create('hrms_job_titles', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('title')->nullable();
        });
        Schema::table('hrms_emp_leaves', function (Blueprint $t) {
            $t->string('slot', 191)->nullable();
            $t->string('comment', 255)->nullable();
            $t->string('hod_comment', 50)->nullable();
            $t->date('hod_comment_date')->nullable();
            $t->string('hr_remarks', 100)->nullable();
            $t->date('hr_remark_date')->nullable();
            $t->string('approved_by', 191)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::table('hrms_leave_types', function (Blueprint $t) {
            $t->boolean('carry_forward')->default(false);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('hrms_attendances', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->date('day')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('department')->nullable();
            $t->integer('status')->default(1);
            $t->softDeletes();
        });
        Schema::create('hrms_weekdays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('day')->nullable();
            $t->string('day_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('department')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode((string) $separator, array_filter($parts, fn ($part) => $part !== null)), -1);
        $pdo->sqliteCreateFunction('DATEDIFF', fn ($to, $from) => (int) round((strtotime((string) $to) - strtotime((string) $from)) / 86400), 2);
        $pdo->sqliteCreateFunction('FIND_IN_SET', function ($needle, $haystack) {
            if ($needle === null || $haystack === null) {
                return null;
            }
            $position = array_search((string) $needle, explode(',', (string) $haystack), true);

            return $position === false ? 0 : $position + 1;
        }, 2);
    }

    /** The Audit Log's event store, for the controllers that audit their own writes (the leave type screen). */
    protected function buildAuditTables(): void
    {
        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        config(['audit.seal.hmac_key' => 'test-key', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDownPatchWorld(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        $this->tearDownLeaveEngineWorld();
    }

    /** The real clock stands still at 10 June 2027, 09:00 in the organisation's timezone (Kolkata) and `isOn` is asked afresh. */
    protected function atToday(string $date = self::TODAY): void
    {
        $now = Carbon::parse($date . ' 09:00:00', 'Asia/Kolkata');
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
        LeaveEngineSwitch::flush();
    }

    /** What `LeaveEngineSwitch::turnOn` leaves behind, without the opening balance. */
    protected function engineOn(int $org = self::T, string $from = '2027-04-01'): void
    {
        foreach (['ms.leave.engine' => 'on', 'ms.leave.engine_from' => $from] as $key => $value) {
            DB::table('tenant_setting')->updateOrInsert(['sub_institute_id' => $org, 'setting_key' => $key], ['setting_value' => $value]);
        }
        LeaveEngineSwitch::flush();
    }

    protected function engineOff(int $org = self::T): void
    {
        DB::table('tenant_setting')->updateOrInsert(['sub_institute_id' => $org, 'setting_key' => 'ms.leave.engine'], ['setting_value' => 'off']);
        LeaveEngineSwitch::flush();
    }

    protected function tokenOf(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    // ── the real controllers, called directly with real tokens (the chain of approvers and the notices are stand-ins) ──────────────

    /** The real `LeaveRequestApiController`, except that every caller may approve and sees everybody (the leave-rights matrix is not what these tests are about). */
    protected function requestsController(?Mockery\MockInterface &$workflow = null): LeaveRequestApiController
    {
        $workflow = Mockery::mock(LeaveApprovalWorkflow::class);
        foreach ([['stepsFor', []], ['openFor', []], ['reopenFor', 0], ['currentStep', null], ['closeOpenSteps', 0], ['timelineFor', []]] as [$method, $answer]) {
            $workflow->shouldReceive($method)->andReturn($answer);
        }
        $notifier = Mockery::mock(LeaveNotifier::class);
        $notifier->shouldReceive('submitted')->andReturnNull();
        $notifier->shouldReceive('decided')->andReturnNull();

        return new class(new LeaveAnalyticsService(), new LeaveDayCounter(), $workflow, $notifier) extends LeaveRequestApiController {
            protected function denyUnlessLeaveCan(array $context, string $permission, string $message)
            {
                return null;
            }

            protected function leaveSubjectInScope(array $context, int $subjectId): bool
            {
                return true;
            }
        };
    }

    /**
     * POST /api/leave/requests as `$user`: the answer's status code and body. Defaults: 3 days of leave type 1 from Monday 14 June 2027, the 2027 leave year.
     *
     * @param  array<string, mixed>  $over
     * @return array{0: int, 1: array<string, mixed>}
     */
    protected function apply(int $user, array $over = []): array
    {
        $input = $over + ['token' => $this->tokenOf($user), 'syear' => 2027, 'leave_type_id' => 1, 'day_type' => 'full', 'from_date' => '2027-06-14', 'to_date' => '2027-06-16', 'comment' => 'Trip'];
        $response = $this->requestsController()->store(Request::create('/api/leave/requests', 'POST', $input));

        return [$response->getStatusCode(), $response->getData(true)];
    }

    /** POST /api/leave/requests/{id}/decision as `$approver`. @return array{0: int, 1: array<string, mixed>} */
    protected function decide(int $approver, int $leaveId, string $status, ?Mockery\MockInterface &$workflow = null): array
    {
        $response = $this->requestsController($workflow)->decision(Request::create('/api/leave/requests/' . $leaveId . '/decision', 'POST', ['token' => $this->tokenOf($approver), 'syear' => 2027, 'status' => $status]), $leaveId);

        return [$response->getStatusCode(), $response->getData(true)];
    }

    /**
     * The write path every decision ends in (`applyDecision`, private), called directly: the way two approvers who press the button together both arrive at it.
     *
     * @param  list<int>  $ids
     */
    protected function applyDecision(array $ids, string $status, int $approver, int $org = self::T): int
    {
        $method = new ReflectionMethod(LeaveRequestApiController::class, 'applyDecision');
        $method->setAccessible(true);

        return $method->invoke($this->requestsController(), $ids, $status, [], [], ['sub_institute_id' => $org, 'user_id' => $approver, 'year' => 2027]);
    }

    /** The statements a callback runs, with the transaction level each ran at. @return list<array{sql: string, level: int}> */
    protected function statementsOf(callable $do): array
    {
        $log = [];
        DB::listen(function ($query) use (&$log) {
            $log[] = ['sql' => $query->sql, 'level' => DB::transactionLevel()];
        });
        $do();

        return $log;
    }

    /** One row of `hrms_emp_leaves` as the tests compare it: only the columns that mean something. @return array<string, mixed> */
    protected function leaveRow(int $id): array
    {
        $row = (array) DB::table('hrms_emp_leaves')->where('id', $id)->first();

        return array_intersect_key($row, array_flip(['id', 'user_id', 'leave_type_id', 'department_id', 'from_date', 'to_date', 'chargeable_days', 'status', 'comment', 'day_type', 'approved_by']));
    }

    /** @return list<array<string, mixed>> the stamp rows, oldest first */
    protected function stamps(int $org = self::T): array
    {
        return array_map(fn ($r) => (array) $r, DB::table('g2g_ms_leave_stamp')->where('sub_institute_id', $org)->orderBy('id')->get(['leave_id', 'policy_version_id', 'paid_hundredths', 'lop_hundredths'])->all());
    }
}
