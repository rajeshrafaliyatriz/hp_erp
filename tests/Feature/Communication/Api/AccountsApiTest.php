<?php

namespace Tests\Feature\Communication\Api;

use App\Domain\Communication\Api\AccountTester;
use App\Services\Platform\Integrations\IntegrationTester;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The Accounts tab's API through the real routes: list, add, change, remove and test of mailboxes, SMS gateways and WhatsApp numbers (CONTRACT.md 9a), on the in-memory database.
 * The two things it exists to prove: no answer ever contains a secret (every secret here is a `FAKE-...` value that is searched for in the raw body), and an account of another
 * organisation is "not found" for every verb. The testers and the mailer are fakes, so nothing opens a socket and nothing is sent.
 */
class AccountsApiTest extends TestCase
{
    use BuildsCommunicationApiWorld;

    private const ALL = ['view', 'add', 'edit', 'delete'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCommunicationApiWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownCommunicationApiWorld();
        parent::tearDown();
    }

    private function admin(int $tenant = self::T, array $over = []): array
    {
        return $this->person('hr_manager', ['organization' => self::ALL], $tenant, $over);
    }

    /** @return array<string, mixed> */
    private function emailBody(array $fields = [], string $label = 'Hiring mailbox'): array
    {
        return ['channel' => 'email', 'label' => $label, 'fields' => $fields + [
            'module_key' => 'talent_recruitment', 'from_address' => 'hiring@example.test', 'from_name' => 'Hiring', 'server' => 'mail.example.test', 'port' => 587, 'password' => 'FAKE-PASSWORD-1',
        ]];
    }

    private function recordingTester(bool $ok = true, string $message = 'Connected and authenticated.'): IntegrationTester
    {
        return new class($ok, $message) implements IntegrationTester {
            /** @var list<array<string, mixed>> */
            public array $calls = [];

            public function __construct(private bool $ok, private string $message)
            {
            }

            public function test(array $config): array
            {
                $this->calls[] = $config;

                return ['ok' => $this->ok, 'message' => $this->message];
            }
        };
    }

    // ─── e-mail ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_mailbox_is_added_with_its_password_stored_encrypted_and_never_answered(): void
    {
        $p = $this->admin();

        $r = $this->comm('POST', '/accounts', $p, $this->emailBody())->assertStatus(201);

        $id = (int) DB::table('smtp_details')->value('id');
        $this->assertSame('smtp:' . $id, $r->json('data.account.key'));
        $this->assertSame('email', $r->json('data.account.channel'));
        $this->assertSame('Hiring', $r->json('data.account.fields.from_name'));
        $this->assertSame('mail.example.test', $r->json('data.account.fields.server'));
        $this->assertSame(587, $r->json('data.account.fields.port'));
        $this->assertStringNotContainsString('FAKE-PASSWORD-1', $r->getContent(), 'a password is write-only');
        $this->assertArrayNotHasKey('password', $r->json('data.account.fields'));

        $stored = DB::table('smtp_details')->first();
        $this->assertNotSame('FAKE-PASSWORD-1', $stored->password);
        $this->assertSame('FAKE-PASSWORD-1', Crypt::decryptString($stored->password));
        $this->assertSame(self::T, (int) $stored->sub_institute_id);
        $this->assertSame('hiring@example.test', $stored->gmail, 'the from address is also the login name');

        $list = $this->comm('GET', '/accounts', $p)->assertOk();
        $this->assertStringNotContainsString('FAKE-PASSWORD-1', $list->getContent());
        $taken = array_column($list->json('data.options.email_modules'), 'taken', 'key');
        $this->assertTrue($taken['talent_recruitment']);
        $this->assertFalse($taken['crm']);
        $this->assertSame(['email', 'sms', 'whatsapp'], $list->json('data.options.channels'));
        $this->assertSame(['edit' => true, 'test' => true, 'disable' => false, 'delete' => true], $list->json('data.accounts.0.can'), 'a mailbox can be edited or removed, not switched off');
    }

