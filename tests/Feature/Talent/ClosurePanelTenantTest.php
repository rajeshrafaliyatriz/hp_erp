<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\interview_panel\talent_interviewpanelController;
use App\Models\auth\tbluserModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * AN INTERVIEW PANEL BELONGS TO ONE ORGANISATION: another organisation's id is not found, to change or to delete (closure run of 24 Dec 2026, found by the BE-2 builder).
 *
 * `talent_interviewpanelController::update()` and `destroy()` looked the panel up by its id alone (`TalentInterviewPanel::find($id)`) after working out the caller's organisation from the
 * token and never using it: a caller of one organisation could rewrite or delete the interview panel of another. The list and the store were already scoped.
 *
 * The world mirrors dev and live: `talent_interview_panel` has `deleted_at` but NO `deleted_by` (SHOW COLUMNS, 24 Dec 2026; the model does not list it as fillable, so `destroy()`'s
 * `update(['deleted_by' => ...])` is dropped and never reaches the table: writing it for real would fail on those hosts).
 *
 * The controller is called as the routes call it (a request that carries `type=API` and a real Sanctum token), in-memory sqlite, no route middleware (the gate has its own tests).
 */
class ClosurePanelTenantTest extends TestCase
{
    private const NOW = '2026-12-24 12:00:00';

    private const ORG = 6;

    private const OTHER_ORG = 7;

    private int $mine;

    private int $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));

        Schema::create('personal_access_tokens', function ($t) {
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
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_interview_panel', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('panel_name')->nullable();
            $t->string('target_positions')->nullable();
            $t->text('description')->nullable();
            $t->text('available_interviewers')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        $this->mine = $this->panel(self::ORG, 'Our panel');
        $this->theirs = $this->panel(self::OTHER_ORG, 'Their panel');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function person(string $name, int $tenant): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name) . $tenant, 'first_name' => $name, 'last_name' => 'Staff', 'email' => strtolower($name) . '@staff.invalid', 'sub_institute_id' => $tenant, 'status' => 1,
        ]);
    }

    private function panel(int $tenant, string $name): int
    {
        return (int) DB::table('talent_interview_panel')->insertGetId([
            'sub_institute_id' => $tenant, 'panel_name' => $name, 'target_positions' => 'Developer', 'description' => 'ORIGINAL-NOTE', 'available_interviewers' => '[7,8]',
            'status' => 'available', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** A request as the front end sends it: the token in the body and as a bearer. */
    private function request(int $userId, string $method, array $body = []): Request
    {
        $token = tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
        $request = Request::create('/api/interview-panel', $method, $body + ['type' => 'API', 'token' => $token]);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . $token);

        return $request;
    }

    private function row(int $id): object
    {
        return DB::table('talent_interview_panel')->where('id', $id)->first();
    }

    public function test_a_panel_of_another_organisation_is_not_found_to_change(): void
    {
        $caller = $this->person('Hema', self::ORG);
        $before = (array) $this->row($this->theirs);

        $response = app(talent_interviewpanelController::class)->update(
            $this->request($caller, 'PUT', ['panel_name' => 'TAKEN OVER', 'description' => 'OVERWRITTEN', 'status' => 'inactive']),
            $this->theirs
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame($before, (array) $this->row($this->theirs), 'the other organisation\'s panel is exactly as it was');
    }

    public function test_a_panel_of_another_organisation_is_not_found_to_delete(): void
    {
        $caller = $this->person('Hema', self::ORG);

        $response = app(talent_interviewpanelController::class)->destroy($this->request($caller, 'DELETE'), $this->theirs);

        $this->assertSame(404, $response->getStatusCode());
        $row = $this->row($this->theirs);
        $this->assertNull($row->deleted_at, 'the other organisation\'s panel is still there');
    }

    public function test_the_callers_own_panel_is_changed_and_deleted_as_before(): void
    {
        $caller = $this->person('Hema', self::ORG);

        $updated = app(talent_interviewpanelController::class)->update(
            $this->request($caller, 'PUT', ['panel_name' => 'Renamed panel', 'description' => 'NEW-NOTE', 'status' => 'inactive']),
            $this->mine
        );
        $this->assertSame(200, $updated->getStatusCode());
        $this->assertSame('Renamed panel', $this->row($this->mine)->panel_name);
        $this->assertSame('NEW-NOTE', $this->row($this->mine)->description);

        $deleted = app(talent_interviewpanelController::class)->destroy($this->request($caller, 'DELETE'), $this->mine);
        $this->assertSame(200, $deleted->getStatusCode());
        $this->assertNotNull($this->row($this->mine)->deleted_at, 'soft deleted');
    }

    public function test_a_panel_that_is_already_deleted_is_not_found(): void
    {
        $caller = $this->person('Hema', self::ORG);
        DB::table('talent_interview_panel')->where('id', $this->mine)->update(['deleted_at' => self::NOW]);

        $this->assertSame(404, app(talent_interviewpanelController::class)->update($this->request($caller, 'PUT', ['panel_name' => 'x']), $this->mine)->getStatusCode());
        $this->assertSame(404, app(talent_interviewpanelController::class)->destroy($this->request($caller, 'DELETE'), $this->mine)->getStatusCode());
    }
}
