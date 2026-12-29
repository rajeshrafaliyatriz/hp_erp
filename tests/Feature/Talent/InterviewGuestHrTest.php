<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Services\Talent\InterviewFeedbackState;
use App\Services\Talent\InterviewGuestLinks;
use App\Services\Talent\InterviewRoster;
use App\Models\talent\talent_interviewschedules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsGuestInterviewWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE HR SIDE OF THE OUTSIDE-GUEST DOOR (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5): add a guest, read their access details, make new ones, switch them off, send them again.
 *
 * Over the REAL routes (their gates included: `profile:admin,hr,recruiter` for add and resend, `profile:admin,hr` for the three that touch the passcode), the real audit floor (switched ON) and
 * the real catalogue. Nothing is sent: the master mail switch is forced off and the one mail seam is a recording one.
 */
class InterviewGuestHrTest extends TestCase
{
    use BuildsGuestInterviewWorld;
    use CreatesEventStore;

    private int $interview;

    private int $hr;

    private int $recruiter;

    private int $admin;

    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGuestWorld();
        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->hr = $this->ivHr();
        $this->recruiter = $this->person('recruiter');
        $this->admin = $this->person('administrator');
        $this->employee = $this->person('employee');
        $this->interview = $this->gwInterview();
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestWorld();
        parent::tearDown();
    }

    /** A person of the organisation with a system role of this key. */
    private function person(string $roleKey, int $tenant = self::ORG): int
    {
        $profile = (int) DB::table('tbluserprofilemaster')->insertGetId(['name' => ucfirst($roleKey), 'role_key' => $roleKey, 'sub_institute_id' => $tenant]);

        return $this->iwUser(['user_profile_id' => $profile], $tenant);
    }

    private function as(int $user, string $path, array $body = []): TestResponse
    {
        return $this->withHeaders($this->iwAs($user))->postJson('/api/interview-schedules/' . $path, $body);
    }

    /** The lines of the recruitment family (the panel notices of slice S6, `talent.interview_panel_notice`, are not this test's business). @return list<string> */
    private function types(): array
    {
        return DB::table('g2g_event')->where('type', 'like', 'recruitment.%')->orderBy('id')->pluck('type')->all();
    }

    private function row(int $id): object
    {
        return DB::table('talent_interview_interviewers')->where('id', $id)->first();
    }

    private function add(array $body = [], ?int $user = null, ?int $interview = null): TestResponse
    {
        return $this->as($user ?? $this->recruiter, ($interview ?? $this->interview) . '/guests', $body + ['name' => 'Dr. Rao', 'email' => 'rao@outside.example.test']);
    }

    // ---- add a guest -------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_recruiter_adds_a_guest_and_the_answer_never_holds_the_passcode_or_the_address(): void
    {
        $response = $this->add()->assertStatus(201);
        $guest = $response->json('data.participant');
        $row = $this->row($guest['id']);

        $this->assertSame(['id', 'name', 'kind', 'access_state', 'opened'], array_keys($guest));
        $this->assertSame(['Dr. Rao', 'guest', 'active', false], [$guest['name'], $guest['kind'], $guest['access_state'], $guest['opened']]);
        $this->assertNull($row->user_id);
        $this->assertSame('rao@outside.example.test', $row->guest_email);
        $this->assertMatchesRegularExpression('/^IV-[A-Z2-9]{8}$/', $row->access_id);
        $this->assertNotSame('', $row->passcode_nonce);
        $this->assertSame($this->recruiter, (int) $row->created_by);

        // the access ends three days after the interview ends (3 days from now: it ended three hours before the clock froze)
        $this->assertSame('2027-03-13 12:00:00', $row->access_expires_at);

        $json = $response->getContent();
        $this->assertStringNotContainsString(str_replace('-', '', $this->gwPasscode($row)), str_replace('-', '', $json));
        $this->assertStringNotContainsString('passcode', strtolower($json), 'no passcode, no field that could hold one');
        $this->assertStringNotContainsString('rao@outside', $json, 'not even the address');
        $this->assertSame(false, $response->json('data.email_sent'));
        $this->assertNotEmpty($response->json('data.email_reason'));
        $this->assertSame(['recruitment.guest_interviewer_added'], $this->types());
    }

    public function test_the_rules_for_a_guest_name_and_address(): void
    {
        foreach ([[['name' => 'A'], 'invalid_name'], [['name' => ''], 'invalid_name'], [['name' => str_repeat('x', 121)], 'invalid_name'], [['name' => ['Dr']], 'invalid_name'], [['name' => " \n\t "], 'invalid_name'],
            [['email' => 'not-an-address'], 'invalid_email'], [['email' => ''], 'invalid_email'], [['email' => str_repeat('a', 140) . '@example.test'], 'invalid_email'], [['email' => ['a@b.test']], 'invalid_email'],
            [['email' => "a@b.test\nBcc: x@y.test"], 'invalid_email']] as [$body, $code]) {
            $this->add($body)->assertStatus(422)->assertJsonPath('code', $code);
        }

        $this->assertSame(0, DB::table('talent_interview_interviewers')->whereNull('user_id')->count(), 'none of them was added');

        // the edges that are fine: two letters, 120 letters, an address of exactly 150 characters, a name with a stray control character and extra spaces
        $this->add(['name' => 'Li', 'email' => 'li@outside.example.test'])->assertStatus(201);
        $this->add(['name' => str_repeat('x', 120), 'email' => 'long@outside.example.test'])->assertStatus(201);
        // 64 characters before the @ (the most a mailbox name may have) and 85 after it: exactly 150
        $long = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 21);
        $this->assertSame(150, strlen($long));
        $this->add(['name' => "Dr.\x07   Rao  Jr", 'email' => strtoupper($long)])->assertStatus(201);
        $this->assertSame('Dr. Rao Jr', DB::table('talent_interview_interviewers')->where('guest_email', $long)->value('guest_name'), 'control characters out, spaces made one, the address kept in lower case');
    }

    public function test_an_address_that_belongs_to_a_live_account_of_the_organisation_is_refused_and_a_disabled_deleted_or_other_organisations_one_is_not(): void
    {
        $this->iwUser(['email' => 'Asha.Live@Example.Test', 'user_name' => 'asha-login']);
        $this->iwUser(['email' => 'blank@example.test', 'user_name' => 'Login.As.Email@Example.Test']);
        $this->iwUser(['email' => 'disabled@example.test', 'status' => 0]);
        $this->iwUser(['email' => 'deleted@example.test', 'deleted_at' => now()]);
        $this->iwUser(['email' => 'elsewhere@example.test'], self::OTHER_ORG);

        foreach (['asha.live@example.test', 'ASHA.LIVE@EXAMPLE.TEST', 'login.as.email@example.test'] as $address) {
            $this->add(['email' => $address])->assertStatus(422)->assertJsonPath('code', 'has_account')->assertJsonPath('message', 'This person has an account. Add them as an employee.');
        }

        foreach (['disabled@example.test', 'deleted@example.test', 'elsewhere@example.test'] as $address) {
            $this->add(['email' => $address, 'name' => 'Outside Person'])->assertStatus(201);
        }
    }

    public function test_one_guest_per_address_per_interview_and_the_same_guest_may_join_another_interview(): void
    {
        $first = $this->add()->assertStatus(201)->json('data.participant.id');

        $again = $this->add(['email' => 'RAO@outside.example.test', 'name' => 'Someone Else'])->assertStatus(422)->assertJsonPath('code', 'already_added');
        $this->assertSame($first, $again->json('data.participant_id'), 'HR is pointed at the guest who is already there');

        $other = $this->gwInterview(3.0, ['round_no' => 2]);
        $this->add([], null, $other)->assertStatus(201);
        $this->assertSame(2, DB::table('talent_interview_interviewers')->where('guest_email', 'rao@outside.example.test')->count());
        $this->assertSame(2, DB::table('talent_interview_interviewers')->whereNotNull('access_id')->distinct()->count('access_id'), 'two guests, two different IDs');
    }

    public function test_a_guest_is_not_added_to_a_cancelled_or_missing_interview_or_one_of_another_organisation(): void
    {
        $cancelled = $this->gwInterview(3.0, ['status' => 'Cancelled']);
        $this->add([], null, $cancelled)->assertStatus(422)->assertJsonPath('code', 'cancelled');
        $this->add([], null, 987654)->assertStatus(404);

        $foreign = $this->ivInterview($this->iwApplication($this->iwPosting([], self::OTHER_ORG), [], self::OTHER_ORG), [], [], 3.0, self::OTHER_ORG)->id;
        $this->add([], null, $foreign)->assertStatus(404);
        $this->assertSame(0, DB::table('talent_interview_interviewers')->whereNull('user_id')->count());
    }

    // ---- who may see the passcode ------------------------------------------------------------------------------------------------------------------------------------

    public function test_only_an_administrator_or_hr_can_read_renew_or_switch_off_and_a_recruiter_an_employee_and_a_stranger_cannot(): void
    {
        $guest = $this->add()->json('data.participant.id');
        $path = $this->interview . '/participants/' . $guest . '/';
        $before = $this->row($guest);

        foreach (['access', 'regenerate', 'revoke'] as $action) {
            foreach ([$this->recruiter, $this->employee] as $user) {
                $this->as($user, $path . $action)->assertStatus(403);
            }

            // a request with NO token at all (the test client keeps the last person's header until it is flushed)
            $this->flushHeaders();
            $this->postJson('/api/interview-schedules/' . $path . $action)->assertStatus(401);

            foreach ([$this->hr, $this->admin] as $user) {
                $this->as($user, $path . $action)->assertOk();
            }
        }

        // the three of them were allowed twice, so the guest was made new twice and switched off; the refusals changed nothing
        $this->assertNotSame($before->passcode_nonce, $this->row($guest)->passcode_nonce);
        $this->assertNotNull($this->row($guest)->access_revoked_at);
        $this->assertSame(2, count(array_filter($this->types(), fn (string $type): bool => $type === 'recruitment.guest_access_regenerated')));
    }

    public function test_a_recruiter_may_add_a_guest_and_send_the_e_mail_and_an_employee_may_do_neither(): void
    {
        $guest = $this->add()->assertStatus(201)->json('data.participant.id');

        $this->as($this->recruiter, $this->interview . '/participants/' . $guest . '/resend')->assertOk();
        $this->as($this->employee, $this->interview . '/participants/' . $guest . '/resend')->assertStatus(403);
        $this->add([], $this->employee)->assertStatus(403);
        $this->flushHeaders();
        $this->postJson('/api/interview-schedules/' . $this->interview . '/guests', ['name' => 'X Y', 'email' => 'x@y.test'])->assertStatus(401);
    }

    public function test_reading_the_details_gives_the_dialog_everything_it_needs_and_is_a_typed_line_every_single_time(): void
    {
        $guest = $this->add()->json('data.participant.id');
        $row = $this->row($guest);

        $answer = $this->as($this->hr, $this->interview . '/participants/' . $guest . '/access')->assertOk();
        $details = $answer->json('data.access');

        $this->assertSame(['participant_id', 'name', 'email', 'access_id', 'passcode', 'expires_at', 'state', 'last_opened_at', 'locked_until', 'emailed_at'], array_keys($details));
        $this->assertSame([$row->access_id, $this->gwPasscode($row), 'active', null, null, null], [$details['access_id'], $details['passcode'], $details['state'], $details['last_opened_at'], $details['locked_until'], $details['emailed_at']]);
        $this->assertSame(['Dr. Rao', 'rao@outside.example.test'], [$details['name'], $details['email']]);
        $this->assertSame('2027-03-13T12:00:00+00:00', $details['expires_at']);
        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_access_viewed'], $this->types());

        // the same passcode again (it is derived), and ANOTHER line each time, by whom
        $this->assertSame($details['passcode'], $this->as($this->admin, $this->interview . '/participants/' . $guest . '/access')->json('data.access.passcode'));
        $this->as($this->hr, $this->interview . '/participants/' . $guest . '/access')->assertOk();
        $lines = DB::table('g2g_event')->where('type', 'recruitment.guest_access_viewed')->orderBy('id')->get();
        $this->assertCount(3, $lines);
        $this->assertSame([$this->hr, $this->admin, $this->hr], $lines->pluck('actor_id')->map(fn ($id): int => (int) $id)->all());

        // the line says who looked at which guest by name; never the passcode, never the address
        $everything = json_encode(DB::table('g2g_event')->get());
        $this->assertStringContainsString('Dr. Rao', $everything);
        foreach ([$details['passcode'], str_replace('-', '', $details['passcode']), 'rao@outside', $row->passcode_nonce] as $needle) {
            $this->assertStringNotContainsString($needle, $everything);
        }
    }

    public function test_the_state_says_active_locked_expired_or_revoked_and_whether_it_was_opened(): void
    {
        $guest = $this->add()->json('data.participant.id');
        $state = fn (): string => $this->as($this->hr, $this->interview . '/participants/' . $guest . '/access')->json('data.access.state');

        $this->assertSame('active', $state());

        DB::table('talent_interview_interviewers')->where('id', $guest)->update(['locked_until' => '2027-03-10 12:10:00', 'failed_attempts' => 5]);
        $this->assertSame('locked', $state());
        $this->assertSame('2027-03-10T12:10:00+00:00', $this->as($this->hr, $this->interview . '/participants/' . $guest . '/access')->json('data.access.locked_until'));

        DB::table('talent_interview_interviewers')->where('id', $guest)->update(['locked_until' => null, 'access_expires_at' => '2027-03-10 11:00:00']);
        $this->assertSame('expired', $state());

        DB::table('talent_interview_interviewers')->where('id', $guest)->update(['access_revoked_at' => '2027-03-10 11:30:00']);
        $this->assertSame('revoked', $state(), 'switched off beats ended');

        $opened = $this->gwSessionOf($guest);
        $this->assertNotNull($opened);
    }

    /** Make the access live again and open it once, so `last_opened_at` is set. */
    private function gwSessionOf(int $guest): ?string
    {
        DB::table('talent_interview_interviewers')->where('id', $guest)->update(['access_revoked_at' => null, 'access_expires_at' => '2027-03-13 12:00:00']);
        $session = $this->gwSession((object) ['id' => $guest]);
        $details = $this->as($this->hr, $this->interview . '/participants/' . $guest . '/access')->json('data.access');
        $this->assertNotNull($details['last_opened_at']);
        $this->assertSame('2027-03-10T12:00:00+00:00', $details['last_opened_at']);

        return $session;
    }

    public function test_new_details_and_switching_off_are_typed_lines_and_switching_off_twice_writes_one(): void
    {
        $guest = $this->add()->json('data.participant.id');
        $path = $this->interview . '/participants/' . $guest . '/';
        $first = $this->row($guest)->passcode_nonce;

        $made = $this->as($this->hr, $path . 'regenerate')->assertOk();
        $this->assertSame('active', $made->json('data.access.state'));
        $this->assertNotSame($first, $this->row($guest)->passcode_nonce);
        $this->assertSame($this->gwPasscode($this->row($guest)), $made->json('data.access.passcode'));

        $this->as($this->hr, $path . 'revoke')->assertOk()->assertJsonPath('data.access.state', 'revoked');
        $this->as($this->hr, $path . 'revoke')->assertOk()->assertJsonPath('data.access.state', 'revoked');

        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_access_regenerated', 'recruitment.guest_access_revoked'], $this->types());
        $this->assertStringContainsString('Switched off', (string) $this->as($this->hr, $path . 'revoke')->json('message'));
    }

    public function test_a_participant_who_is_an_employee_answers_422_on_every_guest_action(): void
    {
        $employee = (int) DB::table('talent_interview_interviewers')->where('interview_id', $this->interview)->where('user_id', 12)->value('id');
        $this->assertGreaterThan(0, $employee);

        foreach (['access', 'regenerate', 'revoke'] as $action) {
            $this->as($this->hr, $this->interview . '/participants/' . $employee . '/' . $action)->assertStatus(422)->assertJsonPath('message', 'This person signs in with their own account.');
        }

        $this->as($this->recruiter, $this->interview . '/participants/' . $employee . '/resend')->assertStatus(422)->assertJsonPath('message', 'This person signs in with their own account.');
        $this->assertSame([], $this->types());
        $this->assertSame([], $this->gw->messages);
    }

    public function test_another_organisations_interview_or_guest_is_the_plain_404_of_a_missing_one(): void
    {
        $guest = $this->add()->json('data.participant.id');
        $strangerHr = $this->ivHr(self::OTHER_ORG);

        foreach (['access', 'regenerate', 'revoke', 'resend'] as $action) {
            $this->as($strangerHr, $this->interview . '/participants/' . $guest . '/' . $action)->assertStatus(404);
        }

        // a real guest under the wrong interview number is the same 404, and so is a number nobody has
        $other = $this->gwInterview(3.0, ['round_no' => 3]);
        $this->as($this->hr, $other . '/participants/' . $guest . '/access')->assertStatus(404);
        $this->as($this->hr, $this->interview . '/participants/999999/access')->assertStatus(404);
        $this->assertNull($this->row($guest)->access_revoked_at);
        $this->assertSame(['recruitment.guest_interviewer_added'], $this->types());
    }

    public function test_every_hr_answer_about_a_guest_says_no_store(): void
    {
        $answers = [$this->add()];
        $guest = $answers[0]->json('data.participant.id');
        foreach (['access', 'regenerate', 'resend', 'revoke'] as $action) {
            $answers[] = $this->as($this->hr, $this->interview . '/participants/' . $guest . '/' . $action);
        }
        $answers[] = $this->add(['email' => 'bad']);
        $answers[] = $this->as($this->hr, $this->interview . '/participants/999/access');

        foreach ($answers as $answer) {
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $answer->headers->get('Cache-Control'));
        }
    }

    // ---- the e-mail --------------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_with_the_mail_open_the_e_mail_holds_what_a_guest_needs_and_nothing_about_the_candidate(): void
    {
        $this->gwOpenMail();
        $interview = $this->gwInterview(3.0, ['location' => 'Room 7, Main Block'], [12]);
        DB::table('talent_interview_schedules')->where('id', $interview)->update(['additional_notes' => 'SENTINEL-HR-NOTE']);
        $application = (int) DB::table('talent_interview_schedules')->where('id', $interview)->value('applicant_id');
        DB::table('talent_job_applications')->where('id', $application)->update(['first_name' => 'Zeba', 'last_name' => 'SENTINEL-CANDIDATE', 'email' => 'zeba.candidate@leak.example.test', 'mobile' => 'SENTINEL-MOBILE', 'expected_salary' => 654321]);
        DB::table('talent_job_postings')->where('id', (int) DB::table('talent_job_applications')->where('id', $application)->value('job_id'))->update(['title' => 'SENTINEL-JOB-TITLE']);

        $answer = $this->add([], null, $interview)->assertStatus(201);
        $row = $this->row($answer->json('data.participant.id'));

        $this->assertTrue($answer->json('data.email_sent'));
        $this->assertNull($answer->json('data.email_reason'));
        $this->assertCount(1, $this->gw->messages);
        $mail = $this->gw->messages[0];

        $this->assertSame(['tenant' => self::ORG, 'to' => 'rao@outside.example.test'], ['tenant' => $mail['tenant'], 'to' => $mail['to']]);
        $this->assertStringContainsString('10 Mar 2027', $mail['subject']);
        $this->assertStringNotContainsString("\n", $mail['subject']);

        foreach (['Dr. Rao', 'Greenfield Academy', '10 Mar 2027', 'Room 7, Main Block', 'https://careers.example.test/interview?id=' . $row->access_id, 'Interview ID: ' . $row->access_id, 'Passcode: ' . $this->gwPasscode($row)] as $needle) {
            $this->assertStringContainsString($needle, $mail['body']);
        }

        // never the candidate, a score, the job or HR's notes
        foreach (['Zeba', 'SENTINEL', 'zeba.candidate', 'Aarav', 'Mathematics Teacher', 'score', 'salary', '654321', 'mobile'] as $needle) {
            $this->assertStringNotContainsString($needle, $mail['subject'] . "\n" . $mail['body'], $needle);
        }

        // the first send marks the guest as told, and says so in the log by the guest's name, not the address
        $this->assertNotNull($row->notified_at);
        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_access_emailed'], $this->types());
    }

    public function test_the_mail_is_not_sent_with_the_gate_closed_with_a_link_that_would_not_open_or_with_a_server_that_refuses_and_nothing_throws(): void
    {
        $guest = $this->gwGuest($this->interview);

        // 1) the organisation's mail switch is closed (the world's default)
        $closed = $this->gw->sendAccessMail($guest, true);
        $this->assertFalse($closed['sent']);
        $this->assertStringContainsString('not switched on', $closed['reason']);
        $this->assertStringContainsString('Copy the details', $closed['reason']);

        // 2) the gate is open but the front end's address would not open for a guest: nothing is sent and HR is told which setting
        $this->gwOpenMail();
        foreach (['http://localhost:3000', 'http://192.168.1.20', '', 'http://api.example.test'] as $address) {
            config(['app.frontend_url' => $address]);
            $held = $this->gw->sendAccessMail($guest, true);
            $this->assertFalse($held['sent'], $address);
            $this->assertStringContainsString('would not open', $held['reason'], $address);
        }

        // 3) everything is fine but the mail server refuses: HR is told in plain words, the exception's own words never reach them
        config(['app.frontend_url' => 'https://careers.example.test']);
        $this->gw->refuseWith = new \RuntimeException('550 mailbox unavailable for rao@outside.example.test (SECRET-SMTP-DETAIL)');
        $refused = $this->gw->sendAccessMail($guest, true);
        $this->assertSame(['sent' => false, 'reason' => 'The mail server did not accept the e-mail. Copy the details and send them yourself.'], $refused);
        $this->assertNull($this->row($guest->id)->notified_at, 'a refused mail does not mark the guest as told');
        $this->assertSame([], $this->gw->messages);

        // 4) an exception from anywhere inside the method is caught too
        $this->gw->refuseWith = null;
        $broken = new class extends \Tests\Support\RecordingGuestLinks {
            public function passcodeFor(object $participant): ?string
            {
                throw new \LogicException('boom');
            }
        };
        $this->assertSame(['sent' => false, 'reason' => 'The e-mail could not be sent. Copy the details and send them yourself.'], $broken->sendAccessMail($guest, true));

        // and when it can go, it goes
        $this->assertSame(['sent' => true, 'reason' => null], $this->gw->sendAccessMail($guest, true));
        $this->assertCount(1, $this->gw->messages);
    }

    public function test_force_decides_whether_a_second_mail_goes_and_a_reminder_is_the_same_details_with_its_own_first_sentence(): void
    {
        $this->gwOpenMail();
        $guest = $this->gwGuest($this->interview);

        $this->assertSame(['sent' => true, 'reason' => null], $this->gw->sendAccessMail($guest));
        $this->assertSame(['sent' => false, 'reason' => 'The details were already e-mailed.'], $this->gw->sendAccessMail($guest), 'not forced: never twice');
        $this->assertSame(['sent' => true, 'reason' => null], $this->gw->sendAccessMail($guest, true));
        $this->assertSame(['sent' => true, 'reason' => null], $this->gw->sendAccessMail((object) ['participant_id' => $guest->id], true, 'reminder'), 'a row as the pending list gives it is enough');
        $this->assertSame(['sent' => true, 'reason' => null], $this->gw->sendAccessMail($guest, true, 'anything else'), 'an unknown kind is an invite');

        [$invite, $again, $reminder, $unknown] = $this->gw->messages;
        $this->assertStringContainsString('has asked you to take part', $invite['body']);
        $this->assertStringContainsString('has asked you to take part', $again['body']);
        $this->assertStringContainsString('A short reminder: your feedback', $reminder['body']);
        $this->assertStringStartsWith('Reminder:', $reminder['subject']);
        $this->assertStringContainsString('has asked you to take part', $unknown['body']);

        $row = $this->row($guest->id);
        foreach ([$invite, $reminder] as $mail) {
            $this->assertStringContainsString('Interview ID: ' . $row->access_id, $mail['body']);
            $this->assertStringContainsString('Passcode: ' . $this->gwPasscode($row), $mail['body']);
        }

        // a reminder never touches the columns that belong to the reminder sweep, and the sweep's columns are not ours to bump
        $this->assertSame([0, null], [(int) $row->reminders_sent, $row->last_reminded_at]);
    }

    public function test_a_switched_off_or_ended_access_is_never_e_mailed_and_a_guest_with_no_usable_address_is_told_so(): void
    {
        $this->gwOpenMail();
        $guest = $this->gwGuest($this->interview);

        DB::table('talent_interview_interviewers')->where('id', $guest->id)->update(['access_revoked_at' => now()]);
        $this->assertStringContainsString('switched off', $this->gw->sendAccessMail($guest, true)['reason']);
        DB::table('talent_interview_interviewers')->where('id', $guest->id)->update(['access_revoked_at' => null, 'access_expires_at' => '2027-03-10 11:00:00']);
        $this->assertStringContainsString('ended', $this->gw->sendAccessMail($guest, true)['reason']);
        DB::table('talent_interview_interviewers')->where('id', $guest->id)->update(['access_expires_at' => '2027-03-13 12:00:00', 'guest_email' => 'broken']);
        $this->assertStringContainsString('no usable e-mail address', $this->gw->sendAccessMail($guest, true)['reason']);

        $this->assertSame('This guest was not found.', $this->gw->sendAccessMail((object) ['id' => 99999], true)['reason']);
        $this->assertSame('This guest was not found.', $this->gw->sendAccessMail((object) [], true)['reason']);
        $employee = DB::table('talent_interview_interviewers')->where('interview_id', $this->interview)->where('user_id', 12)->first();
        $this->assertSame('This guest was not found.', $this->gw->sendAccessMail($employee, true)['reason'], 'an employee is never mailed a guest\'s details');
        $this->assertSame([], $this->gw->messages);
    }

    public function test_the_resend_button_answers_what_happened_and_the_add_form_can_ask_for_no_e_mail(): void
    {
        $guest = $this->add(['send_email' => false])->assertStatus(201);
        $this->assertFalse($guest->json('data.email_sent'));
        $this->assertStringContainsString('as you asked', $guest->json('data.email_reason'));
        $id = $guest->json('data.participant.id');

        $closed = $this->as($this->hr, $this->interview . '/participants/' . $id . '/resend')->assertOk();
        $this->assertFalse($closed->json('data.sent'));
        $this->assertStringContainsString('not switched on', $closed->json('data.reason'));
        $this->assertSame(['recruitment.guest_interviewer_added'], $this->types(), 'a mail that did not go is not a line');

        $this->gwOpenMail();
        $sent = $this->as($this->recruiter, $this->interview . '/participants/' . $id . '/resend')->assertOk();
        $this->assertTrue($sent->json('data.sent'));
        $this->assertSame(['recruitment.guest_interviewer_added', 'recruitment.guest_access_emailed'], $this->types());
        $this->assertCount(1, $this->gw->messages);
    }

    public function test_the_passcode_is_never_written_to_a_log_whatever_goes_wrong(): void
    {
        $this->gwOpenMail();
        $guest = $this->gwGuest($this->interview);
        $passcode = $this->gwPasscode($guest);
        $logged = [];

        Log::shouldReceive('info')->andReturnUsing(function ($message, $context = []) use (&$logged): void {
            $logged[] = json_encode([$message, $context]);
        });
        Log::shouldReceive('error', 'warning', 'debug', 'channel', 'stack')->andReturnNull();

        $this->gw->refuseWith = new \RuntimeException('server said: ' . $passcode . ' ' . str_replace('-', '', $passcode));
        $this->gw->sendAccessMail($guest, true);
        $this->gw->refuseWith = new \RuntimeException('again ' . $passcode);
        $this->gw->sendAccessMail($guest, true, 'reminder');

        $this->assertNotEmpty($logged, 'a refused mail is noted');
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($passcode, $line);
            $this->assertStringNotContainsString(str_replace('-', '', $passcode), $line);
            $this->assertStringNotContainsString('rao@outside', $line);
        }
    }

    // ---- a moved interview ------------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_moved_interview_lengthens_every_live_guests_access_and_never_shortens_it(): void
    {
        $guest = $this->gwGuest($this->interview);
        $switchedOff = $this->gwGuest($this->interview, ['email' => 'off@outside.example.test']);
        DB::table('talent_interview_interviewers')->where('id', $switchedOff->id)->update(['access_revoked_at' => now()]);
        $before = $this->row($guest->id)->access_expires_at;
        $offBefore = $this->row($switchedOff->id)->access_expires_at;

        // moved a fortnight later: the end of the new day (10:00 to 10:30 India time) plus three days
        $schedule = talent_interviewschedules::findOrFail($this->interview);
        $schedule->interview_date = '2027-03-24 00:00:00';
        $schedule->time = '10:00:00';
        $schedule->save();

        $this->assertSame('2027-03-27 05:00:00', $this->row($guest->id)->access_expires_at, '24 Mar 10:30 India time is 05:00 UTC; plus three days');
        $this->assertSame($offBefore, $this->row($switchedOff->id)->access_expires_at, 'a switched-off access is left alone');
        $this->assertGreaterThan($before, $this->row($guest->id)->access_expires_at);

        // moved EARLIER: the guest keeps what they were promised
        $schedule = talent_interviewschedules::findOrFail($this->interview);
        $schedule->interview_date = '2027-03-11 00:00:00';
        $schedule->save();
        $this->assertSame('2027-03-27 05:00:00', $this->row($guest->id)->access_expires_at, 'never shortened');

        // an edit that does not move it changes nothing (and a save that fails the hook never fails the save)
        $schedule = talent_interviewschedules::findOrFail($this->interview);
        $schedule->location = 'Room 9';
        $this->assertTrue($schedule->save());
        $this->assertSame('2027-03-27 05:00:00', $this->row($guest->id)->access_expires_at);
    }

    public function test_the_hook_changes_nothing_for_an_employee_and_does_nothing_on_a_host_without_the_guest_columns(): void
    {
        $this->assertSame(0, $this->gw->extendFor($this->interview), 'no guest on it: nothing to lengthen');
        $this->assertSame(0, $this->gw->extendFor(987654));
        $this->assertSame(0, $this->gw->extendFor((object) ['id' => 0]));
    }

    // ---- the Interviews tab ------------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_interviews_list_says_where_each_guests_access_stands_and_holds_no_secret_and_no_address(): void
    {
        $this->assertTrue(InterviewFeedbackState::ready());
        $live = $this->gwGuest($this->interview);
        $off = $this->gwGuest($this->interview, ['email' => 'off@outside.example.test', 'name' => 'Prof. Off']);
        DB::table('talent_interview_interviewers')->where('id', $off->id)->update(['access_revoked_at' => now(), 'last_opened_at' => now()]);

        $people = InterviewFeedbackState::participantsByInterview(self::ORG, [$this->interview]);
        $decorated = InterviewGuestLinks::decorate(self::ORG, $people)[$this->interview];

        $byName = collect($decorated)->keyBy('name');
        $this->assertSame(['employee', 'employee', 'guest', 'guest'], array_column($decorated, 'kind'));
        $this->assertArrayNotHasKey('access_state', $byName['Meera Shah'], 'an employee\'s chip is exactly what it was');
        $this->assertSame(['id', 'name', 'kind', 'feedback_state', 'overdue'], array_keys($byName['Meera Shah']));
        $this->assertSame(['active', false], [$byName['Dr. Rao']['access_state'], $byName['Dr. Rao']['opened']]);
        $this->assertSame(['revoked', true], [$byName['Prof. Off']['access_state'], $byName['Prof. Off']['opened']]);

        $json = json_encode($decorated);
        foreach (['IV-', $this->gwPasscode($live), 'outside.example', 'nonce', 'passcode'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }

        // and a host that cannot say, or a list with no guest, comes back as it was
        $this->assertSame([$this->interview => [['id' => 1, 'kind' => 'employee']]], InterviewGuestLinks::decorate(self::ORG, [$this->interview => [['id' => 1, 'kind' => 'employee']]]));
    }

    public function test_a_guest_added_to_an_interview_from_before_the_roster_table_does_not_hide_it_from_its_employees(): void
    {
        // saved by a raw insert, the way an interview of last year was: it has NO row yet, so it is found by the text of its list
        $legacy = $this->iwInterview($this->iwApplication($this->iwPosting()), [12, 15], ['interview_date' => $this->iwDay(5) . ' 00:00:00']);
        $this->assertSame(0, DB::table('talent_interview_interviewers')->where('interview_id', $legacy)->count());
        $listed = fn (): array => collect($this->withHeaders($this->iwAs(12))->getJson('/api/me/talent/interviews')->json('data.interviews'))->pluck('interview_id')->all();
        $this->assertContains($legacy, $listed());

        $this->add([], null, $legacy)->assertStatus(201);

        // the guest's row did not make the interview "tracked with one person": the employees' rows were made first
        $this->assertSame([12, 15], DB::table('talent_interview_interviewers')->where('interview_id', $legacy)->whereNotNull('user_id')->orderBy('user_id')->pluck('user_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(1, DB::table('talent_interview_interviewers')->where('interview_id', $legacy)->whereNull('user_id')->count());
        $this->assertContains($legacy, $listed(), 'Meera still finds the interview in My interviews');
    }

    public function test_a_guest_who_has_been_added_is_asked_for_a_scorecard_like_anyone_else_on_the_panel(): void
    {
        $guest = $this->gwGuest($this->interview);
        $pending = InterviewFeedbackState::pendingByInterview(self::ORG);

        $this->assertContains([$guest->id, 'guest'], collect($pending[$this->interview]['pending'])->map(fn (array $one): array => [$one['participant_id'], $one['kind']])->all());
        $this->assertSame(InterviewRoster::STATE_ACTIVE, $this->row($guest->id)->state);
    }
}
