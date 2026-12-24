<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Onboarding\OnboardingJourneyController;
use App\Http\Controllers\Api\Onboarding\OnboardingOverviewController;
use App\Models\auth\tbluserModel;
use App\Services\Talent\OnboardingJourneyFactory;
use App\Support\OrgLocations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * D8 and D16 (finish run of 24 Dec 2026, track BE-7), what the journey API serves.
 *
 * D8  the policy step of the journey: `GET /api/onboarding/filters` has a `policies` key listing the organisation's own policies from the Document Library
 *     (`document_library.document_type` = 'policy', shared with the whole organisation, not deleted, past the processing pipeline). An empty list when there are none: the screen then
 *     keeps its fixed six.
 * D16 the journey's location (T-C15): the employee's real work centre (`tbluser.location_id` -> `org_locations.name`, the centres the Employee Directory uses) FIRST, the journey's free text
 *     second, and the employee's home city (what was always shown) only when there is neither.
 *
 * Real controllers, real Sanctum token, in-memory tables (Finish7World).
 */
class Finish7OnboardingPoliciesAndCentreTest extends TestCase
{
    use Finish7World;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFinish7World();

        Schema::create('document_library', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title', 191);
            $t->string('document_type', 64)->nullable();
            $t->string('visibility', 20)->default('private');
            $t->string('processing_status', 20)->default('pending');
            $t->unsignedInteger('current_version')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        OrgLocations::forget();
        $this->tearDownFinish7World();
        parent::tearDown();
    }

    private function asHr(string $method = 'GET'): Request
    {
        $token = tbluserModel::findOrFail(self::HR)->createToken('test')->plainTextToken;
        $request = Request::create('/api/onboarding', $method);
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    // ── D8: the policies ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A library document; an organisation-wide, finished policy of ORG unless said otherwise. @param array<string, mixed> $over */
    private function document(string $title, array $over = []): int
    {
        return (int) DB::table('document_library')->insertGetId($over + [
            'sub_institute_id' => self::ORG, 'title' => $title, 'document_type' => 'policy', 'visibility' => 'organization', 'processing_status' => 'done', 'current_version' => 1, 'deleted_at' => null,
        ]);
    }

    /** @return list<array{id:int, title:string, version:?int}> */
    private function policies(): array
    {
        $response = app(OnboardingOverviewController::class)->filters($this->asHr());
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $response->getData(true)['data'];
        $this->assertArrayHasKey('policies', $data);

        return $data['policies'];
    }

    public function test_the_policies_are_the_organisations_own_documents_of_the_policy_type_shared_with_everybody_by_title(): void
    {
        $code = $this->document('Code of Conduct', ['current_version' => 3]);
        $harassment = $this->document('Anti-harassment', ['document_type' => 'Policy', 'current_version' => 1]);   // the type in any case
        $noVersion = $this->document('Travel', ['current_version' => null]);

        // none of these is a policy of the organisation
        $this->document('Private draft', ['visibility' => 'private']);
        $this->document('Department policy', ['visibility' => 'department']);
        $this->document('Deleted policy', ['deleted_at' => self::NOW]);
        $this->document('Their policy', ['sub_institute_id' => self::OTHER_ORG]);
        $this->document('A circular', ['document_type' => 'circular']);
        $this->document('Still being read', ['processing_status' => 'pending']);
        $this->document('Could not be read', ['processing_status' => 'failed']);

        $this->assertSame([
            ['id' => $harassment, 'title' => 'Anti-harassment', 'version' => 1],
            ['id' => $code, 'title' => 'Code of Conduct', 'version' => 3],
            ['id' => $noVersion, 'title' => 'Travel', 'version' => null],
        ], $this->policies());
    }

    public function test_an_organisation_with_no_policy_gets_an_empty_list_and_keeps_its_fixed_six_on_screen(): void
    {
        $this->document('Their policy', ['sub_institute_id' => self::OTHER_ORG]);
        $this->document('A circular', ['document_type' => 'circular']);

        $this->assertSame([], $this->policies());
    }

    public function test_the_list_is_capped_at_fifty(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->document(sprintf('Policy %02d', $i));
        }

        $policies = $this->policies();

        $this->assertCount(50, $policies);
        $this->assertSame('Policy 01', $policies[0]['title']);
        $this->assertSame('Policy 50', $policies[49]['title']);
    }

    public function test_a_host_without_the_library_answers_an_empty_list_and_every_other_filter_still_works(): void
    {
        Schema::drop('document_library');

        $response = app(OnboardingOverviewController::class)->filters($this->asHr());
        $data = $response->getData(true)['data'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $data['policies']);
        $this->assertArrayHasKey('journeys', $data);
        $this->assertArrayHasKey('offers', $data);
    }

