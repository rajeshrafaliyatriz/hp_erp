<?php

namespace Tests\Feature;

use App\Services\Ai\AiRequestScope;
use App\Services\Lms\Builder\G2gCourseBuilderAgent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/** The Course Builder agent. In-memory sqlite, a fake AI and a fake LMS: nothing real is called or written. */
class G2gCourseBuilderAgentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        Schema::create('hrms_departments', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('department');
            $t->softDeletes();
        });
        DB::table('hrms_departments')->insert([['sub_institute_id' => 1, 'department' => 'Development'], ['sub_institute_id' => 2, 'department' => 'Other org']]);
    }

    private function scope(): AiRequestScope
    {
        return new AiRequestScope(5, 'admin', 1, [1], null, null, true, false);
    }

    private function aiPlan(): array
    {
        return [
            'title' => '<b>Secure Coding</b> Basics', 'summary' => 'Learn it.', 'duration_minutes' => 90,
            'modules' => [
                ['title' => 'Intro', 'description' => 'd', 'lessons' => [['title' => 'Why', 'body' => '<script>x</script>Because.'], ['title' => '', 'body' => 'dropped']]],
                ['title' => 'No lessons', 'lessons' => []],
            ],
            'quiz' => ['name' => 'Quiz', 'pass_percent' => 70, 'questions' => [
                ['question' => 'Good?', 'options' => [['answer' => 'yes', 'correct' => true], ['answer' => 'no', 'correct' => false]]],
                ['question' => 'No correct', 'options' => [['answer' => 'a', 'correct' => false], ['answer' => 'b', 'correct' => false]]],
                ['question' => 'One option', 'options' => [['answer' => 'a', 'correct' => true]]],
            ]],
            'certification' => ['issue' => true, 'validity_months' => 12],
        ];
    }

    public function test_it_asks_for_the_department_first_and_lists_only_this_organisations_departments(): void
    {
        $out = (new G2gCourseBuilderAgent(fn () => $this->fail('no AI call before the department is known')))
            ->plan(['requirement' => 'a course on secure coding'], $this->scope());

        $this->assertSame('need_info', $out['status']);
        $this->assertSame(['Development'], array_column($out['questions'][0]['options'], 'label'));
    }

    public function test_plan_runs_the_team_cleans_the_plan_and_writes_nothing(): void
    {
        $calls = 0;
        $agent = new G2gCourseBuilderAgent(function () use (&$calls) {
            $calls++;

            return $this->aiPlan();
        }, fn () => $this->fail('plan must not call the LMS'));

        $out = $agent->plan(['requirement' => 'a course on secure coding', 'department_id' => 1], $this->scope());

        $this->assertSame(3, $calls, 'outline, one lesson writer for the one module, quiz writer');
        $this->assertSame(['g2g:course_outline', 'g2g:course_lesson_writer', 'g2g:course_quiz_writer', 'settings'], array_column($out['plan']['team'], 'key'));
        $p = $out['plan'];
        $this->assertSame('Secure Coding Basics', $p['title'], 'markup stripped');
        $this->assertCount(1, $p['modules'], 'a module with no usable lesson is dropped');
        $this->assertCount(1, $p['modules'][0]['lessons']);
        $this->assertStringNotContainsString('<script>', json_encode($p));
        $this->assertCount(1, $p['quiz']['questions'], 'questions without two options or a correct one are dropped');
        $this->assertSame('Development', $p['department_name']);
    }

    public function test_a_department_of_another_organisation_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new G2gCourseBuilderAgent(fn () => $this->aiPlan()))->plan(['requirement' => 'a course on secure coding', 'department_id' => 2], $this->scope());
    }

    public function test_an_unusable_ai_answer_creates_nothing(): void
    {
        $this->expectException(RuntimeException::class);
        (new G2gCourseBuilderAgent(fn () => ['title' => 'x', 'modules' => []]))->plan(['requirement' => 'a course on secure coding', 'department_id' => 1], $this->scope());
    }

    public function test_create_goes_through_the_five_steps_in_order_with_the_callers_token_and_leaves_a_draft(): void
    {
        $log = [];
        $call = function ($method, $uri, $payload, $token) use (&$log) {
            $log[] = [$method, $uri, $payload, $token];

            return match (true) {
                $uri === 'lms/courses' => ['status' => true, 'course_id' => 77],
                $uri === 'lms/learning/chapters' => ['status' => true, 'data' => ['id' => 500 + count($log)]],
                $uri === 'lms/assessments' => ['status' => true, 'data' => ['id' => 900]],
                default => ['status' => true, 'data' => ['id' => 1]],
            };
        };
        $agent = new G2gCourseBuilderAgent(fn () => $this->aiPlan(), $call);
        $plan = $agent->plan(['requirement' => 'a course on secure coding', 'department_id' => 1], $this->scope())['plan'];

        $out = $agent->create($plan, $this->scope(), 'tok-abc');

        $this->assertSame('created', $out['status']);
        $this->assertSame(77, $out['course_id']);
        $this->assertSame(['lms/courses', 'lms/learning/chapters', 'lms/learning/content', 'lms/learning/content/1', 'lms/assessments', 'lms/assessments/900/questions'], array_column($log, 1));
        $this->assertStringContainsString('/lms/interactive/lesson/1?signature=', $log[3][2]['url'], 'the lesson plays in the signed interactive player');
        $this->assertSame(['tok-abc'], array_values(array_unique(array_column($log, 3))), 'every call carries the signed-in person\'s own token');
        $this->assertSame(0, $log[0][2]['status'], 'a draft, never published');
        $this->assertSame(1, $log[0][2]['standard_id']);
        $this->assertTrue($log[0][2]['settings']['issue_certificate']);
        $this->assertSame(12, $log[0][2]['certificate_validity_months']);
        $this->assertSame(77, $log[1][2]['subject_id']);
        $this->assertSame(['Basic information', 'Certification', 'Publish settings', 'Content and modules', 'Assessments'], array_column($out['steps'], 'step'));
    }

    public function test_create_stops_at_the_first_failing_step_and_says_where(): void
    {
        $n = 0;
        $call = function ($method, $uri) use (&$n) {
            $n++;

            return match ($uri) {
                'lms/courses' => ['status' => true, 'course_id' => 77],
                'lms/learning/chapters' => ['status' => true, 'data' => ['id' => 5]],
                default => ['status' => false, 'message' => 'Lesson refused by the LMS'],
            };
        };
        $agent = new G2gCourseBuilderAgent(fn () => $this->aiPlan(), $call);
        $plan = $agent->plan(['requirement' => 'a course on secure coding', 'department_id' => 1], $this->scope())['plan'];

        $out = $agent->create($plan, $this->scope(), 't');

        $this->assertSame('partial', $out['status']);
        $this->assertSame(77, $out['course_id']);
        $this->assertStringContainsString('Content and modules', $out['message']);
        $this->assertStringContainsString('Lesson refused by the LMS', $out['message']);
        $this->assertSame(3, $n, 'nothing after the failing step was attempted');
    }

    public function test_a_failed_first_step_creates_nothing_and_a_tampered_plan_is_re_checked(): void
    {
        $agent = new G2gCourseBuilderAgent(null, fn () => ['status' => false, 'message' => 'Duplicate course']);
        $plan = $agent->sanitize($this->aiPlan(), 1, null, 6, 6, 10);
        $out = $agent->create($plan, $this->scope(), 't');
        $this->assertSame('partial', $out['status']);
        $this->assertNull($out['course_id']);
        $this->assertStringContainsString('Nothing was created', $out['message']);

        $plan['department_id'] = 2;   // another organisation's department, sent back by a browser
        $this->expectException(InvalidArgumentException::class);
        $agent->create($plan, $this->scope(), 't');
    }

    public function test_the_real_sender_dispatches_a_json_request_with_the_callers_token_through_the_router(): void
    {
        \Illuminate\Support\Facades\Route::post('api/lms/__echo', fn (\Illuminate\Http\Request $r) => response()->json([
            'status' => true, 'token' => $r->bearerToken(), 'title' => $r->input('title'), 'nested' => $r->input('settings.language'),
        ]));

        $send = new \ReflectionMethod(G2gCourseBuilderAgent::class, 'send');
        $out = $send->invoke(new G2gCourseBuilderAgent(), 'POST', 'lms/__echo', ['title' => 'T', 'settings' => ['language' => 'English']], 'tok-xyz');

        $this->assertSame(['status' => true, 'token' => 'tok-xyz', 'title' => 'T', 'nested' => 'English'], $out);
    }

    public function test_a_requirement_in_gujarati_reaches_the_ai_and_a_gujarati_course_survives_cleaning(): void
    {
        $seen = null;
        $agent = new G2gCourseBuilderAgent(function ($m) use (&$seen) {
            $seen ??= json_encode($m, JSON_UNESCAPED_UNICODE);

            return ['title' => 'સુરક્ષિત કોડિંગ <b>પરિચય</b>', 'language' => 'Gujarati', 'summary' => 'શીખો.',
                'modules' => [['title' => 'શરૂઆત', 'lessons' => [['title' => 'શા માટે', 'body' => 'સુરક્ષા મહત્વપૂર્ણ છે.']]]]];
        });

        $out = $agent->plan(['requirement' => 'નવા ડેવલપર્સ માટે સુરક્ષિત કોડિંગ પર કોર્સ બનાવો', 'department_id' => 1], $this->scope());

        $this->assertStringContainsString('નવા ડેવલપર્સ', $seen);
        $this->assertStringContainsString('in any language', $seen);
        $this->assertSame('સુરક્ષિત કોડિંગ પરિચય', $out['plan']['title']);
        $this->assertSame('Gujarati', $out['plan']['language']);
        $this->assertSame('શા માટે', $out['plan']['modules'][0]['lessons'][0]['title']);
    }

    public function test_the_chosen_language_is_what_the_course_uses_whatever_language_the_request_is_in(): void
    {
        config(['lms.languages' => ['English', 'Gujarati', 'Hindi']]);
        $seen = null;
        $agent = new G2gCourseBuilderAgent(function ($m) use (&$seen) {
            $seen = json_encode($m);

            return ['title' => 'T', 'language' => 'English', 'modules' => [['title' => 'M', 'lessons' => [['title' => 'L', 'body' => 'b']]]]];
        });

        $out = $agent->plan(['requirement' => 'a course on secure coding for developers', 'department_id' => 1, 'language' => 'Hindi'], $this->scope());

        $this->assertSame('Hindi', $out['plan']['language'], 'the person\'s choice wins over what the AI says');
        $this->assertStringContainsString('in Hindi', $seen);

        $this->expectException(InvalidArgumentException::class);
        $agent->plan(['requirement' => 'a course on secure coding for developers', 'department_id' => 1, 'language' => 'Klingon'], $this->scope());
    }

    public function test_each_agent_of_the_team_gets_its_own_job_and_the_lesson_text_comes_from_the_writer(): void
    {
        $jobs = [];
        $agent = new G2gCourseBuilderAgent(function ($m) use (&$jobs) {
            $sys = (string) $m[0]['content'];
            if (str_contains($sys, 'outline designer')) {
                $jobs[] = 'outline';

                return ['title' => 'Safety', 'modules' => [['title' => 'M1', 'lessons' => [['title' => 'L1', 'objective' => 'Spot hazards'], ['title' => 'L2', 'objective' => 'Report them']]]]];
            }
            if (str_contains($sys, 'lesson writer')) {
                $jobs[] = 'writer';

                return ['lessons' => [['title' => 'L1', 'body' => "Intro.\nKey points:\n- a"], ['title' => 'L2', 'body' => 'Second body']]];
            }
            $jobs[] = 'quiz';
            $this->assertStringContainsString('Second body', (string) $m[1]['content'], 'the quiz agent is given what the writer wrote');

            return ['quiz' => ['name' => 'Q', 'questions' => [['question' => 'Q1?', 'options' => [['answer' => 'a', 'correct' => true], ['answer' => 'b', 'correct' => false]]]]]];
        });

        $out = $agent->plan(['requirement' => 'a course on workplace safety', 'department_id' => 1, 'lessons' => 2, 'modules' => 1, 'questions' => 1], $this->scope());

        $this->assertSame(['outline', 'writer', 'quiz'], $jobs);
        $this->assertSame("Intro.\nKey points:\n- a", $out['plan']['modules'][0]['lessons'][0]['body']);
        $this->assertSame('Second body', $out['plan']['modules'][0]['lessons'][1]['body']);
        $this->assertTrue($out['plan']['team'][0]['reused'], 'the outline agent is found in the shared registry');
        $this->assertSame('done', $out['plan']['team'][1]['status']);
    }

    public function test_a_failing_agent_stops_the_plan_and_is_named(): void
    {
        $agent = new G2gCourseBuilderAgent(function ($m) {
            if (str_contains((string) $m[0]['content'], 'lesson writer')) {
                throw new \RuntimeException('quota');
            }

            return ['title' => 'T', 'modules' => [['title' => 'M', 'lessons' => [['title' => 'L', 'objective' => 'o']]]]];
        });
        $this->expectExceptionMessage('Course Lesson Writer Agent could not finish its part: quota');
        $agent->plan(['requirement' => 'a course on workplace safety', 'department_id' => 1], $this->scope());
    }

    public function test_create_maps_the_course_to_its_competencies_right_after_basic_information(): void
    {
        $log = [];
        $call = function ($method, $uri, $payload) use (&$log) {
            $log[] = [$uri, $payload];

            return match ($uri) {
                'lms/courses' => ['status' => true, 'course_id' => 77],
                'lms/learning/chapters', 'lms/assessments' => ['status' => true, 'data' => ['id' => 5]],
                default => ['status' => true, 'data' => ['id' => 1]],
            };
        };
        $agent = new G2gCourseBuilderAgent(fn () => $this->aiPlan(), $call);
        $plan = $agent->plan(['requirement' => 'a course on secure coding', 'department_id' => 1], $this->scope())['plan'];
        $plan['competencies'] = [['id' => 12, 'name' => 'Secure Coding', 'proficiency_level' => 3, 'is_primary' => true], ['id' => 0, 'name' => 'x']];

        $out = $agent->create($plan, $this->scope(), 'tok');

        $this->assertSame(['lms/courses', 'competency/course-map'], array_slice(array_column($log, 0), 0, 2));
        $this->assertSame(['course_id' => 77, 'items' => [['competency_id' => 12, 'proficiency_level' => 3, 'is_primary' => true]]], $log[1][1]);
        $this->assertSame('Capability mapping', $out['steps'][1]['step']);
    }

    public function test_a_refused_competency_mapping_stops_the_build_and_says_so(): void
    {
        $call = fn ($m, $uri) => $uri === 'lms/courses' ? ['status' => true, 'course_id' => 77] : ['status' => 0, 'message' => 'These competencies do not exist in this organisation: 12'];
        $agent = new G2gCourseBuilderAgent(fn () => $this->aiPlan(), $call);
        $plan = $agent->plan(['requirement' => 'a course on secure coding', 'department_id' => 1], $this->scope())['plan'];
        $plan['competencies'] = [['id' => 12, 'name' => 'Secure Coding']];

        $out = $agent->create($plan, $this->scope(), 'tok');

        $this->assertSame('partial', $out['status']);
        $this->assertStringContainsString('Capability mapping', json_encode($out['steps']));
    }
}
