<?php

namespace Tests\Support;

use App\Http\Controllers\Api\Talent\OfferTemplateController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the offer templates (App\Http\Controllers\Api\Talent\OfferTemplateController, OfferLetterRenderer, TalentOfferController::store's template_id) are tested in
 * (22 Dec 2026): two organisations, people with each role the routes distinguish, real Sanctum tokens, in-memory sqlite, the clock frozen.
 *
 * A migration is not a schema. The tables below carry the columns that SHOW COLUMNS gave on dev (202.47.117.220) and live (128.199.17.97) on 22 Dec 2026, which is what the
 * contract (Docs/talent-management/OFFER-TEMPLATES-CONTRACT.md) says:
 *   - `talent_offer_templates`: id, sub_institute_id, module_name varchar(255) NULL, title varchar(255) NULL, html_content longtext NOT NULL, sort_order int NULL,
 *     status int NULL, created_by NULL, created_at, updated_at. NO deleted_at and no version column, so neither is created here: code that filters on one fails the tests
 *     the way it would fail on the real table.
 *   - `talent_offers`: the create migration plus the reportmanager / punch-time migration. `template_id` is varchar(50) NULL. `status` is a plain string here (a real
 *     ENUM on MySQL; sqlite has none).
 *   - `tbluser`: only the columns the controllers read.
 * The test class sets nothing up itself: `buildOfferTemplateWorld()` in setUp, `tearDownOfferTemplateWorld()` in tearDown.
 */
trait BuildsOfferTemplateWorld
{
    protected const ORG = 6;

    protected const OTHER_ORG = 7;

    protected const NOW = '2026-12-22 10:00:00';

    /** profile id => role_key, the ones the tests need. */
    private const PROFILES = [
        17 => ['Employee', 'employee'],
        19 => ['HR Manager', 'hr_manager'],
        20 => ['Admin', 'administrator'],
        21 => ['Auditor', 'auditor'],
        22 => ['Recruiter', 'recruiter'],
    ];

    protected function buildOfferTemplateWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));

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

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });

        Schema::create('talent_offer_templates', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('module_name', 255)->nullable();
            $t->string('title', 255)->nullable();
            $t->longText('html_content');
            $t->integer('sort_order')->nullable();
            $t->integer('status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });

        Schema::create('talent_offers', function ($t) {
            $t->id();
            $t->unsignedBigInteger('application_id');
            $t->unsignedBigInteger('job_id');
            $t->string('template_id', 50)->nullable();
            $t->string('position', 255);
            $t->string('salary', 100)->nullable();
            $t->date('start_date')->nullable();
            $t->date('expires_at')->nullable();
            $t->string('status')->default('draft');
            $t->string('offer_letter_url', 500)->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->default(0);
            $t->unsignedBigInteger('reportmanager')->nullable();
            $t->time('punchintime')->nullable();
            $t->time('punchouttime')->nullable();
            $t->dateTime('sent_at')->nullable();
            $t->dateTime('rejected_at')->nullable();
            $t->timestamps();
        });

        RoleKey::flushCache();
        foreach (self::PROFILES as $id => [$name, $roleKey]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'name' => $name, 'role_key' => $roleKey]);
        }
    }

    protected function tearDownOfferTemplateWorld(): void
    {
        Carbon::setTestNow();
        RoleKey::flushCache();
    }

    /** A person of an organisation with a role from PROFILES (default: HR Manager). */
    protected function otPerson(string $name, int $profile = 19, int $tenant = self::ORG): int
    {
        return (int) DB::table('tbluser')->insertGetId([
            'user_name' => strtolower($name) . $tenant, 'first_name' => $name, 'last_name' => 'Tester', 'sub_institute_id' => $tenant,
            'user_profile_id' => $profile, 'status' => 1,
        ]);
    }

    /** A real Sanctum token for a person; a request carrying it is resolved by the controller exactly as in production. */
    protected function otToken(int $userId): string
    {
        return tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken;
    }

    /**
     * Calls one OfferTemplateController method as a person (or with no token at all when $userId is null) and returns [http status, decoded body]. The route's
     * `subject:` middleware is NOT run here (see OfferTemplateRouteSecurityTest); this is the controller's own behaviour.
     *
     * @param  array<string, mixed> $body
     * @return array{0:int, 1:array<string, mixed>}
     */
    protected function asPerson(?int $userId, string $method, string $verb = 'GET', array $body = [], mixed ...$arguments): array
    {
        $request = Request::create('/api/talent/admin/offer-templates', $verb, $body);
        $request->headers->set('Accept', 'application/json');

        if ($userId !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $this->otToken($userId));
        }

        $response = app(OfferTemplateController::class)->{$method}($request, ...$arguments);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    /** A template row, written the way the controller writes one unless the test says otherwise. @param array<string, mixed> $over */
    protected function otTemplate(array $over = [], int $tenant = self::ORG): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('talent_offer_templates')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'module_name' => 'offer_letter', 'title' => 'Template ' . $n, 'html_content' => '<p>Dear {candidate_name},</p>',
            'sort_order' => 0, 'status' => 1, 'created_by' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    /** An offer row (the columns an offer letter reads). @param array<string, mixed> $over */
    protected function otOffer(array $over = [], int $tenant = self::ORG): \App\Models\talent\TalentOffer
    {
        $id = DB::table('talent_offers')->insertGetId($over + [
            'application_id' => 1, 'job_id' => 1, 'position' => 'Senior Accountant', 'salary' => '90,000', 'start_date' => '2027-02-01', 'status' => 'draft',
            'sub_institute_id' => $tenant, 'created_by' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return \App\Models\talent\TalentOffer::findOrFail($id);
    }

    /** What sendOfferLetter() hands the renderer. @param array<string, mixed> $over @return array<string, mixed> */
    protected function otLetterData(array $over = []): array
    {
        return $over + [
            'candidate_name' => 'Asha Verma', 'position' => 'Senior Accountant', 'start_date' => 'February 01, 2027', 'salary' => '90,000',
            'deadline' => 'January 29, 2027', 'company_name' => 'Acme Learning Pvt Ltd', 'company_address' => '1 Main Road, Pune', 'cin' => 'U00000MH2020PTC000001',
            'signer_name' => 'Meera Joshi', 'mobile_no' => '9876543210', 'country_code' => '+91', 'email' => 'hr@acme.test', 'website' => 'www.acme.test',
        ];
    }
}
