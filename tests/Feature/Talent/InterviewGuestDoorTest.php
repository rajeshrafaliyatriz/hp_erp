<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\InterviewGuestLinks;
use App\Services\Talent\InterviewGuestSession;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsGuestInterviewWorld;
use Tests\TestCase;

/**
 * THE PUBLIC DOOR OF AN OUTSIDE GUEST INTERVIEWER (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5): `POST api/interview-guest/{open|brief|resume-link|scorecard|scorecard/submit|attendance}`.
 *
 * Proved over the REAL routes, controller, middleware and services on in-memory sqlite, with the real wave 2 migrations and a frozen clock (2027-03-10 12:00 UTC). Nothing is sent: the master mail
 * switch is forced off and the mail seam is a recording one.
 */
class InterviewGuestDoorTest extends TestCase
{
    use BuildsGuestInterviewWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGuestWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestWorld();
        parent::tearDown();
    }

    private function row(object|int $guest): object
    {
        return DB::table('talent_interview_interviewers')->where('id', is_object($guest) ? $guest->id : $guest)->first();
    }

    private function change(object $guest, array $values): void
    {
        DB::table('talent_interview_interviewers')->where('id', $guest->id)->update($values);
    }

    // ---- the door opens for the right details, onto one interview ---------------------------------------------------------------------------------------------------

    public function test_the_right_id_and_passcode_open_the_brief_of_that_one_interview_and_nothing_is_cached(): void
    {
        $interview = $this->gwInterview();
        $guest = $this->gwGuest($interview);
        $row = $this->row($guest);

        $response = $this->gwOpen($row->access_id, $this->gwPasscode($row))->assertOk();
        $data = $response->json('data');

        $this->assertStringStartsWith('IV-', $row->access_id);
        $this->assertSame(11, strlen($row->access_id));
        $this->assertSame(['organisation', 'guest', 'brief', 'session', 'session_expires_at'], array_keys($data));
        $this->assertSame('Greenfield Academy', $data['organisation']);
        $this->assertSame('Dr. Rao', $data['guest']['name']);
        $this->assertSame(['interview', 'candidate_pack', 'my_scorecard', 'others', 'feedback_state'], array_keys($data['brief']));
        $this->assertSame($interview, $data['brief']['interview']['id']);
        $this->assertSame([['Meera Shah', false], ['Dev Patel', false], ['Dr. Rao', true]], collect($data['brief']['interview']['panel'])->map(fn ($p) => [$p['name'], $p['is_me']])->all(), 'the panel by name; the guest marked');
        $this->assertSame('interviewer', $data['brief']['candidate_pack']['audience']);
        $this->assertSame('none', $data['brief']['my_scorecard']['status']);
        $this->assertSame(['visible' => false, 'submitted' => 0, 'total' => 3], $data['brief']['others'], 'a guest is told how many are in, never what they said');

        // the session works for about two hours, and the open was noted
        $this->assertEqualsWithDelta(120 * 60, now()->diffInSeconds(\Carbon\Carbon::parse($data['session_expires_at']), false), 5);
        $this->assertNotNull($this->row($guest)->last_opened_at);

        // nothing about a brief is kept by a cache or a proxy
        $cache = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cache);
        $this->assertStringContainsString('private', $cache);
    }

    public function test_the_id_may_be_typed_loosely_and_the_passcode_with_or_without_its_hyphen(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);
        $bare = substr($row->access_id, 3);
        $passcode = $this->gwPasscode($row);

        $this->gwOpen(' iv ' . strtolower(substr($bare, 0, 4)) . '-' . strtolower(substr($bare, 4)) . ' ', strtolower(str_replace('-', ' ', $passcode)))->assertOk();
        $this->gwOpen($bare, str_replace('-', '', $passcode))->assertOk();
    }

    public function test_the_brief_resume_link_and_scorecard_calls_take_the_session_in_the_body(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $session = $this->gwSession($guest);

        $this->gwPost('brief', ['session' => $session])->assertOk()->assertJsonPath('data.guest.name', 'Dr. Rao')->assertJsonPath('data.brief.interview.status', 'Scheduled');
        // no resume on file in this world: a plain sentence, not a blank page and not an error page
        $this->gwPost('resume-link', ['session' => $session])->assertStatus(404)->assertJsonPath('status', false);
    }

    // ---- ONE failure -----------------------------------------------------------------------------------------------------------------------------------------------

    public function test_an_unknown_wrong_expired_switched_off_locked_removed_or_cancelled_access_all_get_the_same_status_and_the_same_words(): void
    {
        $interview = $this->gwInterview();
        $variants = [];

        $good = $this->gwGuest($interview, ['email' => 'wrong@outside.example.test']);
        $variants['an unknown ID'] = $this->gwOpen('IV-ZZZZZZZZ', 'AAAA-AAAA');
        $variants['a wrong passcode'] = $this->gwOpen($this->row($good)->access_id, 'AAAA-AAAA');
        $variants['a passcode that is not one'] = $this->gwOpen($this->row($good)->access_id, 'nonsense');
        $variants['nothing at all'] = $this->gwPost('open', []);
        $variants['lists instead of text'] = $this->gwPost('open', ['access_id' => ['IV-AAAAAAAA'], 'passcode' => ['x']]);

        foreach (['expired' => ['access_expires_at' => '2027-03-10 11:59:59'], 'switched off' => ['access_revoked_at' => '2027-03-10 11:00:00'], 'locked' => ['locked_until' => '2027-03-10 12:10:00'], 'taken off' => ['state' => 'removed']] as $label => $values) {
            $guest = $this->gwGuest($interview, ['email' => str_replace(' ', '', $label) . '@outside.example.test']);
            $this->change($guest, $values);
            $row = $this->row($guest);
            $variants['an access that is ' . $label . ' (with the RIGHT passcode)'] = $this->gwOpen($row->access_id, $this->gwPasscode($row));
        }

        // an interview that is cancelled AFTER the guest was added (one that is already cancelled does not take a guest at all: see the HR test)
        $later = $this->gwInterview();
        $cancelled = $this->gwGuest($later, ['email' => 'cancelled@outside.example.test']);
        DB::table('talent_interview_schedules')->where('id', $later)->update(['status' => 'Cancelled']);
        $row = $this->row($cancelled);
        $variants['an interview that was cancelled (with the RIGHT passcode)'] = $this->gwOpen($row->access_id, $this->gwPasscode($row));

        $bodies = [];
        foreach ($variants as $label => $response) {
            $this->gwAssertRefused($response);
            $bodies[] = $response->getContent();
            $this->assertSame(['no-store', 'private'], array_map('trim', explode(',', (string) $response->headers->get('Cache-Control'))), $label . ' says no-store');
        }

        $this->assertCount(1, array_unique($bodies), 'one body for every reason: ' . implode(' | ', array_keys($variants)));
        $this->assertStringNotContainsString('code', $bodies[0], 'no reason code');
    }

    public function test_an_id_that_does_not_exist_costs_the_database_what_a_wrong_try_on_a_real_one_costs(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);
        $statementsOf = function (string $id, string $passcode): int {
            $count = 0;
            DB::listen(function ($query) use (&$count): void {
                if (! preg_match('/sqlite_master|pragma/i', $query->sql) && preg_match('/talent_interview_(interviewers|schedules)/', $query->sql)) {
                    $count++;
                }
            });
            $this->gwOpen($id, $passcode)->assertStatus(403);

            return $count;
        };

        $unknown = $statementsOf('IV-ZZZZZZZZ', 'AAAA-AAAA');
        $wrong = $statementsOf($row->access_id, 'AAAA-AAAA');

        $this->assertGreaterThan(0, $unknown);
        $this->assertSame($wrong, $unknown, 'a made-up ID is not answered with fewer statements than a real one');
    }

    public function test_on_a_host_that_has_not_run_the_migration_the_door_answers_the_same_refusal_and_never_an_error(): void
    {
        $this->tearDownGuestWorld();
        $this->refreshApplication();
        $this->buildGuestWorld(false);

        $this->assertFalse(InterviewGuestLinks::ready());
        $this->gwAssertRefused($this->gwOpen('IV-ABCDEFGH', 'ABCD-EFGH'));
        $this->gwAssertRefused($this->gwPost('brief', ['session' => 'v1.1.abc.9999999999.sig']));
    }

    // ---- the lock --------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_five_wrong_passcodes_lock_the_id_for_fifteen_minutes_and_a_right_one_after_that_clears_it(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);
        $right = $this->gwPasscode($row);

        foreach ([1, 2, 3, 4] as $count) {
            $this->gwAssertRefused($this->gwOpen($row->access_id, 'AAAA-AAAA'));
            $this->assertSame($count, (int) $this->row($guest)->failed_attempts);
            $this->assertNull($this->row($guest)->locked_until, 'not locked before the fifth');
        }

        // the fifth wrong passcode locks it, until 12:15
        $this->gwAssertRefused($this->gwOpen($row->access_id, 'AAAA-AAAA'));
        $this->assertSame(5, (int) $this->row($guest)->failed_attempts);
        $this->assertSame('2027-03-10 12:15:00', $this->row($guest)->locked_until);
        $this->assertSame('locked', app(InterviewGuestLinks::class)->details($this->row($guest), \App\Services\Talent\InterviewRoster::scheduleRow($this->row($guest)->interview_id, self::ORG))['state']);

        // the RIGHT passcode while it is locked is refused with the same words, and nothing is counted or extended
        $this->gwAssertRefused($this->gwOpen($row->access_id, $right));
        $this->gwAssertRefused($this->gwOpen($row->access_id, 'AAAA-AAAA'));
        $this->assertSame(5, (int) $this->row($guest)->failed_attempts, 'a try on a locked ID is not counted: nobody can keep a real guest out by typing');
        $this->assertSame('2027-03-10 12:15:00', $this->row($guest)->locked_until);

        // fifteen minutes later the right passcode opens it and the counter starts again
        $this->ivFreezeClock('2027-03-10 12:16:00');
        $this->gwOpen($row->access_id, $right)->assertOk();
        $this->assertSame(0, (int) $this->row($guest)->failed_attempts);
        $this->assertNull($this->row($guest)->locked_until);

        // a lock that ran out is forgotten even if nobody opened with the right passcode: the next wrong try is the FIRST of a new run, not the sixth
        $other = $this->gwGuest($this->gwInterview(), ['email' => 'other@outside.example.test']);
        $this->change($other, ['failed_attempts' => 5, 'locked_until' => '2027-03-10 12:00:00']);
        $this->gwAssertRefused($this->gwOpen($this->row($other)->access_id, 'AAAA-AAAA'));
        $this->assertSame(1, (int) $this->row($other)->failed_attempts);
        $this->assertNull($this->row($other)->locked_until);
    }

    public function test_a_right_passcode_clears_the_wrong_ones_that_came_before_it(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);

        foreach ([1, 2, 3] as $try) {
            $this->gwAssertRefused($this->gwOpen($row->access_id, 'BBBB-BBBB'));
        }
        $this->assertSame(3, (int) $this->row($guest)->failed_attempts);

        $this->gwOpen($row->access_id, $this->gwPasscode($row))->assertOk();
        $this->assertSame(0, (int) $this->row($guest)->failed_attempts);
    }

    // ---- new details and switching off kill the old ones, and the old session, at once -------------------------------------------------------------------------------

    public function test_making_new_details_stops_the_old_passcode_and_every_session_opened_with_it_at_once(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);
        $oldPasscode = $this->gwPasscode($row);
        $session = $this->gwSession($guest);
        $this->gwPost('brief', ['session' => $session])->assertOk();

        $result = $this->gw->regenerate(self::ORG, $row->interview_id, $row->id, null);
        $this->assertTrue($result['ok']);
        $newPasscode = $result['data']['access']['passcode'];

        $this->assertNotSame($oldPasscode, $newPasscode);
        $this->assertSame($row->access_id, $result['data']['access']['access_id'], 'the ID stays: only the passcode is new');
        $this->gwAssertRefused($this->gwPost('brief', ['session' => $session]));
        $this->gwAssertRefused($this->gwPost('scorecard', ['session' => $session, 'comments' => 'still here']));
        $this->gwAssertRefused($this->gwOpen($row->access_id, $oldPasscode));
        $this->gwOpen($row->access_id, $newPasscode)->assertOk();
    }

    public function test_switching_the_access_off_stops_the_passcode_and_every_session_at_once_and_new_details_switch_it_on_again(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);
        $passcode = $this->gwPasscode($row);
        $session = $this->gwSession($guest);

        $this->assertTrue($this->gw->revoke(self::ORG, $row->interview_id, $row->id, null)['ok']);

        $this->gwAssertRefused($this->gwPost('brief', ['session' => $session]));
        $this->gwAssertRefused($this->gwOpen($row->access_id, $passcode));

        $again = $this->gw->regenerate(self::ORG, $row->interview_id, $row->id, null);
        $this->assertSame('active', $again['data']['access']['state']);
        $this->gwOpen($row->access_id, $again['data']['access']['passcode'])->assertOk();
    }

    public function test_an_access_that_ran_out_stops_a_session_that_was_still_good_and_new_details_give_three_more_days(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);
        $session = $this->gwSession($guest);

        $this->change($guest, ['access_expires_at' => '2027-03-10 12:30:00']);
        $this->gwPost('brief', ['session' => $session])->assertOk();

        $this->ivFreezeClock('2027-03-10 12:31:00');
        $this->gwAssertRefused($this->gwPost('brief', ['session' => $session]));

        $made = $this->gw->regenerate(self::ORG, $row->interview_id, $row->id, null);
        $this->assertSame('2027-03-13 12:31:00', $this->row($guest)->access_expires_at, 'an ended access gets three days from the moment HR made new details');
        $this->gwOpen($row->access_id, $made['data']['access']['passcode'])->assertOk();
    }

    // ---- the passcode is derived, not stored ----------------------------------------------------------------------------------------------------------------------------

    public function test_the_passcode_is_derived_shows_the_same_until_it_is_regenerated_and_is_nowhere_in_the_database(): void
    {
        $interview = $this->gwInterview();
        $one = $this->gwGuest($interview);
        $two = $this->gwGuest($interview, ['email' => 'second@outside.example.test']);
        $row = $this->row($one);
        $first = $this->gwPasscode($row);

        $this->assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{4}-[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{4}$/', $first, 'shown as ABCD-2KQ7, from the alphabet with no 0 O 1 I L');
        $this->assertSame($first, $this->gwPasscode($row), 'the same until it is regenerated');
        $this->assertSame($first, $this->gwPasscode($this->row($one)));
        $this->assertNotSame($first, $this->gwPasscode($this->row($two)), 'another guest has another passcode');

        // nothing secret is in the stored row: not the passcode, with or without its hyphen, in any case
        $stored = json_encode($this->row($one)) . json_encode(DB::table('talent_interview_interviewers')->get());
        foreach ([$first, str_replace('-', '', $first), strtolower($first), strtolower(str_replace('-', '', $first))] as $needle) {
            $this->assertStringNotContainsString($needle, $stored);
        }

        $made = $this->gw->regenerate(self::ORG, $row->interview_id, $row->id, null);
        $this->assertNotSame($first, $made['data']['access']['passcode']);
        $this->assertSame($made['data']['access']['passcode'], $this->gwPasscode($row), 'the new one is stable too');
    }

    public function test_the_passcode_depends_on_the_application_key_so_a_changed_key_is_a_changed_passcode(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $before = $this->gwPasscode($guest);

        config(['app.key' => 'base64:' . base64_encode('another-key-another-key-another-k')]);

        $this->assertNotSame($before, $this->gwPasscode($guest));
    }

    // ---- sessions ----------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_session_in_the_address_does_nothing_and_a_forged_cut_old_or_borrowed_one_is_refused(): void
    {
        $interview = $this->gwInterview();
        $mine = $this->gwGuest($interview);
        $theirs = $this->gwGuest($interview, ['email' => 'theirs@outside.example.test']);
        $session = $this->gwSession($mine);

        // the address is not where a session lives
        $this->gwAssertRefused($this->postJson('/api/interview-guest/brief?session=' . urlencode($session), []));
        $this->gwAssertRefused($this->withHeaders(['X-Session' => $session, 'Authorization' => 'Bearer ' . $session])->postJson('/api/interview-guest/brief', []));

        $parts = explode('.', $session);
        $this->assertCount(5, $parts);

        $forged = $parts;
        $forged[1] = (string) $theirs->id;
        $cut = substr($session, 0, -3);
        $badSignature = $parts;
        $badSignature[4] = strrev($parts[4]);
        $longer = $parts;
        $longer[3] = (string) ((int) $parts[3] + 86400);
        $oldVersion = $parts;
        $oldVersion[0] = 'v0';

        foreach (['another guest\'s number put in' => implode('.', $forged), 'a cut one' => $cut, 'a changed signature' => implode('.', $badSignature), 'a longer life written in' => implode('.', $longer), 'an old version' => implode('.', $oldVersion), 'garbage' => 'x', 'a list' => ['a']] as $label => $value) {
            $this->gwAssertRefused($this->gwPost('brief', ['session' => $value]));
        }

        // about two hours and no longer
        $this->gwPost('brief', ['session' => $session])->assertOk();
        $this->ivFreezeClock('2027-03-10 14:00:01');
        $this->gwAssertRefused($this->gwPost('brief', ['session' => $session]));
    }

    public function test_the_session_is_a_signed_string_that_names_the_guest_and_a_fragment_of_the_nonce_and_holds_no_secret(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);
        $issued = InterviewGuestSession::issue($row);

        $this->assertStringNotContainsString($row->passcode_nonce, $issued['session'], 'not the nonce itself');
        $this->assertStringNotContainsString(str_replace('-', '', $this->gwPasscode($row)), strtoupper($issued['session']), 'not the passcode');
        $read = InterviewGuestSession::read($issued['session']);
        $this->assertSame((int) $row->id, $read['participant_id']);
        $this->assertSame(InterviewGuestSession::fragmentOf($row->passcode_nonce), $read['fragment']);
        $this->assertLessThan(120, strlen($issued['session']));
    }

    // ---- the scorecard through the door ---------------------------------------------------------------------------------------------------------------------------

    public function test_a_guest_files_the_same_scorecard_an_employee_files_save_submit_amend_and_then_it_is_locked(): void
    {
        $interview = $this->gwInterview();
        $guest = $this->gwGuest($interview);
        $session = $this->gwSession($guest);
        $card = $this->ivCard();

        $saved = $this->gwPost('scorecard', ['session' => $session] + $card)->assertOk();
        $this->assertSame('draft', $saved->json('data.scorecard.status'));
        $this->assertTrue($saved->json('data.changed'));

        // an incomplete submission says what to fix, in the service's own words, and is not the generic refusal
        $this->gwPost('scorecard/submit', ['session' => $session, 'comments' => 'short'])->assertStatus(422)->assertJsonPath('code', 'incomplete');

        $submitted = $this->gwPost('scorecard/submit', ['session' => $session] + $card)->assertOk();
        $this->assertSame('submitted', $submitted->json('data.scorecard.status'));

        $stored = DB::table('talent_evaluation_form')->where('participant_id', $guest->id)->first();
        $this->assertNotNull($stored->submitted_at);
        $this->assertSame($interview, (int) $stored->interview_id);
        $this->assertNull($stored->entered_by, 'nobody typed it for the guest, and no person number 0 is stored');

        // inside the window the guest may change it; it says so
        $amended = $this->gwPost('scorecard', ['session' => $session, 'comments' => 'A clear interview, changed after more thought.'])->assertOk();
        $this->assertTrue($amended->json('data.scorecard.edited'));

        // 25 hours later it is locked (and the access has not ended: the interview ended three hours before the clock froze)
        $this->ivFreezeClock('2027-03-11 13:00:00');
        $fresh = $this->gwSession($guest);
        $this->gwPost('scorecard', ['session' => $fresh, 'comments' => 'Too late to change this one.'])->assertStatus(422)->assertJsonPath('code', 'locked');
    }

    public function test_a_guest_can_say_they_did_not_attend_and_say_they_did_after_all(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $session = $this->gwSession($guest);

        $this->gwPost('attendance', ['session' => $session])->assertOk();
        $this->assertSame('did_not_attend', $this->row($guest)->state);
        $this->gwPost('scorecard', ['session' => $session] + $this->ivCard())->assertStatus(422)->assertJsonPath('code', 'did_not_attend');

        $this->gwPost('attendance', ['session' => $session, 'attended' => true])->assertOk();
        $this->assertSame('active', $this->row($guest)->state);
    }

    public function test_the_scorecard_service_writes_the_lines_of_a_guests_scorecard_and_nobody_is_named_as_the_typist(): void
    {
        // a host without the audit store keeps the typed lines silent; this proves only that the service ran with no actor and did not fail
        $guest = $this->gwGuest($this->gwInterview());
        $session = $this->gwSession($guest);

        $this->gwPost('scorecard/submit', ['session' => $session] + $this->ivCard())->assertOk();
        $this->assertSame(1, DB::table('talent_evaluation_form')->where('participant_id', $guest->id)->whereNotNull('submitted_at')->count());
    }

    // ---- what a guest cannot do ----------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_guest_changes_no_stage_and_reaches_no_other_interview_no_employee_route_and_no_hr_route(): void
    {
        $interview = $this->gwInterview();
        $other = $this->gwInterview(3.0, [], [12]);
        $guest = $this->gwGuest($interview);
        $session = $this->gwSession($guest);
        $application = (int) DB::table('talent_interview_schedules')->where('id', $interview)->value('applicant_id');
        $stageBefore = DB::table('talent_job_applications')->where('id', $application)->value('status');
        $interviewBefore = DB::table('talent_interview_schedules')->where('id', $interview)->get()->all();

        $this->gwPost('scorecard/submit', ['session' => $session] + $this->ivCard())->assertOk();
        $this->gwPost('attendance', ['session' => $session, 'attended' => true])->assertOk();

        $this->assertSame($stageBefore, DB::table('talent_job_applications')->where('id', $application)->value('status'), 'no stage changed');
        $this->assertEquals($interviewBefore, DB::table('talent_interview_schedules')->where('id', $interview)->get()->all(), 'the interview itself is untouched: not settled, not completed');

        // nothing in the request chooses the interview, the guest or the organisation: another interview's number in the body is ignored
        $brief = $this->gwPost('brief', ['session' => $session, 'interview_id' => $other, 'participant_id' => 999, 'sub_institute_id' => self::OTHER_ORG])->assertOk();
        $this->assertSame($interview, $brief->json('data.brief.interview.id'));

        // no other route opens for a guest: they have no bearer token, and the session is not one
        $this->getJson('/api/me/talent/interviews/' . $interview)->assertStatus(401);
        $this->postJson('/api/me/talent/interviews/' . $interview . '/scorecard/submit', ['session' => $session])->assertStatus(401);
        $this->getJson('/api/interview-schedules/' . $interview . '/brief?session=' . urlencode($session))->assertStatus(401);
        $this->postJson('/api/interview-schedules/' . $interview . '/participants/' . $guest->id . '/access', ['session' => $session])->assertStatus(401);
        $this->postJson('/api/interview-schedules/' . $interview . '/guests', ['session' => $session, 'name' => 'Mallory', 'email' => 'mallory@outside.example.test'])->assertStatus(401);
        $this->postJson('/api/job-applications/' . $application . '/status', ['session' => $session, 'status' => 'Hired'])->assertStatus(401);

        // and the door is POST only
        foreach (['open', 'brief', 'resume-link', 'scorecard', 'scorecard/submit', 'attendance'] as $path) {
            $this->getJson('/api/interview-guest/' . $path)->assertStatus(405);
            $this->putJson('/api/interview-guest/' . $path)->assertStatus(405);
        }
    }

    public function test_an_employees_bearer_token_sent_to_the_door_changes_nothing_and_stands_in_for_nothing(): void
    {
        $interview = $this->gwInterview();
        $guest = $this->gwGuest($interview);
        $employee = $this->iwAs(12);

        // an employee's token is not a session
        $this->gwAssertRefused($this->withHeaders($employee)->postJson('/api/interview-guest/brief', []));
        $this->gwAssertRefused($this->withHeaders($employee)->postJson('/api/interview-guest/open', ['access_id' => $this->row($guest)->access_id, 'passcode' => 'AAAA-AAAA']));

        // and with a good session the answer is the guest's, not the employee's
        $session = $this->gwSession($guest);
        $answer = $this->withHeaders($employee)->postJson('/api/interview-guest/brief', ['session' => $session])->assertOk();
        $this->assertSame('Dr. Rao', $answer->json('data.guest.name'));
        $this->assertSame('none', $answer->json('data.brief.my_scorecard.status'));
    }

    public function test_an_employees_participant_row_never_opens_the_guest_door(): void
    {
        $interview = $this->gwInterview();
        $employee = DB::table('talent_interview_interviewers')->where('interview_id', $interview)->where('user_id', 12)->first();

        // an employee's row has no ID to type, and a session made for it is refused (the door looks only at guests)
        $this->assertNull($employee->access_id);
        $forged = InterviewGuestSession::issue((object) ['id' => $employee->id, 'passcode_nonce' => 'whatever']);
        $this->gwAssertRefused($this->gwPost('brief', ['session' => $forged['session']]));
        $this->gwAssertRefused($this->gwPost('scorecard/submit', ['session' => $forged['session']] + $this->ivCard()));
    }

    public function test_the_ids_are_unique_random_and_from_the_alphabet_with_no_look_alikes(): void
    {
        $seen = [];

        for ($i = 0; $i < 400; $i++) {
            $id = InterviewGuestLinks::newAccessId();
            $this->assertMatchesRegularExpression('/^IV-[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{8}$/', $id);
            $seen[$id] = true;
        }

        $this->assertGreaterThan(395, count($seen), 'random, not a counter');
        $this->assertStringNotContainsString('0', InterviewGuestLinks::ALPHABET);
        foreach (['O', 'I', 'L', '1'] as $lookAlike) {
            $this->assertStringNotContainsString($lookAlike, InterviewGuestLinks::ALPHABET);
        }
        $this->assertSame(31, strlen(InterviewGuestLinks::ALPHABET));
    }

    public function test_the_codes_are_made_every_symbol_equally_likely_and_a_passcode_is_deterministic(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = $this->row($guest);
        $counts = array_fill_keys(str_split(InterviewGuestLinks::ALPHABET), 0);

        // derive many passcodes for many nonces: each of the 31 symbols turns up, none dominates
        for ($i = 0; $i < 600; $i++) {
            $probe = (object) ['id' => $row->id, 'access_id' => $row->access_id, 'passcode_nonce' => 'nonce-' . $i];
            $passcode = str_replace('-', '', (string) $this->gw->passcodeFor($probe));
            $this->assertSame(8, strlen($passcode));
            foreach (str_split($passcode) as $symbol) {
                $counts[$symbol]++;
            }
        }

        $this->assertSame(0, count(array_filter($counts, fn (int $n): bool => $n === 0)), 'every symbol appears');
        $this->assertLessThan(2.0, max($counts) / min($counts), 'no symbol is much commoner than another');
        $this->assertSame($this->gwPasscode($row), $this->gwPasscode($row));
    }
}
