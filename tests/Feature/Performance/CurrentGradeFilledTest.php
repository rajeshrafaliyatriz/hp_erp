<?php

namespace Tests\Feature\Performance;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Mobility\MobilityPromotionController;
use App\Http\Controllers\Api\Performance\PerformanceAppraisalController;
use App\Services\People\DesignationGrades;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WHERE A PERSON IS NOW, ON A PROMOTION AND ON AN APPRAISAL (S1, 30 Dec 2026). Both forms have a "current grade" (a promotion also a "current designation") that HR used to type or leave
 * blank, so the record said where the person was going and nothing about where they were. A blank is now filled from the row every reader reads (the person's first live `org_designation` row,
 * the grade said as the Grade box says it: the words of the step); what HR typed is never changed; a person with nothing recorded stays blank. The organisation (6) has the ladder G1, G2, G3.
 */
class CurrentGradeFilledTest extends OwnReviewWorldTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('org_designation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('designation')->default('');
            $t->string('level')->default('');
            $t->string('branch')->default('');
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        // `jobrole_id` on an appraisal is a later, MySQL-only migration (the review's is added by hand in the base class too)
        Schema::table('s_performance_appraisals', function (Blueprint $t) {
            $t->unsignedBigInteger('jobrole_id')->nullable();
        });

        $clean =(new DesignationGradesArea())->normalise(self::ORG, ['grades' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive'], ['grade' => 'G3', 'designation' => 'Manager']]]);
        (new PolicyStore())->append(self::ORG, DesignationGrades::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2020-01-01', '2020-01-01', null, 1);

        $this->held($this->ravi, 'Developer', 'g2 ');            // on the ladder, written the way an import might
        $this->held($this->meera, 'Manager', 'NULL');            // the word an import leaves behind: no grade
        $this->held($this->dhruv, 'Head', 'Board of Director');  // words on no step: shown as they are
    }

    private function held(int $user, string $designation, string $level, int $org = self::ORG): void
    {
        DB::table('org_designation')->insert(['user_id' => $user, 'sub_institute_id' => $org, 'designation' => $designation, 'level' => $level, 'branch' => 'Main']);
    }

    /** @param array<string, mixed> $more @return object the promotion row that was stored */
    private function promote(int $person, array $more = []): object
    {
        [$status, $body] = $this->asPerson($this->hema, MobilityPromotionController::class, 'store', 'POST', ['user_id' => $person, 'proposed_grade' => 'G3', 'proposed_designation' => 'Lead', 'effective_date' => '2027-01-01'] + $more);
        $this->assertSame(201, $status, json_encode($body));

        return DB::table('s_mobility_promotions')->orderByDesc('id')->first();
    }

    /** @param array<string, mixed> $more @return object the appraisal row that was stored */
    private function appraise(int $person, array $more = []): object
    {
        [$status, $body] = $this->asPerson($this->hema, PerformanceAppraisalController::class, 'store', 'POST', ['user_id_target' => $person] + $more);
        $this->assertSame(201, $status, json_encode($body));

        return DB::table('s_performance_appraisals')->orderByDesc('id')->first();
    }

    // ── a promotion ─────────────────────────────────────────────────────────────

    public function test_a_promotion_with_no_current_grade_says_where_the_person_is_now(): void
    {
        $promotion = $this->promote($this->ravi);

        $this->assertSame('G2', $promotion->current_grade, 'the words of the step the record names, not the text on the row ("g2 ")');
        $this->assertSame('Developer', $promotion->current_designation);
        $this->assertSame('G3', $promotion->proposed_grade, 'where they are going is what HR chose');
    }

    public function test_what_hr_typed_is_never_changed(): void
    {
        $promotion = $this->promote($this->ravi, ['current_grade' => 'L5', 'current_designation' => 'Senior Developer']);

        $this->assertSame(['L5', 'Senior Developer'], [$promotion->current_grade, $promotion->current_designation]);
    }

    public function test_a_person_with_nothing_recorded_stays_blank_and_words_on_no_step_are_said_as_they_are(): void
    {
        $none = $this->promote($this->asha);
        $this->assertNull($none->current_grade);
        $this->assertNull($none->current_designation);

        $null = $this->promote($this->meera);
        $this->assertNull($null->current_grade, 'the word NULL is no grade');
        $this->assertSame('Manager', $null->current_designation);

        $offList = $this->promote($this->dhruv);
        $this->assertSame('Board of Director', $offList->current_grade);
    }

    public function test_a_blank_typed_by_hr_is_treated_as_blank(): void
    {
        $promotion = $this->promote($this->ravi, ['current_grade' => '   ']);

        $this->assertSame('G2', $promotion->current_grade);
    }

    public function test_a_person_of_another_organisation_is_still_refused_and_nothing_is_written(): void
    {
        $this->held($this->olga, 'Clerk', 'G1', self::OTHER_ORG);
        $before = DB::table('s_mobility_promotions')->count();

        [$status] = $this->asPerson($this->hema, MobilityPromotionController::class, 'store', 'POST', ['user_id' => $this->olga, 'proposed_grade' => 'G3', 'proposed_designation' => 'Lead', 'effective_date' => '2027-01-01']);

        $this->assertSame(404, $status);
        $this->assertSame($before, DB::table('s_mobility_promotions')->count());
    }

    // ── an appraisal ────────────────────────────────────────────────────────────

    public function test_an_appraisal_with_no_current_grade_says_the_grade_the_person_holds(): void
    {
        $this->assertSame('G2', $this->appraise($this->ravi)->current_grade);
    }

    public function test_an_appraisal_keeps_what_was_typed_and_leaves_a_person_with_no_grade_blank(): void
    {
        $this->assertSame('Z9', $this->appraise($this->ravi, ['current_grade' => 'Z9'])->current_grade);
        $this->assertNull($this->appraise($this->asha)->current_grade, 'nothing recorded: blank, as it always was');
        $this->assertNull($this->appraise($this->meera)->current_grade, 'the word NULL is no grade');
    }

    public function test_an_organisation_with_no_ladder_gets_the_text_on_the_record(): void
    {
        DB::table('g2g_ms_policy_version')->delete();

        $this->assertSame('g2', $this->appraise($this->ravi)->current_grade, 'no ladder: the text as it is on the record, tidied');
    }
}
