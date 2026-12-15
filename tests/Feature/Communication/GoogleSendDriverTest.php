<?php

namespace Tests\Feature\Communication;

use App\Domain\Communication\Dispatch\Attempt;
use App\Domain\Communication\Driver\DriverMessage;
use App\Domain\Communication\Driver\DriverRegistry;
use App\Domain\Communication\Driver\DriverResult;
use App\Domain\Communication\Driver\GoogleSendDriver;
use App\Domain\Communication\Send\Communicator;
use App\Domain\Communication\Send\MessageRequest;
use App\Domain\Communication\Send\Recipient;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The Google send driver against FAKED Google answers (Http::fake: nothing leaves the process, no Google account exists). It pins the two requests a send is made of, what each answer
 * means, and the rules that make a personal account safe: a send-only scope, no words kept, nothing sent without the owner's client, the safety floor, and "reconnect" instead of a retry
 * when Google says the connection is gone.
 *
 * It does NOT prove the real Google API accepts these requests (that needs the owner's OAuth client and a test account: "not verified", and the connect flow is not built).
 */
class GoogleSendDriverTest extends TestCase
{
    private const T = 6601;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC', 'communication.floor' => 'off', 'communication.allowlist' => ['emails' => [], 'phones' => []],
            'communication.google.client_id' => 'FAKE-CLIENT-ID', 'communication.google.client_secret' => 'FAKE-CLIENT-SECRET',
        ]);

        foreach (['2027_01_14_100000_create_g2g_comm_ledger_tables', '2027_01_14_100100_create_g2g_comm_config_tables'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        Schema::create('tenant_setting', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('school_setup', function ($t) {
            $t->integer('id')->primary();
            $t->integer('parent_sub_institute_id')->nullable();
            $t->integer('outbound_email_enabled')->default(0);
        });
        Schema::create('tbluser', function ($t) {
            $t->integer('id')->primary();
            $t->integer('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
        });
        Schema::create('g2g_notification', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('event_id')->nullable();
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_url', 255)->nullable();
            $t->string('recipient_reason', 64);
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->nullable();
        });

        DB::table('school_setup')->insert(['id' => self::T, 'outbound_email_enabled' => 1]);
        DB::table('tbluser')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'first_name' => 'Priya', 'last_name' => 'Shah', 'email' => 'priya@example.test', 'mobile' => ''],
            ['id' => 2, 'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Rao', 'email' => 'asha@example.test', 'mobile' => ''],
        ]);
        DB::table('tenant_setting')->insert(['sub_institute_id' => self::T, 'setting_key' => 'comm.mode', 'setting_value' => 'live']);

        Ledger::forgetReady();
        Settings::forget();
    }

    private function account(string $state = 'connected', int $tenant = self::T): int
    {
        return (int) DB::table('g2g_comm_account')->insertGetId([
            'sub_institute_id' => $tenant, 'channel' => 'email', 'driver' => 'google_send', 'owner_kind' => 'person', 'owner_ref' => '1', 'label' => 'My Gmail',
            'identity' => 'priya@example.test', 'credentials' => Crypt::encryptString(json_encode(['refresh_token' => 'FAKE-REFRESH-TOKEN'])), 'state' => $state,
        ]);
    }

    private function message(int $id, string $to = 'asha@example.test', int $tenant = self::T): DriverMessage
    {
        return new DriverMessage($tenant, "google:{$id}", 'email', $to, 'Asha Rao', 'Welcome', "Hello Asha,\n\nYour laptop is ready.", 'default', null);
    }

    private function google(array $token = ['access_token' => 'FAKE-ACCESS-TOKEN', 'expires_in' => 3599], array $send = ['id' => 'gmail-msg-1', 'threadId' => 't1']): void
    {
        Http::fake([
            GoogleSendDriver::TOKEN_URL => Http::response($token, isset($token['error']) ? 400 : 200),
            GoogleSendDriver::SEND_URL => Http::response($send, isset($send['error']) ? 429 : 200),
        ]);
    }

    public function test_a_send_is_two_requests_and_the_message_id_is_all_accepted_means(): void
    {
        $id = $this->account();
        $this->google();

        $result = (new GoogleSendDriver())->send($this->message($id));

        $this->assertSame(DriverResult::ACCEPTED, $result->outcome);
        $this->assertSame('gmail-msg-1', $result->providerMessageId);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->url() === GoogleSendDriver::TOKEN_URL
            && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'FAKE-REFRESH-TOKEN' && $r['client_id'] === 'FAKE-CLIENT-ID' && $r['client_secret'] === 'FAKE-CLIENT-SECRET');
        Http::assertSent(function (Request $r) {
            if ($r->url() !== GoogleSendDriver::SEND_URL) {
                return false;
            }

            // the whole message is one base64url text in `raw`, as the Gmail API wants it
            $this->assertSame('Bearer FAKE-ACCESS-TOKEN', $r->header('Authorization')[0] ?? null, 'the short-lived access token, not the refresh token');
            $this->assertDoesNotMatchRegularExpression('/[+\/=]/', (string) $r['raw'], 'base64url: no +, / or padding');
            $mime = base64_decode(strtr((string) $r['raw'], '-_', '+/'));
            $this->assertStringContainsString('From: priya@example.test', $mime);
            $this->assertStringContainsString('To: Asha Rao <asha@example.test>', $mime);
            $this->assertStringContainsString('Subject: Welcome', $mime);
            $this->assertStringContainsString('Your laptop is ready.', $mime);

            return true;
        });
    }

    public function test_nothing_is_sent_until_the_owner_has_supplied_a_google_client(): void
    {
        config(['communication.google.client_id' => null, 'communication.google.client_secret' => '']);
        $id = $this->account();
        Http::fake();

        $result = (new GoogleSendDriver())->send($this->message($id));

        $this->assertSame(DriverResult::FAILED, $result->outcome);
        $this->assertStringContainsString('not set up', $result->sentence);
        $this->assertFalse($result->retryable);
        Http::assertNothingSent();
    }

    public function test_a_connection_google_has_taken_back_says_reconnect_and_is_never_retried(): void
    {
        $id = $this->account();
        $this->google(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']);

        $result = (new GoogleSendDriver())->send($this->message($id));

        $this->assertSame(DriverResult::FAILED, $result->outcome);
        $this->assertFalse($result->retryable, 'asking again cannot bring the connection back');
        $this->assertStringContainsString('connect it again', $result->sentence);
        $this->assertSame('needs_reconnect', DB::table('g2g_comm_account')->where('id', $id)->value('state'), 'the account itself now says so, so every screen and the resolver see it');

        // and an account in that state is not even tried
        Http::fake();
        $again = (new GoogleSendDriver())->send($this->message($id));
        $this->assertStringContainsString('not connected', $again->sentence);
        Http::assertNothingSent();
    }

    public function test_google_limits_and_trouble_are_worth_waiting_for_and_a_silent_google_is_unknown(): void
    {
        $id = $this->account();

        $this->google(send: ['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'errors' => [['reason' => 'rateLimitExceeded']]]]);
        $limited = (new GoogleSendDriver())->send($this->message($id));
        $this->assertSame(DriverResult::FAILED, $limited->outcome);
        $this->assertTrue($limited->retryable);

        Http::fake([GoogleSendDriver::TOKEN_URL => Http::response(['access_token' => 'T']), GoogleSendDriver::SEND_URL => Http::response('', 503)]);
        $this->assertTrue((new GoogleSendDriver())->send($this->message($id))->retryable, 'a 5xx from Google may get better');

        Http::fake([GoogleSendDriver::TOKEN_URL => Http::response(['access_token' => 'T']), GoogleSendDriver::SEND_URL => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
        $silent = (new GoogleSendDriver())->send($this->message($id));
        $this->assertSame(DriverResult::UNKNOWN, $silent->outcome, 'the request went out and no answer came back: Google may have sent it');
        $this->assertFalse($silent->retryable);

        $this->assertSame('connected', DB::table('g2g_comm_account')->where('id', $id)->value('state'), 'trouble is not a reason to disconnect');
    }

    public function test_the_safety_floor_holds_a_stranger_before_any_request_is_made(): void
    {
        config(['communication.floor' => 'enforce', 'communication.allowlist' => ['emails' => ['qa@example.test'], 'phones' => []]]);
        $id = $this->account();
        Http::fake();

        $held = (new GoogleSendDriver())->send($this->message($id, 'stranger@example.org'));

        $this->assertSame(DriverResult::HELD, $held->outcome);
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('g2g_comm_message')->count(), 'the check records nothing: the message already has its own row');
    }

    public function test_another_organisations_account_is_never_used(): void
    {
        $theirs = $this->account('connected', self::T + 1);
        Http::fake();

        $result = (new GoogleSendDriver())->send($this->message($theirs));

        $this->assertSame(DriverResult::FAILED, $result->outcome);
        $this->assertStringContainsString('not available', $result->sentence);
        Http::assertNothingSent();
    }

    public function test_through_communicator_a_persons_message_goes_once_and_its_words_are_not_kept(): void
    {
        $id = $this->account();
        $this->google();
        $communicator = new Communicator(attempt: new Attempt(drivers: new DriverRegistry(['google' => new GoogleSendDriver()])));

        $out = $communicator->send(new MessageRequest(
            self::T, 'hr.employee_message', 'hrms', [new Recipient(userId: 2)],
            ['person_name' => 'Asha', 'headline' => 'Welcome', 'message' => 'Your laptop is ready.', 'sender_name' => 'Priya'], 'personal-1', 1, "google:{$id}",
        ));

        $email = array_values(array_filter($out, fn ($o) => $o->channel === 'email'))[0];
        $this->assertSame('accepted', $email->state);
        $this->assertSame("google:{$id}", $email->accountKey);

        $row = DB::table('g2g_comm_message')->where('channel', 'email')->first();
        $this->assertSame('accepted', $row->state);
        $this->assertSame('gmail-msg-1', $row->provider_message_id);
        $this->assertNull($row->body, "a person's own words are not kept once the message has stopped waiting");
        $this->assertNotNull($row->subject, 'who, when, which kind and what state are kept');
        $this->assertSame(1, DB::table('g2g_comm_message')->where('channel', 'email')->count(), 'one row: the seam is not under a direct Google call');
        $this->assertSame('Handed to the mail server', $email->toArray()['state_label'], 'accepted is never "delivered"');
    }
}
