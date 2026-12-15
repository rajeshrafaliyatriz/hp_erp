<?php

namespace Tests\Feature\Communication;

use App\Domain\Communication\Dispatch\Attempt;
use App\Domain\Communication\Dispatch\Dispatcher;
use App\Domain\Communication\Dispatch\Heartbeat;
use App\Domain\Communication\Driver\Driver;
use App\Domain\Communication\Driver\DriverMessage;
use App\Domain\Communication\Driver\DriverRegistry;
use App\Domain\Communication\Driver\DriverResult;
use App\Domain\Communication\Driver\SmtpDriver;
use App\Domain\Communication\Seam\MailSeam;
use App\Domain\Communication\Seam\SendContext;
use App\Domain\Communication\Send\Communicator;
use App\Domain\Communication\Send\MessageRequest;
use App\Domain\Communication\Send\Recipient;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The whole send path, with the real resolver, ledger, templates, in-app delivery and dispatcher on in-memory sqlite. The mail goes through the real SmtpDriver into Laravel's `array`
 * transport (nothing can leave the process); a fake driver stands in only where a fake is the honest thing (a provider answering "temporary error" or "no answer").
 * Every address is fake (example.test).
 *
 * It does NOT prove: SMS and WhatsApp delivery through their real senders (their own tests do), two PHP processes racing for one message (needs the real database), or a screen.
 */
class CommunicatorTest extends TestCase
{
    private const T = 6601;

    private const OTHER = 6602;

    /** @var list<object> mailers handed out, so a test can count what the array transport really received */
    private array $mailers = [];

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

