<?php

namespace Tests\Support;

use App\Services\Talent\InterviewGuestLinks;
use App\Support\MailGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * The world the OUTSIDE-GUEST DOOR (Talent interviewer programme, wave 3, slice S5: InterviewGuestLinks, the public routes `api/interview-guest/*` and the HR routes that add a guest and show,
 * renew and switch off their access) is tested in.
 *
 * It is S4's interview world (people of two organisations with real Sanctum tokens, a posting, an application, schedules saved THROUGH THE MODEL so the roster hook runs, the scorecard table, the
 * two real wave 2 migrations, a frozen clock: 2027-03-10 12:00 UTC) plus what a guest needs:
 *   - an application key (a test has none unless it sets one) and a front-end address that opens for a candidate, so the e-mail guard `CandidateLink::unreachableForCandidates()` is quiet;
 *   - the two tables the e-mail and the page read: `school_setup` (the organisation's mail switch; CLOSED for everybody until a test calls `gwOpenMail()`) and `institute_detail` (the name);
 *   - the master e-mail switch FORCED OFF whatever this machine's environment says, and the default mailer kept in memory: nothing here can send a message. The one seam of the guest e-mail is replaced
 *     by RecordingGuestLinks, so even a test that opens the gate sees only what would have been sent.
 * `buildGuestWorld()` goes in setUp and `tearDownGuestWorld()` in tearDown.
 */
trait BuildsGuestInterviewWorld
{
    use BuildsInterviewWorld;

    protected ?RecordingGuestLinks $gw = null;

    /** @var array<string, string|false> what the master e-mail switch was before the test */
    private array $gwSavedEnv = [];

    protected function buildGuestWorld(bool $migrated = true): void
    {
        foreach (['G2G_NOTIFY_EMAIL'] as $name) {
            $this->gwSavedEnv[$name] = getenv($name);
            putenv($name . '=false');
            $_ENV[$name] = 'false';
            $_SERVER[$name] = 'false';
        }
        $this->assertFalse(MailGate::allowed(), 'the master e-mail switch must be off in this test');
        config(['mail.default' => 'array', 'app.key' => 'base64:' . base64_encode('0123456789abcdef0123456789abcdef'), 'app.url' => 'http://api.example.test', 'app.frontend_url' => 'https://careers.example.test']);

        $this->buildInterviewWorld($migrated);

        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->boolean('outbound_email_enabled')->default(false);
        });
        DB::table('school_setup')->insert([['id' => self::ORG, 'outbound_email_enabled' => 0], ['id' => self::OTHER_ORG, 'outbound_email_enabled' => 0]]);

        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('organization_name')->nullable();
        });
        DB::table('institute_detail')->insert(['sub_institute_id' => self::ORG, 'organization_name' => 'Greenfield Academy']);

        $this->gw = new RecordingGuestLinks();
        $this->app->instance(InterviewGuestLinks::class, $this->gw);
    }

    protected function tearDownGuestWorld(): void
    {
        foreach ($this->gwSavedEnv as $name => $was) {
            if ($was === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv($name . '=' . $was);
                $_ENV[$name] = $_SERVER[$name] = $was;
            }
        }

        $this->tearDownInterviewWorld();
    }

    /** The organisation's own mail switch, opened for ONE organisation (the master switch stays off, and the seam is the recording one). */
    protected function gwOpenMail(int $tenant = self::ORG): void
    {
        DB::table('school_setup')->where('id', $tenant)->update(['outbound_email_enabled' => 1]);
    }

    /**
     * A guest added the way HR adds one (the service, so the real rules ran). Returns the participant row as stored.
     *
     * @param  array<string, mixed>  $over  `name`, `email`, `tenant`
     */
    protected function gwGuest(int $interviewId, array $over = []): object
    {
        $result = $this->gw->addGuest($over['tenant'] ?? self::ORG, $interviewId, $over['name'] ?? 'Dr. Rao', $over['email'] ?? 'rao@outside.example.test', $over['actor'] ?? null);
        $this->assertTrue($result['ok'], 'the guest should have been added: ' . $result['message']);

        return DB::table('talent_interview_interviewers')->where('id', $result['data']['participant']['id'])->first();
    }

    /** The passcode as HR reads it (`ABCD-2KQ7`), derived from the row. */
    protected function gwPasscode(object $row): string
    {
        return (string) $this->gw->passcodeFor(DB::table('talent_interview_interviewers')->where('id', $row->id)->first());
    }

    /** One ordinary interview of the organisation, with Meera (12) and Dev (15) on the panel, that ended `$endedHoursAgo` hours ago. */
    protected function gwInterview(float $endedHoursAgo = 3.0, array $over = [], array $panel = [12, 15]): int
    {
        foreach ([12 => ['Meera', 'Shah'], 15 => ['Dev', 'Patel']] as $id => [$first, $last]) {
            if (! DB::table('tbluser')->where('id', $id)->exists()) {
                $this->iwUser(['id' => $id, 'first_name' => $first, 'last_name' => $last]);
            }
        }

        return $this->ivInterview($this->iwApplication($this->iwPosting()), $panel, $over, $endedHoursAgo)->id;
    }

    /** @param array<string, mixed> $server */
    protected function gwPost(string $path, array $body = [], array $server = []): TestResponse
    {
        return $this->withServerVariables($server)->postJson('/api/interview-guest/' . ltrim($path, '/'), $body);
    }

    /** @param array<string, mixed> $server */
    protected function gwOpen(string $accessId, string $passcode, array $server = []): TestResponse
    {
        return $this->gwPost('open', ['access_id' => $accessId, 'passcode' => $passcode], $server);
    }

    /** Open the door with the RIGHT details and hand back the session. */
    protected function gwSession(object $guest): string
    {
        $row = DB::table('talent_interview_interviewers')->where('id', $guest->id)->first();
        $response = $this->gwOpen((string) $row->access_id, $this->gwPasscode($row))->assertOk();

        return (string) $response->json('data.session');
    }

    /** The answer every refusal of the door gives: the status and the one sentence. */
    protected function gwAssertRefused(TestResponse $response): void
    {
        $response->assertStatus(403)->assertExactJson(['status' => false, 'message' => InterviewGuestLinks::GENERIC_FAILURE]);
    }
}
