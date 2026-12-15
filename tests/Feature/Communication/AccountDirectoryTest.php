<?php

namespace Tests\Feature\Communication;

use App\Domain\Communication\Account\AccountDirectory;
use App\Domain\Communication\Account\ModuleMap;
use App\Domain\Communication\Core\When;
use App\Domain\Communication\Store\Ledger;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The account directory reads the mailboxes, SMS gateways and WhatsApp numbers that exist today THROUGH the senders' own readers and shows them as one shape, with a state a
 * person can read, and never a secret. In-memory sqlite, fake values only (example.test addresses, FAKE- secrets), nothing sent.
 *
 * It does NOT prove the Integrations "other connections" line (it needs the platform registry) or anything against the dev or live databases.
 */
class AccountDirectoryTest extends TestCase
{
    private const T = 6601;

    private const PARENT = 6600;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);

        foreach (['2027_01_14_100000_create_g2g_comm_ledger_tables', '2027_01_14_100100_create_g2g_comm_config_tables'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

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
        Schema::create('g2g_integration_credentials', function ($t) {
            $t->increments('id');
            $t->integer('sub_institute_id');
            $t->string('provider_key');
            $t->string('status')->nullable();
            $t->text('config')->nullable();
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
        });
        Schema::create('school_setup', function ($t) {
            $t->integer('id')->primary();
            $t->integer('parent_sub_institute_id')->nullable();
        });

        Ledger::forgetReady();
    }

    private function mailbox(int $tenant, string $module, string $label, string $address): int
    {
        return (int) DB::table('smtp_details')->insertGetId([
            'sub_institute_id' => $tenant, 'label' => $label, 'module_key' => $module, 'gmail' => $address, 'from_name' => null,
            'server_address' => 'mail.example.test', 'port' => 587, 'password' => Crypt::encryptString('FAKE-SMTP-SECRET'),
        ]);
    }

    private function vault(int $tenant, string $provider, array $config): void
    {
        DB::table('g2g_integration_credentials')->insert(['sub_institute_id' => $tenant, 'provider_key' => $provider, 'status' => 'configured', 'config' => Crypt::encryptString(json_encode($config))]);
    }

    /** @param  list<array<string, mixed>>  $rows @return array<string, array<string, mixed>> */
    private function byKey(array $rows): array
    {
        return array_column($rows, null, 'key');
    }

    public function test_the_existing_stores_are_listed_as_one_shape_and_no_secret_is_in_it(): void
    {
        $default = $this->mailbox(self::T, 'default', 'School mail', 'office@example.test');
        $crm = $this->mailbox(self::T, 'crm', 'Sales mail', 'sales@example.test');
        $this->mailbox(self::T + 1, 'default', 'Somebody else', 'other@example.test');
        $this->vault(self::T, 'sms', ['url' => 'https://gateway.example.test/secret/path?', 'pram' => 'apikey=FAKE-SMS-KEY&sender=S', 'mobile_var' => '&to=', 'text_var' => '&text=']);
        $this->vault(self::T, 'whatsapp', ['access_token' => 'FAKE-WHATSAPP-TOKEN', 'phone_number_id' => '109876543210']);

        $rows = (new AccountDirectory())->rows(self::T);
        $by = $this->byKey($rows);

        $this->assertSame(["smtp:{$default}", "smtp:{$crm}", 'sms:' . self::T, 'whatsapp:' . self::T], array_keys($by), "another organisation's mailbox must not be listed");

        $this->assertSame('organisation', $by["smtp:{$default}"]['owner']['kind']);
        $this->assertTrue($by["smtp:{$default}"]['is_default']);
        $this->assertSame('module', $by["smtp:{$crm}"]['owner']['kind']);
        $this->assertSame('office@example.test', $by["smtp:{$default}"]['identity']);
        $this->assertSame('mail.example.test', parse_url('//' . 'mail.example.test', PHP_URL_HOST), 'sanity');
        $this->assertSame('gateway.example.test', $by['sms:' . self::T]['identity'], 'the gateway is shown by its host only');
        $this->assertSame('Number id ending 3210', $by['whatsapp:' . self::T]['identity']);

        foreach ($rows as $row) {
            $this->assertSame('connected', $row['state']);
            $this->assertSame('Ready', $row['state_label']);
            $this->assertStringContainsString('not been used or tested yet', $row['state_sentence'], 'saved is not the same as working, and the sentence says so');
            $this->assertSame(0, $row['sent_7d']);
        }

        $json = (string) json_encode($rows);
        foreach (['FAKE-SMTP-SECRET', 'FAKE-SMS-KEY', 'FAKE-WHATSAPP-TOKEN', 'secret/path', 'apikey'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, "the secret '{$secret}' must never leave the directory");
        }
    }

    public function test_a_failure_after_the_last_success_needs_attention_and_a_later_success_clears_it(): void
    {
        $id = $this->mailbox(self::T, 'default', 'School mail', 'office@example.test');
        $key = "smtp:{$id}";
        $ledger = new Ledger();
        $directory = new AccountDirectory();

        $ledger->health(self::T, $key, false, 'The mail server refused the login');
        $row = $directory->find(self::T, $key);
        $this->assertSame('needs_attention', $row['state']);
        $this->assertSame('Needs attention', $row['state_label']);
        $this->assertStringContainsString('did not work', $row['state_sentence']);
        $this->assertSame('The mail server refused the login', $row['last_error_sentence']);

        // ...but it is still ready to be tried: a failed send must never lock an account, or nothing could ever succeed through it again
        $info = array_column($directory->infos(self::T), null, 'key')[$key];
        $this->assertTrue($info->isReady(), 'a failure after the last success changes the words, not the right to try again');

        DB::table(Ledger::HEALTH)->where('account_key', $key)->update(['last_ok_at' => '2999-01-01 00:00:00']);
        $row = $directory->find(self::T, $key);
        $this->assertSame('connected', $row['state'], 'a success AFTER the failure clears it');
        $this->assertStringContainsString('Working', $row['state_sentence']);
        $this->assertNull($row['last_error_sentence']);
        $this->assertNotNull($row['last_ok_at_label']);

        // messages handed over in the last seven days are counted from the ledger; older ones are not
        foreach ([['accepted', now('UTC')->subDay()], ['delivered', now('UTC')->subDays(2)], ['accepted', now('UTC')->subDays(9)], ['failed', now('UTC')->subDay()]] as $n => [$state, $at]) {
            DB::table(Ledger::MESSAGE)->insert([
                'sub_institute_id' => self::T, 'idempotency_key' => sha1("m{$n}"), 'channel' => 'email', 'account_key' => $key, 'state' => $state,
                'created_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => $at->format('Y-m-d H:i:s'),
            ]);
        }
        $this->assertSame(2, $directory->find(self::T, $key)['sent_7d']);
    }

    public function test_a_person_owned_account_is_masked_and_a_switched_off_gateway_is_disabled(): void
    {
        DB::table('g2g_comm_account')->insert([
            'sub_institute_id' => self::T, 'channel' => 'email', 'driver' => 'google_send', 'owner_kind' => 'person', 'owner_ref' => '9', 'label' => 'My Gmail',
            'identity' => 'asha@example.test', 'state' => 'needs_reconnect',
        ]);
        $this->vault(self::T, 'sms', ['url' => 'https://gateway.example.test/s?', 'mobile_var' => '&to=', 'text_var' => '&text=']);
        DB::table('sms_api_details')->insert(['sub_institute_id' => self::T, 'url' => 'https://gateway.example.test/s?', 'mobile_var' => '&to=', 'text_var' => '&text=', 'is_active' => 0]);

        $directory = new AccountDirectory();
        $by = $this->byKey($directory->rows(self::T));

        $google = array_values(array_filter($by, fn ($r) => $r['driver'] === 'google_send'))[0];
        $this->assertStringNotContainsString('asha', $google['identity'], 'a person\'s own address is masked');
        $this->assertStringEndsWith('@example.test', $google['identity']);
        $this->assertSame('needs_reconnect', $google['state']);

        $this->assertSame('disabled', $by['sms:' . self::T]['state']);
        $this->assertStringContainsString('Switched off', $by['sms:' . self::T]['state_sentence']);

        $infos = array_column($directory->infos(self::T), null, 'key');
        $this->assertSame(9, $infos[$google['key']]->ownerUserId);
        $this->assertFalse($infos['sms:' . self::T]->isReady(), 'a switched-off account can never be chosen to send');
    }

    public function test_a_gateway_switched_off_in_the_vault_alone_reads_as_switched_off(): void
    {
        // the case of a host with no legacy table (live has no WhatsApp table): the vault row's status is the only place the switch can be kept
        $this->vault(self::T, 'whatsapp', ['access_token' => 'FAKE-WHATSAPP-TOKEN', 'phone_number_id' => '109876543210']);
        $directory = new AccountDirectory();
        $this->assertSame('connected', $directory->find(self::T, 'whatsapp:' . self::T)['state']);

        DB::table('g2g_integration_credentials')->where('provider_key', 'whatsapp')->update(['status' => 'inactive']);

        $row = $directory->find(self::T, 'whatsapp:' . self::T);
        $this->assertSame('disabled', $row['state']);
        $this->assertSame('Switched off', $row['state_label']);
        $this->assertFalse(array_column($directory->infos(self::T), null, 'key')['whatsapp:' . self::T]->isReady());
    }

    public function test_the_groups_default_accounts_are_offered_only_when_asked_and_are_marked_as_the_groups(): void
    {
        DB::table('school_setup')->insert([['id' => self::T, 'parent_sub_institute_id' => self::PARENT], ['id' => self::PARENT, 'parent_sub_institute_id' => null]]);
        $own = $this->mailbox(self::T, 'default', 'Own mail', 'own@example.test');
        $group = $this->mailbox(self::PARENT, 'default', 'Head office mail', 'head@example.test');
        $this->mailbox(self::PARENT, 'crm', 'Head office sales', 'hsales@example.test');

        $directory = new AccountDirectory();
        $this->assertSame(self::PARENT, $directory->parentOf(self::T));
        $this->assertNull($directory->parentOf(self::PARENT));

        $this->assertSame(["smtp:{$own}"], array_map(fn ($i) => $i->key, $directory->infos(self::T, false)));

        $infos = array_column($directory->infos(self::T, true), null, 'key');
        $this->assertSame(["smtp:{$own}", "smtp:{$group}"], array_keys($infos), "only the group's DEFAULT mailbox, not its module mailbox");
        $this->assertTrue($infos["smtp:{$group}"]->isParentDefault);
        $this->assertFalse($infos["smtp:{$group}"]->isOrganisationDefault);
        $this->assertTrue($infos["smtp:{$own}"]->isOrganisationDefault);
        $this->assertStringStartsWith("Your group's", $infos["smtp:{$group}"]->label);
    }

    public function test_a_message_module_maps_to_the_mailbox_module_and_times_are_written_for_people(): void
    {
        $this->assertSame('hrit_management', ModuleMap::mailbox('hrms'));
        $this->assertSame('talent_recruitment', ModuleMap::mailbox('talent'));
        $this->assertSame('default', ModuleMap::mailbox('lms'), 'a module with no mailbox of its own uses the default one');
        $this->assertSame(['hrms'], ModuleMap::messageModules('hrit_management'));

        $this->assertSame('14 Dec 2026, 6:30 pm', When::label('2026-12-14 13:00:00'));
        $this->assertSame('14 Dec 2026, 1:00 pm', When::label('2026-12-14 13:00:00', 'UTC'));
        $this->assertNull(When::label(null));
        $this->assertNull(When::label('not a time'));
        $this->assertNull(When::label('2026-12-14 13:00:00', 'Nowhere/Land'), 'an unreadable zone gives no time rather than a wrong one');

        $now = new \DateTimeImmutable('2026-12-14 13:00:00', new \DateTimeZone('UTC'));
        $this->assertSame('12 seconds ago', When::ago('2026-12-14 12:59:48', $now));
        $this->assertSame('1 minute ago', When::ago('2026-12-14 12:59:00', $now));
        $this->assertSame('3 hours ago', When::ago('2026-12-14 10:00:00', $now));
        $this->assertSame('2 days ago', When::ago('2026-12-12 13:00:00', $now));
    }
}
