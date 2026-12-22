<?php

namespace Tests\Feature\Talent;

use App\Models\Onboarding\OnboardingJourney;
use App\Services\Events\EventRecorder;
use App\Services\Events\OnboardingLauncher;
use App\Services\Events\ReplayMode;
use App\Services\Talent\OnboardingJourneyFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOnboardingWorld;
use Tests\TestCase;

/**
 * CHARACTERISATION, NOT SPECIFICATION (Stage B, step S2, track S2-GM, 15 Dec 2026).
 *
 * Nothing here says the old onboarding launcher is RIGHT; each test says what `OnboardingLauncher::dispatch()` and `OnboardingJourneyFactory::fromOffer()` do on the day they were
 * written down, so that moving "find the offer and start the journey" into the factory can be shown to change nothing a person or a database can see. Where the old code does
 * something odd, the test pins it and its name or comment says "observed, not endorsed": a later change to it is then a decision, not an accident.
 *
 * The journey is the offer of ORG (3) answered "accepted" by employee 700, a hire event carrying department 12, and an application for Meera Joshi (see BuildsOnboardingWorld).
 */
class OnboardingLauncherCharacterisationTest extends TestCase
{
    use BuildsOnboardingWorld;

    private const NO_OFFER = 'no offer_id on the hire (direct entry, not an offer acceptance)';

    /** The seven default steps: key, title, start, end, status, completed_at, for a journey joining 2027-01-05 and created 2026-12-14. */
    private const STAGES = [
        ['offer_accepted', 'Offer Accepted', '2026-12-14', null, 'completed', self::NOW],
        ['preboarding', 'Preboarding', '2026-12-14', '2027-01-05', 'pending', null],
        ['first_day', 'First Day', '2027-01-05', '2027-01-05', 'pending', null],
        ['orientation', 'Orientation & Training', null, null, 'pending', null],
        ['team_integration', 'Team Integration', null, null, 'pending', null],
        ['probation', 'Probation Period', null, null, 'pending', null],
        ['confirmation', 'Confirmation', null, null, 'pending', null],
    ];

