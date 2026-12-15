<?php

namespace Tests\Feature\Communication;

use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Support\TargetResolver;
use App\Domain\Communication\Dispatch\Attempt;
use App\Domain\Communication\Driver\Driver;
use App\Domain\Communication\Driver\DriverMessage;
use App\Domain\Communication\Driver\DriverRegistry;
use App\Domain\Communication\Driver\DriverResult;
use App\Domain\Communication\Provider\CommunicationProvider;
use App\Domain\Communication\Send\Communicator;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Communication as seen by the Workflows engine: ONE action that goes through Communicator, so a workflow can never send what the Communication system would refuse, and a retry of
 * a step sends nothing twice. The engine's own classes (ActionContext, TargetResolver) are the real ones; the mail server is a fake driver, so nothing is sent. Fake people only.
 *
 * It does NOT prove the provider is listed in config/automation.php (that file is the Workflows session's) or how the builder draws the action.
 */
class CommunicationProviderTest extends TestCase
{
    private const T = 6601;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC', 'communication.floor' => 'off', 'communication.allowlist' => ['emails' => [], 'phones' => []]]);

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
        Schema::create('smtp_details', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('label');
            $t->string('module_key');
            $t->string('gmail');
            $t->string('from_name')->nullable();
            $t->string('server_address');
            $t->integer('port');
            $t->text('password')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->integer('id')->primary();
            $t->integer('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('user_preferences', function ($t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->text('pref_value')->nullable();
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
        DB::table('smtp_details')->insert(['sub_institute_id' => self::T, 'label' => 'School mail', 'module_key' => 'default', 'gmail' => 'office@example.test', 'server_address' => 'mail.example.test', 'port' => 587, 'password' => Crypt::encryptString('FAKE')]);
        DB::table('tbluser')->insert(['id' => 1, 'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Rao', 'email' => 'asha@example.test', 'mobile' => '9000000001']);

        Ledger::forgetReady();
        Settings::forget();
    }

    private function mode(string $mode): void
    {
        DB::table('tenant_setting')->where('setting_key', 'comm.mode')->delete();
        DB::table('tenant_setting')->insert(['sub_institute_id' => self::T, 'setting_key' => 'comm.mode', 'setting_value' => $mode]);
        Settings::forget();
    }

    /** @return array{0: CommunicationProvider, 1: object} the provider and its fake mail driver */
    private function provider(): array
    {
        $driver = new class implements Driver {
            public int $calls = 0;

            public function send(DriverMessage $message): DriverResult
            {
                $this->calls++;

                return DriverResult::accepted('<ok@example.test>');
            }
        };

        return [new CommunicationProvider(new Communicator(attempt: new Attempt(drivers: new DriverRegistry(['smtp' => $driver])))), $driver];
    }

    private function context(string $key = 'step-1'): ActionContext
    {
        return new ActionContext(self::T, 5, 8, 'send', sha1($key), 1, null, 'tenant', self::T, [], CarbonImmutable::now(), new TargetResolver());
    }

    /** @param  array<string, mixed>  $params */
    private function act(CommunicationProvider $provider, ActionContext $context, array $params = []): \App\Domain\Automation\Registry\ActionResult
    {
        return ($provider->actions()[0]->runner)($context, $params + ['to' => 'owner', 'message_type' => 'hr.employee_message', 'note' => 'Your laptop is ready.']);
    }

    public function test_one_action_is_offered_for_people_and_only_workflow_messages_are_listed(): void
    {
        [$provider] = $this->provider();
        $action = $provider->actions()[0];

        $this->assertSame('platform', $provider->module());
        $this->assertSame([], $provider->triggers());
        $this->assertCount(1, $provider->actions());
        $this->assertSame('communication.send', $action->key);
        $this->assertSame('targets', $action->affects, 'it reaches only the people the step names');

        $options = $action->param('message_type')->options;
        $this->assertContains('hr.employee_message', $options);
        $this->assertContains('performance.review_reminder', $options);
        $this->assertNotContains('recruitment.candidate_message', $options, 'not flagged for workflows');
        $this->assertNotContains('leave.submitted', $options, 'an event notice is not something a workflow sends');
    }

    public function test_in_watch_only_mode_the_history_says_the_mail_was_recorded_and_not_sent(): void
    {
        $this->mode('observe');
        [$provider, $driver] = $this->provider();

        $result = $this->act($provider, $this->context());

        $this->assertStringContainsString('NOT sent', $result->message);
        $this->assertStringContainsString('watch-only', $result->message);
        $this->assertSame(0, $driver->calls);
        $this->assertSame('not_sent', DB::table('g2g_comm_message')->where('channel', 'email')->value('state'));
        $this->assertSame(1, $result->records, 'only the in-app notice reached the person');
    }

    public function test_live_sends_and_the_same_step_run_again_sends_nothing(): void
    {
        $this->mode('live');
        [$provider, $driver] = $this->provider();

        $first = $this->act($provider, $this->context());
        $this->assertSame(1, $driver->calls);
        $this->assertStringContainsString('sent', $first->message);
        $this->assertSame('Your laptop is ready.', DB::table('g2g_notification')->value('body'), 'the note filled the message');
        $this->assertStringContainsString('Asha Rao', (string) DB::table('g2g_comm_message')->where('channel', 'email')->value('body'), "the person's own name filled the greeting");

        // a retry, a re-queued run or a crashed worker: the engine gives the SAME key for the same step
        $again = $this->act($provider, $this->context());
        $this->assertSame(1, $driver->calls, 'the mail server was not asked a second time');
        $this->assertSame(2, DB::table('g2g_comm_message')->count());
        $this->assertSame(1, DB::table('g2g_notification')->count());
        $this->assertStringContainsString('already handled', $again->message);

        // another step is another message
        $this->act($provider, $this->context('step-2'));
        $this->assertSame(2, $driver->calls);
    }

    public function test_a_message_a_workflow_may_not_send_is_refused_in_a_sentence(): void
    {
        [$provider] = $this->provider();

        $this->expectException(ActionRefused::class);
        $this->expectExceptionMessage('not one a workflow may send');

        $this->act($provider, $this->context(), ['message_type' => 'recruitment.candidate_message']);
    }
}
