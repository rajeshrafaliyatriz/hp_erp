<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * COM-001 (Critical): an organisation with no SMS gateway or WhatsApp number of its own was handed ANOTHER organisation's: the first active row, preferring
 * organisations 1 and 6, with its web address, its `pram` (which carries `apikey=`) and its parameter names, or its WhatsApp number and phone-number id.
 * Measured on 14 Dec 2026: dev 20 of 24 organisations and live 23 of 25 have no SMS row of their own.
 *
 * Goes through the real route (token, profile gate, controller). Every key, number and address below is invented. Nothing is sent: the screen only reads.
 */
class ComFixDeliveryTenantIsolationTest extends TestCase
{
    private const A = 7;   // the caller's organisation: no SMS row and no WhatsApp row of its own
    private const B = 6;   // another organisation that has both (6 is one of the two the old fallback preferred)

    private const FAKE_KEY = 'FAKE-KEY-123';

    private const FAKE_PHONE_ID = '987654321012345';

    private const FAKE_NUMBER = '+15550100';

    protected function setUp(): void
    {
        parent::setUp();

        RoleKey::flushCache();   // profile ids are cached per process; another test file may have used the same ids

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('school_setup', function ($t) {
            $t->increments('id');
        });
        Schema::create('smtp_details', function ($t) {
            $t->increments('id');
            $t->string('label')->nullable();
            $t->string('module_key')->default('default');
            $t->string('gmail')->nullable();
            $t->string('from_name')->nullable();
            $t->string('server_address')->nullable();
            $t->string('port')->nullable();
            $t->text('password')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_integration_credentials', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('provider_key');
            $t->string('status')->nullable();
            $t->text('config')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('sms_api_details', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id');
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
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('user_whatsapp_no')->nullable();
            $t->string('cloud_api_phone_number_id')->nullable();
            $t->text('cloud_api_access_token')->nullable();
            $t->integer('is_active')->default(1);
            $t->string('created_by_name')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        DB::table('tbluserprofilemaster')->insert(['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator']);
        DB::table('tbluser')->insert([
            ['id' => 1, 'user_name' => 'admin_a', 'first_name' => 'AdminA', 'sub_institute_id' => self::A, 'user_profile_id' => 1],
            ['id' => 2, 'user_name' => 'admin_b', 'first_name' => 'AdminB', 'sub_institute_id' => self::B, 'user_profile_id' => 1],
        ]);
        DB::table('sms_api_details')->insert([
            'sub_institute_id' => self::B, 'url' => 'https://sms.b.example.test/send?', 'pram' => 'apikey=' . self::FAKE_KEY . '&sender=FAKE',
            'mobile_var' => '&to=', 'text_var' => '&text=', 'last_var' => '', 'is_active' => 1,
        ]);
        DB::table('whatapp_user_details')->insert([
            'sub_institute_id' => self::B, 'user_whatsapp_no' => self::FAKE_NUMBER, 'cloud_api_phone_number_id' => self::FAKE_PHONE_ID,
            'cloud_api_access_token' => 'FAKE-TOKEN-456', 'is_active' => 1, 'created_by_name' => 'Fake Person',
        ]);
    }

    private function profilesAs(int $userId): \Illuminate\Testing\TestResponse
    {
        $token = tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;

        return $this->getJson('/api/organization/delivery/profiles', ['Authorization' => 'Bearer ' . $token]);
    }

    public function test_an_organisation_with_no_gateway_of_its_own_is_told_none_and_is_shown_nothing_of_another_organisations(): void
    {
        $response = $this->profilesAs(1)->assertOk();

        $this->assertNull($response->json('data.sms'), 'no SMS row of its own means not configured, never another organisation\'s row');
        $this->assertNull($response->json('data.whatsapp'), 'no WhatsApp row of its own means not configured');

        $body = $response->getContent();
        foreach ([self::FAKE_KEY, self::FAKE_PHONE_ID, self::FAKE_NUMBER, 'sms.b.example.test', 'FAKE-TOKEN-456'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "'{$secret}' belongs to another organisation and must not appear anywhere in the answer");
        }
    }

    public function test_the_organisation_that_owns_the_rows_still_gets_its_own_settings_exactly_as_before(): void
    {
        $response = $this->profilesAs(2)->assertOk();

        $this->assertTrue($response->json('data.sms.configured'));
        $this->assertSame('https://sms.b.example.test/send?', $response->json('data.sms.url'));
        $this->assertSame('apikey=' . self::FAKE_KEY . '&sender=FAKE', $response->json('data.sms.pram'), '`pram` is still returned to its own organisation: that is the screen\'s existing behaviour');
        $this->assertSame('&to=', $response->json('data.sms.mobile_var'));
        $this->assertSame('&text=', $response->json('data.sms.text_var'));

        $this->assertTrue($response->json('data.whatsapp.configured'));
        $this->assertSame(self::FAKE_NUMBER, $response->json('data.whatsapp.user_whatsapp_no'));
        $this->assertSame(self::FAKE_PHONE_ID, $response->json('data.whatsapp.phone_number_id'));
        $this->assertTrue($response->json('data.whatsapp.has_access_token'));
        $this->assertStringNotContainsString('FAKE-TOKEN-456', $response->getContent(), 'the access token itself is never returned');
    }

    public function test_the_controller_no_longer_contains_the_borrow_another_organisations_row_query(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/Api/Organization/DeliveryController.php');

        $this->assertStringNotContainsString('IN (1, 6)', $source, 'the "prefer organisations 1 and 6" fallback is back');
        $this->assertSame(0, preg_match('~DB::table\(\'(?:sms_api_details|whatapp_user_details)\'\)\s*->where\(\'is_active\', 1\)~', $source), 'a gateway row read with no organisation in the query is back');
    }
}
