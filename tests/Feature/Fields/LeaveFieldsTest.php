<?php

namespace Tests\Feature\Fields;

use App\Domain\Fields\Actor;
use App\Http\Controllers\Api\Leave\LeaveRequestApiController;
use App\Services\Fields\ActorFactory;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldRefusal;
use App\Services\Fields\PolicyFactory;
use App\Services\Fields\ValueStore;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Custom fields on a LEAVE request: who may see and change them is what the leave module already decides (`LeavePolicy`, over the leave role matrix), and the applicant fills the fields when
 * they apply, with no right to approve anything.
 *
 * Pinned: an applicant sees their own request and nobody else's, and may not change the answers of a request by being its applicant; an approver whose scope covers the applicant may see and
 * change them; the save that follows a create (the guard's `persistForRecord(..., created: true)`) lets the applicant fill the fields of the request they just made, once, and never lets a
 * create route be used to write into a request that already has answers; and the registry points at the route that really makes a request.
 */
class LeaveFieldsTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
        DB::connection()->getPdo()->sqliteCreateFunction(
            'CONCAT_WS',
            fn ($separator, ...$parts) => implode((string) $separator, array_filter($parts, fn ($part) => $part !== null && $part !== '')),
            -1
        );

        Schema::create('hrms_emp_leaves', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->string('day_type')->nullable();
            $t->string('slot')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('comment', 255)->nullable();
            $t->string('hod_comment', 50)->nullable();
            $t->date('hod_comment_date')->nullable();
            $t->string('hr_remarks', 100)->nullable();
            $t->date('hr_remark_date')->nullable();
            $t->string('approved_by')->nullable();
            $t->string('status')->nullable();
            $t->decimal('chargeable_days', 6, 2)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::table('tbluser', function ($t) {
            $t->unsignedBigInteger('department_id')->nullable();
            $t->date('probation_period_to')->nullable();
        });
        Schema::create('hrms_leave_types', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->string('leave_type', 30)->nullable();
            $t->integer('sort_order')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_leave_allocation', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->integer('year')->nullable();
            $t->decimal('value', 6, 2)->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_weekdays', function ($t) {
            $t->bigIncrements('id');
            $t->string('day', 50)->nullable();
            $t->string('day_type', 50)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name')->nullable();
            $t->string('department')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_leave_workflow_settings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->boolean('reporting_manager_enabled')->default(true);
            $t->boolean('department_head_enabled')->default(true);
            $t->boolean('hr_enabled')->default(false);
            $t->boolean('multi_level_enabled')->default(false);
            $t->unsignedTinyInteger('multi_level_count')->default(2);
            $t->boolean('escalation_enabled')->default(true);
            $t->unsignedInteger('escalation_time')->default(24);
            $t->string('escalation_unit')->default('hours');
            $t->string('escalate_to')->default('hr');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_leave_approval_steps', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('leave_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedTinyInteger('step_order');
            $t->string('approver_role', 40);
            $t->string('approver_user_id')->nullable();
            $t->string('approver_user_name')->nullable();
            $t->string('step_name')->nullable();
            $t->unsignedSmallInteger('sla_hours')->nullable();
            $t->string('on_breach')->nullable();
            $t->boolean('require_comment')->default(false);
            $t->string('source')->default('settings');
            $t->unsignedBigInteger('workflow_id')->nullable();
            $t->string('status')->default('waiting');
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->string('approver_name')->nullable();
            $t->string('comment')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('pending_since')->nullable();
            $t->timestamp('escalated_at')->nullable();
            $t->string('escalated_to')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        DB::table('hrms_leave_types')->insert([
            'id'              => 1,
            'leave_type_id'   => 'LTY001',
            'leave_type'      => 'Casual Leave',
            'sort_order'      => 1,
            'status'          => 1,
            'sub_institute_id'=> self::A,
        ]);
        Schema::create('hrms_leave_role_permissions', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('role_name');
            $t->string('scope')->default('Self');
            foreach (['approve_leave', 'view_reports', 'configure_settings', 'bulk_operations', 'escalation_rights', 'user_management'] as $permission) {
                $t->boolean($permission)->default(false);
            }
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('hrms_leave_role_permissions')->insert([
            ['sub_institute_id' => self::A, 'role_name' => 'Employee', 'scope' => 'Self', 'approve_leave' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['sub_institute_id' => self::A, 'role_name' => 'HR Manager', 'scope' => 'Organization', 'approve_leave' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    private function actor(array $person): Actor
    {
        return app(ActorFactory::class)->forUser(DB::table('tbluser')->where('id', $person['id'])->first());
    }

    private function request(int $applicant): int
    {
        return (int) DB::table('hrms_emp_leaves')->insertGetId(['sub_institute_id' => self::A, 'user_id' => $applicant]);
    }

    public function test_an_applicant_sees_their_own_request_only_and_an_approver_who_covers_them_sees_and_changes_it(): void
    {
        $policy = app(PolicyFactory::class)->for(app(EntityRegistry::class)->find('hrms_emp_leaves'));
        $applicant = $this->person('employee', [], self::A);
        $colleague = $this->person('employee', [], self::A);
        $approver = $this->person('hr_manager', [], self::A);
        $mine = $this->request($applicant['id']);
        $theirs = $this->request($colleague['id']);

        $this->assertTrue($policy->canView($this->actor($applicant), self::A, $mine), 'my own request');
        $this->assertFalse($policy->canView($this->actor($applicant), self::A, $theirs), 'a colleague\'s request');
        $this->assertFalse($policy->canEdit($this->actor($applicant), self::A, $mine), 'being the applicant is not the right to approve');
        $this->assertTrue($policy->canView($this->actor($approver), self::A, $theirs));
        $this->assertTrue($policy->canEdit($this->actor($approver), self::A, $theirs));
        $this->assertFalse($policy->canView($this->actor($approver), self::B, $theirs), 'another organisation\'s request is never in reach');
        $this->assertFalse($policy->canView($this->actor($approver), self::A, 0), 'record 0 is not a request: nobody may see "the leave requests in general" through this rule');
    }

    public function test_the_applicant_fills_the_fields_of_the_request_they_just_made_once_and_not_a_request_that_already_has_answers(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $reason = $this->makeField($admin, ['entity' => 'hrms_emp_leaves', 'label' => 'Contact during leave', 'type' => 'phone']);
        $applicant = $this->person('employee', [], self::A);
        $store = app(ValueStore::class);
        $entity = app(EntityRegistry::class)->find('hrms_emp_leaves');
        $request = $this->request($applicant['id']);

        $this->assertSame(1, $store->persistForRecord($entity, $this->actor($applicant), $request, [$reason => '+91 98200 12345'], true));
        $this->assertSame('+91 98200 12345', DB::table('g2g_custom_field_values')->where(['record_table' => 'hrms_emp_leaves', 'record_id' => $request])->value('value'));

        // The same call again names a request that now has an answer: it is no longer "just made", so the right to edit is asked, and an applicant has none.
        $this->expectException(FieldRefusal::class);
        $store->persistForRecord($entity, $this->actor($applicant), $request, [$reason => '+91 99999 00000'], true);
    }

    public function test_a_create_route_cannot_be_used_to_write_into_somebody_elses_request_or_another_organisations(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $reason = $this->makeField($admin, ['entity' => 'hrms_emp_leaves', 'label' => 'Contact during leave', 'type' => 'phone']);
        $applicant = $this->person('employee', [], self::A);
        $outsider = $this->person('employee', [], self::B);
        $store = app(ValueStore::class);
        $entity = app(EntityRegistry::class)->find('hrms_emp_leaves');
        $request = $this->request($applicant['id']);

        try {
            $store->persistForRecord($entity, $this->actor($outsider), $request, [$reason => 'x'], true);
            $this->fail('Another organisation\'s person wrote into a request.');
        } catch (FieldRefusal $refusal) {
            $this->assertSame(404, $refusal->status, 'it is no such request for them');
        }

        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }

    public function test_the_real_leave_controller_rejects_a_missing_required_field_and_saves_a_valid_answer(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, [
            'entity'   => 'hrms_emp_leaves',
            'label'    => 'Reason detail',
            'type'     => 'text',
            'required' => 1,
        ]);
        $employee = $this->person('employee', [], self::A);
        $date = Carbon::now()->addDay()->format('Y-m-d');
        $payload = [
            'leave_type_id' => 1,
            'day_type'      => 'full',
            'from_date'     => $date,
            'to_date'       => $date,
            'comment'       => 'Personal work',
        ];

        $missing = $this->withHeaders($employee['h'])
            ->json('POST', '/api/leave/requests', $payload)
            ->assertStatus(422);
        $this->assertSame('This field is required.', $missing->json('errors')['custom_fields.' . $field][0]);
        $this->assertSame(0, DB::table('hrms_emp_leaves')->count());

        $response = $this->withHeaders($employee['h'])->json('POST', '/api/leave/requests', $payload + [
            'custom_fields' => [$field => 'Working from home'],
        ]);

        $response->assertStatus(201)->assertJsonPath('data.id', fn ($id) => is_int($id) && $id > 0);
        $leaveId = (int) $response->json('data.id');
        $this->assertSame(1, DB::table('hrms_emp_leaves')->where('id', $leaveId)->count());
        $this->assertSame('Working from home', DB::table('g2g_custom_field_values')->where([
            'record_table' => 'hrms_emp_leaves',
            'record_id'    => $leaveId,
            'field_id'     => $field,
        ])->value('value'));
    }

    public function test_the_registry_points_at_the_route_that_makes_a_leave_request_and_has_no_edit_route_because_there_is_none(): void
    {
        $entity = app(EntityRegistry::class)->find('hrms_emp_leaves');
        $this->assertCount(1, $entity->guard);
        $this->assertSame(['method' => 'POST', 'uri' => 'api/leave/requests', 'surface' => 'create', 'id_from' => 'data.id'], $entity->guard[0]);

        $found = null;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->uri() === 'api/leave/requests' && in_array('POST', $route->methods(), true)) {
                $found = $route;
            }
            $this->assertFalse($route->uri() === 'api/leave/requests/{id}' && in_array('PUT', $route->methods(), true), 'a request is not edited after it is made: if that changes, the registry needs an edit entry');
        }

        $this->assertNotNull($found);
        $this->assertSame(LeaveRequestApiController::class . '@store', $found->getActionName());
    }
}