    // ── D16: the journey's location ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** The centres feature, as the Employee Directory finds it: the table, and the column on departments, employees and movements. */
    private function withCentres(): void
    {
        Schema::create('org_locations', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->unsignedTinyInteger('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::table('hrms_departments', function ($t) {
            $t->unsignedBigInteger('location_id')->nullable();
        });
        Schema::create('s_mobility_transfers', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('to_location_id')->nullable();
        });
        OrgLocations::forget();
        $this->assertTrue(OrgLocations::ready());
    }

    private function centre(string $name, int $tenant = self::ORG, ?string $deletedAt = null): int
    {
        return (int) DB::table('org_locations')->insertGetId(['sub_institute_id' => $tenant, 'name' => $name, 'status' => 1, 'deleted_at' => $deletedAt]);
    }

    /** The location the journey answers with, as HR reads it on the profile card. */
    private function locationOf(string $freeText, ?int $employeeCentre, ?string $homeCity = null, bool $withEmployee = true): ?string
    {
        DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['location_id' => $employeeCentre, 'city' => $homeCity]);
        $journey = app(OnboardingJourneyFactory::class)->create(self::ORG, self::HR, [
            'candidate_name' => 'Meera Joshi', 'employee_id' => $withEmployee ? self::EMPLOYEE : null, 'location' => $freeText !== '' ? $freeText : null, 'joining_date' => '2027-01-05', 'seed_stages' => false,
        ]);

        $response = app(OnboardingJourneyController::class)->show($this->asHr(), $journey->id);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $response->getData(true)['data']['location'];
    }

    public function test_the_employees_real_centre_comes_before_the_journeys_free_text(): void
    {
        $this->withCentres();

        $this->assertSame('Adajan', $this->locationOf('Surat', $this->centre('Adajan')));
    }

    public function test_the_journeys_own_free_text_is_also_sent_untouched_so_that_an_edit_never_writes_the_centre_into_it(): void
    {
        $this->withCentres();
        DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['location_id' => $this->centre('Adajan')]);
        $journey = app(OnboardingJourneyFactory::class)->create(self::ORG, self::HR, [
            'candidate_name' => 'Meera Joshi', 'employee_id' => self::EMPLOYEE, 'location' => 'Surat', 'joining_date' => '2027-01-05', 'seed_stages' => false,
        ]);

        $data = app(OnboardingJourneyController::class)->show($this->asHr(), $journey->id)->getData(true)['data'];

        $this->assertSame('Adajan', $data['location'], 'what is shown: the centre first');
        $this->assertSame('Surat', $data['location_text'], 'what the journey itself holds');

        $blank = app(OnboardingJourneyFactory::class)->create(self::ORG, self::HR, [
            'candidate_name' => 'Meera Joshi', 'employee_id' => self::EMPLOYEE, 'location' => null, 'joining_date' => '2027-01-05', 'seed_stages' => false,
        ]);
        $this->assertNull(app(OnboardingJourneyController::class)->show($this->asHr(), $blank->id)->getData(true)['data']['location_text'], 'no text of its own: null, never the centre');
    }

    public function test_without_a_centre_the_journeys_free_text_is_shown(): void
    {
        $this->withCentres();

        $this->assertSame('Surat', $this->locationOf('Surat', null));
    }

    public function test_a_deleted_centre_or_another_organisations_centre_is_not_the_employees_centre(): void
    {
        $this->withCentres();

        $this->assertSame('Surat', $this->locationOf('Surat', $this->centre('Closed branch', self::ORG, self::NOW)), 'the name of a centre that is gone is not where anybody works');
        $this->assertSame('Surat', $this->locationOf('Surat', $this->centre('Their branch', self::OTHER_ORG)), 'another organisation\'s centre is never shown');
    }

    public function test_with_neither_a_centre_nor_a_free_text_the_home_city_is_what_was_always_shown(): void
    {
        $this->withCentres();

        $this->assertSame('Vadodara', $this->locationOf('', null, 'Vadodara'));
        $this->assertNull($this->locationOf('', null, null));
    }

    public function test_a_hire_with_no_employee_record_yet_shows_the_journeys_free_text(): void
    {
        $this->withCentres();

        $this->assertSame('Surat', $this->locationOf('Surat', $this->centre('Adajan'), null, false));
    }

    public function test_a_database_without_centres_shows_the_free_text_and_does_not_fail(): void
    {
        // Finish7World has no `org_locations` table and no `location_id` on departments: OrgLocations::ready() is false here, as on a host that is ahead of its schema.
        OrgLocations::forget();
        $this->assertFalse(OrgLocations::ready());

        $this->assertSame('Surat', $this->locationOf('Surat', 7));
    }
}
