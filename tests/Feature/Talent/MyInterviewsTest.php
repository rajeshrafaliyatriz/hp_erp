<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Me\MyTalentController;
use App\Http\Controllers\Api\Me\MyTalentInterviewsController;
use App\Http\Middleware\ThrottleByTokenOwner;
use App\Services\Talent\CandidatePack;
use App\Services\Talent\InterviewBrief;
use App\Services\Talent\InterviewRoster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsMyInterviewsWorld;
use Tests\TestCase;

/**
 * "MY INTERVIEWS" (Talent interviewer programme, wave 1, 26 Dec 2026): an employee on an interview panel reads the interviews they are on, opens one, and reads the candidate's brief.
 * Read-only. The routes, the controller `Api\Me\MyTalentInterviewsController`, `InterviewRoster` (the one parser of `interviewer_id`) and `InterviewBrief`, through the real router and
 * the real Sanctum tokens, on in-memory sqlite.
 *
 * EXPECTED, written before the assertions:
 *   roster        `[12]`, `["12"]`, `"12,15"` (a JSON string), `12,15` (comma text), `12` and `[{"id":12}]` all name person 12; 12 never matches 112 or 120; what is not a whole number is left out
 *   list          a person sees only the interviews THEY are on, in any of those shapes; a role made on the Roles screen (NULL `role_key`) is let in like any other; another organisation's
 *                 interview with the same person number is not theirs; upcoming first (soonest first), then earlier (newest first); a cancelled one is shown as Cancelled and is not upcoming;
 *                 the hiring side's words after an interview (Selected, Rejected ...) read as Completed; a page is 30; `q` narrows by name or role; a host without the tables answers an empty
 *                 list, never a 500
 *   brief         the same 404, with the same body, for an interview that is not theirs, one that does not exist and one of another organisation; a cancelled interview is still readable and says
 *                 Cancelled; the interview's facts and the panel's names (live, enabled people; no e-mail, mobile or login name); the candidate pack for the INTERVIEWER audience and nothing else,
 *                 with the stored resume address, the decision's reason and its decider taken out; the scorecard's places are empty
 *   sentinel      with the real pack and values planted in every HR-only place (salary, e-mail, mobile, notes, offer, recruiter, another candidate, another interviewer's scorecard, the stored
 *                 resume address, the cancel reason), none of them is anywhere in the brief
 *   resume link   a signed address that works for 5 minutes, made from the application row (nothing in the request is read), never the stored public address; the same 404 for a person who is
 *                 not on the interview; `Cache-Control: no-store, private`; a resume that is not there, not under the folder, or cannot be signed is a 404 with a sentence, never a 500
 *   summary       `GET /me/talent/summary` carries `interviews.upcoming`, the same rows as the list, and 0 on a host without the tables
 */
class MyInterviewsTest extends TestCase
{
    use BuildsMyInterviewsWorld;