        DB::table('school_setup')->insert([['id' => self::T, 'outbound_email_enabled' => 1], ['id' => self::OTHER, 'outbound_email_enabled' => 1]]);
        DB::table('smtp_details')->insert(['sub_institute_id' => self::T, 'label' => 'School mail', 'module_key' => 'default', 'gmail' => 'office@example.test', 'server_address' => 'mail.example.test', 'port' => 587, 'password' => Crypt::encryptString('FAKE-PASSWORD')]);
        DB::table('tbluser')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Rao', 'email' => 'asha@example.test', 'mobile' => '9000000001'],
            ['id' => 2, 'sub_institute_id' => self::T, 'first_name' => 'Ben', 'last_name' => 'Iyer', 'email' => 'qa@example.test', 'mobile' => ''],
            ['id' => 9, 'sub_institute_id' => self::OTHER, 'first_name' => 'Zed', 'last_name' => 'Other', 'email' => 'zed@example.test', 'mobile' => ''],
        ]);

        Ledger::forgetReady();
        Settings::forget();
        MailSeam::forgetOpen();
        SendContext::reset();
        $this->live();
    }

    private function live(string $mode = 'live'): void
    {
        DB::table('tenant_setting')->where('setting_key', 'comm.mode')->delete();
        DB::table('tenant_setting')->insert(['sub_institute_id' => self::T, 'setting_key' => 'comm.mode', 'setting_value' => $mode]);
        Settings::forget();
    }

    /** The real SmtpDriver, building an `array` mailer stamped the way MailSender stamps its own. */
    private function smtp(): SmtpDriver
    {
        return new SmtpDriver(function (object $row, string $module) {
            $mailer = Mail::build(['transport' => 'array', 'name' => 'g2g|' . (int) $row->sub_institute_id . '|' . $module . '|' . (int) $row->id]);
            $mailer->alwaysFrom('office@example.test');

            return $this->mailers[] = $mailer;
        });
    }

    private function received(): int
    {
        return array_sum(array_map(static fn ($m) => $m->getSymfonyTransport()->messages()->count(), $this->mailers));
    }

    private function communicator(?Driver $smtp = null): Communicator
    {
        return new Communicator(attempt: new Attempt(drivers: new DriverRegistry(['smtp' => $smtp ?? $this->smtp()])));
    }

    private function request(array $recipients, string $key = 'review-1', bool $inline = true): MessageRequest
    {
        return new MessageRequest(
            self::T, 'hr.employee_message', 'hrms', $recipients,
            ['person_name' => 'Asha', 'headline' => 'Welcome', 'message' => 'Your laptop is ready.', 'sender_name' => 'Priya'], $key, 7, null, $inline,
        );
    }

    /** @param  list<\App\Domain\Communication\Send\SendOutcome>  $outcomes @return array<string, \App\Domain\Communication\Send\SendOutcome> */
    private function byChannel(array $outcomes): array
    {
        return array_column(array_map(static fn ($o) => ['c' => $o->channel, 'o' => $o], $outcomes), 'o', 'c');
    }

    public function test_an_email_goes_through_the_mailbox_is_recorded_once_and_is_handed_over_never_delivered(): void
    {
        $out = $this->byChannel($this->communicator()->send($this->request([new Recipient(userId: 1)])));

        $this->assertSame('accepted', $out['email']->state);
        $this->assertSame('Handed to the mail server', $out['email']->toArray()['state_label'], 'the mail server taking it is not the same as an inbox receiving it');
        $this->assertSame('delivered', $out['inapp']->state);
        $this->assertSame(1, $this->received());

        // exactly one ledger row per channel: the seam stood back, so the same mail is not counted twice
        $this->assertSame(2, DB::table('g2g_comm_message')->count());
        $mail = DB::table('g2g_comm_message')->where('channel', 'email')->first();
        $this->assertSame('communicator', $mail->source);
        $this->assertSame('accepted', $mail->state);
        $this->assertSame('smtp:1', $mail->account_key);
        $this->assertNotNull($mail->provider_message_id);
        $this->assertStringContainsString('Welcome', (string) $mail->subject);
        $this->assertStringContainsString('Your laptop is ready.', (string) $mail->body);
        $this->assertSame('["person_name","headline","message","sender_name"]', $mail->variables, 'only the NAMES of the facts are kept');
        $this->assertSame(1, DB::table('g2g_notification')->count());
        $this->assertNotNull(DB::table('g2g_comm_account_health')->where('account_key', 'smtp:1')->value('last_ok_at'));
    }

    public function test_the_same_send_made_twice_sends_and_writes_nothing_the_second_time(): void
    {
        $communicator = $this->communicator();
        $communicator->send($this->request([new Recipient(userId: 1)]));
        $again = $this->byChannel($communicator->send($this->request([new Recipient(userId: 1)])));

        $this->assertFalse($again['email']->created);
        $this->assertFalse($again['inapp']->created);
        $this->assertSame(1, $this->received(), 'the mail server was asked once');
        $this->assertSame(2, DB::table('g2g_comm_message')->count());
        $this->assertSame(1, DB::table('g2g_notification')->count());

        // another key is another message
        $communicator->send($this->request([new Recipient(userId: 1)], 'review-2'));
        $this->assertSame(2, $this->received());
    }

    public function test_watch_only_mode_records_the_mail_but_sends_nothing_while_the_inbox_notice_still_arrives(): void
    {
        $this->live('observe');

        $out = $this->byChannel($this->communicator()->send($this->request([new Recipient(userId: 1)])));

        $this->assertSame('not_sent', $out['email']->state);
        $this->assertStringContainsString('watch-only', $out['email']->sentence);
        $this->assertSame('observe_captured', DB::table('g2g_comm_message')->where('channel', 'email')->value('reason_code'));
        $this->assertSame(0, $this->received());
        $this->assertSame('delivered', $out['inapp']->state, 'an in-app notice is always delivered');
    }

    public function test_the_floor_holds_a_stranger_and_lets_the_test_recipient_through(): void
    {
        config(['communication.floor' => 'enforce', 'communication.allowlist' => ['emails' => ['qa@example.test'], 'phones' => []]]);

        $stranger = $this->byChannel($this->communicator()->send($this->request([new Recipient(userId: 1)], 'a')));
        $listed = $this->byChannel($this->communicator()->send($this->request([new Recipient(userId: 2)], 'b')));

        $this->assertSame('not_sent', $stranger['email']->state);
        $this->assertSame('floor_held', DB::table('g2g_comm_message')->where('to_address', 'asha@example.test')->value('reason_code'));
        $this->assertSame('accepted', $listed['email']->state);
        $this->assertSame(1, $this->received(), 'only the listed person was mailed');
    }

    public function test_a_person_of_another_organisation_is_never_reached_and_nothing_is_written(): void
    {
        $out = $this->communicator()->send($this->request([new Recipient(userId: 9)]));

        $this->assertCount(1, $out);
        $this->assertSame('not_sent', $out[0]->state);
        $this->assertStringContainsString('no address on file', $out[0]->sentence);
        $this->assertSame(0, DB::table('g2g_comm_message')->count());
        $this->assertSame(0, DB::table('g2g_notification')->count());
        $this->assertSame(0, $this->received());
    }

    public function test_a_switched_off_channel_is_refused_with_the_reason_and_the_other_channel_still_goes(): void
    {
        DB::table('user_preferences')->insert(['user_id' => 1, 'device_id' => '', 'pref_key' => 'comm_pref.hr.employee_message.email', 'pref_value' => '0']);

        $out = $this->byChannel($this->communicator()->send($this->request([new Recipient(userId: 1)])));

        $this->assertSame('not_sent', $out['email']->state);
        $this->assertSame('preference_off', DB::table('g2g_comm_message')->where('channel', 'email')->value('reason_code'));
        $this->assertSame('delivered', $out['inapp']->state);
        $this->assertSame(0, $this->received());
    }

    public function test_the_existing_mail_valve_is_never_loosened(): void
    {
        DB::table('school_setup')->where('id', self::T)->update(['outbound_email_enabled' => 0]);

        $out = $this->byChannel($this->communicator()->send($this->request([new Recipient(userId: 1)])));

        $this->assertSame('not_sent', $out['email']->state);
        $this->assertSame('mail_gate_off', DB::table('g2g_comm_message')->where('channel', 'email')->value('reason_code'));
        $this->assertSame(0, $this->received());
    }

    public function test_a_temporary_error_waits_and_is_tried_again_and_an_unknown_answer_is_never_retried(): void
    {
        $driver = new class implements Driver {
            public array $answers = [];

            public int $calls = 0;

            public function send(DriverMessage $message): DriverResult
            {
                $this->calls++;

                return array_shift($this->answers) ?? DriverResult::accepted('<ok@example.test>');
            }
        };
        $communicator = $this->communicator($driver);
        $dispatcher = new Dispatcher(attempt: new Attempt(drivers: new DriverRegistry(['smtp' => $driver])));

        // a temporary error: back to waiting, with a time, not failed
        $driver->answers = [DriverResult::failed('The mail server was busy.', true)];
        $out = $this->byChannel($communicator->send($this->request([new Recipient(userId: 1)], 'retry')));
        $this->assertSame('waiting', $out['email']->state);
        $row = DB::table('g2g_comm_message')->where('channel', 'email')->first();
        $this->assertSame(1, (int) $row->attempt);
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s', time() + 60), (string) $row->not_before, 'the first retry waits about two minutes');

        // not due yet: a tick sends nothing
        $this->assertSame(0, $dispatcher->tick()['attempted']);
        $this->assertSame(1, $driver->calls);

        // due: the clock sends it, and it ends handed over, on its second attempt
        DB::table('g2g_comm_message')->where('id', $row->id)->update(['not_before' => gmdate('Y-m-d H:i:s', time() - 5)]);
        $tick = $dispatcher->tick();
        $this->assertSame(1, $tick['attempted']);
        $this->assertSame('accepted', DB::table('g2g_comm_message')->where('id', $row->id)->value('state'), 'reason: ' . DB::table('g2g_comm_message')->where('id', $row->id)->value('reason_code'));
        $this->assertSame(2, (int) DB::table('g2g_comm_message')->where('id', $row->id)->value('attempt'));

        // no answer at all: unknown, and a later tick does NOT send it again
        $driver->answers = [DriverResult::unknown('The mail server stopped answering.')];
        $out = $this->byChannel($communicator->send($this->request([new Recipient(userId: 1)], 'silent')));
        $this->assertSame('unknown', $out['email']->state);
        $calls = $driver->calls;
        $dispatcher->tick();
        $this->assertSame($calls, $driver->calls, 'an unknown outcome is never retried blindly');
    }

    public function test_a_refusal_that_cannot_get_better_fails_at_once_and_is_never_tried_again(): void
    {
        $driver = new class implements Driver {
            public int $calls = 0;

            public function send(DriverMessage $message): DriverResult
            {
                $this->calls++;

                return DriverResult::failed('The mail server refused the login.', false);
            }
        };
        $dispatcher = new Dispatcher(attempt: new Attempt(drivers: new DriverRegistry(['smtp' => $driver])));

        $out = $this->byChannel($this->communicator($driver)->send($this->request([new Recipient(userId: 1)], 'login')));
        $dispatcher->tick();

        $this->assertSame('failed', $out['email']->state);
        $this->assertSame(1, $driver->calls, 'a bad login is not retried');
        $this->assertSame(1, (int) DB::table('g2g_comm_message')->where('channel', 'email')->value('attempt'));
        $this->assertStringContainsString('refused the login', (string) DB::table('g2g_comm_account_health')->where('account_key', 'smtp:1')->value('last_error'));
    }

    public function test_after_four_attempts_a_message_stops_and_is_failed(): void
    {
        $driver = new class implements Driver {
            public function send(DriverMessage $message): DriverResult
            {
                return DriverResult::failed('The mail server was busy.', true);
            }
        };
        $communicator = $this->communicator($driver);
        $dispatcher = new Dispatcher(attempt: new Attempt(drivers: new DriverRegistry(['smtp' => $driver])));

        $communicator->send($this->request([new Recipient(userId: 1)], 'busy'));
        $id = (int) DB::table('g2g_comm_message')->where('channel', 'email')->value('id');

        for ($i = 0; $i < 3; $i++) {
            DB::table('g2g_comm_message')->where('id', $id)->update(['not_before' => gmdate('Y-m-d H:i:s', time() - 5)]);
            $dispatcher->tick();
        }

        $row = DB::table('g2g_comm_message')->where('id', $id)->first();
        $this->assertSame('failed', $row->state, 'reason: ' . $row->reason_code . ' / ' . $row->reason);
        $this->assertSame(4, (int) $row->attempt);
        $this->assertSame('provider_rejected', $row->reason_code);
    }

    public function test_a_message_is_claimed_once_so_a_second_taker_does_nothing(): void
    {
        $driver = new class implements Driver {
            public int $calls = 0;

            public function send(DriverMessage $message): DriverResult
            {
                $this->calls++;

                return DriverResult::accepted('<ok@example.test>');
            }
        };
        $attempt = new Attempt(drivers: new DriverRegistry(['smtp' => $driver]));
        (new Communicator(attempt: $attempt))->send($this->request([new Recipient(userId: 1)], 'left', false));
        $id = (int) DB::table('g2g_comm_message')->where('channel', 'email')->value('id');
        $this->assertSame('waiting', DB::table('g2g_comm_message')->where('id', $id)->value('state'), 'a send nobody waits for is left for the clock');

        $this->assertSame('accepted', $attempt->run($id, 'worker-a')['state']);
        $this->assertNull($attempt->run($id, 'worker-b'), 'the second worker finds nothing to take');
        $this->assertSame(1, $driver->calls);
    }

    public function test_a_message_that_waited_is_checked_again_when_it_is_finally_sent(): void
    {
        $driver = new class implements Driver {
            public int $calls = 0;

            public function send(DriverMessage $message): DriverResult
            {
                $this->calls++;

                return DriverResult::accepted('<ok@example.test>');
            }
        };
        $attempt = new Attempt(drivers: new DriverRegistry(['smtp' => $driver]));

        // made while the organisation is live, left for the clock...
        (new Communicator(attempt: $attempt))->send($this->request([new Recipient(userId: 1)], 'waits', false));
        $id = (int) DB::table('g2g_comm_message')->where('channel', 'email')->value('id');
        $this->assertSame('waiting', DB::table('g2g_comm_message')->where('id', $id)->value('state'));

        // ...and by the time the clock gets to it the organisation has been put back to watch-only: nothing goes
        $this->live('observe');
        $result = (new Dispatcher(attempt: $attempt))->tick();

        $this->assertSame(['not_sent' => 1], $result['by_state']);
        $this->assertSame('observe_captured', DB::table('g2g_comm_message')->where('id', $id)->value('reason_code'));
        $this->assertSame(0, $driver->calls, 'the mail server was never asked');

        // the person switching the message off in between is respected the same way
        $this->live();
        (new Communicator(attempt: $attempt))->send($this->request([new Recipient(userId: 1)], 'waits-2', false));
        DB::table('user_preferences')->insert(['user_id' => 1, 'device_id' => '', 'pref_key' => 'comm_pref.hr.employee_message.email', 'pref_value' => '0']);
        (new Dispatcher(attempt: $attempt))->tick();
        $this->assertSame(0, $driver->calls);
        $this->assertSame('preference_off', DB::table('g2g_comm_message')->where('idempotency_key', sha1('waits-2|email|asha@example.test'))->value('reason_code'));
    }

    public function test_the_clock_sweeps_what_expired_or_lost_its_sender_and_writes_its_heartbeat(): void
    {
        $dispatcher = new Dispatcher();
        $this->assertSame('never', (new Heartbeat())->status()['state']);

        $base = ['sub_institute_id' => self::T, 'source' => 'communicator', 'channel' => 'email', 'type_key' => 'hr.employee_message'];
        DB::table('g2g_comm_message')->insert($base + ['idempotency_key' => sha1('old'), 'state' => 'waiting', 'expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        DB::table('g2g_comm_message')->insert($base + ['idempotency_key' => sha1('lost'), 'state' => 'sending', 'attempt' => 1, 'claimed_by' => 'dead-worker', 'lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 60)]);

        $tick = $dispatcher->tick();

        $this->assertSame(1, $tick['swept_expired']);
        $this->assertSame(1, $tick['swept_unknown']);
        $this->assertSame('not_sent', DB::table('g2g_comm_message')->where('idempotency_key', sha1('old'))->value('state'));
        $this->assertSame('unknown', DB::table('g2g_comm_message')->where('idempotency_key', sha1('lost'))->value('state'), 'a message whose sender died is "unknown", never "failed"');

        $status = (new Heartbeat())->status();
        $this->assertSame('running', $status['state']);
        $this->assertSame(1, (int) DB::table('g2g_comm_heartbeat')->value('ticks'));

        // a dry run changes nothing, not even the heartbeat
        $dispatcher->tick(null, 50, 25, true);
        $this->assertSame(1, (int) DB::table('g2g_comm_heartbeat')->value('ticks'));

        // the clock's own words for its age
        $old = new \DateTimeImmutable('+20 minutes', new \DateTimeZone('UTC'));
        $this->assertSame('stopped', (new Heartbeat())->status($old)['state']);
        $this->assertSame('late', (new Heartbeat())->status(new \DateTimeImmutable('+5 minutes', new \DateTimeZone('UTC')))['state']);
    }
}
