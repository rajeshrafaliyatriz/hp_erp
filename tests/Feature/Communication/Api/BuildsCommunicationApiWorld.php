<?php

namespace Tests\Feature\Communication\Api;

use App\Domain\Communication\Dispatch\Attempt;
use App\Domain\Communication\Driver\Driver;
use App\Domain\Communication\Driver\DriverMessage;
use App\Domain\Communication\Driver\DriverRegistry;
use App\Domain\Communication\Driver\DriverResult;
use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Send\Communicator;
use App\Domain\Communication\Seam\MailSeam;
use App\Domain\Communication\Seam\SendContext;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Platform\BuildsPlatformFixWorld;

/**
 * The world the Communication API tests run in: the platform's own fixtures (tokens, people, profiles, the rights matrix: `BuildsPlatformFixWorld`) plus the REAL migrations of the
 * Communication ledger and configuration tables, and hand-built copies of the few older tables the API reads and writes (mailboxes, the vault, the legacy SMS and WhatsApp tables,
 * settings, preferences), on the in-memory database.
 *
 * Nothing here can send anything: the one driver a test hands to `Communicator` or `Attempt` is a fake that records what it was asked and answers "accepted", and every address and
 * number is a fake (example.test, +1555...). Real secrets never appear; `FAKE-...` values do, so a test can prove they never come back.
 */
trait BuildsCommunicationApiWorld
{
    use BuildsPlatformFixWorld;

    /** @var list<array<string, mixed>> what the fake driver was asked to send */
    public array $sent = [];

    protected function buildCommunicationApiWorld(): void
    {
        $this->buildPlatformFixWorld();

        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC', 'communication.floor' => 'off', 'communication.allowlist' => ['emails' => [], 'phones' => []]]);

        foreach (['2027_01_14_100000_create_g2g_comm_ledger_tables', '2027_01_14_100100_create_g2g_comm_config_tables'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        Schema::table('tbluser', fn ($t) => $t->string('mobile')->nullable());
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
            $t->string('port');
            $t->text('password')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_integration_credentials', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('provider_key');
            $t->string('status')->nullable();
            $t->text('config')->nullable();
            $t->timestamp('last_tested_at')->nullable();
            $t->string('last_test_message')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('sms_api_details', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('url')->nullable();
            $t->string('pram')->nullable();
            $t->string('mobile_var')->nullable();
            $t->string('text_var')->nullable();
            $t->string('last_var')->nullable();
            $t->integer('is_active')->default(1);
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('whatapp_user_details', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('user_whatsapp_no')->nullable();
            $t->string('user_whatsapp_sid')->nullable();
            $t->string('user_whatsapp_token')->nullable();
            $t->string('cloud_api_phone_number_id')->nullable();
            $t->text('cloud_api_access_token')->nullable();
            $t->string('api_type')->nullable();
            $t->integer('is_active')->default(1);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('created_by_name')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('user_preferences', function ($t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->integer('sub_institute_id')->nullable();
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->text('pref_value')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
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
        Schema::create('g2g_notification_template', function ($t) {
            $t->increments('id');
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('locale', 10)->default('en');
            $t->string('subject', 255)->nullable();
            $t->text('body');
            $t->string('action_path', 255)->nullable();
            $t->boolean('is_active')->default(true);
        });

        // the two organisations of every test: 1 (T) and 2 (T2), both open for e-mail
        DB::table('school_setup')->insert([['id' => self::T, 'outbound_email_enabled' => 1], ['id' => self::T2, 'outbound_email_enabled' => 1]]);

        // a mandatory event and an optional one have their platform wording in the table the notifier reads, as they do on a real server
        foreach (['leave.submitted', 'rights.changed'] as $event) {
            foreach (['email', 'inapp'] as $channel) {
                DB::table('g2g_notification_template')->insert(['event_type' => $event, 'channel' => $channel, 'subject' => 'A notice', 'body' => 'Please look at {payload.title}.', 'action_path' => null]);
            }
        }

        MessageTypes::forget();
        Ledger::forgetReady();
        Settings::forget();
        MailSeam::forgetOpen();
        SendContext::reset();

        // the routes of this work are loaded by one line in bootstrap/app.php that the lead adds; until it is there (and after, without loading them twice) load them here
        $has = collect(app('router')->getRoutes()->getRoutes())->contains(fn ($route) => $route->uri() === 'api/platform/communication/overview');
        if (! $has) {
            Route::group([], base_path('routes/communication.php'));
            app('router')->getRoutes()->refreshNameLookups();
            app('router')->getRoutes()->refreshActionLookups();
        }
    }

    protected function tearDownCommunicationApiWorld(): void
    {
        $this->tearDownPlatformFixWorld();
        MessageTypes::forget();
        Settings::forget();
    }

    /** One call to the Communication API as a person. @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    protected function comm(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, '/api/platform/communication' . $path, $body);
    }

    protected function mode(int $tenant, string $mode): void
    {
        DB::table('tenant_setting')->where('sub_institute_id', $tenant)->where('setting_key', 'comm.mode')->delete();
        DB::table('tenant_setting')->insert(['sub_institute_id' => $tenant, 'setting_key' => 'comm.mode', 'setting_value' => $mode]);
        Settings::forget();
    }

    protected function mailbox(int $tenant, string $module = 'default', string $label = 'School mail', string $address = 'office@example.test'): int
    {
        return (int) DB::table('smtp_details')->insertGetId([
            'sub_institute_id' => $tenant, 'label' => $label, 'module_key' => $module, 'gmail' => $address, 'from_name' => 'School', 'server_address' => 'mail.example.test', 'port' => '587',
            'password' => Crypt::encryptString('FAKE-PASSWORD'),
        ]);
    }

    /** A driver that answers "accepted" and remembers what it was asked. */
    protected function fakeDriver(): Driver
    {
        $test = $this;

        return new class($test) implements Driver {
            public function __construct(private object $test)
            {
            }

            public function send(DriverMessage $message): DriverResult
            {
                $this->test->sent[] = ['account' => $message->accountKey, 'channel' => $message->channel, 'subject' => $message->subject];

                return DriverResult::accepted('<ok@example.test>');
            }
        };
    }

    /** `Communicator` and `Attempt` as the container will hand them to the controllers: the fake driver is the only way out. */
    protected function useFakeDriver(): void
    {
        $registry = new DriverRegistry(['smtp' => $this->fakeDriver()]);
        $this->app->instance(Attempt::class, new Attempt(drivers: $registry));
        $this->app->instance(Communicator::class, new Communicator(attempt: new Attempt(drivers: $registry)));
    }

    /** @param  array<string, mixed>  $over */
    protected function message(int $tenant, array $over = []): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('g2g_comm_message')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'idempotency_key' => sha1("api-test|{$tenant}|{$n}"), 'source' => 'communicator', 'type_key' => 'hr.employee_message', 'module' => 'hrms', 'channel' => 'email',
            'account_key' => 'smtp:1', 'to_address' => 'qa@example.test', 'to_name' => 'Ben Iyer', 'subject' => 'Welcome', 'body' => 'Hello Ben, your laptop is ready.', 'state' => 'accepted',
            'attempt' => 1, 'provider_message_id' => '<m@example.test>', 'sent_at' => gmdate('Y-m-d H:i:s'), 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