    private const PUBLIC_RESUME = 'https://store.example.test/public/hp_resume/resume_6_Aarav__Shah.pdf';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyInterviewsWorld();
    }

    // ---- the routes -------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_three_routes_are_registered_to_the_controller_behind_the_token_gate_alone_and_the_resume_link_is_limited_per_person(): void
    {
        foreach ([['index', '/api/me/talent/interviews'], ['show', '/api/me/talent/interviews/12'], ['resumeLink', '/api/me/talent/interviews/12/resume-link']] as [$method, $uri]) {
            $route = Route::getRoutes()->match(Request::create($uri, 'GET'));

            $this->assertSame(MyTalentInterviewsController::class . '@' . $method, $route->getActionName(), $uri);
            $this->assertContains('api.token', $route->gatherMiddleware(), $uri);

            // no role, profile or subject gate: every signed-in person is let in, and the service decides per interview
            foreach ($route->gatherMiddleware() as $middleware) {
                $this->assertDoesNotMatchRegularExpression('/^(profile|subject|role|can|menu)/', (string) $middleware, "$uri: $middleware");
            }
        }

        $this->assertContains(ThrottleByTokenOwner::class . ':interview-resume,20,10', Route::getRoutes()->match(Request::create('/api/me/talent/interviews/12/resume-link', 'GET'))->gatherMiddleware());
        $this->assertSame([], array_filter(Route::getRoutes()->match(Request::create('/api/me/talent/interviews', 'GET'))->gatherMiddleware(), fn ($m) => str_contains((string) $m, 'Throttle')));

        // the AuditScopeTest maps Api\Me\MyTalent* to the Talent audit module; a name outside the pattern fails it
        $this->assertStringStartsWith('App\\Http\\Controllers\\Api\\Me\\MyTalent', MyTalentInterviewsController::class);

        // WAVE 2 (slice S4), changed on purpose: the controller has six routes. The three READS above answer GET (and HEAD) only; the three that write are the person's OWN scorecard and attendance
        // (PUT the draft, POST the submission, POST "I did not attend"), each behind the same token gate and a limit per person.
        $own = array_filter(iterator_to_array(Route::getRoutes()), fn ($route) => str_starts_with($route->getActionName(), MyTalentInterviewsController::class . '@'));
        $this->assertCount(6, $own);
        $reads = array_filter($own, fn ($route) => in_array('GET', $route->methods(), true));
        $this->assertCount(3, $reads);
        foreach ($reads as $route) {
            $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
        }
        $writes = [];
        foreach (array_diff_key($own, $reads) as $route) {
            $writes[] = $route->methods()[0] . ' ' . $route->uri();
            $this->assertContains('api.token', $route->gatherMiddleware(), $route->uri());
        }
        sort($writes);
        $this->assertSame(['POST api/me/talent/interviews/{id}/attendance', 'POST api/me/talent/interviews/{id}/scorecard/submit', 'PUT api/me/talent/interviews/{id}/scorecard'], $writes);
    }

    public function test_a_request_without_a_token_is_refused_before_any_controller_code_runs(): void
    {
        foreach (['', '/12', '/12/resume-link'] as $path) {
            $response = $this->iwGet($path, null);

            $this->assertSame(401, $response->getStatusCode(), $path);
            $this->assertSame(0, $response->json('status'), $path);
        }

        $response = $this->withHeader('Authorization', 'Bearer not-a-real-token')->getJson('/api/me/talent/interviews');
        $this->assertSame(401, $response->getStatusCode());
    }

    // ---- the one parser of interviewer_id ---------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: mixed, 1: list<int>}> */
    public static function rosterShapes(): array
    {
        return [
            'a JSON list of numbers' => ['[12]', [12]],
            'a JSON list of digit strings' => ['["12"]', [12]],
            'a JSON string holding a list' => ['"12,15"', [12, 15]],
            'comma text' => ['12,15', [12, 15]],
            'comma text with spaces' => [' 12 , 15 ', [12, 15]],
            'a lone number as text' => ['12', [12]],
            'a lone number' => [12, [12]],
            'an already decoded list' => [[12, '15'], [12, 15]],
            'a list of numbers and digit strings' => ['[12,"15"]', [12, 15]],
            'a list written inside a string' => ['"[12,15]"', [12, 15]],
            'a list whose entry is comma text' => ['["12,15"]', [12, 15]],
            'records with an id' => ['[{"id":12},{"user_id":"15"}]', [12, 15]],
            'once each, in the order written' => ['[15,12,15,12]', [15, 12]],
            'what is not a person number is left out' => ['[12,"abc",null,0,-3,"",1.5,[7],"1e3"]', [12]],
            'a whole float is a number' => ['[12.0]', [12]],
            'blank text' => ['   ', []],
            'null' => [null, []],
            'an empty list' => ['[]', []],
            'broken JSON' => ['[12,', []],
            'a name' => ['Meera Shah', []],
            'a number too long to be a person' => ['[99999999999999999999999]', []],
        ];
    }

    #[DataProvider('rosterShapes')]
    public function test_the_roster_reads_every_shape_the_column_has_been_written_in(mixed $raw, array $expected): void
    {
        $this->assertSame($expected, InterviewRoster::parse($raw));
    }

    public function test_a_person_number_is_never_a_piece_of_another_number(): void
    {
        foreach (['[112]', '["112"]', '112', '112,120', '"112,120"', '[120,1120]', '[{"id":112}]'] as $raw) {
            $this->assertFalse(InterviewRoster::userIsOn((object) ['interviewer_id' => $raw], 12), $raw);
            $this->assertFalse(InterviewRoster::userIsOn(['interviewer_id' => $raw], 12), $raw . ' (as an array)');
        }

        foreach (['[12]', '["12"]', '12', '12,15', '"12,15"', '[112,12]'] as $raw) {
            $this->assertTrue(InterviewRoster::userIsOn((object) ['interviewer_id' => $raw], 12), $raw);
        }

        $this->assertFalse(InterviewRoster::userIsOn((object) ['interviewer_id' => '[12]'], 0));
        $this->assertFalse(InterviewRoster::userIsOn((object) ['interviewer_id' => '[0]'], 0));
        $this->assertFalse(InterviewRoster::userIsOn((object) [], 12));
    }

    public function test_the_roster_finds_a_person_through_the_text_search_and_throws_out_the_numbers_that_only_contain_theirs(): void
    {
        $job = $this->iwPosting();
        $me = $this->iwUser(['id' => 12]);
        $this->iwUser(['id' => 112]);
        $app = $this->iwApplication($job);

        foreach ([['[12]', true], ['["12"]', true], ['"12,15"', true], ['12,15', true], ['[112]', false], ['120,121', false], ['[1,2]', false], [null, false]] as $n => [$raw, $mine]) {
            $this->iwInterview($app, $raw, ['round_no' => $n + 1]);
        }

        $found = InterviewRoster::interviewsFor(self::ORG, $me);

        $this->assertCount(4, $found);
        $this->assertSame([1, 2, 3, 4], $found->map(fn ($row) => (int) $row->round_no)->sort()->values()->all());

        // only the listing columns: HR's private notes are not even selected
        $this->assertSame(InterviewRoster::LISTING_COLUMNS, array_keys((array) $found->first()));
    }

    // ---- the list ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_person_sees_only_the_interviews_they_are_on_whatever_shape_the_column_holds(): void
    {
        $job = $this->iwPosting(['title' => 'Mathematics Teacher']);
        $me = $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah']);
        $this->iwUser(['id' => 112]);
        $other = $this->iwUser(['id' => 15]);

        $mine = [];
        foreach (['[12]', '["12"]', '"12,15"', '12,15'] as $n => $raw) {
            $mine[] = $this->iwInterview($this->iwApplication($job, ['first_name' => 'Cand' . $n]), $raw);
        }

        $notMine = [
            $this->iwInterview($this->iwApplication($job, ['first_name' => 'Notmine1']), '[112]'),
            $this->iwInterview($this->iwApplication($job, ['first_name' => 'Notmine2']), [15]),
            $this->iwInterview($this->iwApplication($job, ['first_name' => 'Notmine3']), null),
        ];

        $body = $this->iwGet('', $me)->assertOk()->json('data');

        $this->assertSame($mine, collect($body['interviews'])->pluck('interview_id')->sort()->values()->all());
        $this->assertSame([], array_intersect($notMine, collect($body['interviews'])->pluck('interview_id')->all()));
        $this->assertSame(4, $body['total']);
        $this->assertSame(['upcoming' => 4, 'earlier' => 0], $body['counts']);

        // person 15 sees theirs: the two comma shapes and the one written as [15]
        $this->assertSame([$mine[2], $mine[3], $notMine[1]], collect($this->iwGet('', $other)->json('data.interviews'))->pluck('interview_id')->sort()->values()->all());
    }

    public function test_a_list_row_has_exactly_what_the_screen_prints(): void
    {
        $job = $this->iwPosting(['title' => 'Mathematics Teacher']);
        $me = $this->iwUser();
        $app = $this->iwApplication($job, ['first_name' => 'Aarav', 'middle_name' => 'Kumar', 'last_name' => 'Shah']);
        $id = $this->iwInterview($app, [$me], ['round_no' => 2, 'interview_date' => $this->iwDay(3) . ' 00:00:00', 'time' => '09:05:00']);

        $row = $this->iwGet('', $me)->assertOk()->json('data.interviews.0');

        $this->assertSame([
            'interview_id' => $id,
            'candidate_name' => 'Aarav Kumar Shah',
            'job_title' => 'Mathematics Teacher',
            'date' => $this->iwDay(3),
            'time' => '09:05',
            'status' => 'Scheduled',
            'status_key' => 'scheduled',
            'interview_no' => 2,
            'group' => 'upcoming',
        ], $row);
    }

    public function test_a_role_made_on_the_roles_screen_with_no_role_key_is_let_in_like_any_other(): void
    {
        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Panel lead', 'role_key' => null, 'sub_institute_id' => self::ORG]);
        $me = $this->iwUser(['user_profile_id' => $profile]);
        $employee = $this->iwUser(['user_profile_id' => DB::table('tbluserprofilemaster')->insertGetId(['name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => self::ORG])]);

        $app = $this->iwApplication($this->iwPosting());
        $id = $this->iwInterview($app, [$me, $employee]);

        foreach ([$me, $employee] as $person) {
            $this->assertSame([$id], collect($this->iwGet('', $person)->assertOk()->json('data.interviews'))->pluck('interview_id')->all());
        }
    }

    public function test_the_list_is_upcoming_first_soonest_first_then_earlier_newest_first_and_a_cancelled_interview_is_never_upcoming(): void
    {
        // 06:00 on the organisation's own day: an interview that ENDED today is behind (see the test after this one), so "today 15:00" is still to come only when the clock stands before it
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($this->iwDay(0) . ' 06:00:00', 'Asia/Kolkata'));
        $this->beforeApplicationDestroyed(fn () => \Carbon\Carbon::setTestNow());

        $job = $this->iwPosting();
        $me = $this->iwUser();
        $at = fn (int $day, string $time, array $over = []) => $this->iwInterview($this->iwApplication($job), [$me], $over + ['interview_date' => $this->iwDay($day) . ' 00:00:00', 'time' => $time]);

        $later = $at(9, '09:00:00');
        $today = $at(0, '15:00:00');
        $soon = $at(2, '08:00:00');
        $soonLater = $at(2, '11:30:00');
        $yesterday = $at(-1, '10:00:00', ['status' => 'Completed']);
        $lastMonth = $at(-30, '10:00:00', ['status' => 'Completed']);
        $cancelledAhead = $at(5, '10:00:00', ['status' => 'Cancelled']);
        $scheduledButPast = $at(-3, '10:00:00');

        $body = $this->iwGet('', $me)->assertOk()->json('data');

        // what is still to come, soonest first (today 15:00, day 2 08:00, day 2 11:30, day 9); then what is behind, newest day first (the cancelled one of day +5, yesterday, day -3, day -30)
        $this->assertSame([$today, $soon, $soonLater, $later, $cancelledAhead, $yesterday, $scheduledButPast, $lastMonth], collect($body['interviews'])->pluck('interview_id')->all());
        $this->assertSame(['upcoming' => 4, 'earlier' => 4], $body['counts']);

        $groups = collect($body['interviews'])->pluck('group', 'interview_id');
        $this->assertSame('upcoming', $groups[$today], 'today is still to come');
        $this->assertSame('earlier', $groups[$cancelledAhead], 'a cancelled interview is no longer going to happen');
        $this->assertSame('earlier', $groups[$scheduledButPast], 'a scheduled interview whose day has passed is behind');

        $chip = collect($body['interviews'])->keyBy('interview_id');
        $this->assertSame(['Cancelled', 'cancelled'], [$chip[$cancelledAhead]['status'], $chip[$cancelledAhead]['status_key']]);
    }

    public function test_the_hiring_sides_words_after_an_interview_read_as_completed_and_a_blank_status_reads_as_scheduled(): void
    {
        $job = $this->iwPosting();
        $me = $this->iwUser();
        $ids = [];

        foreach (['Selected', 'Rejected', 'Under Review', 'Pending Review', 'Completed', '', 'active', 'Scheduled', 'Cancelled'] as $status) {
            $ids[$status] = $this->iwInterview($this->iwApplication($job), [$me], ['status' => $status, 'interview_date' => $this->iwDay(4) . ' 00:00:00']);
        }

        $rows = collect($this->iwGet('', $me)->assertOk()->json('data.interviews'))->keyBy('interview_id');

        foreach (['Selected', 'Rejected', 'Under Review', 'Pending Review', 'Completed'] as $status) {
            $this->assertSame('Completed', $rows[$ids[$status]]['status'], $status);
            $this->assertSame('earlier', $rows[$ids[$status]]['group'], $status);
        }

        foreach (['', 'active', 'Scheduled'] as $status) {
            $this->assertSame(['Scheduled', 'upcoming'], [$rows[$ids[$status]]['status'], $rows[$ids[$status]]['group']], "'{$status}'");
        }

        $this->assertSame('Cancelled', $rows[$ids['Cancelled']]['status']);
        $this->assertStringNotContainsString('Selected', $this->iwGet('', $me)->getContent());
        $this->assertStringNotContainsString('Rejected', $this->iwGet('', $me)->getContent());
    }

    public function test_another_organisations_interview_with_the_same_person_number_is_not_theirs_and_cannot_be_opened(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $stranger = $this->iwUser(['id' => 13], self::OTHER_ORG);

        $foreignJob = $this->iwPosting([], self::OTHER_ORG);
        $foreignApp = $this->iwApplication($foreignJob, [], self::OTHER_ORG);
        $foreign = $this->iwInterview($foreignApp, [12, 13], [], self::OTHER_ORG);

        $ownApp = $this->iwApplication($this->iwPosting());
        $own = $this->iwInterview($ownApp, [12]);

        $this->assertSame([$own], collect($this->iwGet('', $me)->json('data.interviews'))->pluck('interview_id')->all());
        $this->assertSame([$foreign], collect($this->iwGet('', $stranger)->json('data.interviews'))->pluck('interview_id')->all());

        // each is a stranger to the other's interview: the same 404, with the same body
        $this->assertSame($this->iwGet('/' . $foreign, $me)->getContent(), $this->iwGet('/' . $own, $stranger)->getContent());
        $this->assertSame(404, $this->iwGet('/' . $foreign, $me)->getStatusCode());
        $this->assertSame(404, $this->iwGet('/' . $own, $stranger)->getStatusCode());
        $this->assertSame(404, $this->iwGet('/' . $foreign . '/resume-link', $me)->getStatusCode());
    }

    public function test_an_application_that_is_gone_is_not_listed_and_a_deleted_interview_is_not_there(): void
    {
        $job = $this->iwPosting();
        $me = $this->iwUser();
        $gone = $this->iwApplication($job, ['deleted_at' => now()]);
        $kept = $this->iwApplication($job);

        $this->iwInterview($gone, [$me]);
        $deleted = $this->iwInterview($kept, [$me], ['deleted_at' => now()]);
        $alive = $this->iwInterview($kept, [$me], ['round_no' => 2]);

        $this->assertSame([$alive], collect($this->iwGet('', $me)->json('data.interviews'))->pluck('interview_id')->all());
        $this->assertSame(404, $this->iwGet('/' . $deleted, $me)->getStatusCode());
    }

    public function test_a_person_who_is_on_no_interview_gets_an_empty_list_not_an_error(): void
    {
        $me = $this->iwUser();

        $body = $this->iwGet('', $me)->assertOk()->json();

        $this->assertTrue($body['status']);
        $this->assertSame([], $body['data']['interviews']);
        $this->assertSame([0, false, ['upcoming' => 0, 'earlier' => 0]], [$body['data']['total'], $body['data']['has_more'], $body['data']['counts']]);
    }

    public function test_a_host_without_the_interview_tables_answers_an_empty_list_the_summary_a_zero_and_the_brief_a_404(): void
    {
        $me = $this->iwUser();

        foreach (['talent_interview_schedules', 'talent_job_applications'] as $table) {
            Schema::drop($table);
            $this->assertSame([], $this->iwGet('', $me)->assertOk()->json('data.interviews'), "without {$table}");
            $this->assertSame(404, $this->iwGet('/1', $me)->getStatusCode(), "without {$table}");
            $this->assertSame(404, $this->iwGet('/1/resume-link', $me)->getStatusCode(), "without {$table}");
            $this->assertSame(0, app(InterviewBrief::class)->upcomingCount(self::ORG, $me), "without {$table}");
        }
    }

    public function test_a_host_without_the_postings_table_lists_the_interview_with_no_role_named(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $app = $this->iwApplication($this->iwPosting());
        $id = $this->iwInterview($app, [12]);
        Schema::drop('talent_job_postings');

        $row = $this->iwGet('', $me)->assertOk()->json('data.interviews.0');

        $this->assertSame([$id, 'Aarav Shah', null], [$row['interview_id'], $row['candidate_name'], $row['job_title']]);
    }

    public function test_the_list_is_paged_at_thirty_and_the_search_narrows_by_name_or_role(): void
    {
        $maths = $this->iwPosting(['title' => 'Mathematics Teacher']);
        $art = $this->iwPosting(['title' => 'Art Coordinator']);
        $me = $this->iwUser();

        foreach (range(1, 35) as $n) {
            $this->iwInterview($this->iwApplication($maths, ['first_name' => 'Cand' . str_pad((string) $n, 2, '0', STR_PAD_LEFT), 'last_name' => 'Patel']), [$me], ['interview_date' => $this->iwDay(1 + $n) . ' 00:00:00']);
        }
        $this->iwInterview($this->iwApplication($art, ['first_name' => 'Zeenat', 'last_name' => 'Khan']), [$me], ['interview_date' => $this->iwDay(60) . ' 00:00:00']);

        $one = $this->iwGet('', $me)->assertOk()->json('data');
        $two = $this->iwGet('?page=2', $me)->assertOk()->json('data');

        $this->assertSame([30, 36, true, 1], [count($one['interviews']), $one['total'], $one['has_more'], $one['page']]);
        $this->assertSame([6, 36, false, 2], [count($two['interviews']), $two['total'], $two['has_more'], $two['page']]);
        $this->assertSame([], array_intersect(collect($one['interviews'])->pluck('interview_id')->all(), collect($two['interviews'])->pluck('interview_id')->all()), 'no row on two pages');
        $this->assertSame(30, $one['per_page']);

        $byName = $this->iwGet('?q=zeenat', $me)->json('data');
        $this->assertSame([1, 'Zeenat Khan'], [$byName['total'], $byName['interviews'][0]['candidate_name']]);

        $byRole = $this->iwGet('?q=' . urlencode('art coord'), $me)->json('data');
        $this->assertSame(1, $byRole['total']);

        $both = $this->iwGet('?q=' . urlencode('cand07 math'), $me)->json('data');
        $this->assertSame(1, $both['total']);
        $this->assertSame(0, $this->iwGet('?q=' . urlencode('cand07 art'), $me)->json('data.total'), 'every word must match the same row');

        $this->assertSame(0, $this->iwGet('?q=nobody', $me)->json('data.total'));
        $this->assertSame(1, $this->iwGet('?page=0', $me)->json('data.page'), 'a page below 1 is page 1');
        $this->assertSame([], $this->iwGet('?page=9', $me)->json('data.interviews'));
    }

    public function test_the_list_reaches_120_days_either_side_of_today_and_no_further(): void
    {
        $job = $this->iwPosting();
        $me = $this->iwUser();
        $inside = [-119, -1, 119];
        $outside = [-125, 125, 400];
        $made = [];

        foreach (array_merge($inside, $outside) as $offset) {
            $made[$offset] = $this->iwInterview($this->iwApplication($job), [$me], ['interview_date' => $this->iwDay($offset) . ' 00:00:00']);
        }

        $listed = collect($this->iwGet('', $me)->json('data.interviews'))->pluck('interview_id')->sort()->values()->all();

        $this->assertSame(collect($inside)->map(fn ($offset) => $made[$offset])->sort()->values()->all(), $listed);
    }

    public function test_today_is_the_organisations_own_day_and_not_the_servers(): void
    {
        // 20:00 UTC on the 26th is 01:30 on the 27th in India (the organisation's own calendar when it has set none): an interview dated the 26th is already behind, one dated the 27th is today
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-26 20:00:00', 'UTC'));

        try {
            $job = $this->iwPosting();
            $me = $this->iwUser(['id' => 12]);
            $yesterdayThere = $this->iwInterview($this->iwApplication($job), [12], ['interview_date' => '2026-12-26 00:00:00']);
            $todayThere = $this->iwInterview($this->iwApplication($job), [12], ['interview_date' => '2026-12-27 00:00:00']);

            $groups = collect($this->iwGet('', $me)->assertOk()->json('data.interviews'))->pluck('group', 'interview_id');

            $this->assertSame(['earlier', 'upcoming'], [$groups[$yesterdayThere], $groups[$todayThere]]);
            $this->assertSame(1, app(InterviewBrief::class)->upcomingCount(self::ORG, $me));
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_an_interview_that_has_already_ended_today_is_earlier_and_one_later_today_is_still_to_come(): void
    {
        // seen in a real browser run (26 Dec 2026): an interview that ended in the morning sat under "Upcoming" until midnight, carrying "Scorecard due"
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($this->iwDay(0) . ' 12:00:00', 'Asia/Kolkata'));
        $this->beforeApplicationDestroyed(fn () => \Carbon\Carbon::setTestNow());

        $job = $this->iwPosting();
        $me = $this->iwUser(['id' => 12]);
        $at = fn (string $time) => $this->iwInterview($this->iwApplication($job), [12], ['interview_date' => $this->iwDay(0) . ' 00:00:00', 'time' => $time, 'duration' => 30]);
        $endedMorning = $at('09:00:00');
        $endedJustNow = $at('11:20:00');
        $runningNow = $at('11:50:00');
        $laterToday = $at('15:00:00');
        $noTime = $at('');

        $groups = collect($this->iwGet('', $me)->assertOk()->json('data.interviews'))->pluck('group', 'interview_id');

        $this->assertSame(['earlier', 'earlier'], [$groups[$endedMorning], $groups[$endedJustNow]], 'ended today: behind');
        $this->assertSame(['upcoming', 'upcoming', 'upcoming'], [$groups[$runningNow], $groups[$laterToday], $groups[$noTime]], 'running, later today, or with no clock time: still to come');
        $this->assertSame(3, app(InterviewBrief::class)->upcomingCount(self::ORG, $me));
    }

    public function test_an_interview_with_no_date_yet_is_still_to_come_and_the_row_says_so_with_no_date(): void
    {
        $me = $this->iwUser();
        $id = $this->iwInterview($this->iwApplication($this->iwPosting()), [$me], ['interview_date' => null, 'time' => null]);

        $row = $this->iwGet('', $me)->assertOk()->json('data.interviews.0');

        $this->assertSame([$id, null, null, 'upcoming'], [$row['interview_id'], $row['date'], $row['time'], $row['group']]);
    }

    // ---- the brief (with the candidate pack stood in) ---------------------------------------------------------------------------------------------------------------

    public function test_an_interview_that_is_not_theirs_and_one_that_does_not_exist_are_the_same_404_with_the_same_body(): void
    {
        $this->swapPack(new StandInCandidatePackForMyInterviews($this->fakePack(1)));
        $me = $this->iwUser(['id' => 12]);
        $someoneElse = $this->iwUser(['id' => 13]);
        $app = $this->iwApplication($this->iwPosting());
        $theirs = $this->iwInterview($app, [13]);

        $notYours = $this->iwGet('/' . $theirs, $me);
        $missing = $this->iwGet('/987654', $me);

        $this->assertSame(404, $notYours->getStatusCode());
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame($missing->getContent(), $notYours->getContent(), 'not yours and not there cannot be told apart');
        $this->assertSame(['status' => false, 'message' => 'This interview was not found.'], $notYours->json());
        $this->assertStringContainsString('no-store', (string) $notYours->headers->get('Cache-Control'));

        // and the same for the resume link
        $this->assertSame($this->iwGet('/987654/resume-link', $me)->getContent(), $this->iwGet('/' . $theirs . '/resume-link', $me)->getContent());

        // the person it IS for gets it
        $this->assertSame(200, $this->iwGet('/' . $theirs, $someoneElse)->getStatusCode());
    }

    public function test_the_brief_is_the_interviews_facts_the_panels_names_and_the_pack_for_the_interviewer_audience(): void
    {
        $job = $this->iwPosting();
        $me = $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah', 'email' => 'meera.leak@leak.example.test', 'mobile' => '+91 90000 11111']);
        $colleague = $this->iwUser(['id' => 15, 'first_name' => 'Dev', 'last_name' => 'Patel', 'email' => 'dev.leak@leak.example.test']);
        $left = $this->iwUser(['id' => 16, 'first_name' => 'Gone', 'last_name' => 'Away', 'deleted_at' => now()]);
        $disabled = $this->iwUser(['id' => 17, 'first_name' => 'Switched', 'last_name' => 'Off', 'status' => 0]);
        $otherOrg = $this->iwUser(['id' => 18, 'first_name' => 'Elsewhere', 'last_name' => 'Person'], self::OTHER_ORG);
        $app = $this->iwApplication($job, ['first_name' => 'Aarav', 'last_name' => 'Shah']);

        $fake = new StandInCandidatePackForMyInterviews($this->fakePack($app));
        $this->swapPack($fake);

        $id = $this->iwInterview($app, [12, 15, 16, 17, 18], ['round_no' => 2, 'time' => '14:15:00', 'duration' => 60, 'location' => 'Room 7', 'additional_notes' => 'HR ONLY: the notes']);

        $response = $this->iwGet('/' . $id, $me)->assertOk();
        $data = $response->json('data');

        $this->assertSame(['interview', 'candidate_pack', 'my_scorecard', 'others', 'feedback_state'], array_keys($data));
        $this->assertSame([null, null, 'not_available_yet'], [$data['my_scorecard'], $data['others'], $data['feedback_state']]);

        $this->assertSame([
            'id' => $id,
            'interview_no' => 2,
            'date' => $this->iwDay(3),
            'time' => '14:15',
            'duration_minutes' => 60,
            'status' => 'Scheduled',
            'status_key' => 'scheduled',
            'location' => 'Room 7',
            'panel' => [['name' => 'Meera Shah', 'is_me' => true], ['name' => 'Dev Patel', 'is_me' => false]],
            'mode' => null,
            'meeting_link' => null,
            'instructions' => null,
        ], $data['interview'], 'live, enabled people of this organisation only; a deleted, a disabled and a foreign person are not named');

        // the pack was asked for exactly this application, in this organisation, for the interviewer, as this viewer
        $this->assertSame([[$app, self::ORG, CandidatePack::INTERVIEWER, 12]], $fake->calls);
        $this->assertSame('interviewer', $data['candidate_pack']['audience']);
        $this->assertSame('Aarav Shah', $data['candidate_pack']['application']['name']);

        // no e-mail, mobile, login name or HR note of anybody anywhere in it
        foreach (['meera.leak', 'dev.leak', '90000 11111', 'login', 'HR ONLY', 'Gone Away', 'Switched', 'Elsewhere'] as $needle) {
            $this->assertStringNotContainsString($needle, $response->getContent(), $needle);
        }

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_brief_takes_the_stored_resume_address_the_decisions_reason_and_its_decider_out_of_whatever_the_pack_says(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $app = $this->iwApplication($this->iwPosting());
        $id = $this->iwInterview($app, [12]);

        // a pack that (wrongly) carries what only HR may hold, as an HR pack would
        $pack = $this->fakePack($app);
        $pack['resume'] = ['has_file' => true, 'url' => self::PUBLIC_RESUME];
        $pack['verdict'] = ['value' => 'advance', 'label' => 'Move to interview', 'reason' => 'REASON-OF-THE-DECISION', 'source' => 'person', 'by' => 'Decider Name', 'at' => '2026-12-20 10:00:00'];
        $this->swapPack(new StandInCandidatePackForMyInterviews($pack));

        $response = $this->iwGet('/' . $id, $me)->assertOk();
        $brief = $response->json('data.candidate_pack');

        $this->assertSame(['has_file' => true], $brief['resume']);
        $this->assertSame(['value' => 'advance', 'label' => 'Move to interview'], $brief['verdict']);

        foreach ([self::PUBLIC_RESUME, 'store.example.test', 'hp_resume', 'REASON-OF-THE-DECISION', 'Decider Name', 'source', '"by"'] as $needle) {
            $this->assertStringNotContainsString($needle, $response->getContent(), $needle);
        }
    }

    public function test_a_host_that_has_not_run_the_verdict_migration_has_no_decision_to_show(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $app = $this->iwApplication($this->iwPosting());
        $id = $this->iwInterview($app, [12]);
        $pack = $this->fakePack($app);
        $pack['verdict'] = null;
        $this->swapPack(new StandInCandidatePackForMyInterviews($pack));

        $this->assertNull($this->iwGet('/' . $id, $me)->assertOk()->json('data.candidate_pack.verdict'));
    }

    public function test_the_pack_cannot_hand_an_interviewer_a_pack_built_for_somebody_else_and_a_missing_application_is_a_404(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $app = $this->iwApplication($this->iwPosting());
        $id = $this->iwInterview($app, [12]);

        $hr = $this->fakePack($app);
        $hr['audience'] = 'hr';
        $this->swapPack(new StandInCandidatePackForMyInterviews($hr));
        $this->assertSame(500, $this->iwGet('/' . $id, $me)->getStatusCode(), 'failed closed: an HR pack is never sent to an interviewer');

        $this->swapPack(new StandInCandidatePackForMyInterviews(null));
        $this->assertSame(404, $this->iwGet('/' . $id, $me)->getStatusCode());
    }

    public function test_a_cancelled_interview_is_still_readable_and_says_cancelled_and_the_packs_status_words_are_the_interviews_states_only(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $app = $this->iwApplication($this->iwPosting());
        $id = $this->iwInterview($app, [12], ['status' => 'Cancelled', 'cancel_reason' => 'REASON-HR-GAVE']);

        $pack = $this->fakePack($app);
        $pack['interviews'] = [
            ['interview_no' => 1, 'date' => $this->iwDay(-9), 'time' => '10:00', 'status' => 'Selected', 'is_mine' => false],
            ['interview_no' => 2, 'date' => $this->iwDay(3), 'time' => '10:30', 'status' => 'Cancelled', 'is_mine' => true],
            ['interview_no' => 3, 'date' => $this->iwDay(4), 'time' => '10:30', 'status' => 'Scheduled', 'is_mine' => false],
            ['interview_no' => 4, 'date' => $this->iwDay(-2), 'time' => '10:30', 'status' => 'Rejected', 'is_mine' => false],
        ];
        $this->swapPack(new StandInCandidatePackForMyInterviews($pack));

        $response = $this->iwGet('/' . $id, $me)->assertOk();

        $this->assertSame(['Cancelled', 'cancelled'], [$response->json('data.interview.status'), $response->json('data.interview.status_key')]);
        $this->assertSame(['Completed', 'Cancelled', 'Scheduled', 'Completed'], collect($response->json('data.candidate_pack.interviews'))->pluck('status')->all());
        $this->assertStringNotContainsString('REASON-HR-GAVE', $response->getContent());
        $this->assertStringNotContainsString('Selected', $response->getContent());
        $this->assertStringNotContainsString('Rejected', $response->getContent());
    }

    public function test_the_facts_of_wave_two_are_carried_when_the_host_has_them_and_null_when_it_has_not(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $app = $this->iwApplication($this->iwPosting());
        $this->swapPack(new StandInCandidatePackForMyInterviews($this->fakePack($app)));
        $id = $this->iwInterview($app, [12]);

        $before = $this->iwGet('/' . $id, $me)->assertOk()->json('data.interview');
        $this->assertSame([null, null, null], [$before['mode'], $before['meeting_link'], $before['instructions']]);

        $this->iwAddWaveTwoColumns();
        DB::table('talent_interview_schedules')->where('id', $id)->update(['mode' => 'video', 'meeting_link' => 'https://meet.example.test/abc', 'instructions' => 'Ask about lesson plans.', 'additional_notes' => 'HR-ONLY-NOTE']);

        $response = $this->iwGet('/' . $id, $me)->assertOk();

        $this->assertSame(['video', 'https://meet.example.test/abc', 'Ask about lesson plans.'], [$response->json('data.interview.mode'), $response->json('data.interview.meeting_link'), $response->json('data.interview.instructions')]);
        $this->assertStringNotContainsString('HR-ONLY-NOTE', $response->getContent(), 'additional_notes is HR\'s and is never read');
    }

    public function test_the_brief_never_reads_a_column_the_host_does_not_have(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $app = $this->iwApplication($this->iwPosting());
        $this->swapPack(new StandInCandidatePackForMyInterviews($this->fakePack($app)));
        $id = $this->iwInterview($app, [12]);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->iwGet('/' . $id, $me)->assertOk();

        $onSchedules = array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'talent_interview_schedules') && ! preg_match('/sqlite_master|pragma/i', $sql)));
        $this->assertNotEmpty($onSchedules, 'the interview was read');

        foreach ($onSchedules as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\b(mode|meeting_link|instructions)\b/', $sql, 'a column that is not on this host must not be selected: ' . $sql);
            $this->assertStringNotContainsString('additional_notes', $sql);
            $this->assertDoesNotMatchRegularExpression('/select\s+\*/i', $sql, 'never select *: ' . $sql);
        }
    }

    // ---- the sentinel scan, with the real pack ----------------------------------------------------------------------------------------------------------------------

    public function test_nothing_an_interviewer_may_not_see_is_anywhere_in_the_brief_with_the_real_pack(): void
    {
        // a host that has run the shortlist migration, and the other tables the pack reads
        Schema::table('talent_job_applications', function ($t) {
            foreach (['shortlist_verdict' => 16, 'shortlist_source' => 8, 'shortlist_reason' => 500] as $column => $length) {
                $t->string($column, $length)->nullable();
            }
            $t->unsignedBigInteger('shortlist_by')->nullable();
            $t->dateTime('shortlist_at')->nullable();
        });
        Schema::create('talent_offers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('status', 100)->nullable();
            $t->decimal('salary', 12, 2)->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_evaluation_form', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->unsignedBigInteger('panel_id')->nullable();
            $t->text('evaluation_criteria')->nullable();
            $t->string('recommendation', 40)->nullable();
            $t->text('key_strengths')->nullable();
            $t->text('areas_of_concern')->nullable();
            $t->text('additional_comments')->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_screening_results', function ($t) {
            $t->id();
            $t->unsignedBigInteger('candidate_id')->nullable();
            $t->text('strengths')->nullable();
            $t->text('skill_gaps')->nullable();
            $t->integer('competency_match')->nullable();
            $t->string('cultural_fit', 100)->nullable();
            $t->string('predicted_success', 100)->nullable();
            $t->integer('overall_fit_score')->nullable();
            $t->integer('ranking_score')->nullable();
            $t->text('recommendation')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $recruiter = $this->iwUser(['first_name' => 'Recruiter', 'last_name' => 'SENTINEL-RECRUITER']);
        $decider = $this->iwUser(['first_name' => 'Decider', 'last_name' => 'SENTINEL-DECIDER']);
        $me = $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah', 'email' => 'SENTINEL-INTERVIEWER-EMAIL@leak.example.test', 'mobile' => 'SENTINEL-INTERVIEWER-MOBILE']);
        $colleague = $this->iwUser(['id' => 15, 'first_name' => 'Dev', 'last_name' => 'Patel', 'email' => 'SENTINEL-COLLEAGUE-EMAIL@leak.example.test', 'mobile' => 'SENTINEL-COLLEAGUE-MOBILE']);

        $job = $this->iwPosting(['title' => 'Mathematics Teacher']);
        $app = $this->iwApplication($job, [
            'first_name' => 'Aarav', 'last_name' => 'Shah', 'email' => 'SENTINEL-CANDIDATE-EMAIL@leak.example.test', 'mobile' => 'SENTINEL-CANDIDATE-MOBILE', 'expected_salary' => 987654.32,
            'resume_path' => self::PUBLIC_RESUME, 'recruiter_id' => $recruiter, 'experience' => '6 years', 'education' => 'M.Sc. Mathematics', 'skills' => 'Algebra, Calculus',
            'shortlist_verdict' => 'advance', 'shortlist_source' => 'person', 'shortlist_reason' => 'SENTINEL-VERDICT-REASON', 'shortlist_by' => $decider, 'shortlist_at' => now(),
        ]);
        $other = $this->iwApplication($job, ['first_name' => 'Zoltan', 'last_name' => 'SENTINEL-OTHER-CANDIDATE', 'email' => 'SENTINEL-OTHER-EMAIL@leak.example.test']);

        $id = $this->iwInterview($app, [12, 15], ['round_no' => 2, 'additional_notes' => 'SENTINEL-HR-NOTE', 'feedback' => 'SENTINEL-SCHEDULE-FEEDBACK', 'cancel_reason' => 'SENTINEL-CANCEL-REASON', 'panel_id' => 5]);
        $this->iwInterview($app, [15], ['round_no' => 1, 'status' => 'Selected', 'interview_date' => $this->iwDay(-8) . ' 00:00:00', 'additional_notes' => 'SENTINEL-EARLIER-NOTE', 'panel_id' => 5]);
        $this->iwInterview($other, [15], ['round_no' => 1, 'additional_notes' => 'SENTINEL-OTHER-INTERVIEW-NOTE']);

        DB::table('talent_offers')->insert(['application_id' => $app, 'status' => 'SENTINEL-OFFER-STATUS', 'salary' => 123456.78, 'sub_institute_id' => self::ORG]);
        DB::table('talent_evaluation_form')->insert(['job_id' => $job, 'candidate_id' => $app, 'panel_id' => 5, 'additional_comments' => 'SENTINEL-OTHER-INTERVIEWER-SCORECARD', 'key_strengths' => 'SENTINEL-OTHER-STRENGTHS', 'notes' => 'SENTINEL-EVALUATION-NOTES', 'recommendation' => 'SENTINEL-RECOMMENDATION', 'sub_institute_id' => self::ORG]);
        DB::table('talent_evaluation_form')->insert(['job_id' => $job, 'candidate_id' => $other, 'panel_id' => 6, 'additional_comments' => 'SENTINEL-OTHER-CANDIDATE-SCORECARD', 'sub_institute_id' => self::ORG]);
        DB::table('talent_screening_results')->insert([
            'candidate_id' => $app, 'strengths' => json_encode(['Clear lesson plans']), 'skill_gaps' => json_encode(['No classroom technology']), 'competency_match' => 71, 'cultural_fit' => 'SENTINEL-CULTURAL-FIT',
            'predicted_success' => 'SENTINEL-PREDICTED', 'overall_fit_score' => 4242, 'ranking_score' => 4343, 'recommendation' => 'SENTINEL-AI-RECOMMENDATION', 'sub_institute_id' => self::ORG,
        ]);


        $response = $this->iwGet('/' . $id, $me)->assertOk();
        $json = $response->getContent();
        $data = $response->json('data');

        // the real pack answered, for the interviewer
        $this->assertSame('interviewer', $data['candidate_pack']['audience']);
        $this->assertSame(['Aarav Shah', 'Mathematics Teacher', '6 years'], [$data['candidate_pack']['application']['name'], $data['candidate_pack']['application']['job_title'], $data['candidate_pack']['application']['profile']['experience']]);
        $this->assertSame(['Clear lesson plans'], $data['candidate_pack']['screening']['summary']['strengths']);
        $this->assertSame(['value' => 'advance', 'label' => 'Move to interview'], $data['candidate_pack']['verdict'], 'the decision, but not its reason or its decider');
        $this->assertSame(['has_file' => true], $data['candidate_pack']['resume']);
        $this->assertSame([['Meera Shah', true], ['Dev Patel', false]], collect($data['interview']['panel'])->map(fn ($p) => [$p['name'], $p['is_me']])->all());
        $this->assertSame([true, false], collect($data['candidate_pack']['interviews'])->sortByDesc('interview_no')->pluck('is_mine')->values()->all(), 'interview 2 is mine, interview 1 is not');

        // THE SCAN: every value planted in an HR-only place, and every shape of the stored resume address
        foreach ([
            'SENTINEL-CANDIDATE-EMAIL', 'SENTINEL-CANDIDATE-MOBILE', '987654', 'SENTINEL-RECRUITER', 'SENTINEL-DECIDER', 'SENTINEL-VERDICT-REASON', 'SENTINEL-HR-NOTE', 'SENTINEL-SCHEDULE-FEEDBACK',
            'SENTINEL-CANCEL-REASON', 'SENTINEL-EARLIER-NOTE', 'SENTINEL-OTHER-INTERVIEW-NOTE', 'SENTINEL-OFFER-STATUS', '123456', 'SENTINEL-OTHER-INTERVIEWER-SCORECARD', 'SENTINEL-OTHER-STRENGTHS',
            'SENTINEL-EVALUATION-NOTES', 'SENTINEL-RECOMMENDATION', 'SENTINEL-OTHER-CANDIDATE', 'SENTINEL-OTHER-EMAIL', 'SENTINEL-OTHER-CANDIDATE-SCORECARD', 'SENTINEL-CULTURAL-FIT', 'SENTINEL-PREDICTED',
            'SENTINEL-AI-RECOMMENDATION', 'SENTINEL-INTERVIEWER-EMAIL', 'SENTINEL-INTERVIEWER-MOBILE', 'SENTINEL-COLLEAGUE-EMAIL', 'SENTINEL-COLLEAGUE-MOBILE', 'Zoltan',
            self::PUBLIC_RESUME, 'store.example.test', 'hp_resume', 'resume_6_Aarav', '4242', '4343', 'expected_salary', 'recruiter', 'consent',
        ] as $needle) {
            $this->assertStringNotContainsString($needle, $json, "the brief must not contain {$needle}");
        }

        // the keys of an HR pack are not there either
        foreach (['"email"', '"mobile"', '"offer"', '"scorecards"', '"history"', '"composite"', '"percent"', '"score"', '"pass_percent"', '"answers"', '"by"', '"reason"', '"source"'] as $key) {
            $this->assertStringNotContainsString($key, $json, $key);
        }

        // the one interview the candidate had earlier says Completed, not the decision word written on it
        $this->assertContains('Completed', collect($data['candidate_pack']['interviews'])->pluck('status')->all());
        $this->assertStringNotContainsString('Selected', $json);
    }

    // ---- the resume link --------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_resume_link_is_a_signed_address_made_from_the_application_row_and_never_the_stored_public_one(): void
    {
        Storage::fake('digitalocean');
        Storage::disk('digitalocean')->put('public/hp_resume/resume_6_Aarav__Shah.pdf', 'pdf bytes');

        $me = $this->iwUser(['id' => 12]);
        $app = $this->iwApplication($this->iwPosting(), ['resume_path' => self::PUBLIC_RESUME]);
        $id = $this->iwInterview($app, [12]);

        $response = $this->iwGet('/' . $id . '/resume-link', $me)->assertOk();
        $data = $response->json('data');

        $this->assertSame(['url', 'expires_at'], array_keys($data));
        $this->assertStringContainsString('public/hp_resume/resume_6_Aarav__Shah.pdf', $data['url']);
        $this->assertStringContainsString('expiration=', $data['url'], 'it is the store\'s signed address');
        $this->assertStringNotContainsString('store.example.test', $data['url'], 'never the stored public address');
        $this->assertNotSame(self::PUBLIC_RESUME, $data['url']);

        // it works for five minutes
        $expires = \Carbon\Carbon::parse($data['expires_at']);
        $this->assertEqualsWithDelta(5 * 60, now()->diffInSeconds($expires, false), 5);
        preg_match('/expiration=(\d+)/', $data['url'], $stamp);
        $this->assertEqualsWithDelta($expires->getTimestamp(), (int) $stamp[1], 1);

        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
        $this->assertStringNotContainsString('store.example.test', $response->getContent());
    }

    public function test_nothing_in_the_request_chooses_which_file_is_signed(): void
    {
        Storage::fake('digitalocean');
        Storage::disk('digitalocean')->put('public/hp_resume/resume_6_Aarav__Shah.pdf', 'mine');
        Storage::disk('digitalocean')->put('public/hp_resume/resume_6_Someone__Else.pdf', 'not mine');
        Storage::disk('digitalocean')->put('private/secret.pdf', 'secret');

        $me = $this->iwUser(['id' => 12]);
        $id = $this->iwInterview($this->iwApplication($this->iwPosting(), ['resume_path' => self::PUBLIC_RESUME]), [12]);

        foreach ([
            ['public/hp_resume/resume_6_Someone__Else.pdf', '../private/secret.pdf'],
            ['https://evil.example.test/x.pdf', '999'],
        ] as [$first, $second]) {
            $query = http_build_query(['key' => $first, 'path' => $second, 'file' => $first, 'resume' => $second, 'url' => $first, 'resume_path' => $second, 'application_id' => $second, 'id' => $second, 'token' => 'x']);

            $url = $this->iwGet('/' . $id . '/resume-link?' . $query, $me)->assertOk()->json('data.url');

            $this->assertStringContainsString('resume_6_Aarav__Shah.pdf', $url);
            $this->assertStringNotContainsString('Someone', $url);
            $this->assertStringNotContainsString('secret', $url);
            $this->assertStringNotContainsString('evil', $url);
        }
    }

    public function test_the_resume_link_is_limited_to_twenty_requests_in_ten_minutes_per_person(): void
    {
        $me = $this->iwUser(['id' => 12]);
        $other = $this->iwUser(['id' => 13]);

        // an interview that does not exist is a 404, and every request counts (a loop of bad requests is a loop)
        foreach (range(1, 20) as $n) {
            $this->assertSame(404, $this->iwGet('/777/resume-link', $me)->getStatusCode(), "request {$n}");
        }

        $limited = $this->iwGet('/777/resume-link', $me);
        $this->assertSame(429, $limited->getStatusCode());
        $this->assertSame(0, $limited->json('status'));
        $this->assertNotNull($limited->headers->get('Retry-After'));

        // another person is not held up, and the list and the brief are not limited at all
        $this->assertSame(404, $this->iwGet('/777/resume-link', $other)->getStatusCode());
        $this->assertSame(200, $this->iwGet('', $me)->getStatusCode());
        $this->assertSame(404, $this->iwGet('/777', $me)->getStatusCode());
    }

    public function test_a_person_who_is_not_on_the_interview_cannot_get_a_link_and_asking_creates_nothing(): void
    {
        Storage::fake('digitalocean');
        Storage::disk('digitalocean')->put('public/hp_resume/resume_6_Aarav__Shah.pdf', 'pdf bytes');

        $me = $this->iwUser(['id' => 12]);
        $stranger = $this->iwUser(['id' => 99]);
        $foreigner = $this->iwUser(['id' => 12 + 1000], self::OTHER_ORG);
        $id = $this->iwInterview($this->iwApplication($this->iwPosting(), ['resume_path' => self::PUBLIC_RESUME]), [12, 1012]);

        $this->assertSame(200, $this->iwGet('/' . $id . '/resume-link', $me)->getStatusCode());

        foreach ([$stranger, $foreigner] as $person) {
            $response = $this->iwGet('/' . $id . '/resume-link', $person);

            $this->assertSame(404, $response->getStatusCode());
            $this->assertSame(['status' => false, 'message' => 'This interview was not found.'], $response->json());
            $this->assertStringNotContainsString('hp_resume', $response->getContent());
        }

        $this->assertSame(404, $this->iwGet('/55555/resume-link', $me)->getStatusCode());
    }

    public function test_a_resume_that_cannot_be_handed_out_is_a_404_with_a_sentence_never_a_500(): void
    {
        Storage::fake('digitalocean');
        $me = $this->iwUser(['id' => 12]);
        $job = $this->iwPosting();
        $sentence = 'The resume could not be opened. It may not be on file. Ask HR for it.';

        $cases = [
            'no resume on file' => null,
            'blank' => '   ',
            'not under the resume folder' => 'https://store.example.test/public/other_folder/resume.pdf',
            'a traversal' => 'https://store.example.test/public/hp_resume/../secret.pdf',
            'an address with no file' => 'https://store.example.test/public/hp_resume/',
            'plain text' => 'see attachment',
            'not on the store' => 'https://store.example.test/public/hp_resume/resume_missing.pdf',
        ];

        foreach ($cases as $name => $stored) {
            $id = $this->iwInterview($this->iwApplication($job, ['resume_path' => $stored]), [12]);

            $response = $this->iwGet('/' . $id . '/resume-link', $me);

            $this->assertSame(404, $response->getStatusCode(), $name);
            $this->assertSame(['status' => false, 'message' => $sentence], $response->json(), $name);
        }
    }

    public function test_a_store_that_cannot_sign_is_a_404_with_a_sentence_and_not_a_500(): void
    {
        $disk = Storage::fake('digitalocean');
        $disk->put('public/hp_resume/resume_6_Aarav__Shah.pdf', 'pdf bytes');
        $disk->buildTemporaryUrlsUsing(fn () => throw new \RuntimeException('This driver does not support creating temporary URLs.'));

        $me = $this->iwUser(['id' => 12]);
        $id = $this->iwInterview($this->iwApplication($this->iwPosting(), ['resume_path' => self::PUBLIC_RESUME]), [12]);

        $response = $this->iwGet('/' . $id . '/resume-link', $me);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString('driver', $response->getContent(), 'the store\'s own words are not shown');
    }

    public function test_the_key_is_made_only_from_a_file_name_under_the_resume_folder(): void
    {
        foreach ([
            ['https://store.example.test/public/hp_resume/resume_6_Aarav__Shah.pdf', 'public/hp_resume/resume_6_Aarav__Shah.pdf'],
            ['https://cdn.example.test/bucket/public/hp_resume/resume_6_x.docx', 'public/hp_resume/resume_6_x.docx'],
            ['https://store.example.test/public/hp_resume/resume%206%20Asha.pdf', 'public/hp_resume/resume 6 Asha.pdf'],
            ['https://store.example.test/public/hp_resume/resume 6 Asha.pdf', 'public/hp_resume/resume 6 Asha.pdf'],
            ['/public/hp_resume/resume_6_x.pdf', 'public/hp_resume/resume_6_x.pdf'],
            ['https://store.example.test/public/hp_resume/a..b.pdf', 'public/hp_resume/a..b.pdf'],
            ['https://store.example.test/public/hp_resume/x.pdf?download=1', 'public/hp_resume/x.pdf'],
            [null, null],
            ['', null],
            ['https://store.example.test/public/hp_resume/', null],
            ['https://store.example.test/public/hp_resume', null],
            ['https://store.example.test/public/hp_resume/../secret.pdf', null],
            ['https://store.example.test/public/hp_resume/%2e%2e', null],
            ['https://store.example.test/public/hp_resume/%2E', null],
            ['https://store.example.test/public/hp_resume/sub/x.pdf', null],
            ['https://store.example.test/private/hp_resume/x.pdf', null],
            ['https://store.example.test/x.pdf', null],
            ['https://store.example.test/public/hp_resume/x%00.pdf', null],
            ['https://store.example.test/public/hp_resume/x%5Cy.pdf', null],
            ['not an address', null],
        ] as [$stored, $expected]) {
            $this->assertSame($expected, InterviewBrief::resumeKey($stored), (string) $stored);
        }
    }

    public function test_a_store_that_cannot_be_asked_still_signs(): void
    {
        $disk = Storage::fake('digitalocean');
        $me = $this->iwUser(['id' => 12]);
        $id = $this->iwInterview($this->iwApplication($this->iwPosting(), ['resume_path' => self::PUBLIC_RESUME]), [12]);

        // the file is not on the fake store, so a store that CAN answer says no: 404 ...
        $this->assertSame(404, $this->iwGet('/' . $id . '/resume-link', $me)->getStatusCode());

        // ... and a store that cannot answer at all (network) is not a reason to refuse: signing is arithmetic on the key
        $broken = \Mockery::mock($disk)->makePartial();
        $broken->shouldReceive('exists')->andThrow(new \RuntimeException('connection reset'));
        Storage::set('digitalocean', $broken);

        $this->assertSame(200, $this->iwGet('/' . $id . '/resume-link', $me)->getStatusCode());
    }

    // ---- the summary ------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_summary_counts_the_interviews_still_to_come_and_the_list_agrees(): void
    {
        // 06:00 on the organisation's own day: an interview of today that ended is behind, one later today is still to come
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($this->iwDay(0) . ' 06:00:00', 'Asia/Kolkata'));
        $this->beforeApplicationDestroyed(fn () => \Carbon\Carbon::setTestNow());

        $this->iwAddMyTalentTables();
        $job = $this->iwPosting();
        $me = $this->iwUser(['id' => 12]);
        $this->iwUser(['id' => 112]);

        $this->iwInterview($this->iwApplication($job), [12], ['interview_date' => $this->iwDay(2) . ' 00:00:00']);
        $this->iwInterview($this->iwApplication($job), '"12,15"', ['interview_date' => $this->iwDay(0) . ' 00:00:00']);
        $this->iwInterview($this->iwApplication($job), [12], ['interview_date' => $this->iwDay(5) . ' 00:00:00', 'status' => 'Cancelled']);
        $this->iwInterview($this->iwApplication($job), [12], ['interview_date' => $this->iwDay(-4) . ' 00:00:00']);
        $this->iwInterview($this->iwApplication($job), [12], ['interview_date' => $this->iwDay(-9) . ' 00:00:00', 'status' => 'Completed']);
        $this->iwInterview($this->iwApplication($job), [112], ['interview_date' => $this->iwDay(2) . ' 00:00:00']);
        $this->iwInterview($this->iwApplication($job, [], self::OTHER_ORG), [12], ['interview_date' => $this->iwDay(2) . ' 00:00:00'], self::OTHER_ORG);

        $summary = $this->withHeaders($this->iwAs($me))->getJson('/api/me/talent/summary');

        $this->assertSame(200, $summary->getStatusCode());
        $this->assertSame(['upcoming' => 2, 'feedback_due' => 0], $summary->json('data.interviews'));   // wave 2 adds `feedback_due` (0 here: the host has no scorecards yet)
        $this->assertSame(2, $this->iwGet('', $me)->json('data.counts.upcoming'));

        $nobody = $this->iwUser();
        $this->assertSame(['upcoming' => 0, 'feedback_due' => 0], $this->withHeaders($this->iwAs($nobody))->getJson('/api/me/talent/summary')->json('data.interviews'));
    }

    public function test_the_summary_is_still_answered_when_the_interview_tables_are_not_there_or_the_count_fails(): void
    {
        $this->iwAddMyTalentTables();
        $me = $this->iwUser();

        Schema::drop('talent_interview_schedules');
        $this->assertSame(['upcoming' => 0, 'feedback_due' => 0], $this->withHeaders($this->iwAs($me))->getJson('/api/me/talent/summary')->assertOk()->json('data.interviews'));

        // a count that throws costs the summary one number, never the whole page
        $this->app->instance(InterviewBrief::class, new class extends InterviewBrief {
            public function upcomingCount(int $tenantId, int $userId): int
            {
                throw new \RuntimeException('boom');
            }
        });
        $summary = $this->withHeaders($this->iwAs($me))->getJson('/api/me/talent/summary');

        $this->assertSame(200, $summary->getStatusCode());
        $this->assertSame(['upcoming' => 0, 'feedback_due' => 0], $summary->json('data.interviews'));
        $this->assertSame(0, $summary->json('data.internal_jobs_open'));
    }

    public function test_the_summary_keeps_every_key_it_had_and_adds_one(): void
    {
        $this->iwAddMyTalentTables();
        $me = $this->iwUser();

        $data = $this->withHeaders($this->iwAs($me))->getJson('/api/me/talent/summary')->assertOk()->json('data');

        $this->assertSame(['onboarding', 'exit', 'internal_jobs_open', 'interviews'], array_keys($data));
        $this->assertTrue(method_exists(MyTalentController::class, 'summary'));
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------------------------------------------------------

    private function swapPack(object $pack): void
    {
        $this->app->instance(CandidatePack::class, $pack);
    }

    /**
     * A pack in the shape of Appendix A for the interviewer audience (what CandidatePack answers), for the tests that stand it in.
     *
     * @return array<string, mixed>
     */
    private function fakePack(int $applicationId): array
    {
        return [
            'pack_version' => 1,
            'audience' => 'interviewer',
            'generated_at' => '2026-12-26T10:00:00+00:00',
            'application' => [
                'id' => $applicationId, 'name' => 'Aarav Shah', 'job_title' => 'Mathematics Teacher', 'department' => 'Science', 'applied_on' => $this->iwDay(-10), 'stage' => 'Interview',
                'profile' => ['experience' => '6 years', 'education' => 'M.Sc.', 'skills' => ['Algebra'], 'certifications' => [], 'current_location' => 'Surat', 'employment_type' => 'Full-Time'],
            ],
            'resume' => ['has_file' => true],
            'screening' => ['summary' => ['strengths' => ['Clear plans'], 'gaps' => ['No ICT']]],
            'assessment' => [
                'rounds_total' => 1, 'complete' => true,
                'rounds' => [[
                    'round_no' => 1, 'name' => 'Subject test', 'kind' => 'competency', 'state' => 'graded', 'band' => 'meets',
                    'competencies' => [['competency_id' => 7, 'name' => 'Problem solving', 'required_level' => 3, 'level' => 2, 'gap' => 1, 'mandatory' => true]],
                    'probes' => [['competency' => 'Problem solving', 'topics' => ['Breaks a problem into steps']]],
                ]],
            ],
            'verdict' => ['value' => null, 'label' => 'No decision yet', 'reason' => null],
            'interviews' => [['interview_no' => 1, 'date' => $this->iwDay(3), 'time' => '10:30', 'status' => 'Scheduled', 'is_mine' => true]],
        ];
    }
}

/** A stand-in for CandidatePack (the container hands it out wherever `app(CandidatePack::class)` is asked). Records what it was asked. */
class StandInCandidatePackForMyInterviews
{
    /** @var list<array{0:int, 1:int, 2:string, 3:?int}> */
    public array $calls = [];

    /** @param  array<string, mixed>|null  $pack */
    public function __construct(private readonly ?array $pack)
    {
    }

    public function for(int $applicationId, int $tenantId, string $audience, ?int $viewerUserId = null): ?array
    {
        $this->calls[] = [$applicationId, $tenantId, $audience, $viewerUserId];

        return $this->pack;
    }
}
