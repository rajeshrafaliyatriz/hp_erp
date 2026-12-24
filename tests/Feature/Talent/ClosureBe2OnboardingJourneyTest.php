<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Onboarding\OnboardingJourneyController;
use App\Http\Controllers\Api\Onboarding\OnboardingOverviewController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsOnboardingWorld;
use Tests\TestCase;

/**
 * Closure run of 24 Dec 2026, track BE-2, items T-C23 (journeys) and T-B8 (the offer picker's "Work location").
 *
 * T-C23. The generic `POST /onboarding/journeys` had no duplicate check (only the from-offer path had one), so HR could make a second journey for an offer or for an employee that already
 * had one, and `PUT /onboarding/journeys/{id}` could link an employee of another organisation (a different 404 sentence, and no duplicate check). Now, in `store` AND `update`:
 *   - an `employee_id` must be a live person of the CALLER's organisation, else a plain 422 "That person is not in your organisation.";
 *   - an offer or an employee that already has a non-deleted journey is refused with a 422 that names the journey by code and by id (`journey_id`), the same shape the from-offer path uses;
 *   - a journey may keep its own employee, link a free one, or be unlinked.
 * The VOCABULARY of `stage` and `status` was already a closed list (`in:` rules in store and update): those tests pin it. What was NOT closed: an explicit blank on update passed `nullable`
 * and hit a NOT NULL column (a database error, or a blank word stored on a host that is not strict). The transition RULES between stages are the owner's and are not touched here.
 *
 * T-B8. The "start from an accepted offer" picker labelled the CANDIDATE's current city "Work location" while the journey it creates carries the requisition's. It now returns the posting's
 * location (looked up inside the caller's own organisation) under the same key, and never the candidate's city.
 *
 * Real controllers, real Sanctum token, in-memory sqlite, the real offers migration (see BuildsOnboardingWorld). Nothing is sent.
 */
class ClosureBe2OnboardingJourneyTest extends TestCase
{
    use BuildsOnboardingWorld;

    private const ADMIN = 901;

    private const PERSON = 700;

    private const FREE = 701;

    private const OTHER_ORG_PERSON = 800;

    private const DELETED_PERSON = 703;

