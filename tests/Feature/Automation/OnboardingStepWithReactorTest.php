<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Registry\Providers\HrmsProvider;
use App\Domain\Automation\Registry\Providers\TalentProvider;
use App\Domain\Automation\Service\Templates;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use App\Models\Onboarding\OnboardingJourney;
use App\Services\Events\EventRecorder;
use App\Services\Talent\OnboardingJourneyFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsAutomationWorld;
use Tests\Support\BuildsOnboardingWorld;
use Tests\TestCase;

/**
 * "Start onboarding for the new hire" next to the older reactor, with the REAL journey factory (Stage B, step S2).
 *
 * The claim this file proves: a workflow that starts onboarding and the older reactor `onboarding_launcher` can both be listening to the same hire, in either order, and
 * exactly ONE journey exists afterwards; and a journey made by the step is the same journey the reactor makes. That is why the reactor is not removed (a workflow is not
 * in every organisation), and why it is safe to add the step beside it. TalentProviderTest is about what the step reads and says (with a fake factory); the old reactor's
 * own behaviour is pinned by OnboardingLauncherCharacterisationTest, which this change leaves green and untouched.
 *
 * The two worlds are used together: the automation world (the engine, its tables, the event store and a fuller `tbluser`) and the onboarding world's tables WITHOUT the two it
 * would build a second time. The clock is frozen at Monday 2026-12-14 10:00 UTC by both.
 */
