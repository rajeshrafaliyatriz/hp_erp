<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SkillDevelopmentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsLegacyRatingWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * L1, track L1-B, consumer C6 (7 Dec 2026): the learner dashboard widget "skill progress" (`GET /api/skill-development/progress`) used to read the OLD matrix (`s_skill_matrix`), which is empty for every
 * pilot person. It now reads the person's ratings of the new model through the skill's one-item competency (the wrapper), and falls back to the old matrix ONLY for a person who has no new rating at all.
 * THE RESPONSE SHAPE IS UNCHANGED (the front end and `explainDevelopmentPath`, which calls this method, read it as it was).
 *
 * Pinned: the numbers (average per category and sub-category, progress percent, level word, status, overall block) read back from the response; one skill counts once even when two competencies hold it
 * (the latest rating wins); a rating through an archived competency does not count; a person with no new rating keeps the old answer; another organisation's ratings and skills never appear; the
 * course counts are what they were; a person with nothing at all gets the old "no data" answer.
 */
class SkillProgressWrappersTest extends TestCase
{
    use BuildsLegacyRatingWorld;
    use CreatesEventStore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRatingTables();
        Schema::create('sub_std_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_category')->nullable();
            $t->string('display_name')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('course_id');
            $t->string('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $skill = fn (int $id, int $tenant, string $title, ?string $category, ?string $sub) => DB::table('s_users_skills')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'title' => $title, 'category' => $category, 'sub_category' => $sub]);
        $skill(101, self::RT, 'Auditing', 'Core', 'Audit');
        $skill(102, self::RT, 'Listening', 'Core', 'Audit');
        $skill(103, self::RT, 'Cloud basics', 'Tech', 'Cloud');
        $skill(104, self::RT, 'No category', null, null);
        $skill(105, self::RT, 'Archived wrapper skill', 'Core', 'Audit');
        $skill(201, self::RO, 'Other org skill', 'Core', 'Audit');

        $competency = fn (int $id, int $tenant, string $code, ?string $approve = 'Approved') => DB::table('competency')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'code' => $code, 'name' => $code, 'competency_type' => 'migrated', 'approve_status' => $approve]);
        $competency(5001, self::RT, 'SKILL-101');
        $competency(5002, self::RT, 'SKILL-102');
        $competency(5009, self::RT, 'BUNDLE-9');
        $competency(5003, self::RT, 'SKILL-103');
        $competency(5005, self::RT, 'SKILL-105', 'Cancelled');
        $competency(6001, self::RO, 'SKILL-201');
        foreach ([[7001, self::RT, 5001, 101], [7002, self::RT, 5002, 102], [7009, self::RT, 5009, 102], [7003, self::RT, 5003, 103], [7005, self::RT, 5005, 105], [7101, self::RO, 6001, 201]] as [$id, $tenant, $comp, $skillId]) {
            DB::table('competency_kasba_item')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'competency_id' => $comp, 'kasba_type' => 'skill', 'item_id' => $skillId, 'weight' => 1]);
        }
        $rate = fn (int $tenant, int $user, int $item, int $rating, string $at) => DB::table('competency_kasba_rating')->insert(['sub_institute_id' => $tenant, 'user_id' => $user, 'kasba_item_id' => $item, 'rating' => $rating, 'source' => 'manual', 'rated_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
        $rate(self::RT, 701, 7001, 4, '2026-05-01 10:00:00');
        $rate(self::RT, 701, 7002, 2, '2026-05-01 10:00:00');
        $rate(self::RT, 701, 7009, 3, '2026-06-01 10:00:00');   // the same skill 102 in another competency, rated LATER: this one counts
        $rate(self::RT, 701, 7003, 5, '2026-05-01 10:00:00');
        $rate(self::RT, 701, 7005, 5, '2026-05-01 10:00:00');   // through an ARCHIVED competency: does not count
        $rate(self::RO, 703, 7101, 3, '2026-05-01 10:00:00');
        $rate(self::RO, 703, 7001, 5, '2026-05-01 10:00:00');   // a row of organisation RO on an item of RT: never counted for anybody

        // the old matrix: person 701 has rows too (they must be ignored, the person has new ratings); person 702 has ONLY old rows
        foreach ([[self::RT, 701, 101, '1'], [self::RT, 702, 101, '2'], [self::RT, 702, 103, '4'], [self::RT, 702, 104, '5']] as [$tenant, $user, $skillId, $level]) {
            DB::table('s_skill_matrix')->insert(['sub_institute_id' => $tenant, 'user_id' => $user, 'type' => 'skill', 'skill_id' => $skillId, 'skill_level' => $level, 'created_at' => '2025-09-04 10:00:00', 'updated_at' => '2025-09-04 10:00:00']);
        }

        // one course of skill 101, completed by person 701
        DB::table('sub_std_map')->insert(['id' => 11, 'subject_id' => 101, 'subject_category' => 'skill', 'display_name' => 'Audit course']);
        DB::table('lms_course_enroll')->insert(['user_id' => 701, 'course_id' => 11, 'status' => 'completed']);
    }

    /** @return array<string,mixed> */
    private function progress(int $user, int $tenant = self::RT): array
    {
        $controller = new class($user, $tenant) extends SkillDevelopmentController {
            public function __construct(private int $callerId, private int $callerTenant)
            {
            }

            protected function resolveApiIdentity(Request $request)
            {
                return ['user' => (object) ['id' => $this->callerId], 'user_id' => $this->callerId, 'sub_institute_id' => $this->callerTenant];
            }
        };
        $response = $controller->getSkillProgress(new Request());
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true);
    }

    public function test_a_person_with_new_ratings_is_read_through_the_wrappers_and_the_old_matrix_is_ignored(): void
    {
        $body = $this->progress(701);

        $this->assertTrue($body['status']);
        $this->assertSame('Skill development progress retrieved successfully', $body['message']);
        $this->assertEquals([
            ['skill_name' => 'Core', 'sub_category' => 'Audit', 'progress_percentage' => 70, 'proficiency_level' => 'Intermediate', 'courses_completed' => 1, 'total_courses' => 1, 'status' => 'in-progress'],
            ['skill_name' => 'Tech', 'sub_category' => 'Cloud', 'progress_percentage' => 100, 'proficiency_level' => 'Advanced', 'courses_completed' => 0, 'total_courses' => 1, 'status' => 'completed'],
        ], $body['data']['skill_progress'], 'Core/Audit: skills 101 (4) and 102 (3, the later rating of the two competencies that hold it) = 3.5; the archived one and the old matrix row do not count');
        $this->assertEquals(['overall_progress_percentage' => 85, 'total_skills' => 2, 'skills_in_progress' => 1, 'average_progress' => 85], $body['data']['overall']);
        $this->assertArrayHasKey('timestamps', $body['data']);
    }

    public function test_a_person_with_no_new_rating_keeps_the_old_matrix_answer(): void
    {
        $body = $this->progress(702);

        $this->assertEquals([
            ['skill_name' => 'Core', 'sub_category' => 'Audit', 'progress_percentage' => 40, 'proficiency_level' => 'Beginner', 'courses_completed' => 0, 'total_courses' => 1, 'status' => 'in-progress'],
            ['skill_name' => 'Tech', 'sub_category' => 'Cloud', 'progress_percentage' => 80, 'proficiency_level' => 'Advanced', 'courses_completed' => 0, 'total_courses' => 1, 'status' => 'in-progress'],
        ], $body['data']['skill_progress'], 'the old rows of skill 104 (no category) were never shown and still are not');
        $this->assertSame(2, $body['data']['overall']['total_skills']);
    }

    public function test_a_person_with_nothing_gets_the_old_no_data_answer(): void
    {
        $body = $this->progress(704);

        $this->assertTrue($body['status']);
        $this->assertSame('No skill progress data found for this user', $body['message']);
        $this->assertSame([], $body['data']['skill_progress']);
        $this->assertSame(0, $body['data']['overall']['total_skills']);
    }

    public function test_another_organisations_ratings_and_skills_never_appear(): void
    {
        $other = $this->progress(703, self::RO);

        $this->assertEquals([['skill_name' => 'Core', 'sub_category' => 'Audit', 'progress_percentage' => 60, 'proficiency_level' => 'Intermediate', 'courses_completed' => 0, 'total_courses' => 1, 'status' => 'in-progress']], $other['data']['skill_progress'],
            'only organisation RO skill 201 at level 3: the row on an item of organisation RT is not counted');
        $this->assertSame(1, $other['data']['overall']['total_skills']);

        // and organisation RT's person 701 does not see organisation RO's skill
        $this->assertStringNotContainsString('Other org skill', json_encode($this->progress(701)));
    }

    public function test_the_widget_still_works_on_a_host_without_the_new_rating_tables(): void
    {
        Schema::drop('competency_kasba_rating');
        Schema::drop('competency_kasba_item');

        $body = $this->progress(702);

        $this->assertSame(2, $body['data']['overall']['total_skills'], 'the old matrix answers, as it always did');
    }
}