    private const NOT_YOUR_ORG = 'That person is not in your organisation.';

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
        Schema::table('talent_job_applications', function ($t) {
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_onboarding_notes', function ($t) {
            $t->id();
            $t->unsignedBigInteger('journey_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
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
        foreach ([self::PERSON => 'Meera', self::FREE => 'Ravi'] as $id => $first) {
            DB::table('tbluser')->insert(['id' => $id, 'user_name' => strtolower($first), 'first_name' => $first, 'last_name' => 'Joshi', 'sub_institute_id' => self::ORG, 'user_profile_id' => 801]);
        }
        DB::table('tbluser')->insert(['id' => self::DELETED_PERSON, 'user_name' => 'gone', 'first_name' => 'Gone', 'last_name' => 'Person', 'sub_institute_id' => self::ORG, 'user_profile_id' => 801, 'deleted_at' => self::NOW]);
        DB::table('tbluser')->insert(['id' => self::OTHER_ORG_PERSON, 'user_name' => 'outsider', 'first_name' => 'Out', 'last_name' => 'Sider', 'sub_institute_id' => self::OTHER_ORG, 'user_profile_id' => 801]);
    }

    protected function tearDown(): void
    {
        $this->tearDownOnboardingWorld();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function asAdmin(string $method = 'POST', array $body = []): Request
    {
        $token = tbluserModel::findOrFail(self::ADMIN)->createToken('test')->plainTextToken;
        $request = Request::create('/api/onboarding/journeys', $method, $body);
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    /** @return array{0:int, 1:array<string,mixed>} the status and the body; a ValidationException is read as the 422 it becomes over HTTP */
    private function answer(callable $action): array
    {
        try {
            $response = $action();

            return [$response->getStatusCode(), (array) $response->getData(true)];
        } catch (ValidationException $e) {
            return [422, ['message' => $e->getMessage(), 'errors' => $e->errors()]];
        }
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function store(array $body): array
    {
        return $this->answer(fn () => app(OnboardingJourneyController::class)->store($this->asAdmin('POST', $body)));
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function update(int $journeyId, array $body): array
    {
        return $this->answer(fn () => app(OnboardingJourneyController::class)->update($this->asAdmin('PUT', $body), $journeyId));
    }

    private function journeyCount(): int
    {
        return DB::table('talent_onboarding_journeys')->whereNull('deleted_at')->count();
    }

    private function acceptedOffer(): int
    {
        $offer = $this->onbOffer(['reportmanager' => null, 'status' => 'sent']);
        $this->onbAcceptance($offer);

        return $offer;
    }

    /** A journey that exists for a candidate who has no employee record yet; returns its id. */
    private function plainJourney(string $name = 'Plain Candidate'): int
    {
        [$status, $body] = $this->store(['candidate_name' => $name]);
        $this->assertSame(201, $status, json_encode($body));

        return (int) $body['data']['id'];
    }

    // ── store: duplicates ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_second_journey_for_the_same_offer_is_refused_and_names_the_first(): void
    {
        $offer = $this->acceptedOffer();
        [$first, $firstBody] = $this->store(['candidate_name' => 'Meera Joshi', 'offer_id' => $offer]);
        $this->assertSame(201, $first, json_encode($firstBody));

        [$status, $body] = $this->store(['candidate_name' => 'Meera Joshi again', 'offer_id' => $offer]);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertSame($firstBody['data']['id'], $body['journey_id'], 'the journey that already exists, by id');
        $this->assertStringContainsString($firstBody['data']['journey_code'], $body['message'], 'and by code');
        $this->assertStringContainsString('offer already has an onboarding journey', $body['message']);
        $this->assertSame(1, $this->journeyCount(), 'nothing was added');
    }

    public function test_a_second_journey_for_the_same_employee_is_refused_and_names_the_first(): void
    {
        [$first, $firstBody] = $this->store(['employee_id' => self::PERSON]);
        $this->assertSame(201, $first, json_encode($firstBody));

        [$status, $body] = $this->store(['employee_id' => self::PERSON, 'candidate_name' => 'Meera typed twice']);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertSame($firstBody['data']['id'], $body['journey_id']);
        $this->assertStringContainsString($firstBody['data']['journey_code'], $body['message']);
        $this->assertStringContainsString('person already has an onboarding journey', $body['message']);
        $this->assertSame(1, $this->journeyCount());
    }

    public function test_a_deleted_journey_does_not_block_a_new_one(): void
    {
        $offer = $this->acceptedOffer();
        [, $one] = $this->store(['employee_id' => self::PERSON, 'offer_id' => $offer]);
        DB::table('talent_onboarding_journeys')->where('id', $one['data']['id'])->update(['deleted_at' => self::NOW]);

        [$status, $body] = $this->store(['employee_id' => self::PERSON, 'offer_id' => $offer]);

        $this->assertSame(201, $status, 'only a journey that still exists blocks: ' . json_encode($body));
    }

    public function test_a_journey_for_an_employee_and_an_offer_that_have_none_is_created_and_linked(): void
    {
        $offer = $this->acceptedOffer();

        [$status, $body] = $this->store(['employee_id' => self::FREE, 'offer_id' => $offer]);

        $this->assertSame(201, $status, json_encode($body));
        $row = DB::table('talent_onboarding_journeys')->where('id', $body['data']['id'])->first();
        $this->assertSame(self::FREE, (int) $row->employee_id);
        $this->assertSame($offer, (int) $row->offer_id);
    }

    public function test_another_offers_or_another_persons_journey_does_not_block(): void
    {
        $this->store(['employee_id' => self::PERSON]);

        [$status, $body] = $this->store(['employee_id' => self::FREE]);

        $this->assertSame(201, $status, 'a journey belonging to somebody else is not a duplicate: ' . json_encode($body));
    }

    public function test_a_journey_of_another_organisation_neither_blocks_nor_is_named(): void
    {
        // data that should not exist (an id carried across organisations), kept so that "inside the caller's own organisation" means something
        $offer = $this->acceptedOffer();
        DB::table('talent_onboarding_journeys')->insert([
            'sub_institute_id' => self::OTHER_ORG, 'journey_code' => 'OHB-2026-0900', 'offer_id' => $offer, 'employee_id' => self::FREE, 'candidate_name' => 'Elsewhere',
            'stage' => 'preboarding', 'status' => 'not-started', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        [$status, $body] = $this->store(['employee_id' => self::FREE, 'offer_id' => $offer]);

        $this->assertSame(201, $status, 'only the journeys of this organisation count: ' . json_encode($body));
        $this->assertStringNotContainsString('OHB-2026-0900', json_encode($body));
    }

    // ── store and update: the person must be a live person of the caller's organisation ─────────────────────────────────────────────────────────────────

    /** @return array<string, array{0:int}> */
    public static function notYourPeople(): array
    {
        return [
            'a person of another organisation' => [self::OTHER_ORG_PERSON],
            'a deleted person' => [self::DELETED_PERSON],
            'nobody at all' => [99999],
        ];
    }

    #[DataProvider('notYourPeople')]
    public function test_store_refuses_a_person_who_is_not_a_live_member_of_the_callers_organisation(int $person): void
    {
        [$status, $body] = $this->store(['employee_id' => $person]);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertSame(self::NOT_YOUR_ORG, $body['message']);
        $this->assertSame(0, $this->journeyCount());
    }

    #[DataProvider('notYourPeople')]
    public function test_update_refuses_a_person_who_is_not_a_live_member_of_the_callers_organisation(int $person): void
    {
        $journey = $this->plainJourney();

        [$status, $body] = $this->update($journey, ['employee_id' => $person]);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertSame(self::NOT_YOUR_ORG, $body['message']);
        $this->assertNull(DB::table('talent_onboarding_journeys')->where('id', $journey)->value('employee_id'), 'the journey was not linked');
    }

    // ── update: duplicates ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_update_refuses_an_employee_who_already_has_another_journey_and_names_it(): void
    {
        [, $taken] = $this->store(['employee_id' => self::PERSON]);
        $journey = $this->plainJourney();

        [$status, $body] = $this->update($journey, ['employee_id' => self::PERSON]);

        $this->assertSame(422, $status, json_encode($body));
        $this->assertSame($taken['data']['id'], $body['journey_id'], 'the other journey, by id');
        $this->assertStringContainsString($taken['data']['journey_code'], $body['message'], 'and by code');
        $this->assertNull(DB::table('talent_onboarding_journeys')->where('id', $journey)->value('employee_id'));
    }

    public function test_update_may_keep_its_own_employee_link_a_free_one_and_unlink(): void
    {
        [, $own] = $this->store(['employee_id' => self::PERSON]);
        $id = (int) $own['data']['id'];

        [$kept] = $this->update($id, ['employee_id' => self::PERSON, 'notes' => 'still the same person']);
        $this->assertSame(200, $kept, 'its own employee is not "another journey"');

        [$moved, $movedBody] = $this->update($id, ['employee_id' => self::FREE]);
        $this->assertSame(200, $moved, json_encode($movedBody));
        $this->assertSame(self::FREE, (int) DB::table('talent_onboarding_journeys')->where('id', $id)->value('employee_id'));

        [$unlinked] = $this->update($id, ['employee_id' => null]);
        $this->assertSame(200, $unlinked);
        $this->assertNull(DB::table('talent_onboarding_journeys')->where('id', $id)->value('employee_id'));
    }

    public function test_update_may_link_a_free_employee_to_an_unlinked_journey(): void
    {
        $journey = $this->plainJourney();

        [$status, $body] = $this->update($journey, ['employee_id' => self::FREE]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(self::FREE, (int) DB::table('talent_onboarding_journeys')->where('id', $journey)->value('employee_id'));
    }

    // ── stage and status: the module's own words ────────────────────────────────────────────────────────────────────────────────────────────────────────

    private const STAGES = ['offer_accepted', 'preboarding', 'first_day', 'orientation', 'team_integration', 'probation', 'confirmed', 'exited'];

    private const STATUSES = ['not-started', 'in-progress', 'completed', 'on-hold', 'cancelled'];

    public function test_every_word_of_the_vocabulary_is_accepted_on_update(): void
    {
        $journey = $this->plainJourney();

        foreach (self::STAGES as $stage) {
            [$status, $body] = $this->update($journey, ['stage' => $stage]);
            $this->assertSame(200, $status, $stage . ': ' . json_encode($body));
            $this->assertSame($stage, DB::table('talent_onboarding_journeys')->where('id', $journey)->value('stage'));
        }
        foreach (self::STATUSES as $word) {
            [$status, $body] = $this->update($journey, ['status' => $word]);
            $this->assertSame(200, $status, $word . ': ' . json_encode($body));
            $this->assertSame($word, DB::table('talent_onboarding_journeys')->where('id', $journey)->value('status'));
        }
    }

    public function test_a_word_outside_the_vocabulary_is_a_422_and_is_never_stored(): void
    {
        $journey = $this->plainJourney();
        $before = (array) DB::table('talent_onboarding_journeys')->where('id', $journey)->first();

        foreach ([['stage' => 'confirmation'], ['stage' => 'archived'], ['stage' => 'PREBOARDING'], ['status' => 'done'], ['status' => 'in_progress'], ['status' => 'Completed']] as $body) {
            [$status, $answer] = $this->update($journey, $body);
            $this->assertSame(422, $status, json_encode($body) . ' ' . json_encode($answer));
            $this->assertArrayHasKey(array_key_first($body), $answer['errors'], 'the answer says which field');
        }
        $this->assertSame($before, (array) DB::table('talent_onboarding_journeys')->where('id', $journey)->first(), 'not a single column changed');

        $count = $this->journeyCount();
        foreach ([['stage' => 'archived'], ['status' => 'done']] as $body) {
            [$status] = $this->store(['candidate_name' => 'Word Test'] + $body);
            $this->assertSame(422, $status, 'store refuses them too: ' . json_encode($body));
        }
        $this->assertSame($count, $this->journeyCount());
    }

    public function test_a_blank_stage_or_status_on_update_is_refused_and_never_stored(): void
    {
        $journey = $this->plainJourney();

        foreach ([['stage' => null], ['status' => null], ['stage' => ''], ['status' => '']] as $body) {
            [$status, $answer] = $this->update($journey, $body);
            $this->assertSame(422, $status, json_encode($body) . ' ' . json_encode($answer));
            $this->assertArrayHasKey(array_key_first($body), $answer['errors']);
        }

        $row = DB::table('talent_onboarding_journeys')->where('id', $journey)->first();
        $this->assertSame('preboarding', $row->stage, 'still the stage the journey was born with');
        $this->assertSame('not-started', $row->status);
    }

    public function test_a_journey_is_born_with_the_default_stage_and_status_when_none_is_sent(): void
    {
        [$status, $body] = $this->store(['candidate_name' => 'Defaults', 'stage' => null, 'status' => null]);

        $this->assertSame(201, $status, json_encode($body));
        $this->assertSame('preboarding', $body['data']['stage']);
        $this->assertSame('not-started', $body['data']['status']);
    }

    // ── T-B8: the offer picker ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function pickerOffers(): array
    {
        return (array) app(OnboardingOverviewController::class)->filters($this->asAdmin('GET'))->getData(true)['data']['offers'];
    }

    public function test_the_picker_shows_the_requisitions_work_location_not_the_candidates_city(): void
    {
        // The default application of this world lives in Ahmedabad; the requisition (job 1) is in Surat.
        DB::table('talent_job_postings')->where('id', 1)->update(['location' => 'Surat']);
        $offer = $this->acceptedOffer();

        $offers = $this->pickerOffers();

        $this->assertCount(1, $offers);
        $this->assertSame((string) $offer, $offers[0]['value']);
        $this->assertSame('Surat', $offers[0]['location'], 'the posting\'s location, under the key the dialog reads as "Work location"');
        $this->assertNotSame('Ahmedabad', $offers[0]['location'], 'never the candidate\'s own city');
    }

    public function test_a_requisition_without_a_location_gives_none_and_never_falls_back_to_the_candidates_city(): void
    {
        DB::table('talent_job_postings')->where('id', 1)->update(['location' => null]);
        $this->acceptedOffer();

        $this->assertNull($this->pickerOffers()[0]['location']);
    }

    public function test_the_picker_never_reads_another_organisations_posting_even_when_the_offer_points_at_it(): void
    {
        DB::table('talent_job_postings')->insert(['id' => 2, 'sub_institute_id' => self::OTHER_ORG, 'title' => 'Other org job', 'location' => 'Delhi', 'department_id' => 55]);
        $offer = $this->onbOffer(['reportmanager' => null, 'status' => 'sent', 'job_id' => 2]);
        $this->onbAcceptance($offer);

        $offers = $this->pickerOffers();

        $this->assertCount(1, $offers);
        $this->assertNull($offers[0]['location'], 'another organisation\'s location must not reach this organisation\'s screen');
        $this->assertNull($offers[0]['department_id'], 'nor its department');
    }

    public function test_the_picker_never_shows_another_organisations_candidate_even_when_the_offer_points_at_their_application(): void
    {
        // Found by the BE-2 builder, fixed by the lead: the picker joined the application by its id alone.
        $foreign = (int) DB::table('talent_job_applications')->insertGetId([
            'sub_institute_id' => self::OTHER_ORG, 'first_name' => 'Foreign', 'last_name' => 'Candidate', 'email' => 'foreign.candidate@elsewhere.test', 'mobile' => '9000000099', 'current_location' => 'Pune',
        ]);
        $offer = $this->onbOffer(['reportmanager' => null, 'status' => 'sent'], self::ORG, $foreign);
        $this->onbAcceptance($offer);

        $offers = $this->pickerOffers();

        $this->assertCount(1, $offers);
        $this->assertSame('Candidate #' . $foreign, $offers[0]['candidate_name'], 'not the other organisation\'s candidate\'s name');
        $this->assertNull($offers[0]['candidate_email'], 'nor their address');
        $this->assertNull($offers[0]['candidate_phone'], 'nor their phone');
    }

    public function test_the_picker_keeps_the_other_facts_the_dialog_reads(): void
    {
        DB::table('talent_job_postings')->where('id', 1)->update(['location' => 'Surat', 'department_id' => 12]);
        $offer = $this->acceptedOffer();

        $row = $this->pickerOffers()[0];

        $this->assertSame((string) $offer, $row['value']);
        $this->assertSame('Senior Accountant', $row['position']);
        $this->assertSame('Meera Joshi', $row['candidate_name']);
        $this->assertSame('meera.joshi@example.test', $row['candidate_email']);
        $this->assertSame('12', $row['department_id']);
        $this->assertSame('2027-01-05', substr((string) $row['start_date'], 0, 10));
    }
}