class OnboardingStepWithReactorTest extends TestCase
{
    use BuildsAutomationWorld;
    use BuildsOnboardingWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        Schema::disableForeignKeyConstraints();
        $this->buildOnboardingTables(withEventStore: false, withUserTable: false);
        ProviderRegistry::useProviders([new CoreProvider(), new HrmsProvider(), new TalentProvider()]);
    }

    protected function tearDown(): void
    {
        $this->tearDownOnboardingWorld();
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    // ─── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The hire event, recorded the way `OfferAcceptanceService` records it, `$minutesAgo` minutes before the frozen now. The hire is a real person of the organisation. */
    private function hiredAgo(int $minutesAgo, array $payload): object
    {
        $hire = $this->person('employee', [], self::ORG, ['first_name' => 'Meera', 'last_name' => 'Joshi']);
        $id = app(EventRecorder::class)->record('employee.hired', self::ORG, 'employee', $hire['id'], null, $payload, null, null, null, null, null, $this->now->subMinutes($minutesAgo)->format('Y-m-d H:i:s.v'));

        return DB::table('g2g_event')->where('id', $id)->first();
    }

    /** An accepted offer of the organisation and the payload its hire carries. @return array{0: int, 1: array<string, mixed>} */
    private function acceptedOffer(array $payloadOver = []): array
    {
        $offer = $this->onbOffer();
        $this->onbAcceptance($offer);

        return [$offer, $this->onbHirePayload($offer, $payloadOver)];
    }

    /** The shipped template, as an active whole-organisation workflow that began listening `$activeMinutesAgo` minutes ago (an older event is never acted on). */
    private function onboardingWorkflow(int $activeMinutesAgo = 10): int
    {
        $template = (new Templates(ProviderRegistry::shared()))->find('talent.start_onboarding', 'Asia/Kolkata');
        $this->assertNotNull($template);

        return $this->workflow($template['definition'], [
            'name' => $template['name'], 'module' => $template['module'], 'scope_type' => $template['scope_type'], 'sub_institute_id' => self::ORG,
            'activated_at' => Utc::ms($this->now->subMinutes($activeMinutesAgo)),
        ]);
    }

    /** @return list<array{0: string, 1: string, 2: int}> each run of the workflow, oldest first: run status / step status, the step's sentence, the records it touched */
    private function runsOf(int $automation): array
    {
        $out = [];
        foreach (DB::table(Tables::RUN)->where('automation_id', $automation)->orderBy('id')->get() as $run) {
            $step = DB::table(Tables::STEP)->where('run_id', $run->id)->where('step_key', 'start_onboarding')->first();
            $out[] = [$run->status . '/' . ($step->status ?? 'no step'), (string) ($step->result ?? ''), (int) ($step->records_affected ?? 0)];
        }

        return $out;
    }

    private function tickClean(): void
    {
        $result = (new Tick())->run();
        $this->assertSame([], $result['errors'], 'the clock ran without an error');
    }

    /**
     * Everything a person can see of one journey, without what only identifies it (its own number, its code, the offer and application it came from, when the row was
     * written): the row, its stages, its tasks and the activity feed's who and what.
     *
     * @return array<string, mixed>
     */
    private function shapeOf(int $offerId): array
    {
        $row = (array) DB::table('talent_onboarding_journeys')->where('offer_id', $offerId)->first();
        $this->assertNotSame([], $row, 'the offer has a journey');
        $id = (int) $row['id'];
        foreach (['id', 'journey_code', 'offer_id', 'application_id', 'created_at', 'updated_at'] as $identity) {
            unset($row[$identity]);
        }
        $rows = fn (string $table, array $drop) => DB::table($table)->where('journey_id', $id)->orderBy('id')->get()->map(function ($r) use ($drop) {
            $r = (array) $r;
            foreach ($drop as $key) {
                unset($r[$key]);
            }

            return $r;
        })->all();

        return [
            'journey' => $row,
            'stages' => $rows('talent_onboarding_journey_stages', ['id', 'journey_id', 'created_at', 'updated_at']),
            'tasks' => $rows('talent_onboarding_tasks', ['id', 'journey_id', 'created_at', 'updated_at']),
            'activity' => DB::table('talent_onboarding_activity_log')->where('journey_id', $id)->orderBy('id')->get(['action', 'user_id', 'actor_name', 'subject_name'])->map(fn ($r) => (array) $r)->all(),
        ];
    }

    // ─── the step on its own ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_hire_through_an_offer_gets_exactly_one_journey_from_the_step_and_the_run_says_so(): void
    {
        [$offer, $payload] = $this->acceptedOffer();
        $automation = $this->onboardingWorkflow();
        $this->hiredAgo(1, $payload);

        $this->tickClean();

        $this->assertSame([['succeeded/succeeded', 'Onboarding was started for the new hire.', 1]], $this->runsOf($automation));
        $journeys = $this->onbJourneyRows();
        $this->assertCount(1, $journeys, 'one journey, in this organisation');
        $this->assertSame([$offer, 12, 41, 700, null, 'Meera Joshi'], [(int) $journeys[0]['offer_id'], (int) $journeys[0]['department_id'], (int) $journeys[0]['manager_id'], (int) $journeys[0]['employee_id'], $journeys[0]['created_by'], $journeys[0]['candidate_name']],
            'from the offer, the department the hire carried, the accepted employee, and nobody pressed anything');
        $this->assertSame([7, 15], [$this->onbCount('talent_onboarding_journey_stages'), $this->onbCount('talent_onboarding_tasks')], 'its seven steps and fifteen template tasks');
        $this->assertSame(0, $this->onbCount('talent_onboarding_journeys', self::OTHER_ORG));
    }

    public function test_the_same_hire_twice_still_makes_one_journey_and_the_second_run_says_nothing_new_was_made(): void
    {
        [, $payload] = $this->acceptedOffer();
        $automation = $this->onboardingWorkflow();
        $this->hiredAgo(2, $payload);
        $this->hiredAgo(1, $payload);

        $this->tickClean();

        $this->assertSame([
            ['succeeded/succeeded', 'Onboarding was started for the new hire.', 1],
            ['succeeded/succeeded', 'Onboarding had already been started for this hire, so nothing new was made.', 0],
        ], $this->runsOf($automation));
        $this->assertSame(1, $this->onbCount('talent_onboarding_journeys'));
    }

    public function test_a_hire_without_an_offer_makes_no_journey_and_the_run_does_not_fail(): void
    {
        $automation = $this->onboardingWorkflow();
        $this->hiredAgo(1, ['email' => 'direct@example.test', 'department_id' => 12, 'jobrole_id' => null, 'source' => 'directory']);

        $this->tickClean();

        $this->assertSame([['succeeded/succeeded', 'This person was not hired through an accepted job offer (or this workflow did not start from a hire), so there is no onboarding to start.', 0]], $this->runsOf($automation));
        $this->assertSame(0, $this->onbCount('talent_onboarding_journeys'));
    }

    public function test_an_offer_of_another_organisation_is_never_used_by_the_step(): void
    {
        $foreign = $this->onbOffer([], self::OTHER_ORG);
        $this->onbAcceptance($foreign, [], self::OTHER_ORG);
        $automation = $this->onboardingWorkflow();
        $this->hiredAgo(1, $this->onbHirePayload($foreign));

        $this->tickClean();

        $this->assertSame([['succeeded/succeeded', 'The job offer for this hire was not found in this organisation, so no onboarding was started.', 0]], $this->runsOf($automation));
        $this->assertSame([0, 0], [$this->onbCount('talent_onboarding_journeys', self::ORG), $this->onbCount('talent_onboarding_journeys', self::OTHER_ORG)], 'nothing was made in either organisation');
    }

    // ─── the step and the reactor on the same hire ─────────────────────────────────────────────────────────────────────────────

    public function test_the_reactor_after_the_step_makes_nothing_more_and_says_so_in_its_own_ledger(): void
    {
        [, $payload] = $this->acceptedOffer();
        $this->onboardingWorkflow();
        $event = $this->hiredAgo(1, $payload);

        $this->tickClean();
        $this->assertSame(1, $this->onbCount('talent_onboarding_journeys'));
        $countsAfterTheStep = [$this->onbCount('talent_onboarding_journey_stages'), $this->onbCount('talent_onboarding_tasks'), $this->onbCount('talent_onboarding_activity_log')];

        $this->onbDispatch($event);

        $this->assertSame(1, $this->onbCount('talent_onboarding_journeys'), 'still one journey');
        $this->assertSame($countsAfterTheStep, [$this->onbCount('talent_onboarding_journey_stages'), $this->onbCount('talent_onboarding_tasks'), $this->onbCount('talent_onboarding_activity_log')], 'and nothing else written');
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => 'journey already existed (already_exists)', 'completed_at' => self::NOW], $this->onbLedger((int) $event->id));
    }

    public function test_the_step_after_the_reactor_makes_nothing_more_and_says_so_in_the_runs_history(): void
    {
        [, $payload] = $this->acceptedOffer();
        $automation = $this->onboardingWorkflow();
        $event = $this->hiredAgo(1, $payload);

        $this->onbDispatch($event);
        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $event->id), 'the reactor made the journey');
        $this->assertSame(1, $this->onbCount('talent_onboarding_journeys'));

        $this->tickClean();

        $this->assertSame([['succeeded/succeeded', 'Onboarding had already been started for this hire, so nothing new was made.', 0]], $this->runsOf($automation));
        $this->assertSame(1, $this->onbCount('talent_onboarding_journeys'), 'still one journey');
    }

    public function test_a_journey_made_by_the_step_is_the_journey_the_reactor_makes(): void
    {
        // Hire A is made by the reactor alone (it happened before the workflow began to listen); hire B, with the same details, by the step alone.
        [$offerA, $payloadA] = $this->acceptedOffer();
        $eventA = $this->hiredAgo(5, $payloadA);
        $this->onbDispatch($eventA);

        [$offerB, $payloadB] = $this->acceptedOffer();
        $automation = $this->onboardingWorkflow(activeMinutesAgo: 1);
        $this->hiredAgo(0, $payloadB);
        $this->tickClean();

        $this->assertSame(['status' => 'done', 'attempts' => 1, 'last_error' => null, 'completed_at' => self::NOW], $this->onbLedger((int) $eventA->id), 'A: the reactor');
        $this->assertSame([['succeeded/succeeded', 'Onboarding was started for the new hire.', 1]], $this->runsOf($automation), 'B: the step, and only B (A happened before the workflow began to listen)');
        $this->assertSame(2, $this->onbCount('talent_onboarding_journeys'));
        $shapeA = $this->shapeOf($offerA);
        $shapeB = $this->shapeOf($offerB);
        // Equal is only worth something if there is something to be equal: the seven steps, the fifteen tasks and the feed lines are really there on both sides.
        $this->assertSame([7, 15, 1], [count($shapeA['stages']), count($shapeA['tasks']), count($shapeA['activity'])], 'the journey made by the reactor is a whole journey');
        $this->assertSame([7, 15, 1], [count($shapeB['stages']), count($shapeB['tasks']), count($shapeB['activity'])], 'and so is the journey made by the step');
        $this->assertSame($shapeA, $shapeB, 'the same row, the same seven steps, the same fifteen tasks, the same feed lines');
    }

    public function test_the_reactor_alone_still_skips_a_hire_without_an_offer_and_an_unknown_offer_exactly_as_before(): void
    {
        $direct = $this->hiredAgo(1, ['email' => 'direct@example.test', 'department_id' => 12]);
        $foreign = $this->onbOffer([], self::OTHER_ORG);
        $unknown = $this->hiredAgo(1, $this->onbHirePayload($foreign));

        $this->onbDispatch($direct);
        $this->onbDispatch($unknown);

        $this->assertSame(['status' => 'skipped', 'attempts' => 1, 'last_error' => 'no offer_id on the hire (direct entry, not an offer acceptance)', 'completed_at' => null], $this->onbLedger((int) $direct->id));
        $this->assertSame(['status' => 'skipped', 'attempts' => 1, 'last_error' => 'offer ' . $foreign . ' not found in this tenant', 'completed_at' => null], $this->onbLedger((int) $unknown->id));
        $this->assertSame(0, $this->onbCount('talent_onboarding_journeys'));
    }

    // ─── the factory methods both of them use ──────────────────────────────────────────────────────────────────────────────────

    public function test_from_hire_says_which_of_four_things_happened_and_never_makes_a_second_journey(): void
    {
        $factory = app(OnboardingJourneyFactory::class);
        [$offer] = $this->acceptedOffer();
        $foreign = $this->onbOffer([], self::OTHER_ORG);

        $this->assertSame(['no_offer', null, null], $this->outcome($factory->fromHire(self::ORG, 0, 12)), 'no offer number');
        $this->assertSame(['no_offer', null, null], $this->outcome($factory->fromHire(self::ORG, -4, 12)), 'a number that is not an offer');
        $this->assertSame(['offer_not_found', null, null], $this->outcome($factory->fromHire(self::ORG, 99999, 12)), 'no such offer');
        $this->assertSame(['offer_not_found', null, null], $this->outcome($factory->fromHire(self::ORG, $foreign, 12)), 'another organisation\'s offer');
        $this->assertSame(0, $this->onbCount('talent_onboarding_journeys'), 'none of those made anything');

        $created = $factory->fromHire(self::ORG, $offer, '12');
        $this->assertSame(['created', null], [$created['outcome'], $created['reason']]);
        $this->assertInstanceOf(OnboardingJourney::class, $created['journey']);
        $this->assertSame(12, (int) $created['journey']->department_id, 'the department arrives as the event carried it (a number written as text is still the number)');

        $again = $factory->fromHire(self::ORG, $offer, 12);
        $this->assertSame(['exists', 'already_exists'], [$again['outcome'], $again['reason']]);
        $this->assertSame((int) $created['journey']->id, (int) $again['journey']->id);
        $this->assertSame(1, $this->onbCount('talent_onboarding_journeys'));
    }

    public function test_the_offer_for_a_hire_is_looked_up_in_the_hires_organisation_only_and_carries_the_hires_department(): void
    {
        $factory = app(OnboardingJourneyFactory::class);
        $offer = $this->onbOffer();
        $foreignApplication = $this->onbApplication(['first_name' => 'Zoya', 'last_name' => 'Khan'], self::OTHER_ORG);
        $withForeignApplication = $this->onbOffer([], self::ORG, $foreignApplication);
        $foreignOffer = $this->onbOffer([], self::OTHER_ORG);

        $found = $factory->findOfferForHire(self::ORG, $offer, 12);
        $this->assertSame(['id', 'application_id', 'job_id', 'position', 'start_date', 'reportmanager', 'first_name', 'last_name', 'email', 'mobile', 'current_location', 'department_id'], array_keys((array) $found));
        $this->assertSame([$offer, 'Senior Accountant', 41, 'Meera', 'Joshi', 12], [(int) $found->id, $found->position, (int) $found->reportmanager, $found->first_name, $found->last_name, $found->department_id]);

        $this->assertNull($factory->findOfferForHire(self::ORG, $foreignOffer, 12), 'another organisation\'s offer does not exist for this hire');
        $this->assertNull($factory->findOfferForHire(self::ORG, 99999, 12));
        $this->assertNull($factory->findOfferForHire(self::ORG, $offer, null)->department_id, 'no department on the hire is none');
        $theirs = $factory->findOfferForHire(self::ORG, $withForeignApplication, 12);
        $this->assertSame([null, null, null], [$theirs->first_name, $theirs->last_name, $theirs->email], 'an application of another organisation is never joined');
    }

    // ─── one caller at a time per offer: what the parallel-process proof on the real database shows, here made visible without a second process ───

    /** A factory that gives up at once instead of waiting 20 seconds for a lock another caller holds. */
    private function impatientFactory(): OnboardingJourneyFactory
    {
        return new class(new EventRecorder()) extends OnboardingJourneyFactory {
            protected function lockWaitSeconds(): int
            {
                return 0;
            }
        };
    }

    public function test_the_lock_of_an_offer_has_one_name_for_one_organisation_and_one_offer(): void
    {
        $this->assertSame('onboarding:journey:3:41', OnboardingJourneyFactory::journeyLockKey(3, 41));
        $this->assertSame('onboarding:journey:4:41', OnboardingJourneyFactory::journeyLockKey(4, 41));
        $this->assertSame('onboarding:journey:3:42', OnboardingJourneyFactory::journeyLockKey(3, 42));
    }

    public function test_a_caller_who_must_make_the_journey_does_not_while_another_caller_is_making_it_and_says_why_in_words(): void
    {
        [$offer] = $this->acceptedOffer();
        $other = Cache::lock('onboarding:journey:' . self::ORG . ':' . $offer, 30);
        $this->assertTrue($other->get(), 'another caller is in the middle of making this offer\'s journey');

        $refused = null;
        try {
            $this->impatientFactory()->fromHire(self::ORG, $offer, 12);
        } catch (\RuntimeException $e) {
            $refused = $e;
        }

        $this->assertNotNull($refused, 'the second caller did not go ahead');
        $this->assertInstanceOf(\App\Services\Talent\OnboardingBusyException::class, $refused, 'a workflow step can tell this apart from a failure and ask again later');
        $this->assertSame('Another process is starting the onboarding of offer ' . $offer . ' at this moment; this attempt waited for it and gave up, and the other process makes the journey.', $refused->getMessage());
        $this->assertSame(0, $this->onbCount('talent_onboarding_journeys'), 'and made nothing');
        $this->assertFalse(Cache::lock('onboarding:journey:' . self::ORG . ':' . $offer, 5)->get(), 'the other caller still holds its lock: a refused caller does not take it away');
        $other->release();
    }

    public function test_a_caller_who_finds_the_journey_already_there_never_waits_for_the_lock(): void
    {
        [$offer] = $this->acceptedOffer();
        $this->assertSame('created', app(OnboardingJourneyFactory::class)->fromHire(self::ORG, $offer, 12)['outcome']);
        $other = Cache::lock('onboarding:journey:' . self::ORG . ':' . $offer, 30);
        $this->assertTrue($other->get());

        $again = $this->impatientFactory()->fromHire(self::ORG, $offer, 12);

        $this->assertSame(['exists', 'already_exists'], [$again['outcome'], $again['reason']], 'a repeat is answered at once, lock or no lock');
        $this->assertSame(1, $this->onbCount('talent_onboarding_journeys'));
        $other->release();
    }

    public function test_the_check_is_made_again_inside_the_lock_so_a_caller_whose_first_look_was_stale_makes_no_second_journey(): void
    {
        // The case the lock exists for: this caller looked (nothing there), then another caller made the journey, then this caller got the lock. Simulated by a factory whose FIRST
        // look finds nothing even though the journey is already there; only a second look, inside the lock, can save it.
        [$offer] = $this->acceptedOffer();
        $this->assertSame('created', app(OnboardingJourneyFactory::class)->fromHire(self::ORG, $offer, 12)['outcome'], 'the other caller made it');
        $stale = new class(new EventRecorder()) extends OnboardingJourneyFactory {
            private int $looks = 0;

            protected function journeyOf(int $tenant, int $offerId): ?array
            {
                return ++$this->looks === 1 ? null : parent::journeyOf($tenant, $offerId);
            }
        };

        $result = $stale->fromHire(self::ORG, $offer, 12);

        $this->assertSame(['exists', 'already_exists'], [$result['outcome'], $result['reason']], 'the second look, inside the lock, found the other caller\'s journey');
        $this->assertSame(1, $this->onbCount('talent_onboarding_journeys'), 'one journey, not two');
    }

    public function test_a_caller_waits_twenty_seconds_for_another_caller_and_the_lock_outlives_that_wait(): void
    {
        $patient = new class(new EventRecorder()) extends OnboardingJourneyFactory {
            public function waitSeconds(): int
            {
                return $this->lockWaitSeconds();
            }
        };
        $lease = (new \ReflectionClassConstant(OnboardingJourneyFactory::class, 'LOCK_SECONDS'))->getValue();

        // Measured on the real database: making a journey takes about half a second, and eight callers at once were served one after another within 13 seconds on a busy machine.
        $this->assertSame(20, $patient->waitSeconds(), 'long enough for a burst to be served one at a time');
        $this->assertSame(60, $lease, 'the lock is held no longer than a minute even if its holder dies, and always longer than the wait');
        $this->assertGreaterThan($patient->waitSeconds(), $lease);
    }

    public function test_two_offers_never_wait_for_each_other(): void
    {
        [$first] = $this->acceptedOffer();
        [$second] = $this->acceptedOffer();
        $other = Cache::lock('onboarding:journey:' . self::ORG . ':' . $first, 30);
        $this->assertTrue($other->get());

        $result = $this->impatientFactory()->fromHire(self::ORG, $second, 12);

        $this->assertSame('created', $result['outcome'], 'the second offer is not held up by the first');
        $other->release();
    }

    public function test_the_lock_is_given_back_when_the_journey_was_made_and_when_making_it_failed(): void
    {
        [$offer] = $this->acceptedOffer();
        $key = 'onboarding:journey:' . self::ORG . ':' . $offer;

        app(OnboardingJourneyFactory::class)->fromHire(self::ORG, $offer, 12);
        $free = Cache::lock($key, 5);
        $this->assertTrue($free->get(), 'free after a journey was made');
        $free->release();

        [$broken] = $this->acceptedOffer();
        Schema::drop('talent_onboarding_journey_stages');   // the journey row is written, the stages cannot be: the failure comes in the middle
        try {
            app(OnboardingJourneyFactory::class)->fromHire(self::ORG, $broken, 12);
            $this->fail('making the journey should have failed');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('talent_onboarding_journey_stages', $e->getMessage());
        }
        $freeAgain = Cache::lock('onboarding:journey:' . self::ORG . ':' . $broken, 5);
        $this->assertTrue($freeAgain->get(), 'free after the attempt failed: a failure never leaves an offer locked');
        $freeAgain->release();
    }

    /** @param  array<string, mixed>  $result @return array{0: string, 1: ?string, 2: mixed} */
    private function outcome(array $result): array
    {
        return [$result['outcome'], $result['reason'] ?? null, $result['journey'] ?? null];
    }

    // ─── the real list of modules ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_shipped_provider_list_offers_the_step_so_a_real_organisation_can_use_it(): void
    {
        $shipped = (require base_path('config/automation.php'))['providers'];
        $this->assertContains(TalentProvider::class, $shipped, 'listed in config/automation.php: a provider that is not listed is never offered');

        ProviderRegistry::useProviders(array_map(fn (string $class) => new $class(), $shipped));
        $catalogue = ProviderRegistry::shared()->catalogue();

        $this->assertContains('talent.start_onboarding', array_column($catalogue['actions'], 'key'));
        $this->assertContains('talent.start_onboarding', array_column((new Templates(ProviderRegistry::shared()))->all('Asia/Kolkata'), 'key'));
    }
}
