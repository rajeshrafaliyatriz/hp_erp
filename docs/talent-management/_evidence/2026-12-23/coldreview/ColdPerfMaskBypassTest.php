<?php

namespace ColdReview;

use App\Http\Controllers\Api\Performance\PerformanceActivityController;
use App\Http\Controllers\Api\Performance\PerformanceOverviewController;
use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * COLD REVIEW scratch test: does the "own unfinished review is masked" rule (presentRowFor) hold on every path an ordinary Employee has?
 */
class ColdPerfMaskBypassTest extends TestCase
{
    private const ORG = 6;

    private int $asha;
    private int $ravi;
    private int $hr;
    private int $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        (require base_path('database/migrations/2026_07_30_100000_create_performance_module_tables.php'))->up();
        (require base_path('database/migrations/2026_08_11_000600_add_competency_to_performance_goals.php'))->up();

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->date('joined_date')->nullable();
            $t->string('image')->nullable();
            $t->string('mobile')->nullable();
            $t->string('city')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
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

        RoleKey::flushCache();
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 17, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 20, 'name' => 'HR Manager', 'role_key' => 'hr_manager'],
            ['id' => 21, 'name' => 'Reporting Manager', 'role_key' => 'reporting_manager'],
        ]);
        DB::table('hrms_departments')->insert(['id' => 11, 'department' => 'Development', 'sub_institute_id' => self::ORG]);

        $this->asha = $this->person('Asha', 17);
        $this->ravi = $this->person('Ravi', 17);
        $this->hr = $this->person('Hema', 20);
        $this->manager = $this->person('Meera', 21);
    }

    protected function tearDown(): void
    {
        RoleKey::flushCache();
        parent::tearDown();
    }

    private function person(string $name, int $profile): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name), 'first_name' => $name, 'last_name' => 'Test', 'employee_no' => 'E-' . $name, 'department_id' => 11,
            'sub_institute_id' => self::ORG, 'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    private function asUser(string $controller, string $method, int $userId, string $verb = 'GET', array $params = [], mixed ...$args): array
    {
        $request = Request::create('/api/x', $verb, $params);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('t')->plainTextToken);

        $response = app($controller)->{$method}($request, ...$args);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    private function review(int $userId, string $stage, ?int $managerId = null): int
    {
        $cycle = DB::table('s_performance_cycles')->insertGetId(['sub_institute_id' => self::ORG, 'name' => 'FY26', 'code' => 'FY26-' . $userId . $stage, 'status' => 'active', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00']);

        return (int) DB::table('s_performance_reviews')->insertGetId([
            'sub_institute_id' => self::ORG, 'cycle_id' => $cycle, 'user_id' => $userId, 'manager_id' => $managerId ?? $this->manager, 'stage' => $stage, 'status' => 'in_progress',
            'self_rating' => 3.0, 'manager_rating' => 4.0, 'calibrated_rating' => 4.2, 'overall_rating' => 4.1, 'overall_rating_label' => 'Exceeds', 'potential_rating' => 4.5,
            'potential_rating_label' => 'High', 'manager_comments' => 'Strong year, being considered for promotion', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    /** show() answers the subject with the masked row, but review_history carries the raw overall rating of the same unfinished review. */
    public function test_show_review_history_leaks_the_masked_overall_rating(): void
    {
        $id = $this->review($this->asha, 'calibration');

        [$status, $body] = $this->asUser(PerformanceReviewController::class, 'show', $this->asha, 'GET', [], $id);
        $this->assertSame(200, $status);
        $this->assertNull($body['data']['overall_rating'], 'the row itself is masked (the claim)');
        $current = collect($body['data']['review_history'])->firstWhere('is_current', true);
        fwrite(STDERR, "\nREVIEW_HISTORY current = " . json_encode($current) . "\n");
        $this->assertNull($current['overall_rating'], 'LEAK: review_history carries the overall rating that was masked above');
    }

    /** The audit trail / feed of the employee's own review carries old/new manager and overall ratings. */
    public function test_activity_feed_leaks_the_masked_ratings_through_changes(): void
    {
        $id = $this->review($this->asha, 'calibration');
        // the row's manager writes ratings through the real endpoint (this is what produces the audit entry)
        [$st, ] = $this->asUser(PerformanceReviewController::class, 'update', $this->manager, 'PUT', ['manager_rating' => 2.0, 'overall_rating' => 2.5, 'manager_comments' => 'Needs a PIP'], $id);
        $this->assertSame(200, $st);

        [$status, $body] = $this->asUser(PerformanceActivityController::class, 'index', $this->asha, 'GET', ['review_id' => $id, 'tab' => 'audit']);
        $this->assertSame(200, $status);
        fwrite(STDERR, "\nACTIVITY as Asha = " . json_encode($body['data']) . "\n");
        $this->assertSame([], $body['data'], 'LEAK: an unfinished review of Asha is readable through the audit trail');
    }

    /** rating_min / rating_max filter on the raw overall_rating column, so the masked value can be read back by bisecting. */
    public function test_rating_filter_is_an_oracle_for_the_masked_overall_rating(): void
    {
        $this->review($this->asha, 'calibration'); // overall_rating 4.1

        [, $hit] = $this->asUser(PerformanceReviewController::class, 'index', $this->asha, 'GET', ['rating_min' => 4.05, 'rating_max' => 4.15]);
        [, $miss] = $this->asUser(PerformanceReviewController::class, 'index', $this->asha, 'GET', ['rating_min' => 4.2, 'rating_max' => 5]);
        fwrite(STDERR, "\nORACLE hit=" . count($hit['data']) . " miss=" . count($miss['data']) . "\n");
        $this->assertSame(count($hit['data']), count($miss['data']), 'LEAK: the filter answers differently depending on the hidden rating');
    }

    /** notes: no ownership check on the read. */
    public function test_notes_of_a_colleagues_review_are_readable_by_any_employee(): void
    {
        $ravisReview = $this->review($this->ravi, 'manager_review');
        DB::table('s_performance_notes')->insert([
            'sub_institute_id' => self::ORG, 'review_id' => $ravisReview, 'user_id' => $this->ravi, 'note_type' => 'note', 'visibility' => 'hr',
            'body' => 'HR only: performance improvement plan being considered', 'author_id' => $this->hr, 'author_name' => 'Hema', 'created_by' => $this->hr,
            'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
        ]);

        [$status, $body] = $this->asUser(PerformanceActivityController::class, 'notes', $this->asha, 'GET', [], $ravisReview);
        fwrite(STDERR, "\nNOTES as Asha about Ravi = status $status " . json_encode($body['data'] ?? $body) . "\n");
        $this->assertSame(403, $status, 'LEAK: Asha read an HR-only note about Ravi');
    }

    public function test_attachments_of_a_colleagues_review_are_listed_to_any_employee(): void
    {
        $ravisReview = $this->review($this->ravi, 'manager_review');
        DB::table('s_performance_attachments')->insert([
            'sub_institute_id' => self::ORG, 'review_id' => $ravisReview, 'user_id' => $this->ravi, 'title' => 'Appraisal letter', 'file_name' => 'ravi-appraisal.pdf',
            'file_path' => 'performance_attachments/6/perf_x.pdf', 'document_type' => 'appraisal_letter', 'uploaded_by' => $this->hr, 'created_by' => $this->hr,
            'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
        ]);

        [$status, $body] = $this->asUser(PerformanceActivityController::class, 'attachments', $this->asha, 'GET', [], $ravisReview);
        fwrite(STDERR, "\nATTACHMENTS as Asha about Ravi = status $status " . json_encode($body['data'] ?? $body) . "\n");
        $this->assertSame(403, $status, 'LEAK: Asha lists Ravi\'s appraisal letter and its public url');
    }

    public function test_team_comparison_is_a_one_person_average_for_a_small_department(): void
    {
        // Ravi is the only rated person of department 11 besides Asha's unfinished one; make Ravi's the only rated review
        DB::table('hrms_departments')->insert(['id' => 12, 'department' => 'Legal', 'sub_institute_id' => self::ORG]);
        DB::table('tbluser')->where('id', $this->ravi)->update(['department_id' => 12]);
        $r = $this->review($this->ravi, 'completed');
        DB::table('s_performance_reviews')->where('id', $r)->update(['department_id' => 12, 'overall_rating' => 1.2]);

        [$status, $body] = $this->asUser(PerformanceOverviewController::class, 'teamComparison', $this->asha, 'GET', ['department_id' => 12]);
        fwrite(STDERR, "\nTEAMCOMP as Asha dept 12 = " . json_encode(['avg' => $body['data']['average_rating'], 'low' => $body['data']['low_performers'], 'rated' => $body['data']['rated_count']]) . "\n");
        $this->assertNull($body['data']['average_rating'], 'LEAK: a one-person department average is that person\'s rating');
    }

    /** the subject reading HR-only and manager-only notes about THEIR OWN review */
    public function test_the_subject_reads_the_hr_only_note_about_their_own_review(): void
    {
        $own = $this->review($this->asha, 'calibration');
        foreach (['hr' => 'HR only: calibrate down', 'manager' => 'Manager only: promotion is unlikely'] as $visibility => $body) {
            DB::table('s_performance_notes')->insert([
                'sub_institute_id' => self::ORG, 'review_id' => $own, 'user_id' => $this->asha, 'note_type' => 'note', 'visibility' => $visibility,
                'body' => $body, 'author_id' => $this->hr, 'author_name' => 'Hema', 'created_by' => $this->hr,
                'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
            ]);
        }

        [$status, $body] = $this->asUser(PerformanceActivityController::class, 'notes', $this->asha, 'GET', [], $own);
        $visibilities = array_column($body['data'], 'visibility');
        fwrite(STDERR, "
OWN NOTES as Asha visibilities=" . json_encode($visibilities) . "
");
        $this->assertSame([], array_values(array_diff($visibilities, ['all'])), 'LEAK: the subject reads notes written so that the subject cannot');
    }
}