    /** The fifteen template tasks, in order: category, who is accountable, due date for a journey joining 2027-01-05, title. */
    private const TASKS = [
        ['payroll', 'Finance', '2026-12-31', 'Collect bank account, IFSC and cancelled cheque'],
        ['payroll', 'Finance', '2026-12-31', 'Capture PAN and Aadhaar for TDS and UAN linking'],
        ['payroll', 'Finance', '2027-01-02', 'Register or link UAN, and ESIC number if applicable'],
        ['payroll', 'Finance', '2027-01-02', 'Assign salary structure and confirm tax regime'],
        ['it', 'IT', '2027-01-02', 'Issue laptop and peripherals'],
        ['it', 'IT', '2027-01-03', 'Create email account and directory identity'],
        ['it', 'IT', '2027-01-04', 'Grant system and application access for the role'],
        ['it', 'IT', '2027-01-05', 'Issue access card and desk phone or SIM'],
        ['compliance', 'HR', '2027-01-06', 'Acknowledge employee handbook and code of conduct'],
        ['compliance', 'HR', '2027-01-06', 'Acknowledge IT and data protection policy'],
        ['compliance', 'HR', '2027-01-08', 'Verify education certificates and previous relieving letter'],
        ['benefits', 'HR', '2027-01-12', 'Enrol in group health cover and record nominee'],
        ['benefits', 'HR', '2027-01-12', 'Record statutory nomination for PF and gratuity'],
        ['learning', 'Manager', '2027-01-07', 'Confirm role-mandatory courses are assigned'],
        ['learning', 'Manager', '2027-01-19', 'Review induction learning progress'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOnboardingWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownOnboardingWorld();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * An accepted offer of ORG and the hire event it produced.
     *
     * @param  array<string, mixed>  $payloadOver
     * @param  array<string, mixed>  $offerOver
     * @param  array<string, mixed>  $applicationOver
     * @return array{offer: int, application: int, event: object}
     */
    private function aHire(array $payloadOver = [], array $offerOver = [], array $applicationOver = [], bool $accepted = true): array
    {
        $application = $this->onbApplication($applicationOver);
        $offer = $this->onbOffer($offerOver, self::ORG, $application);

        if ($accepted) {
            $this->onbAcceptance($offer);
        }

        return ['offer' => $offer, 'application' => $application, 'event' => $this->onbHire($this->onbHirePayload($offer, $payloadOver))];
    }

    /**
     * Everything one launch can write, counted over all organisations. @param list<string> $except counters to leave out (a test that dropped a table cannot count it)
     *
     * @return array<string, int>
     */
    private function counts(array $except = []): array
    {
        return array_diff_key([
            'journeys' => $this->onbCount('talent_onboarding_journeys'),
            'stages' => in_array('stages', $except, true) ? 0 : $this->onbCount('talent_onboarding_journey_stages'),
            'tasks' => $this->onbCount('talent_onboarding_tasks'),
            'documents' => $this->onbCount('talent_onboarding_documents'),
            'activity' => $this->onbCount('talent_onboarding_activity_log'),
            'started' => count($this->onbEvents('onboarding.journey_started')),
            'deliveries' => $this->onbCount('g2g_event_delivery'),
        ], array_flip($except));
    }

    /** @return array<string, int> */
    private function nothingWritten(int $deliveries = 0): array
    {
        return ['journeys' => 0, 'stages' => 0, 'tasks' => 0, 'documents' => 0, 'activity' => 0, 'started' => 0, 'deliveries' => $deliveries];
    }

    /**
     * The journey of the hire made by aHire(), every column. @param array{offer: int, application: int, event: object} $hire @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private function expectedJourney(array $hire, array $over = []): array
    {
        return $over + [
            'sub_institute_id' => self::ORG, 'journey_code' => 'OHB-2026-0001', 'employee_id' => 700, 'offer_id' => $hire['offer'], 'application_id' => $hire['application'],
            'candidate_name' => 'Meera Joshi', 'candidate_email' => 'meera.joshi@example.test', 'candidate_phone' => '9876543210', 'department_id' => 12,
            'location' => 'Ahmedabad', 'position' => 'Senior Accountant', 'joining_date' => '2027-01-05', 'stage' => 'preboarding', 'status' => 'not-started',
            'buddy_id' => null, 'manager_id' => 41, 'completed_at' => null, 'probation_start' => null, 'probation_end' => null, 'extension_end' => null,
            'confirmation_status' => 'pending', 'confirmed_on' => null, 'confirmed_by' => null, 'confirmation_notes' => null, 'notes' => null,
            'created_by' => null, 'updated_by' => null, 'deleted_by' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW, 'deleted_at' => null,
        ];
    }

    /** @param array<string, mixed> $expected @param array<string, mixed> $actual */
    private function assertRow(array $expected, array $actual, string $what = ''): void
    {
        unset($actual['id']);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual, $what);
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(string $table, int $journeyId, string $order = 'sort_order'): array
    {
        return DB::table($table)->where('journey_id', $journeyId)->orderBy($order)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    /** @return array<string, mixed> the one journey of ORG, once the launcher has run */
    private function theJourney(): array
    {
        $rows = $this->onbJourneyRows();
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    private function recorderThatThrows(\Throwable $failure): EventRecorder
    {
        return new class($failure) extends EventRecorder {
            public function __construct(private \Throwable $failure)
            {
            }

            public function record(string $type, int $subInstituteId, string $entityType, ?int $entityId, ?int $actorId, array $payload, ?array $metadata = null, ?string $idempotencyKey = null, ?string $correlationId = null, ?string $causationId = null, ?int $actingForId = null, ?string $occurredAt = null): int
            {
                throw $this->failure;
            }
        };
    }

    // ── what the launcher listens to ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_launcher_names_itself_onboarding_launcher_and_handles_only_the_employee_hired_event(): void
    {
        $launcher = app(OnboardingLauncher::class);

        $this->assertSame('onboarding_launcher', OnboardingLauncher::CONSUMER);
        $this->assertSame(['employee.hired'], OnboardingLauncher::HANDLES);
        $this->assertSame(['employee.hired'], $launcher->handledTypes());
        $this->assertTrue($launcher->handles('employee.hired'));
        foreach (['employee.role_assigned', 'employee.hired ', 'Employee.Hired', 'onboarding.journey_started', ''] as $other) {
            $this->assertFalse($launcher->handles($other), "[$other]");
        }
    }

    public function test_an_event_of_another_type_does_nothing_no_journey_and_no_delivery_row(): void
    {
        $offer = $this->onbOffer();
        $this->onbAcceptance($offer);

        foreach (['employee.role_assigned', 'employee.hired ', 'Employee.Hired', 'onboarding.journey_started'] as $type) {
            $event = $this->onbHire($this->onbHirePayload($offer), self::ORG, $type);

            $this->onbDispatch($event, seedLedger: false);

            $this->assertNull($this->onbLedger((int) $event->id), "[$type] a delivery row was written");
        }

        // The only `onboarding.journey_started` event is the hire event we filed ourselves under that type; the launcher wrote none.
        $this->assertSame(['journeys' => 0, 'stages' => 0, 'tasks' => 0, 'documents' => 0, 'activity' => 0, 'started' => 1, 'deliveries' => 0], $this->counts());
    }

    // ── the ledger: what was already done ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_delivery_already_done_for_this_event_is_left_alone_and_no_journey_is_made(): void
    {
        $hire = $this->aHire();
        $this->onbSeedLedger((int) $hire['event']->id, 'done', 1, null, '2026-12-13 09:00:00');
        $before = $this->onbLedger((int) $hire['event']->id);

        $this->onbDispatch($hire['event']);
        $this->onbDispatch($hire['event']);

        $this->assertSame($before, $this->onbLedger((int) $hire['event']->id));
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => '2026-12-13 09:00:00'], $before);
        $this->assertSame($this->nothingWritten(deliveries: 1), $this->counts());
    }

    public function test_a_done_delivery_of_another_consumer_or_of_another_event_does_not_stop_this_event(): void
    {
        $hire = $this->aHire();
        $other = $this->onbHire($this->onbHirePayload($hire['offer']));
        $this->onbSeedLedger((int) $hire['event']->id, 'done', 1, null, '2026-12-13 09:00:00', 'offer_letter_filer');
        $this->onbSeedLedger((int) $other->id, 'done', 1, null, '2026-12-13 09:00:00');

        $this->onbDispatch($hire['event']);

        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $hire['event']->id));
        $this->assertCount(1, $this->onbJourneyRows());
        // The two rows that were not this consumer's for this event are exactly as they were.
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => '2026-12-13 09:00:00'], $this->onbLedger((int) $hire['event']->id, 'offer_letter_filer'));
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => '2026-12-13 09:00:00'], $this->onbLedger((int) $other->id));
    }

    // ── a hire that cannot start a journey is a result, not a failure ───────────────────────────────────────────────────────────────

    public function test_a_hire_with_no_usable_offer_id_is_skipped_with_the_exact_reason_and_makes_no_journey(): void
    {
        $offer = $this->onbOffer();
        $this->onbAcceptance($offer);

        $payloads = [
            'no offer_id at all' => [],
            'offer_id 0' => ['offer_id' => 0],
            'offer_id as text 0' => ['offer_id' => '0'],
            'offer_id empty text' => ['offer_id' => ''],
            'offer_id null' => ['offer_id' => null],
            'offer_id negative' => ['offer_id' => -4],
            'offer_id not a number' => ['offer_id' => 'abc'],
            'a payload that is no JSON at all' => 'not json',
            'an empty payload' => '',
            'JSON null' => 'null',
            'JSON that is a text' => '"' . $offer . '"',
            'JSON list' => '[' . $offer . ']',
        ];

        foreach ($payloads as $label => $payload) {
            $event = $this->onbHire($payload);

            $this->onbDispatch($event);

            $this->assertSame(['status' => 'skipped', 'attempts' => 1, 'last_error' => self::NO_OFFER, 'completed_at' => null], $this->onbLedger((int) $event->id), $label);
        }

        $this->assertSame($this->nothingWritten(deliveries: count($payloads)), $this->counts());
    }

    public function test_an_offer_id_that_does_not_exist_is_skipped_with_the_exact_reason_and_nothing_is_created(): void
    {
        $this->onbOffer();

        foreach ([999999, '424242'] as $number) {
            $event = $this->onbHire(['offer_id' => $number]);

            $this->onbDispatch($event);

            $this->assertSame(
                ['status' => 'skipped', 'attempts' => 1, 'last_error' => 'offer ' . (int) $number . ' not found in this tenant', 'completed_at' => null],
                $this->onbLedger((int) $event->id),
                (string) $number,
            );
        }

        $this->assertSame($this->nothingWritten(deliveries: 2), $this->counts());
    }

    public function test_an_offer_of_another_organisation_is_skipped_and_nothing_is_created_in_either_organisation(): void
    {
        $theirs = $this->onbOffer([], self::OTHER_ORG);
        $this->onbAcceptance($theirs, [], self::OTHER_ORG);
        $ours = $this->onbOffer();
        $this->onbAcceptance($ours);

        $hireOfOurs = $this->onbHire($this->onbHirePayload($theirs), self::ORG);
        $hireOfTheirs = $this->onbHire($this->onbHirePayload($ours), self::OTHER_ORG);

        $this->onbDispatch($hireOfOurs);
        $this->onbDispatch($hireOfTheirs);

        $this->assertSame(['status' => 'skipped', 'attempts' => 1, 'last_error' => "offer $theirs not found in this tenant", 'completed_at' => null], $this->onbLedger((int) $hireOfOurs->id));
        $this->assertSame(['status' => 'skipped', 'attempts' => 1, 'last_error' => "offer $ours not found in this tenant", 'completed_at' => null], $this->onbLedger((int) $hireOfTheirs->id));
        $this->assertSame($this->nothingWritten(deliveries: 2), $this->counts());
    }

    // ── a real offer: what is written ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_real_offer_starts_one_journey_with_every_column_the_factory_fills_and_the_delivery_is_done(): void
    {
        $hire = $this->aHire();

        $this->onbDispatch($hire['event']);

        $this->assertRow($this->expectedJourney($hire), $this->theJourney());
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $hire['event']->id));
        $this->assertSame(['journeys' => 1, 'stages' => 7, 'tasks' => 15, 'documents' => 0, 'activity' => 1, 'started' => 1, 'deliveries' => 1], $this->counts());
        $this->assertSame(0, $this->onbCount('talent_onboarding_journeys', self::OTHER_ORG));
    }

    public function test_the_journey_gets_seven_stages_in_order_with_the_dates_the_journey_knows(): void
    {
        $hire = $this->aHire();
        $this->onbDispatch($hire['event']);
        $journeyId = $this->theJourney()['id'];

        $rows = $this->rowsOf('talent_onboarding_journey_stages', $journeyId);

        $this->assertCount(7, $rows);
        foreach (self::STAGES as $index => [$key, $title, $start, $end, $status, $completedAt]) {
            $this->assertRow([
                'journey_id' => $journeyId, 'sub_institute_id' => self::ORG, 'stage_key' => $key, 'title' => $title, 'start_date' => $start, 'end_date' => $end, 'status' => $status,
                'sort_order' => $index, 'completed_at' => $completedAt, 'created_by' => null, 'updated_by' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
            ], $rows[$index], $key);
        }
    }

    public function test_the_journey_gets_fifteen_template_tasks_with_due_dates_counted_from_the_joining_date(): void
    {
        // The factory reads no template from the database: the checklist is the constant ONBOARDING_TASK_TEMPLATE in ResolvesOnboardingContext, pinned here row by row.
        $hire = $this->aHire();
        $this->onbDispatch($hire['event']);
        $journeyId = $this->theJourney()['id'];

        $rows = $this->rowsOf('talent_onboarding_tasks', $journeyId);

        $this->assertCount(15, $rows);
        foreach (self::TASKS as $index => [$category, $owner, $due, $title]) {
            $this->assertRow([
                'journey_id' => $journeyId, 'sub_institute_id' => self::ORG, 'title' => $title, 'description' => null, 'category' => $category, 'owner_id' => null, 'owner_label' => $owner,
                'due_date' => $due, 'status' => 'pending', 'completed_at' => null, 'sort_order' => $index, 'created_by' => null, 'updated_by' => null, 'deleted_by' => null,
                'created_at' => self::NOW, 'updated_at' => self::NOW, 'deleted_at' => null,
            ], $rows[$index], $title);
        }
    }

    public function test_a_journey_with_no_joining_date_gets_no_due_dates_and_only_the_two_stage_dates_that_do_not_need_one(): void
    {
        $hire = $this->aHire([], ['start_date' => null]);
        $this->onbDispatch($hire['event']);
        $journey = $this->theJourney();

        $this->assertRow($this->expectedJourney($hire, ['joining_date' => null]), $journey);
        $this->assertSame(array_fill(0, 15, null), array_column($this->rowsOf('talent_onboarding_tasks', $journey['id']), 'due_date'));
        $this->assertSame(
            [['2026-12-14', null], ['2026-12-14', null], [null, null], [null, null], [null, null], [null, null], [null, null]],
            array_map(fn ($row) => [$row['start_date'], $row['end_date']], $this->rowsOf('talent_onboarding_journey_stages', $journey['id'])),
        );
        $this->assertSame(['joining_date' => null], array_intersect_key(json_decode($this->onbEvents('onboarding.journey_started')[0]->payload, true), ['joining_date' => 0]));
    }

    public function test_starting_a_journey_writes_one_activity_line_and_records_one_journey_started_event_by_the_system(): void
    {
        $hire = $this->aHire();
        $this->onbDispatch($hire['event']);
        $journeyId = $this->theJourney()['id'];

        $activity = DB::table('talent_onboarding_activity_log')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertCount(1, $activity);
        $this->assertRow([
            'sub_institute_id' => self::ORG, 'user_id' => null, 'actor_name' => null, 'action' => 'created_journey', 'description' => 'started onboarding journey OHB-2026-0001',
            'subject_type' => 'journey', 'subject_id' => $journeyId, 'subject_name' => 'Meera Joshi', 'changes' => null, 'journey_id' => $journeyId, 'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $activity[0]);

        $started = $this->onbEvents('onboarding.journey_started');
        $this->assertCount(1, $started);
        $this->assertSame(
            ['sub_institute_id' => self::ORG, 'entity_type' => 'onboarding_journey', 'entity_id' => $journeyId, 'actor_id' => null, 'acting_for_id' => null, 'metadata' => null, 'idempotency_key' => null],
            ['sub_institute_id' => $started[0]->sub_institute_id, 'entity_type' => $started[0]->entity_type, 'entity_id' => $started[0]->entity_id, 'actor_id' => $started[0]->actor_id,
                'acting_for_id' => $started[0]->acting_for_id, 'metadata' => $started[0]->metadata, 'idempotency_key' => $started[0]->idempotency_key],
        );
        $this->assertSame(
            ['journey_code' => 'OHB-2026-0001', 'employee_id' => 700, 'offer_id' => $hire['offer'], 'department_id' => 12, 'position' => 'Senior Accountant', 'joining_date' => '2027-01-05'],
            json_decode($started[0]->payload, true),
        );
    }

    // ── who the journey is for ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_employee_is_linked_only_from_an_accepted_undeleted_answer_of_this_organisation_with_an_employee_in_it(): void
    {
        $variants = [
            'accepted by employee 700' => [fn (int $o) => $this->onbAcceptance($o), 700],
            'accepted, no employee recorded' => [fn (int $o) => $this->onbAcceptance($o, ['accepted_employee_id' => null]), null],
            'accepted, employee 0' => [fn (int $o) => $this->onbAcceptance($o, ['accepted_employee_id' => 0]), null],
            'still pending, employee already named' => [fn (int $o) => $this->onbAcceptance($o, ['decision' => 'pending', 'accepted_employee_id' => 701]), null],
            'declined, employee named' => [fn (int $o) => $this->onbAcceptance($o, ['decision' => 'declined', 'accepted_employee_id' => 702]), null],
            'accepted, but the answer was deleted' => [fn (int $o) => $this->onbAcceptance($o, ['accepted_employee_id' => 703, 'deleted_at' => self::NOW]), null],
            'accepted in ANOTHER organisation, for the same offer number' => [fn (int $o) => $this->onbAcceptance($o, ['accepted_employee_id' => 704], self::OTHER_ORG), null],
            'no answer at all' => [fn (int $o) => null, null],
            'a declined answer and an accepted one: the accepted one counts' => [function (int $o) {
                $this->onbAcceptance($o, ['decision' => 'declined', 'accepted_employee_id' => 801]);
                $this->onbAcceptance($o, ['accepted_employee_id' => 802]);
            }, 802],
        ];

        foreach ($variants as $label => [$answer, $employee]) {
            $offer = $this->onbOffer();
            $answer($offer);
            $event = $this->onbHire($this->onbHirePayload($offer));

            $this->onbDispatch($event);

            $this->assertSame($employee, DB::table('talent_onboarding_journeys')->where('offer_id', $offer)->value('employee_id'), $label);
        }
    }

    public function test_the_employee_the_hire_event_is_about_is_not_used_to_link_the_journey_observed_not_endorsed(): void
    {
        // The event's own entity (entity_id) IS the new employee, but the launcher never reads it: with no accepted answer row the journey stays unlinked.
        $hire = $this->aHire([], [], [], accepted: false);
        $event = $this->onbHire($this->onbHirePayload($hire['offer']), self::ORG, 'employee.hired', 777);

        $this->onbDispatch($event);

        $this->assertNull($this->theJourney()['employee_id']);
    }

    public function test_the_department_comes_from_the_event_payload_and_only_a_non_empty_value_is_kept(): void
    {
        $variants = [
            'number 12' => [12, 12],
            'text 12' => ['12', 12],
            'zero' => [0, null],
            'text zero' => ['0', null],
            'null' => [null, null],
            'empty text' => ['', null],
        ];

        foreach ($variants as $label => [$sent, $kept]) {
            $offer = $this->onbOffer();
            $event = $this->onbHire($this->onbHirePayload($offer, ['department_id' => $sent]));

            $this->onbDispatch($event);

            $journey = DB::table('talent_onboarding_journeys')->where('offer_id', $offer)->first();
            $this->assertSame($kept, $journey->department_id, $label);
            $started = collect($this->onbEvents('onboarding.journey_started'))->first(fn ($e) => (int) $e->entity_id === (int) $journey->id);
            $this->assertSame($kept, json_decode($started->payload, true)['department_id'], $label . ' (in the journey_started event)');
        }

        // A payload with no department key at all is the same as null.
        $offer = $this->onbOffer();
        $payload = $this->onbHirePayload($offer);
        unset($payload['department_id']);
        $this->onbDispatch($this->onbHire($payload));
        $this->assertNull(DB::table('talent_onboarding_journeys')->where('offer_id', $offer)->value('department_id'));
    }

    public function test_the_manager_is_the_offers_report_manager_and_an_empty_one_is_kept_as_none(): void
    {
        foreach ([[41, 41], [0, null], [null, null]] as [$stored, $kept]) {
            $offer = $this->onbOffer(['reportmanager' => $stored]);
            $this->onbDispatch($this->onbHire($this->onbHirePayload($offer)));

            $this->assertSame($kept, DB::table('talent_onboarding_journeys')->where('offer_id', $offer)->value('manager_id'), 'reportmanager ' . var_export($stored, true));
        }
    }

    public function test_the_payload_may_arrive_as_an_array_as_well_as_the_stored_json_text(): void
    {
        $hire = $this->aHire();
        $hire['event']->payload = json_decode($hire['event']->payload, true);

        $this->onbDispatch($hire['event']);

        $this->assertRow($this->expectedJourney($hire), $this->theJourney());
    }

    public function test_the_organisation_is_the_events_own_and_never_one_the_payload_names(): void
    {
        $hire = $this->aHire(['sub_institute_id' => self::OTHER_ORG]);

        $this->onbDispatch($hire['event']);

        $this->assertRow($this->expectedJourney($hire), $this->theJourney());
        $this->assertSame(0, $this->onbCount('talent_onboarding_journeys', self::OTHER_ORG));
    }

    // ── twice ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_second_event_for_the_same_offer_creates_nothing_and_the_delivery_says_the_journey_already_existed(): void
    {
        $hire = $this->aHire();
        $this->onbDispatch($hire['event']);
        $journeyBefore = $this->theJourney();
        $second = $this->onbHire($this->onbHirePayload($hire['offer'], ['department_id' => 99]));

        $this->onbDispatch($second);

        $this->assertSame($journeyBefore, $this->theJourney(), 'the existing journey is not touched, not even to take the new event\'s department');
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => 'journey already existed (already_exists)', 'completed_at' => self::NOW], $this->onbLedger((int) $second->id));
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $hire['event']->id));
        $this->assertSame(['journeys' => 1, 'stages' => 7, 'tasks' => 15, 'documents' => 0, 'activity' => 1, 'started' => 1, 'deliveries' => 2], $this->counts());
    }

    public function test_a_journey_of_another_organisation_with_the_same_offer_number_does_not_count_as_existing_and_codes_count_per_organisation(): void
    {
        $hire = $this->aHire();
        DB::table('talent_onboarding_journeys')->insert([
            'sub_institute_id' => self::OTHER_ORG, 'journey_code' => 'OHB-2026-0001', 'offer_id' => $hire['offer'], 'candidate_name' => 'Somebody Else', 'stage' => 'preboarding',
            'status' => 'not-started', 'confirmation_status' => 'pending', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        $this->onbDispatch($hire['event']);

        $this->assertRow($this->expectedJourney($hire), $this->theJourney());
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $hire['event']->id));
        $this->assertSame(['Somebody Else'], array_column($this->onbJourneyRows(self::OTHER_ORG), 'candidate_name'));
    }

    // ── when the factory fails ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_when_the_factory_fails_midway_the_delivery_is_failed_the_message_is_cut_to_500_and_only_the_delivery_row_stays(): void
    {
        // The stage table is gone, so the journey row is written first and the stages cannot be: the failure comes in the middle of the factory's transaction.
        Schema::drop('talent_onboarding_journey_stages');
        $hire = $this->aHire();

        $this->onbDispatch($hire['event']);

        $ledger = $this->onbLedger((int) $hire['event']->id);
        $this->assertSame('failed', $ledger['status']);
        $this->assertSame(1, $ledger['attempts']);
        $this->assertNull($ledger['completed_at']);
        $this->assertStringStartsWith('SQLSTATE[HY000]: General error: 1 no such table: talent_onboarding_journey_stages', $ledger['last_error']);
        $this->assertSame(500, mb_strlen($ledger['last_error']));
        // What stays: the delivery row. The journey row that was already written is rolled back with everything else, and no event was recorded. (The stage table is gone, so it is not counted.)
        $counts = $this->counts(except: ['stages']);
        $this->assertSame(['journeys' => 0, 'tasks' => 0, 'documents' => 0, 'activity' => 0, 'started' => 0, 'deliveries' => 1], $counts);
    }

    public function test_a_failure_after_everything_else_was_written_rolls_the_whole_journey_back_and_a_long_message_is_cut_by_characters_not_bytes(): void
    {
        // Recording the journey_started event is the LAST thing the factory does inside its transaction: the journey, its 7 stages, its 15 tasks and its activity line exist by then.
        $message = 'Ünïcode ' . str_repeat('é', 700);
        $hire = $this->aHire();
        $this->app->instance(EventRecorder::class, $this->recorderThatThrows(new \RuntimeException($message)));

        $this->onbDispatch($hire['event']);

        $this->assertSame(
            ['status' => 'failed', 'attempts' => 1, 'last_error' => 'Ünïcode ' . str_repeat('é', 492), 'completed_at' => null],
            $this->onbLedger((int) $hire['event']->id),
        );
        $this->assertSame($this->nothingWritten(deliveries: 1), $this->counts());
    }

    public function test_a_failure_that_is_an_error_and_not_an_exception_is_ledgered_too_with_its_whole_short_message(): void
    {
        $hire = $this->aHire();
        $this->app->instance(EventRecorder::class, $this->recorderThatThrows(new \TypeError('the recorder broke')));

        $this->onbDispatch($hire['event']);

        $this->assertSame(['status' => 'failed', 'attempts' => 1, 'last_error' => 'the recorder broke', 'completed_at' => null], $this->onbLedger((int) $hire['event']->id));
        $this->assertSame($this->nothingWritten(deliveries: 1), $this->counts());
    }

    public function test_a_lookup_of_the_offer_that_itself_fails_is_not_ledgered_it_leaves_dispatch_and_the_row_stays_as_it_was_observed_not_endorsed(): void
    {
        // The offer is read OUTSIDE the launcher's try block (only the call into the factory is inside it), so a database error in the LOOKUP is not written to the ledger as
        // `failed`: it leaves `dispatch` as an exception and the delivery row stays pending with no attempt counted. This is pinned because the lookup moved into the factory
        // (findOfferForHire) and must still be made outside the try, exactly as before.
        $hire = $this->aHire();
        Schema::drop('talent_job_applications');   // the lookup joins the application, so it cannot be answered

        $escaped = null;
        try {
            $this->onbDispatch($hire['event']);
        } catch (\Throwable $e) {
            $escaped = $e;
        }

        $this->assertInstanceOf(\Illuminate\Database\QueryException::class, $escaped, 'the failure left dispatch');
        $this->assertStringContainsString('no such table: talent_job_applications', $escaped->getMessage());
        $this->assertSame(['status' => 'pending', 'attempts' => 0, 'last_error' => null, 'completed_at' => null], $this->onbLedger((int) $hire['event']->id), 'and nothing was written to the ledger');
        $this->assertSame(0, $this->onbCount('talent_onboarding_journeys'));
    }

    public function test_an_event_that_failed_or_was_skipped_before_is_tried_again_when_dispatched_again_and_attempts_counts_up(): void
    {
        // Failed first, then fine.
        $hire = $this->aHire();
        $this->app->instance(EventRecorder::class, $this->recorderThatThrows(new \RuntimeException('first try')));
        $this->onbDispatch($hire['event']);
        $this->assertSame('failed', $this->onbLedger((int) $hire['event']->id)['status']);

        $this->app->instance(EventRecorder::class, new EventRecorder());
        $this->onbDispatch($hire['event']);

        $this->assertSame(['status' => 'done', 'attempts' => 2, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $hire['event']->id));
        $this->assertRow($this->expectedJourney($hire), $this->theJourney());

        // Skipped first (the offer did not exist yet), then the offer appears.
        $event = $this->onbHire($this->onbHirePayload(5000));
        $this->onbDispatch($event);
        $this->assertSame(['status' => 'skipped', 'attempts' => 1, 'last_error' => 'offer 5000 not found in this tenant', 'completed_at' => null], $this->onbLedger((int) $event->id));

        $this->onbOffer(['id' => 5000]);
        $this->onbDispatch($event);

        $this->assertSame(['status' => 'done', 'attempts' => 2, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $event->id));
        $this->assertSame(2, $this->onbCount('talent_onboarding_journeys', self::ORG));
    }

    // ── replaying ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_while_replaying_dispatch_throws_before_it_reads_anything_even_for_an_event_it_would_ignore(): void
    {
        $hire = $this->aHire();
        $this->onbSeedLedger((int) $hire['event']->id);
        $ignored = $this->onbHire($this->onbHirePayload($hire['offer']), self::ORG, 'employee.role_assigned');
        $launcher = app(OnboardingLauncher::class);

        ReplayMode::enable();
        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach ([$hire['event'], $ignored] as $event) {
            try {
                $launcher->dispatch($event);
                $this->fail('dispatch returned during a replay');
            } catch (\RuntimeException $e) {
                $this->assertStringStartsWith('Reactor [onboarding_launcher] was dispatched during replay.', $e->getMessage());
            }
        }
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        ReplayMode::disable();

        $this->assertSame([], $queries, 'a query ran during replay');
        $this->assertSame(['status' => 'pending', 'attempts' => 0, 'last_error' => null, 'completed_at' => null], $this->onbLedger((int) $hire['event']->id));
        $this->assertSame($this->nothingWritten(deliveries: 1), $this->counts());
    }

    // ── the candidate's name ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_candidate_with_no_first_or_last_name_gets_the_fallback_name_from_the_application_number(): void
    {
        $variants = [
            'both null' => [['first_name' => null, 'last_name' => null], null],
            'both empty' => [['first_name' => '', 'last_name' => ''], null],
            'both blanks' => [['first_name' => '  ', 'last_name' => ' '], null],
            'first name only' => [['first_name' => 'Anita', 'last_name' => null], 'Anita'],
            'last name only' => [['first_name' => null, 'last_name' => 'Shah'], 'Shah'],
            'both' => [['first_name' => 'Anita', 'last_name' => 'Shah'], 'Anita Shah'],
        ];

        // A spare application first, so that no application number equals an offer number: the fallback is named after the APPLICATION, and a code that named it after the
        // offer would otherwise read the same digit (found by the mutation proof: FA-11 survived while the two numbers were always equal).
        $this->onbApplication();

        foreach ($variants as $label => [$names, $expected]) {
            $application = $this->onbApplication($names);
            $offer = $this->onbOffer([], self::ORG, $application);
            $this->onbDispatch($this->onbHire($this->onbHirePayload($offer)));

            $journey = DB::table('talent_onboarding_journeys')->where('offer_id', $offer)->first();
            $this->assertSame($expected ?? 'Candidate #' . $application, $journey->candidate_name, $label);
            $this->assertSame($expected ?? 'Candidate #' . $application, DB::table('talent_onboarding_activity_log')->where('journey_id', $journey->id)->value('subject_name'), $label . ' (in the activity line)');
        }
    }

    public function test_an_application_of_another_organisation_is_never_joined_so_the_journey_carries_no_details_of_it(): void
    {
        $this->onbApplication();   // a spare application of this organisation, so the foreign application's number is not the offer's number (see the test above)
        $foreign = $this->onbApplication(['first_name' => 'Zoya', 'last_name' => 'Khan', 'email' => 'zoya.khan@example.test', 'mobile' => '1111111111', 'current_location' => 'Pune'], self::OTHER_ORG);
        $offer = $this->onbOffer([], self::ORG, $foreign);
        $this->onbAcceptance($offer);
        $event = $this->onbHire($this->onbHirePayload($offer));
        $hire = ['offer' => $offer, 'application' => $foreign, 'event' => $event];

        $this->onbDispatch($event);

        $this->assertRow($this->expectedJourney($hire, [
            // The candidate's own details are not joined (another organisation's application), but the work location is the REQUISITION's - the offer's own organisation - so it stays.
            'candidate_name' => 'Candidate #' . $foreign, 'candidate_email' => null, 'candidate_phone' => null, 'location' => 'Ahmedabad',
        ]), $this->theJourney());
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $event->id));
    }

    // ── fromOffer, called directly ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_from_offer_returns_the_journey_created_and_reason_and_a_second_call_returns_the_same_journey_without_writing(): void
    {
        $hire = $this->aHire();
        $factory = app(OnboardingJourneyFactory::class);

        $first = $factory->fromOffer($this->onbOfferObject($hire['offer']), self::ORG, null);

        $this->assertSame(['journey', 'created', 'reason'], array_keys($first));
        $this->assertTrue($first['created']);
        $this->assertNull($first['reason']);
        $this->assertInstanceOf(OnboardingJourney::class, $first['journey']);
        $this->assertSame('OHB-2026-0001', $first['journey']->journey_code);
        $this->assertRow($this->expectedJourney($hire), $this->theJourney());
        $countsAfterFirst = $this->counts();

        $second = $factory->fromOffer($this->onbOfferObject($hire['offer']), self::ORG, null);

        $this->assertSame(['journey', 'created', 'reason'], array_keys($second));
        $this->assertFalse($second['created']);
        $this->assertSame('already_exists', $second['reason']);
        $this->assertInstanceOf(OnboardingJourney::class, $second['journey']);
        $this->assertSame((int) $first['journey']->id, (int) $second['journey']->id);
        $this->assertTrue($second['journey']->exists);
        $this->assertSame($countsAfterFirst, $this->counts());
    }

    public function test_from_offer_does_not_count_a_deleted_journey_as_existing_and_the_new_one_does_not_reuse_its_code(): void
    {
        $hire = $this->aHire();
        $factory = app(OnboardingJourneyFactory::class);
        $first = $factory->fromOffer($this->onbOfferObject($hire['offer']), self::ORG, null);
        DB::table('talent_onboarding_journeys')->where('id', $first['journey']->id)->update(['deleted_at' => self::NOW]);

        $second = $factory->fromOffer($this->onbOfferObject($hire['offer']), self::ORG, null);
        $third = $factory->fromOffer($this->onbOfferObject($hire['offer']), self::ORG, null);

        $this->assertTrue($second['created']);
        $this->assertNotSame((int) $first['journey']->id, (int) $second['journey']->id);
        $this->assertSame('OHB-2026-0002', $second['journey']->journey_code);
        $this->assertFalse($third['created']);
        $this->assertSame((int) $second['journey']->id, (int) $third['journey']->id);
        $this->assertSame(2, $this->onbCount('talent_onboarding_journeys', self::ORG));
    }

    public function test_from_offer_names_a_candidate_with_no_application_after_the_offer_and_a_zero_application_as_candidate_zero_observed_not_endorsed(): void
    {
        $factory = app(OnboardingJourneyFactory::class);
        $none = ['application_id' => null, 'first_name' => null, 'last_name' => null, 'email' => null, 'mobile' => null, 'current_location' => null];

        $offerA = $this->onbOffer();
        $a = $factory->fromOffer($this->onbOfferObject($offerA, $none), self::ORG, null);
        $offerB = $this->onbOffer();
        $b = $factory->fromOffer($this->onbOfferObject($offerB, ['application_id' => 0] + $none), self::ORG, null);

        $this->assertSame('Candidate #' . $offerA, $a['journey']->candidate_name);
        $this->assertNull($a['journey']->application_id);
        // `$offer->application_id ?? $offer->id`: 0 is not null, so the fallback keeps the 0; the column itself stores none because 0 is falsy.
        $this->assertSame('Candidate #0', $b['journey']->candidate_name);
        $this->assertNull($b['journey']->application_id);
    }

    public function test_from_offer_given_an_actor_writes_that_actor_on_the_journey_its_rows_the_activity_line_and_the_event(): void
    {
        DB::table('tbluser')->insert(['id' => 55, 'first_name' => 'Ravi', 'last_name' => 'Patel', 'user_name' => 'ravi.patel']);
        $hire = $this->aHire();

        $result = app(OnboardingJourneyFactory::class)->fromOffer($this->onbOfferObject($hire['offer']), self::ORG, 55);

        $journeyId = (int) $result['journey']->id;
        $this->assertRow($this->expectedJourney($hire, ['created_by' => 55, 'updated_by' => 55]), $this->theJourney());
        $this->assertSame([55], array_values(array_unique(array_merge(...array_map(fn ($r) => [$r['created_by'], $r['updated_by']], $this->rowsOf('talent_onboarding_journey_stages', $journeyId))))));
        $this->assertSame([55], array_values(array_unique(array_merge(...array_map(fn ($r) => [$r['created_by'], $r['updated_by']], $this->rowsOf('talent_onboarding_tasks', $journeyId))))));
        $activity = DB::table('talent_onboarding_activity_log')->first();
        $this->assertSame([55, 'Ravi Patel'], [$activity->user_id, $activity->actor_name]);
        $this->assertSame(55, $this->onbEvents('onboarding.journey_started')[0]->actor_id);
    }
}
