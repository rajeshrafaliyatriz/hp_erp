<?php

namespace Tests\Feature\Communication;

use App\Domain\Communication\Seam\MailSeam;
use App\Domain\Communication\Seam\SendContext;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use App\Services\Sms\TenantSmsGateway;
use App\Services\Whatsapp\TenantWhatsappCloud;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The same seam for the two gateways that are called directly (CONTRACT.md section 7): `TenantSmsGateway::dispatch` and `TenantWhatsappCloud::send`. Every HTTP call is
 * faked (`Http::fake`), so a failure of the floor shows up as a request that was SENT to the fake, never as a message on a phone. Every number is a fake.
 *
 * Which KIND of check this is: a feature test on in-memory sqlite with faked HTTP. It does not prove anything about a real gateway or about Meta.
 */
class GatewayGuardTest extends TestCase
{
    private const T = 6602;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['2027_01_14_100000_create_g2g_comm_ledger_tables', '2027_01_14_100100_create_g2g_comm_config_tables'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        if (! Schema::hasTable('tenant_setting')) {
            Schema::create('tenant_setting', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('setting_key', 96);
                $t->text('setting_value')->nullable();
                $t->timestamps();
            });
        }

        foreach (['g2g_comm_message', 'g2g_comm_event', 'g2g_comm_account_health', 'tenant_setting'] as $table) {
            DB::table($table)->delete();
        }

        Ledger::forgetReady();
        Settings::forget();
        MailSeam::forgetOpen();
        config(['communication.floor' => 'enforce', 'communication.allowlist' => ['emails' => [], 'phones' => ['+919000000001']]]);
    }

    private function gateway(): array
    {
        return ['url' => 'https://gw.example.test/send', 'pram' => '?k=FAKE', 'mobileVar' => '&to=', 'textVar' => '&text=', 'lastVar' => '', 'tenantId' => self::T];
    }

    public function test_an_sms_to_a_number_outside_the_allowlist_never_reaches_the_gateway(): void
    {
        Http::fake();

        $result = (new TenantSmsGateway())->dispatch($this->gateway(), '9111111111', 'hello');

        Http::assertNothingSent();
        $this->assertSame('failed', $result[0]);
        $this->assertStringContainsString('safety floor', (string) $result[1]);
        $row = DB::table('g2g_comm_message')->first();
        $this->assertSame('not_sent', $row->state);
        $this->assertSame('floor_held', $row->reason_code);
        $this->assertSame('sms', $row->channel);
        $this->assertSame('+919111111111', $row->to_address);
    }

    public function test_an_sms_to_an_allowed_number_goes_and_the_gateways_own_word_is_recorded(): void
    {
        Http::fake(['gw.example.test/*' => Http::response('OK', 200)]);

        $result = (new TenantSmsGateway())->dispatch($this->gateway(), '90000 00001', 'hello');

        $this->assertSame(['sent', null], $result);
        $row = DB::table('g2g_comm_message')->first();
        $this->assertSame('accepted', $row->state);
        $this->assertSame('sms:' . self::T, $row->account_key);
        $this->assertNotNull(DB::table('g2g_comm_account_health')->where('account_key', 'sms:' . self::T)->value('last_ok_at'));
    }

    public function test_inside_a_communicator_send_the_gateways_write_no_row_but_the_floor_still_holds(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);

        [$status] = SendContext::run(fn () => (new TenantSmsGateway())->dispatch($this->gateway(), '9000000001', 'Hello'));
        $this->assertSame('sent', $status);
        $this->assertSame(0, DB::table('g2g_comm_message')->count(), 'Communicator records its own message');
        $this->assertSame(0, DB::table('g2g_comm_account_health')->count(), 'and its own account health');

        Http::fake();
        [$status, $why] = SendContext::run(fn () => (new TenantSmsGateway())->dispatch($this->gateway(), '9111111111', 'Hello'));
        $this->assertSame('failed', $status);
        $this->assertStringStartsWith('Held by the safety floor', (string) $why);
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('g2g_comm_message')->count());
    }

    public function test_a_gateway_that_refuses_in_its_reply_is_recorded_as_failed_without_the_number(): void
    {
        Http::fake(['gw.example.test/*' => Http::response('ERROR: invalid template for 9000000001', 200)]);

        $result = (new TenantSmsGateway())->dispatch($this->gateway(), '9000000001', 'hello');

        $this->assertSame('failed', $result[0]);
        $row = DB::table('g2g_comm_message')->first();
        $this->assertSame('failed', $row->state);
        $this->assertStringNotContainsString('9000000001', (string) $row->reason, 'a gateway reply may echo the number: it is redacted before it is stored');
    }

    public function test_a_whatsapp_to_a_number_outside_the_allowlist_never_reaches_meta(): void
    {
        Http::fake();

        $result = (new TenantWhatsappCloud())->send(['token' => 'FAKE', 'phone_number_id' => '123', 'version' => 'v25.0', 'tenantId' => self::T], '919111111111', 'hello');

        Http::assertNothingSent();
        $this->assertSame('failed', $result['status']);
        $this->assertSame('whatsapp', DB::table('g2g_comm_message')->value('channel'));
        $this->assertSame('floor_held', DB::table('g2g_comm_message')->value('reason_code'));
    }

    public function test_a_whatsapp_to_an_allowed_number_is_recorded_with_metas_message_id(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.FAKE1']]], 200)]);

        $result = (new TenantWhatsappCloud())->send(['token' => 'FAKE', 'phone_number_id' => '123', 'version' => 'v25.0', 'tenantId' => self::T], '919000000001', 'hello');

        $this->assertSame('sent', $result['status']);
        $row = DB::table('g2g_comm_message')->first();
        $this->assertSame('accepted', $row->state);
        $this->assertSame('wamid.FAKE1', $row->provider_message_id);
    }
}
