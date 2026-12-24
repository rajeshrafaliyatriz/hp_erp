<?php

namespace Tests\Feature\Competency;

use App\Services\Lms\CourseAlerts;
use App\Services\Lms\CourseAssessmentGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCourseAlertWorld;
use Tests\TestCase;

/**
 * The one sentence of the "needs an assessment" alerts that names a level: a course with a quiz and no pass mark is advised "60 percent (the Applied Expertise band) is a common choice".
 * The pass mark suggested is where level 3 starts on the default scale, so the advice says the organisation's own word for level 3 (the Levels screen sets it; the default set until it
 * rewords it), on the admin list, in the notice that is recorded when the alert is raised and in the answer to linking a quiz that is still not ready.
 *
 * The REAL gate and the REAL alert service over in-memory tables (the world of CourseAlertServiceTest), plus the table the Levels screen keeps the words in. Organisations ET and EO.
 */
class ProficiencyWordsCourseAlertsTest extends TestCase
{
    use BuildsCourseAlertWorld;

    private const DEFAULT_ADVICE = 'Set a pass mark in the course settings; 60 percent (the Applied Expertise band) is a common choice.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAlertWorld();
        // the columns the link action writes (as CourseAlertEndpointsTest adds them)
        Schema::table('question_paper', function ($t) {
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
        });

        Schema::create('s_proficiency_levels', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('skill_id')->nullable();
            $t->string('proficiency_level')->nullable();
            $t->text('description')->nullable();
            $t->string('proficiency_type')->nullable();
            $t->text('type_description')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
    }

    /** A course with lessons and a quiz and NO pass mark: its alert says why. */
    private function courseWithNoPassMark(int $id, int $tenant = self::ET): int
    {
        $course = $this->lmsCourse($id, $tenant, 2, ['passing_score' => null]);
        $this->lmsPaper($course, $tenant);
        app(CourseAssessmentGate::class)->sync($tenant, $course);
        $this->assertSame('no_pass_mark', $this->alertOf($course, $tenant)->reason);

        return $course;
    }

    private function word(int $tenant, int $level, string $word): void
    {
        DB::table('s_proficiency_levels')->insert(['skill_id' => null, 'proficiency_level' => 'Level ' . $level, 'proficiency_type' => (string) $level, 'type_description' => $word, 'sub_institute_id' => $tenant]);
    }

    /** @return list<string> the "what to do" of every open alert of an organisation */
    private function advice(int $tenant): array
    {
        return array_column(app(CourseAlerts::class)->listFor($tenant)['rows'], 'next_step');
    }

    public function test_the_advice_on_the_admin_list_says_the_default_word_for_level_3_until_the_organisation_rewords_it(): void
    {
        $this->courseWithNoPassMark(30);
        $this->assertSame([self::DEFAULT_ADVICE], $this->advice(self::ET), 'no row of its own: the default set');

        $this->word(self::ET, 3, '  Practitioner ');
        $this->assertSame(['Set a pass mark in the course settings; 60 percent (the Practitioner band) is a common choice.'], $this->advice(self::ET), 'its own word, tidied');
    }

    public function test_another_organisations_word_is_never_used(): void
    {
        $this->courseWithNoPassMark(30);
        $this->courseWithNoPassMark(31, self::EO);
        $this->word(self::EO, 3, 'Grand Master');

        $this->assertSame([self::DEFAULT_ADVICE], $this->advice(self::ET));
        $this->assertSame(['Set a pass mark in the course settings; 60 percent (the Grand Master band) is a common choice.'], $this->advice(self::EO));
    }

    public function test_a_reason_that_names_no_level_is_said_as_it_always_was_and_asks_for_no_word(): void
    {
        $this->lmsCourse(32, self::ET, 2, ['passing_score' => 60]);
        app(CourseAssessmentGate::class)->sync(self::ET, 32);   // no quiz at all
        $this->assertSame('no_paper', $this->alertOf(32)->reason);
        $this->word(self::ET, 3, 'Practitioner');

        DB::enableQueryLog();
        $this->assertSame(['Create an assessment for this course, or link an existing one.'], $this->advice(self::ET));
        $levelQueries = array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 's_proficiency_levels'));
        $this->assertSame([], array_values($levelQueries), 'the Levels table is not asked when no row of the list needs a word');
    }

    public function test_the_pure_functions_take_the_word_from_the_caller_and_the_default_set_when_none_is_given(): void
    {
        $this->assertSame(self::DEFAULT_ADVICE, CourseAlerts::nextStep('no_pass_mark'));
        $this->assertSame('Set a pass mark in the course settings; 60 percent (the Principal band) is a common choice.', CourseAlerts::nextStep('no_pass_mark', 'Principal'));
        $this->assertSame('Add at least one question to the assessment.', CourseAlerts::nextStep('no_questions', 'Principal'));
        $this->assertSame('', CourseAlerts::nextStep('no_such_reason', 'Principal'));
        $this->assertSame('', CourseAlerts::nextStep(null));
        $this->assertStringNotContainsString('{', CourseAlerts::nextStep('no_pass_mark'), 'the place held for the word never reaches a reader');

        $detail = CourseAlerts::missingPayload(5, 11, 'Safety basics', 'no_pass_mark', 3, 2, 4, 'Principal')['detail'];
        $this->assertStringContainsString('Set a pass mark in the course settings; 60 percent (the Principal band) is a common choice.', $detail);
        $this->assertSame(
            CourseAlerts::missingPayload(5, 11, 'Safety basics', 'no_pass_mark', 3, 2, 4)['detail'],
            str_replace('Principal', 'Applied Expertise', $detail),
            'the default set when the caller gives none: only the word changes',
        );
    }

    public function test_the_notice_recorded_when_the_alert_is_raised_carries_the_organisations_word(): void
    {
        $this->word(self::ET, 3, 'Practitioner');

        $course = $this->courseWithNoPassMark(33);

        $payload = json_decode((string) DB::table('g2g_event')->where('type', CourseAlerts::EVENT_MISSING)->where('sub_institute_id', self::ET)->value('payload'), true);
        $this->assertStringContainsString('60 percent (the Practitioner band) is a common choice.', $payload['detail']);
        $this->assertStringContainsString('Course ' . $course . ' has 2 lessons and no valid assessment: the course has no pass mark.', $payload['detail']);
    }

    public function test_linking_a_quiz_to_a_course_that_still_has_no_pass_mark_answers_with_the_organisations_word(): void
    {
        $this->word(self::ET, 3, 'Practitioner');
        $course = $this->lmsCourse(34, self::ET, 2, ['passing_score' => null]);
        app(CourseAssessmentGate::class)->sync(self::ET, $course);   // no quiz yet: the alert says so
        [$paper] = $this->lmsPaper(9034, self::ET);                    // a quiz that belongs to no course of this organisation
        $alert = $this->alertOf($course);

        $result = app(CourseAlerts::class)->linkPaper(self::ET, (int) $alert->id, $paper, 28);

        $this->assertTrue($result['ok']);
        $this->assertSame('no_pass_mark', $result['reason']);
        $this->assertStringContainsString('the course has no pass mark. Set a pass mark in the course settings; 60 percent (the Practitioner band) is a common choice.', $result['message']);
    }
}
