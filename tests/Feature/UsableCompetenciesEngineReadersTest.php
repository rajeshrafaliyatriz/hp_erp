<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CapabilityProgressController;
use App\Http\Controllers\Api\Competency\CareerPathController;
use App\Http\Controllers\Api\Competency\CompetencyProfileController;
use App\Http\Controllers\Api\Competency\NineBoxController;
use App\Http\Controllers\Api\Competency\RoleFitController;
use App\Services\Competency\EnginePreview;
use App\Services\Competency\ProficiencyService;
use App\Services\Competency\RatingWriter;
use App\Services\Dashboard\MeDashboardService;
use App\Services\DeepSeekService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\TestCase;

/**
 * FO11: an archived competency (and, with the approval gate ON, a competency that is not approved) leaves every reader of the engine - and comes back when it is restored.
 *
 * The world is person 101 on role 900 with the eight requirements of BuildsFoEngineEverywhereWorld (C1 .. C8, hand-worked numbers there). C4, "Self shortfall" (needs 3, rated 2 by
 * herself: a gap), is the competency that gets archived, so every number that moves is a number worked out by hand below:
 *
 *   gap report ........ 8 requirements -> 7; the C4 row is gone; the other seven rows are the rows they were
 *   employeesBelow .... C4 no longer lists the person as below it
 *   radar ............. axes 8 -> 7, below target 2 -> 1 (C6 only)
 *   capability progress 8 rows -> 7
 *   role fit .......... required 8 -> 7, measured 5 -> 4, fit (1 + 1 + 2/3 + 1) / 4 = 0.9167 (was 0.8667)
 *   9-box axis ........ levels 4 3 4 2 4 2 4 -> 4 3 4 4 2 4: 21 / 6 = 3.5 (was 23 / 7 = 3.29), competencies required 7
 *   profile ........... rated competencies 7 -> 6
 *   career counts ..... requirement rows of the role 8 -> 7
 *   engine preview .... requirement rows 8 -> 7, definitions 8 -> 7
 *
 * A person's RATINGS are never touched: the rating rows are counted before and after. This file runs the REAL readers on in-memory tables; the readers that need a larger world
 * (Dashboard block, My Capability, the rating screen, role needs) are in UsableCompetenciesScreensTest.
 */
class UsableCompetenciesEngineReadersTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    private const ARCHIVED = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    public function tenantId(): int
    {
        return self::TENANT;
    }

    public function callerId(): int
    {
        return self::PERSON_A;
    }

    /** Give the library the review state every real database has. Every competency starts as "never submitted" (NULL), the state of almost all of them. */
    private function withReviewState(): void
    {
        Schema::table('competency', function ($t) {
            $t->string('approve_status', 20)->nullable();
        });
    }

    private function review(int $competencyId, ?string $state): void
    {
        DB::table('competency')->where('id', $competencyId)->update(['approve_status' => $state]);
    }

    private function gate(bool $on, int $tenant = self::TENANT): void
    {
        DB::table('s_competency_settings')->where('sub_institute_id', $tenant)->where('scope', 'approval')->delete();
        DB::table('s_competency_settings')->insert([
            'sub_institute_id' => $tenant, 'scope' => 'approval', 'scope_id' => null, 'key' => 'gate_on', 'value' => $on ? '1' : '0',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ── the readers, called the way the existing FO1d tests call them ───────────────────────

    private function radar(): array
    {
        return (new MeDashboardService(app(ProficiencyService::class)))->capabilityGap(self::TENANT, self::PERSON_A, self::ROLE);
    }

    private function progress(): array
    {
        $test = $this;
        $writer = new class extends RatingWriter {
            public function __construct()
            {
            }

            public function historyFor(int $tenant, int $userId, ?int $competencyId = null, int $limit = 200)
            {
                return [];
            }
        };

        $controller = new class($writer, app(ProficiencyService::class), $test) extends CapabilityProgressController {
            public function __construct($writer, $proficiency, private $test)
            {
                parent::__construct($writer, $proficiency);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->index(Request::create('/competency/capability-progress', 'GET'))->getData(true)['data'];
    }

    private function roleFit(): array
    {
        if (!Schema::hasTable('tbluserprofilemaster')) {
            Schema::table('tbluser', function ($t) {
                $t->unsignedBigInteger('user_profile_id')->nullable();
            });
            Schema::create('tbluserprofilemaster', function ($t) {
                $t->unsignedBigInteger('id')->primary();
                $t->string('role_key')->nullable();
            });
            DB::table('tbluserprofilemaster')->insert(['id' => 1, 'role_key' => 'administrator']);
            DB::table('tbluser')->where('id', self::PERSON_A)->update(['user_profile_id' => 1]);
        }

        $controller = new class(app(ProficiencyService::class), new DeepSeekService(), $this) extends RoleFitController {
            public function __construct($proficiency, $ai, private $test)
            {
                parent::__construct($proficiency, $ai);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->rank(Request::create('/competency/role-fit', 'GET', ['jobrole_id' => self::ROLE]))->getData(true)['data'];
    }

    private function nineBox(): array
    {
        if (!Schema::hasTable('s_performance_reviews')) {
            Schema::create('s_performance_reviews', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->unsignedBigInteger('user_id');
                $t->decimal('manager_rating', 3, 1)->nullable();
                $t->decimal('overall_rating', 3, 1)->nullable();
                $t->decimal('potential_rating', 3, 1)->nullable();
            });
            DB::table('s_performance_reviews')->insert(['sub_institute_id' => self::TENANT, 'user_id' => self::PERSON_A, 'manager_rating' => 3.0, 'overall_rating' => 3.0, 'potential_rating' => 3.0]);
        }

        $controller = new class(app(ProficiencyService::class), $this) extends NineBoxController {
            public function __construct($proficiency, private $test)
            {
                parent::__construct($proficiency);
            }

            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->index(Request::create('/competency/nine-box', 'GET'))->getData(true)['data'];
    }

    private function profile(): array
    {
        $controller = new class(app(ProficiencyService::class), new DeepSeekService(), $this) extends CompetencyProfileController {
            public function __construct($proficiency, $ai, private $test)
            {
                parent::__construct($proficiency, $ai);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->show(Request::create('/competency/profile/101', 'GET', ['narrate' => '0']), self::PERSON_A)->getData(true)['data'];
    }

    /** @return array<int, int> role id => number of requirement rows the career explorer counts */
    private function careerCounts(): array
    {
        $controller = (new ReflectionClass(CareerPathController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($controller, 'requirementCountsFor');
        $method->setAccessible(true);

        return $method->invoke($controller, self::TENANT, [self::ROLE]);
    }

    /** Every reader's answer, reduced to what this file asserts on, in one array so "before" and "after" can be compared whole. */
    private function everything(): array
    {
        $gap = $this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE);
        $below = $this->realEngine()->below(self::TENANT, self::C);
        $radar = $this->radar();
        $roleFit = $this->roleFit();
        $nine = $this->nineBox()['employees'][0];
        $preview = app(EnginePreview::class)->forTenant(self::TENANT, 180, '2026-12-05')['facts'];

        return [
            'gap' => $gap,
            'below' => $below,
            'radar' => $radar,
            'progress' => $this->progress()['competencies'],
            'role_fit' => $roleFit,
            'nine_box' => $nine,
            'profile' => $this->profile()['competencies'],
            'career' => $this->careerCounts(),
            'preview' => ['requirement_rows' => $preview['requirement_rows'], 'requirement_definitions' => $preview['requirement_definitions']],
        ];
    }

    private function ratingRows(): int
    {
        return DB::table('competency_kasba_rating')->count();
    }

    // ── nothing archived, gate off: today's answer, byte for byte ───────────────────────────

    public function test_with_nothing_archived_and_the_gate_off_every_reader_answers_what_it_answered_without_the_rule(): void
    {
        $this->allOffExplicitly();
        $before = $this->everything();    // this world has no review-state column at all: the rule cannot be read, so it hides nothing

        $this->withReviewState();         // ... and now it has one, every competency never submitted
        $this->gate(false);
        $after = $this->everything();

        $this->assertSame(json_encode($before), json_encode($after), 'identical, key for key and value for value');
        $this->assertSame(8, $after['gap']['coverage']['competencies_required']);
        $this->assertSame(8, $after['radar']['axes_total']);
    }

    public function test_the_gap_report_is_the_frozen_old_answer_when_nothing_is_archived(): void
    {
        $this->allOffExplicitly();
        $this->withReviewState();

        $this->assertSame(
            json_encode($this->todaysEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE)),
            json_encode($this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE))
        );
        $this->assertSame(
            json_encode($this->todaysEngine()->below(self::TENANT, self::C)),
            json_encode($this->realEngine()->below(self::TENANT, self::C))
        );
    }

    // ── one archived competency: out of every reader, back on restore ───────────────────────

    public function test_an_archived_competency_leaves_every_reader_and_ratings_are_kept(): void
    {
        $this->allOffExplicitly();
        $this->withReviewState();
        $before = $this->everything();
        $ratings = $this->ratingRows();

        $this->review(self::ARCHIVED, 'Cancelled');
        $a = $this->everything();

        // gap report: 7 requirements, the C4 row gone, the rest untouched
        $this->assertSame(7, $a['gap']['coverage']['competencies_required']);
        $names = array_column($a['gap']['competencies'], 'competency_name');
        $this->assertNotContains('C4 Self shortfall', $names);
        $keep = fn (array $rows) => array_values(array_filter($rows, fn ($r) => $r['competency_id'] !== self::ARCHIVED));
        $this->assertSame(json_encode($keep($before['gap']['competencies'])), json_encode($a['gap']['competencies']));

        // who is below: the person is no longer listed against C4
        $belowIds = array_column($a['below']['below'], 'competency_id');
        $this->assertContains(self::ARCHIVED, array_column($before['below']['below'], 'competency_id'));
        $this->assertNotContains(self::ARCHIVED, $belowIds);

        // radar
        $this->assertSame(7, $a['radar']['axes_total']);
        $this->assertSame(1, $a['radar']['axes_below_target'], 'C6 only; C4 was the other');
        $this->assertNotContains('C4 Self shortfall', array_column($a['radar']['axes'], 'competency'));

        // capability progress
        $this->assertCount(7, $a['progress']);
        $this->assertNotContains(self::ARCHIVED, array_column($a['progress'], 'competency_id'));

        // role fit: (1 + 1 + 2/3 + 1) / 4
        $this->assertSame(7, $a['role_fit']['ranked'][0]['required_count']);
        $this->assertSame(4, $a['role_fit']['ranked'][0]['measured_count']);
        $this->assertEqualsWithDelta(0.9167, $a['role_fit']['ranked'][0]['fit_score'], 0.0001);

        // 9-box axis: (4 + 3 + 4 + 4 + 2 + 4) / 6
        $this->assertSame(3.5, $a['nine_box']['capability']);
        $this->assertSame(7, $a['nine_box']['competencies_required']);

        // profile, career counts, engine preview
        $this->assertCount(6, $a['profile']);
        $this->assertSame([self::ROLE => 7], $a['career']);
        $this->assertSame(['requirement_rows' => 7, 'requirement_definitions' => 7], $a['preview']);

        // nothing was deleted or rewritten: the rating rows, the requirement row and the competency row itself are all still there
        $this->assertSame($ratings, $this->ratingRows());
        $this->assertSame(1, DB::table('jobrole_competency_map')->where('competency_id', self::ARCHIVED)->count());
        $this->assertSame(1, DB::table('competency')->where('id', self::ARCHIVED)->count());

        // RESTORE: the very same answers as before it was archived
        $this->review(self::ARCHIVED, null);
        $this->assertSame(json_encode($before), json_encode($this->everything()), 'it counts again, and so do her ratings');
    }

    // ── the approval gate ───────────────────────────────────────────────────────────────────

    public function test_with_the_gate_on_only_approved_competencies_count_and_with_it_off_they_all_do_again(): void
    {
        $this->allOffExplicitly();
        $this->withReviewState();
        foreach ([3, 5, 7] as $approved) {
            $this->review($approved, 'Approved');
        }
        $before = $this->everything();           // gate off: all eight count, approved or not
        $this->assertSame(8, $before['gap']['coverage']['competencies_required']);

        $this->gate(true);
        $on = $this->everything();

        $this->assertSame(['C3 Self pass', 'C5 Old pass', 'C7 Verified pass'], array_column($on['gap']['competencies'], 'competency_name'));
        $this->assertSame(3, $on['radar']['axes_total']);
        $this->assertCount(3, $on['progress']);
        $this->assertSame(3, $on['role_fit']['ranked'][0]['required_count']);
        $this->assertSame([self::ROLE => 3], $on['career']);
        $this->assertSame(['requirement_rows' => 3, 'requirement_definitions' => 3], $on['preview']);

        // switching the gate off again brings every requirement back, because nothing was written
        $this->gate(false);
        $this->assertSame(json_encode($before), json_encode($this->everything()));
    }

    public function test_archive_hides_even_an_approved_competency_while_the_gate_is_on(): void
    {
        $this->allOffExplicitly();
        $this->withReviewState();
        foreach ([3, 5] as $approved) {
            $this->review($approved, 'Approved');
        }
        $this->gate(true);
        $this->review(5, 'Cancelled');

        $this->assertSame(['C3 Self pass'], array_column($this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE)['competencies'], 'competency_name'));
    }

    // ── another organisation is unaffected ──────────────────────────────────────────────────

    public function test_another_organisations_archive_and_gate_do_not_reach_this_one(): void
    {
        $this->allOffExplicitly();
        $this->withReviewState();
        $before = $this->everything();

        // organisation 6102 has its own competency, archived, and has turned the gate ON
        DB::table('competency')->insert(['id' => 11, 'sub_institute_id' => self::OTHER_TENANT, 'code' => 'C11', 'name' => 'Theirs', 'approve_status' => 'Cancelled']);
        DB::table('jobrole_competency_map')->insert(['sub_institute_id' => self::OTHER_TENANT, 'jobrole_id' => self::ROLE, 'competency_id' => 11, 'required_proficiency' => 3, 'is_mandatory' => 1]);
        $this->gate(true, self::OTHER_TENANT);

        $this->assertSame(json_encode($before), json_encode($this->everything()));
        $this->assertSame([], $this->realEngine()->gap(self::OTHER_TENANT, 999, self::ROLE)['competencies'], 'their only requirement is archived, so theirs is empty');
    }
}
