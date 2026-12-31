<?php

namespace Tests\Feature\Talent;

use App\Http\Middleware\EnsureCurrentEmployee;
use App\Services\Attendance\ShiftSchema;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * THE ACCESS GATE OF AN EXIT (S2 / E, 30 Dec 2026): `EnsureCurrentEmployee`, the one global middleware that looks at the owner of every bearer token, with REAL Sanctum tokens on the world of
 * My Talent (in-memory sqlite, the clock frozen at 21 Dec 2026 10:00 UTC = 15:30 the same day on the organisation's clock).
 *
 *   an active person, no token, an unknown token          the gate says nothing (other layers decide), and an active person costs ONE query: the token's own;
 *   status other than 1, or deleted                       401 `login_switched_off` on EVERY route (a status-0 person's old token used to open `/api/my-hr/*` and every controller that
 *                                                         looks the token up with Sanctum itself: the gate asks the token's owner, whatever the route uses);
 *   Door 1 (last working day passed, window running)      403 `former_employee` with the sentence and both dates, except the payslips and documents (ExitAccessRules);
 *   Door 2 (window over)                                  401 on every route, the allowed ones too;
 *   a group delegate                                      never closed (it is switched off on purpose);
 *   a database failure inside the gate                    the request goes on (the layers behind still apply) and the failure is reported.
 */
class EnsureCurrentEmployeeTest extends TestCase
{
    use BuildsMyTalentWorld;

    private EnsureCurrentEmployee $gate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
            $t->date('relieving_date')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        ShiftSchema::flush();

        $this->gate = new EnsureCurrentEmployee();
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        ShiftSchema::flush();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: array<string, mixed>} the HTTP status the request ends with, and the JSON the gate answered ([] when it let the request through) */
    private function through(string $method, string $uri, ?string $token, bool $asInput = false): array
    {
        $request = Request::create($uri, $method, $asInput && $token !== null ? ['token' => $token] : []);
        $request->headers->set('Accept', 'application/json');
        if (! $asInput && $token !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

        $response = $this->gate->handle($request, fn () => new Response('went through', 200));

        return [$response->getStatusCode(), $response->getStatusCode() === 200 ? [] : (array) json_decode($response->getContent(), true)];
    }

    private function left(string $date, array $over = []): string
    {
        $user = $this->mtUser($over + ['terminated_date' => $date, 'first_name' => 'Leaver', 'last_name' => 'Left']);

        return $this->mtToken($user);
    }

    // ── a gate that costs nothing for the people who work here ──────────────────────────────────────────────────────────────────

    public function test_an_active_person_goes_through_on_every_kind_of_route_and_costs_one_query(): void
    {
        $token = $this->mtToken($this->mtUser());

        $this->through('GET', '/api/me/talent/interviews', $token);   // the first call of a process may learn the schema; the count below is the steady state
        DB::flushQueryLog();
        DB::enableQueryLog();
        [$status] = $this->through('GET', '/api/me/talent/interviews', $token);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame(200, $status);
        $this->assertCount(1, $queries, 'one read: the token joined to its owner. No clock, no policy lookup, no second query for somebody who works here');
        $this->assertSame(200, $this->through('POST', '/api/offboarding/cases', $token)[0]);
    }

    public function test_no_token_a_wrong_token_and_an_expired_token_are_not_the_gates_business(): void
    {
        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', null)[0], 'no token: the route\'s own authentication decides');
        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', '999|nonsense')[0], 'a token that does not exist');

        $user = $this->mtUser(['status' => 0]);
        $token = $this->mtToken($user);
        [$id] = explode('|', $token);
        $this->assertSame(401, $this->through('GET', '/api/x', $token)[0]);
        $this->assertSame(200, $this->through('GET', '/api/x', $id . '|wrongsecret')[0], 'a token whose secret is wrong is not a token: it never reveals that the owner is switched off');

        DB::table('personal_access_tokens')->where('id', $id)->update(['expires_at' => '2020-01-01 00:00:00']);
        $this->assertSame(200, $this->through('GET', '/api/x', $token)[0], 'an expired token is for the layers behind to refuse; the gate does not judge it');
    }

    public function test_every_token_a_request_carries_is_judged_not_only_the_first(): void
    {
        $off = $this->mtToken($this->mtUser(['status' => 0]));
        $active = $this->mtToken($this->mtUser());

        // a junk header and the real token of a switched-off person in the address: the code behind may read the address first
        $junkHeader = Request::create('/api/me/talent/interviews', 'GET', ['token' => $off]);
        $junkHeader->headers->set('Authorization', 'Bearer 999|nonsense');
        $junkHeader->headers->set('Accept', 'application/json');
        $this->assertSame(401, $this->gate->handle($junkHeader, fn () => new Response('went through', 200))->getStatusCode());

        // a good header and the address of a switched-off person
        $goodHeader = Request::create('/api/me/talent/interviews', 'GET', ['token' => $off]);
        $goodHeader->headers->set('Authorization', 'Bearer ' . $active);
        $goodHeader->headers->set('Accept', 'application/json');
        $this->assertSame(401, $this->gate->handle($goodHeader, fn () => new Response('went through', 200))->getStatusCode(), 'the active header does not vouch for the address');

        // the same token twice (the screens still send both) is judged once and goes through
        $twice = Request::create('/api/me/talent/interviews', 'GET', ['token' => $active]);
        $twice->headers->set('Authorization', 'Bearer ' . $active);
        $twice->headers->set('Accept', 'application/json');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(200, $this->gate->handle($twice, fn () => new Response('went through', 200))->getStatusCode());
        $this->assertCount(1, DB::getQueryLog(), 'one token, one query');
        DB::disableQueryLog();
    }

    public function test_the_token_may_come_as_the_token_input_too(): void
    {
        $token = $this->mtToken($this->mtUser(['status' => 0]));

        [$status, $body] = $this->through('GET', '/api/x', $token, true);

        $this->assertSame(401, $status);
        $this->assertSame('login_switched_off', $body['code']);
    }

    // ── status 0 and deleted ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_switched_off_or_deleted_person_gets_a_401_with_a_plain_sentence_on_any_route_even_the_payslips(): void
    {
        $off = $this->mtToken($this->mtUser(['status' => 0]));
        $deleted = $this->mtToken($this->mtUser(['deleted_at' => '2026-12-01 00:00:00']));

        foreach (['GET /api/me/talent/interviews', 'GET /api/my-hr/payslips', 'POST /api/account/logout', 'GET /api/attendance-weekly', 'GET /anything/else'] as $call) {
            [$method, $uri] = explode(' ', $call);
            foreach ([$off, $deleted] as $token) {
                [$status, $body] = $this->through($method, $uri, $token);
                $this->assertSame(401, $status, $call);
                $this->assertSame(0, $body['status']);
                $this->assertSame('login_switched_off', $body['code']);
                $this->assertSame('Your login has been switched off. Please contact HR if you need something from your time here.', $body['message']);
            }
        }
    }

    public function test_a_group_delegate_is_never_closed_it_is_switched_off_on_purpose(): void
    {
        $delegate = $this->mtToken($this->mtUser(['status' => 0, 'group_home_user_id' => 77]));

        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', $delegate)[0]);
    }

    // ── Door 1 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_door_one_leaves_the_payslips_and_documents_and_closes_everything_else_with_the_sentence_and_both_dates(): void
    {
        $token = $this->left('2026-12-18');   // 3 days ago; the default window is 30 days, so the login works until 17 Jan 2027

        [$status, $body] = $this->through('GET', '/api/me/talent/interviews', $token);
        $this->assertSame(403, $status);
        $this->assertSame('former_employee', $body['code']);
        $this->assertSame('2026-12-18', $body['last_working_day']);
        $this->assertSame('2027-01-17', $body['login_until']);
        $this->assertSame('Your last working day was 18 Dec 2026. You can still open your payslips and documents until 17 Jan 2027.', $body['message']);

        foreach (['GET /api/offboarding/cases', 'POST /api/offboarding/cases', 'GET /api/employees-management', 'PUT /api/attendance/admin/department-defaults', 'POST /api/account/documents', 'DELETE /api/account/documents/5', 'GET /user/ajax_sidebar_menu_g2g_extra'] as $call) {
            [$method, $uri] = explode(' ', $call);
            $this->assertSame(403, $this->through($method, $uri, $token)[0], "{$call} is closed");
        }

        foreach (['GET /api/my-hr/summary', 'GET /api/my-hr/payslips', 'POST /api/my-hr/salary-certificate', 'GET /api/account/documents', 'HEAD /api/account/documents/5/download', 'POST /api/account/logout', 'GET /user/ajax_sidebar_menu_g2g'] as $call) {
            [$method, $uri] = explode(' ', $call);
            $this->assertSame(200, $this->through($method, $uri, $token)[0], "{$call} stays open");
        }
    }

    public function test_the_last_working_day_itself_is_still_a_working_day(): void
    {
        $token = $this->left('2026-12-21');   // today, on the organisation's clock

        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', $token)[0]);
    }

    public function test_the_door_follows_the_organisations_day_not_the_servers(): void
    {
        $token = $this->left('2026-12-20');

        // 20 Dec 18:29 UTC is 23:59 on the 20th in the organisation: the last working day is not over
        Carbon::setTestNow(Carbon::parse('2026-12-20 18:29:00', 'UTC'));
        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', $token)[0]);

        // one minute later it is 00:00 on the 21st there: Door 1 is closed although the server still says the 20th
        Carbon::setTestNow(Carbon::parse('2026-12-20 18:30:00', 'UTC'));
        $this->assertSame(403, $this->through('GET', '/api/me/talent/interviews', $token)[0]);
    }

    // ── Door 2 ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_door_two_closes_the_whole_login_the_day_after_the_window_ends(): void
    {
        // left 18 Nov: the window of 30 days ends on 18 Dec; today is 21 Dec
        $token = $this->left('2026-11-18');
        foreach (['GET /api/my-hr/payslips', 'GET /api/me/talent/interviews', 'POST /api/account/logout'] as $call) {
            [$method, $uri] = explode(' ', $call);
            [$status, $body] = $this->through($method, $uri, $token);
            $this->assertSame(401, $status, $call);
            $this->assertSame('login_switched_off', $body['code']);
        }

        // left 21 Nov: the window ends TODAY, 21 Dec: the last day the payslips still open
        $last = $this->left('2026-11-21');
        $this->assertSame(200, $this->through('GET', '/api/my-hr/payslips', $last)[0], 'the last day of the window is still inside it');
        $this->assertSame(403, $this->through('GET', '/api/me/talent/interviews', $last)[0]);

        // left 20 Nov: the window ended yesterday
        $over = $this->left('2026-11-20');
        $this->assertSame(401, $this->through('GET', '/api/my-hr/payslips', $over)[0]);
    }

    public function test_the_window_is_the_one_the_organisation_chose_and_zero_means_no_window(): void
    {
        $store = new \App\Domain\MasterSetup\PolicyStore();
        $store->append(self::ORG, 'people.leaving_rules', \App\Domain\MasterSetup\Scope::ORGANISATION, '', \App\Domain\MasterSetup\Version::SET, ['access_grace_days' => 0, 'payroll_ready_day' => 0], '2026-01-01', '2026-01-01', null, 1);
        $token = $this->left('2026-12-20');   // yesterday

        [$status, $body] = $this->through('GET', '/api/my-hr/payslips', $token);

        $this->assertSame(401, $status, 'with no window the login is off the day after the last working day, the payslips too');
        $this->assertSame('login_switched_off', $body['code']);

        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', $this->left('2026-12-21'))[0], 'the last working day itself is still a working day');
    }

    public function test_payroll_day_keeps_the_login_on_after_the_days_are_over(): void
    {
        // nothing saved: 30 days and payroll by the 10th. Left on 12 Nov: the 30 days ended on 12 Dec, November's payroll is generated by 10 Dec, so the days are the longer one; the clock is 21 Dec.
        $this->assertSame(401, $this->through('GET', '/api/my-hr/payslips', $this->left('2026-11-12'))[0], 'both are over');

        // HR chose 5 days and payroll by the 28th: left on 10 Nov, the 5 days ended on 15 Nov, payroll is generated by 28 Dec: still the payslips-only window on 21 Dec
        $store = new \App\Domain\MasterSetup\PolicyStore();
        $store->append(self::ORG, 'people.leaving_rules', \App\Domain\MasterSetup\Scope::ORGANISATION, '', \App\Domain\MasterSetup\Version::SET, ['access_grace_days' => 5, 'payroll_ready_day' => 28], '2026-01-01', '2026-01-01', null, 1);
        [$status, $body] = $this->through('GET', '/api/my-hr/payslips', $this->left('2026-11-10'));
        $this->assertSame(200, $status, 'payslips are still open: payroll for November is not generated yet');
        [$status, $body] = $this->through('GET', '/api/me/talent/interviews', $this->left('2026-11-10'));
        $this->assertSame(403, $status, 'and everything else is the first door');
        $this->assertSame('former_employee', $body['code']);

        // the same person after payroll day: the login is off
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-29 10:00:00', 'UTC'));
        $this->assertSame(401, $this->through('GET', '/api/my-hr/payslips', $this->left('2026-11-10'))[0]);
    }

    public function test_a_zero_or_empty_leaving_date_means_the_person_never_left(): void
    {
        $zero = $this->mtToken($this->mtUser(['first_name' => 'Zero', 'last_name' => 'Date']));
        DB::statement("UPDATE tbluser SET terminated_date = '0000-00-00' WHERE first_name = 'Zero'");

        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', $zero)[0], 'a legacy import wrote zeros where it meant "never": 100 active people hold one');
    }

    // ── it never turns a hiccup into a lock-out ─────────────────────────────────────────────────────────────────────────────────

    public function test_a_database_failure_inside_the_gate_lets_the_request_go_on_and_reports_it(): void
    {
        $token = $this->mtToken($this->mtUser(['status' => 0]));
        $reported = [];
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e;

            return false;
        });
        Schema::drop('personal_access_tokens');

        [$status] = $this->through('GET', '/api/me/talent/interviews', $token);

        $this->assertSame(200, $status, 'the layers behind still apply; the gate must not turn a database hiccup into a lock-out');
        $this->assertNotEmpty($reported, 'and the failure is reported, not hidden');
    }

    public function test_a_host_without_the_leaving_date_column_still_refuses_a_switched_off_person_and_judges_nobody_by_a_date(): void
    {
        Schema::table('tbluser', fn ($t) => $t->dropColumn('terminated_date'));
        ShiftSchema::flush();

        $off = $this->mtToken($this->mtUser(['status' => 0]));
        [$status, $body] = $this->through('GET', '/api/me/talent/interviews', $off);
        $this->assertSame(401, $status, 'status and deletion are columns every host has');
        $this->assertSame('login_switched_off', $body['code']);

        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', $this->mtToken($this->mtUser()))[0], 'an active person goes through: there is no date to judge them by');

        // the delegate marker is read on such a host too: a group admin's delegate (a technical identity, status 0) is NOT judged as a switched-off person
        $delegate = $this->mtToken($this->mtUser(['status' => 0, 'group_home_user_id' => 77]));
        $this->assertSame(200, $this->through('GET', '/api/me/talent/interviews', $delegate)[0], 'a marked delegate goes through even where the leaving date column is missing');
    }
}
