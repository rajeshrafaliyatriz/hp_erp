<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Onboarding\OnboardingJourneyController;
use App\Http\Controllers\Api\Onboarding\OnboardingOverviewController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOnboardingWorld;
use Tests\TestCase;

/**
 * Starting onboarding from an ACCEPTED offer, on the REAL offers table.
 *
 * Why this file exists (21 Dec 2026): the 19 Dec guard compared `talent_offers.status` with 'accepted'. That column is ENUM('draft','sent','rejected','expired') on dev and
 * live, so the comparison could never be true and "Start onboarding from offer" failed for every offer; a second 19 Dec line asked `talent_offers` for a `deleted_at` column that
 * does not exist, so a journey carrying an offer id ended in SQL error 1054. 44 tests stayed green because none of them called the journey controller, and the world they build
 * for the launcher uses only the factory. This test drives the controller itself, with a real Sanctum token, on the REAL `talent_offers` migration (so the status enum is a CHECK
 * constraint on sqlite and the table has no `deleted_at`, exactly like the real databases). Acceptance is recorded the way production records it: a row in `talent_offer_acceptances`.
 */
class OnboardingFromOfferTest extends TestCase
{
    use BuildsOnboardingWorld;

    private const ADMIN = 901;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());

        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse(self::NOW, 'UTC'));
        Schema::disableForeignKeyConstraints();
        $this->buildOnboardingTables(withEventStore: true, withUserTable: false);

        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('employee_no')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            // read when a journey is presented with its people (onboardingDirectory)
            foreach (['mobile', 'city', 'image', 'joined_date', 'probation_period_from', 'probation_period_to'] as $column) {
                $t->string($column)->nullable();
            }
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedInteger('is_admin')->default(0);
            $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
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
        // The launcher's world builds talent_job_applications without the soft-delete column the real table has (SHOW COLUMNS on dev: deleted_at timestamp NULL).
        Schema::table('talent_job_applications', function ($t) {
            $t->timestamp('deleted_at')->nullable();
        });
        // presentJourney() reads these; the launcher's world has no use for them.
        Schema::create('talent_onboarding_notes', function ($t) {
            $t->id();
            $t->unsignedBigInteger('journey_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        // Presenting a journey that has a manager reads that person's designation.
        Schema::create('org_designation', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('designation')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('document_type', function ($t) {
            $t->id();
            $t->string('document_type')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('department')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        DB::table('tbluserprofilemaster')->insert(['id' => 801, 'sub_institute_id' => self::ORG, 'name' => 'Admin', 'role_key' => 'administrator']);
        DB::table('tbluser')->insert(['id' => self::ADMIN, 'user_name' => 'admin', 'first_name' => 'Asha', 'last_name' => 'Admin', 'sub_institute_id' => self::ORG, 'user_profile_id' => 801]);
        // The person accepting an offer created (onbAcceptance() names employee 700): a real accepted offer always has one.
        DB::table('tbluser')->insert(['id' => 700, 'user_name' => 'meera', 'first_name' => 'Meera', 'last_name' => 'Joshi', 'sub_institute_id' => self::ORG, 'user_profile_id' => 801]);
    }

    protected function tearDown(): void
    {
        $this->tearDownOnboardingWorld();
        parent::tearDown();
    }

    private function asAdmin(string $method = 'POST', array $body = []): Request
    {
        $token = tbluserModel::findOrFail(self::ADMIN)->createToken('test')->plainTextToken;
        $request = Request::create('/api/onboarding/journeys', $method, $body);
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    /** A sent offer, as production holds it (the real column default is 'sent'; the migration file's own default says 'draft'). */
    private function sentOffer(int $tenant = self::ORG): int
    {
        return $this->onbOffer(['reportmanager' => null, 'status' => 'sent'], $tenant);
    }

    /** An accepted offer as production stores it: status stays 'sent' (the enum has no 'accepted'); acceptance is a row in talent_offer_acceptances. */
    private function acceptedOffer(): int
    {
        $offer = $this->sentOffer();
        $this->onbAcceptance($offer);

        return $offer;
    }

    public function test_the_real_offers_table_cannot_hold_accepted_and_has_no_deleted_at(): void
    {
        // The facts the whole fix rests on, asserted so a future "accepted" literal in a comparison is a red test, not a surprise in production.
        $this->assertFalse(Schema::hasColumn('talent_offers', 'deleted_at'));
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('talent_offers')->insert(['application_id' => 1, 'job_id' => 1, 'sub_institute_id' => self::ORG, 'status' => 'accepted']);
    }

    public function test_an_accepted_offer_starts_onboarding_and_the_journey_is_linked_to_the_employee_it_produced(): void
    {
        $offer = $this->acceptedOffer();

        $response = app(OnboardingJourneyController::class)->storeFromOffer($this->asAdmin(), $offer);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $row = DB::table('talent_onboarding_journeys')->where('offer_id', $offer)->first();
        $this->assertNotNull($row, 'a journey row was written');
        $this->assertSame(700, (int) $row->employee_id, 'the journey points at the employee the acceptance created');
    }

    public function test_an_offer_that_is_only_sent_cannot_start_onboarding(): void
    {
        $offer = $this->sentOffer();   // no acceptance row

        $response = app(OnboardingJourneyController::class)->storeFromOffer($this->asAdmin(), $offer);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, DB::table('talent_onboarding_journeys')->count());
    }

    public function test_creating_a_journey_that_names_an_accepted_offer_works_and_is_not_a_database_error(): void
    {
        $offer = $this->acceptedOffer();

        $response = app(OnboardingJourneyController::class)->store($this->asAdmin('POST', ['candidate_name' => 'Meera Joshi', 'offer_id' => $offer]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    }

    public function test_creating_a_journey_that_names_an_offer_nobody_accepted_is_refused_with_422(): void
    {
        $offer = $this->sentOffer();

        $response = app(OnboardingJourneyController::class)->store($this->asAdmin('POST', ['candidate_name' => 'Meera Joshi', 'offer_id' => $offer]));

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
    }

    public function test_an_offer_of_another_organisation_is_not_found(): void
    {
        $offer = $this->sentOffer(self::OTHER_ORG);
        $this->onbAcceptance($offer, [], self::OTHER_ORG);

        $response = app(OnboardingJourneyController::class)->storeFromOffer($this->asAdmin(), $offer);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function test_the_start_from_offer_picker_lists_accepted_offers_that_have_no_journey_and_only_those(): void
    {
        $accepted = $this->acceptedOffer();
        $sentOnly = $this->sentOffer();
        $acceptedAndStarted = $this->acceptedOffer();
        DB::table('talent_onboarding_journeys')->insert([
            'sub_institute_id' => self::ORG, 'journey_code' => 'OHB-2026-0099', 'offer_id' => $acceptedAndStarted, 'candidate_name' => 'Already Started',
            'stage' => 'offer_accepted', 'status' => 'not-started', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        $response = app(OnboardingOverviewController::class)->filters($this->asAdmin('GET'));
        $offers = collect($response->getData(true)['data']['offers'] ?? [])->pluck('value')->map(fn ($v) => (int) $v)->all();

        $this->assertSame([$accepted], $offers, 'only the accepted offer without a journey is offered; the merely-sent and the already-started ones are not');
        $this->assertNotContains($sentOnly, $offers);
    }

    public function test_the_journey_carries_the_requisitions_work_location_not_the_candidates_own_city(): void
    {
        // The default application of this world lives in Ahmedabad; the job is in Surat. The journey says where the person will WORK.
        DB::table('talent_job_postings')->where('id', 1)->update(['location' => 'Surat']);
        $offer = $this->acceptedOffer();

        app(OnboardingJourneyController::class)->storeFromOffer($this->asAdmin(), $offer);

        $this->assertSame('Surat', DB::table('talent_onboarding_journeys')->where('offer_id', $offer)->value('location'));
    }

    public function test_the_journey_manager_is_the_requisitions_when_the_offer_and_the_employee_name_nobody_and_the_employees_when_they_do(): void
    {
        foreach ([41, 42] as $id) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => 'm' . $id, 'first_name' => 'Manager', 'last_name' => (string) $id, 'sub_institute_id' => self::ORG, 'user_profile_id' => 801]);
        }
        DB::table('talent_job_postings')->where('id', 1)->update(['hiring_manager_id' => 42]);

        // employee 700 has no reporting manager: the requisition's hiring manager (42) is used
        $first = $this->acceptedOffer();
        app(OnboardingJourneyController::class)->storeFromOffer($this->asAdmin(), $first);
        $this->assertSame(42, (int) DB::table('talent_onboarding_journeys')->where('offer_id', $first)->value('manager_id'));

        // the Employee Directory is the master: once the employee has a manager, that person wins over the requisition's
        DB::table('tbluser')->where('id', 700)->update(['reporting_manager_id' => 41]);
        $second = $this->acceptedOffer();
        app(OnboardingJourneyController::class)->storeFromOffer($this->asAdmin(), $second);
        $this->assertSame(41, (int) DB::table('talent_onboarding_journeys')->where('offer_id', $second)->value('manager_id'));
    }
}