    public function test_a_second_mailbox_for_one_module_and_a_bad_form_are_refused_with_the_field_named(): void
    {
        $p = $this->admin();
        $this->comm('POST', '/accounts', $p, $this->emailBody())->assertStatus(201);

        $dup = $this->comm('POST', '/accounts', $p, $this->emailBody(['from_address' => 'other@example.test']))->assertStatus(422);
        $this->assertArrayHasKey('module_key', $dup->json('errors'));

        $bad = $this->comm('POST', '/accounts', $p, $this->emailBody(['module_key' => 'crm', 'server' => '', 'port' => 99999, 'password' => '']))->assertStatus(422);
        foreach (['server', 'port', 'password'] as $field) {
            $this->assertArrayHasKey($field, $bad->json('errors'), 'the key is the bare field name');
        }
        $this->assertArrayNotHasKey('fields.server', $bad->json('errors'));
        $this->assertStringNotContainsString('field is required', $bad->getContent(), 'a sentence, not the validator\'s own phrasing');

        $this->assertArrayHasKey('module_key', $this->comm('POST', '/accounts', $p, $this->emailBody(['module_key' => 'not_a_module']))->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('channel', $this->comm('POST', '/accounts', $p, ['channel' => 'fax', 'fields' => []])->assertStatus(422)->json('errors'));
        $this->assertSame(1, DB::table('smtp_details')->count());
    }

    public function test_changing_a_mailbox_keeps_the_saved_password_unless_a_new_one_is_given(): void
    {
        $p = $this->admin();
        $this->comm('POST', '/accounts', $p, $this->emailBody())->assertStatus(201);
        $key = 'smtp:' . DB::table('smtp_details')->value('id');

        $r = $this->comm('PUT', '/accounts/' . $key, $p, ['label' => 'Hiring and offers', 'fields' => ['server' => 'smtp2.example.test', 'password' => '']])->assertOk();
        $this->assertSame('Hiring and offers', $r->json('data.account.label'));
        $this->assertSame('smtp2.example.test', $r->json('data.account.fields.server'));
        $row = DB::table('smtp_details')->first();
        $this->assertSame('FAKE-PASSWORD-1', Crypt::decryptString($row->password), 'an empty password keeps the stored one');
        $this->assertSame('talent_recruitment', $row->module_key);
        $this->assertSame('hiring@example.test', $row->gmail, 'a field that was left out keeps its stored value');

        $this->comm('PUT', '/accounts/' . $key, $p, ['fields' => ['password' => 'FAKE-PASSWORD-2']])->assertOk();
        $this->assertSame('FAKE-PASSWORD-2', Crypt::decryptString(DB::table('smtp_details')->value('password')));

        $this->assertArrayHasKey('module_key', $this->comm('PUT', '/accounts/' . $key, $p, ['fields' => ['module_key' => 'crm']])->assertStatus(422)->json('errors'));
        $this->assertArrayHasKey('is_active', $this->comm('PUT', '/accounts/' . $key, $p, ['fields' => ['is_active' => 0]])->assertStatus(422)->json('errors'));
        $this->assertSame('talent_recruitment', DB::table('smtp_details')->value('module_key'));
    }

    public function test_an_account_of_another_organisation_is_not_found_for_every_verb(): void
    {
        $mine = $this->admin();
        $theirs = $this->mailbox(self::T2, 'default', 'Their mail', 'theirs@example.test');
        $this->mailbox(self::T);

        $list = $this->comm('GET', '/accounts', $mine)->assertOk();
        $this->assertSame(['School mail'], array_column($list->json('data.accounts'), 'label'));
        $this->assertStringNotContainsString('theirs@example.test', $list->getContent());

        $this->comm('PUT', "/accounts/smtp:{$theirs}", $mine, ['fields' => ['server' => 'evil.example.test']])->assertNotFound();
        $this->comm('POST', "/accounts/smtp:{$theirs}/test", $mine)->assertNotFound();
        $this->comm('DELETE', "/accounts/smtp:{$theirs}", $mine)->assertNotFound();
        $this->comm('DELETE', '/accounts/sms:' . self::T2, $mine)->assertNotFound();
        $this->comm('DELETE', '/accounts/whatsapp:' . self::T2, $mine)->assertNotFound();
        $this->comm('DELETE', '/accounts/smtp:9999', $mine)->assertNotFound();
        $this->comm('DELETE', '/accounts/nonsense', $mine)->assertNotFound();

        $row = DB::table('smtp_details')->where('id', $theirs)->first();
        $this->assertSame('mail.example.test', $row->server_address, 'nothing of theirs was changed or removed');
    }

    public function test_removing_a_mailbox_removes_it(): void
    {
        $p = $this->admin();
        $id = $this->mailbox(self::T);

        $this->assertTrue($this->comm('DELETE', "/accounts/smtp:{$id}", $p)->assertOk()->json('data.removed'));
        $this->assertSame(0, DB::table('smtp_details')->count());
        $this->comm('DELETE', "/accounts/smtp:{$id}", $p)->assertNotFound();
    }

    // ─── SMS ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function smsBody(array $fields = []): array
    {
        return ['channel' => 'sms', 'fields' => $fields + ['url' => 'https://sms.example.test/send?', 'pram' => 'apikey=FAKE-SMS-KEY&', 'mobile_var' => 'to=', 'text_var' => '&msg=', 'last_var' => '&sender=ABC']];
    }

    public function test_an_sms_gateway_is_saved_in_the_vault_and_the_older_table_and_its_key_never_comes_back(): void
    {
        $p = $this->admin();

        $r = $this->comm('POST', '/accounts', $p, $this->smsBody())->assertStatus(201);

        $this->assertSame('sms:' . self::T, $r->json('data.account.key'));
        $this->assertSame('sms.example.test', $r->json('data.account.identity'), 'only the host of the address is shown');
        $this->assertStringNotContainsString('FAKE-SMS-KEY', $r->getContent());
        $this->assertArrayNotHasKey('url', $r->json('data.account.fields'));
        $this->assertArrayNotHasKey('pram', $r->json('data.account.fields'));
        $this->assertTrue($r->json('data.account.can.disable'));

        $vault = json_decode(Crypt::decryptString(DB::table('g2g_integration_credentials')->where('provider_key', 'sms')->value('config')), true);
        $this->assertSame('apikey=FAKE-SMS-KEY&', $vault['pram']);
        $this->assertSame('configured', DB::table('g2g_integration_credentials')->where('provider_key', 'sms')->value('status'));
        $this->assertSame('apikey=FAKE-SMS-KEY&', DB::table('sms_api_details')->value('pram'), 'the older screen\'s table is kept in step, as before');

        $this->assertArrayHasKey('channel', $this->comm('POST', '/accounts', $p, $this->smsBody())->assertStatus(422)->json('errors'), 'one gateway per organisation');
        $this->assertArrayHasKey('url', $this->comm('PUT', '/accounts/sms:' . self::T, $p, ['fields' => ['url' => 'ftp://sms.example.test']])->assertStatus(422)->json('errors'));
    }

    public function test_an_sms_gateway_can_be_switched_off_and_on_and_keeps_its_key_when_edited(): void
    {
        $p = $this->admin();
        $this->comm('POST', '/accounts', $p, $this->smsBody())->assertStatus(201);
        $key = 'sms:' . self::T;

        $off = $this->comm('PUT', '/accounts/' . $key, $p, ['fields' => ['is_active' => 0]])->assertOk();
        $this->assertSame('disabled', $off->json('data.account.state'));
        $this->assertSame('Switched off', $off->json('data.account.state_label'));
        $this->assertSame('inactive', DB::table('g2g_integration_credentials')->where('provider_key', 'sms')->value('status'));
        $this->assertSame(0, (int) DB::table('sms_api_details')->value('is_active'));

        $on = $this->comm('PUT', '/accounts/' . $key, $p, ['fields' => ['is_active' => 1]])->assertOk();
        $this->assertSame('connected', $on->json('data.account.state'));

        $this->comm('PUT', '/accounts/' . $key, $p, ['fields' => ['pram' => '', 'text_var' => '&text=']])->assertOk();
        $vault = json_decode(Crypt::decryptString(DB::table('g2g_integration_credentials')->where('provider_key', 'sms')->value('config')), true);
        $this->assertSame('apikey=FAKE-SMS-KEY&', $vault['pram'], 'an empty key keeps the saved one');
        $this->assertSame('&text=', $vault['text_var']);
        $this->assertSame('https://sms.example.test/send?', $vault['url']);

        $this->comm('PUT', '/accounts/' . $key, $p, ['fields' => ['pram' => 'apikey=FAKE-SMS-KEY-2&']])->assertOk();
        $this->assertSame('apikey=FAKE-SMS-KEY-2&', DB::table('sms_api_details')->value('pram'));

        $this->assertTrue($this->comm('DELETE', '/accounts/' . $key, $p)->assertOk()->json('data.removed'));
        $this->assertSame(0, DB::table('sms_api_details')->count());
        $this->assertSame(0, DB::table('g2g_integration_credentials')->count());
    }

    // ─── WhatsApp ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function waBody(array $fields = []): array
    {
        return ['channel' => 'whatsapp', 'fields' => $fields + ['user_whatsapp_no' => '+15550100', 'phone_number_id' => '1234567890', 'access_token' => 'FAKE-WA-TOKEN', 'app_secret' => 'FAKE-APP-SECRET']];
    }

    public function test_a_whatsapp_number_never_returns_its_token_or_app_secret_and_an_edit_keeps_the_app_secret(): void
    {
        $p = $this->admin();

        $r = $this->comm('POST', '/accounts', $p, $this->waBody())->assertStatus(201);

        $this->assertSame('whatsapp:' . self::T, $r->json('data.account.key'));
        $this->assertStringNotContainsString('FAKE-WA-TOKEN', $r->getContent());
        $this->assertStringNotContainsString('FAKE-APP-SECRET', $r->getContent());
        $this->assertSame('1234567890', $r->json('data.account.fields.phone_number_id'));

        $this->comm('PUT', '/accounts/whatsapp:' . self::T, $p, ['fields' => ['user_whatsapp_no' => '+15550101', 'access_token' => '']])->assertOk();
        $vault = json_decode(Crypt::decryptString(DB::table('g2g_integration_credentials')->where('provider_key', 'whatsapp')->value('config')), true);
        $this->assertSame('+15550101', $vault['user_whatsapp_no']);
        $this->assertSame('FAKE-WA-TOKEN', $vault['access_token'], 'an empty token keeps the saved one');
        $this->assertSame('FAKE-APP-SECRET', $vault['app_secret'], 'the secret that checks delivery reports survives a change of number');

        $off = $this->comm('PUT', '/accounts/whatsapp:' . self::T, $p, ['fields' => ['is_active' => 0]])->assertOk();
        $this->assertSame('disabled', $off->json('data.account.state'));

        // an organisation with no number yet, asked to add one without the number id or the token
        $missing = $this->comm('POST', '/accounts', $this->admin(self::T2), ['channel' => 'whatsapp', 'fields' => ['user_whatsapp_no' => '+15550100']])->assertStatus(422);
        $this->assertArrayHasKey('phone_number_id', $missing->json('errors'));
        $this->assertArrayHasKey('access_token', $missing->json('errors'));
        $this->assertArrayHasKey('channel', $this->comm('POST', '/accounts', $p, $this->waBody())->assertStatus(422)->json('errors'), 'one number per organisation');

        $this->comm('DELETE', '/accounts/whatsapp:' . self::T, $p)->assertOk();
        $this->assertSame(0, DB::table('whatapp_user_details')->count());
        $this->assertSame(0, DB::table('g2g_integration_credentials')->count());
    }

    // ─── Test ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_testing_a_mailbox_checks_the_connection_sends_nothing_and_records_the_result(): void
    {
        $mail = Mail::build(['transport' => 'array']);
        $mail->alwaysFrom('office@example.test');
        $tester = $this->recordingTester();
        $this->app->instance(AccountTester::class, new AccountTester(['email' => $tester], fn () => $mail));
        $p = $this->admin();
        $id = $this->mailbox(self::T);

        $r = $this->comm('POST', "/accounts/smtp:{$id}/test", $p)->assertOk();

        $this->assertTrue($r->json('data.ok'));
        $this->assertSame('Connected and authenticated.', $r->json('data.sentence'));
        $this->assertNotEmpty($r->json('data.checked_at_label'));
        $this->assertCount(1, $tester->calls);
        $this->assertSame('mail.example.test', $tester->calls[0]['host']);
        $this->assertSame(0, $mail->getSymfonyTransport()->messages()->count(), 'no address was given, so no message was made');
        $health = DB::table('g2g_comm_account_health')->where('account_key', "smtp:{$id}")->first();
        $this->assertNotNull($health->last_tested_at);
        $this->assertNotNull($health->last_ok_at);
        $this->assertStringNotContainsString('FAKE-PASSWORD', $r->getContent());
    }

    public function test_a_test_message_goes_only_to_the_callers_own_address_or_a_test_recipient(): void
    {
        $mail = Mail::build(['transport' => 'array']);
        $mail->alwaysFrom('office@example.test');
        $tester = $this->recordingTester();
        $this->app->instance(AccountTester::class, new AccountTester(['email' => $tester], fn () => $mail));
        $p = $this->admin(self::T, ['email' => 'asha@example.test']);
        $id = $this->mailbox(self::T);

        // somebody else's address: refused before anything is opened, and the sentence says what to do
        $no = $this->comm('POST', "/accounts/smtp:{$id}/test", $p, ['to' => 'someone.else@example.test'])->assertStatus(422);
        $this->assertArrayHasKey('to', $no->json('errors'));
        $this->assertStringContainsString('your own address', $no->json('errors.to.0'));
        $this->assertSame([], $tester->calls, 'a refused target opens no connection');
        $this->assertArrayHasKey('to', $this->comm('POST', "/accounts/smtp:{$id}/test", $p, ['to' => 'not an address'])->assertStatus(422)->json('errors'));

        // their own
        $r = $this->comm('POST', "/accounts/smtp:{$id}/test", $p, ['to' => 'Asha@Example.test'])->assertOk();
        $this->assertTrue($r->json('data.ok'));
        $this->assertSame(1, $mail->getSymfonyTransport()->messages()->count());
        $this->assertStringNotContainsString('asha@example.test', strtolower($r->getContent()), 'the sentence never prints the address');

        // where the safety rule is enforcing, even their own address must be on the test list
        config(['communication.floor' => 'enforce']);
        $held = $this->comm('POST', "/accounts/smtp:{$id}/test", $p, ['to' => 'asha@example.test'])->assertStatus(422);
        $this->assertStringContainsString('test recipients', $held->json('errors.to.0'));
        $this->assertSame(1, $mail->getSymfonyTransport()->messages()->count());

        config(['communication.allowlist' => ['emails' => ['asha@example.test'], 'phones' => []]]);
        $this->comm('POST', "/accounts/smtp:{$id}/test", $p, ['to' => 'asha@example.test'])->assertOk();
        $this->assertSame(2, $mail->getSymfonyTransport()->messages()->count());
    }

    public function test_a_failed_check_is_reported_in_redacted_words_and_remembered(): void
    {
        $tester = $this->recordingTester(false, 'Could not connect: refused for someone@example.test with password=FAKE-PW');
        $this->app->instance(AccountTester::class, new AccountTester(['email' => $tester]));
        $p = $this->admin();
        $id = $this->mailbox(self::T);

        $r = $this->comm('POST', "/accounts/smtp:{$id}/test", $p)->assertOk();

        $this->assertFalse($r->json('data.ok'));
        $this->assertStringNotContainsString('someone@example.test', $r->getContent());
        $this->assertStringNotContainsString('FAKE-PW', $r->getContent());
        $health = DB::table('g2g_comm_account_health')->where('account_key', "smtp:{$id}")->first();
        $this->assertNotNull($health->last_error_at);
        $this->assertStringNotContainsString('FAKE-PW', (string) $health->last_error);
    }

    public function test_an_sms_test_sends_only_when_asked_and_never_to_a_number_saved_earlier(): void
    {
        $tester = $this->recordingTester(true, 'Reached the gateway (200).');
        $this->app->instance(AccountTester::class, new AccountTester(['sms' => $tester]));
        $p = $this->admin(self::T, ['mobile' => '9000000001']);
        $this->comm('POST', '/accounts', $p, $this->smsBody())->assertStatus(201);
        // an older screen once saved a test number in the vault: pressing Test must never text it
        $vault = json_decode(Crypt::decryptString(DB::table('g2g_integration_credentials')->value('config')), true);
        DB::table('g2g_integration_credentials')->update(['config' => Crypt::encryptString(json_encode($vault + ['test_mobile_number' => '9111111111']))]);
        $key = 'sms:' . self::T;

        $this->comm('POST', "/accounts/{$key}/test", $p)->assertOk();
        $this->assertArrayNotHasKey('test_mobile_number', $tester->calls[0], 'a check with no number given sends no text');

        $this->comm('POST', "/accounts/{$key}/test", $p, ['to' => '9222222222'])->assertStatus(422);
        $this->assertCount(1, $tester->calls);

        $this->comm('POST', "/accounts/{$key}/test", $p, ['to' => '9000000001'])->assertOk();
        $this->assertSame('9000000001', $tester->calls[1]['test_mobile_number']);
        $this->assertStringNotContainsString('FAKE-SMS-KEY', json_encode($this->comm('POST', "/accounts/{$key}/test", $p)->json()));
    }

    public function test_a_whatsapp_test_reads_the_number_and_says_that_nothing_was_sent(): void
    {
        $tester = $this->recordingTester(true, 'Connected to WhatsApp number +15550100. No message was sent.');
        $this->app->instance(AccountTester::class, new AccountTester(['whatsapp' => $tester]));
        $p = $this->admin(self::T, ['mobile' => '9000000001']);
        $this->comm('POST', '/accounts', $p, $this->waBody())->assertStatus(201);

        $r = $this->comm('POST', '/accounts/whatsapp:' . self::T . '/test', $p, ['to' => '9000000001'])->assertOk();

        $this->assertStringContainsString('WhatsApp only sends approved templates', $r->json('data.sentence'));
        $this->assertSame('FAKE-WA-TOKEN', $tester->calls[0]['access_token'], 'the saved token is used for the check');
        $this->assertStringNotContainsString('FAKE-WA-TOKEN', $r->getContent(), 'and is never answered');
    }
}
