<?php

namespace Tests\Support;

use App\Services\Events\EventRecorder;
use App\Services\Events\OnboardingLauncher;
use App\Services\Events\ReplayMode;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The world the old onboarding launcher is characterised in (Stage B, step S2, track S2-GM, 15 Dec 2026): what `OnboardingLauncher` (the `events:react` reactor that starts an
 * onboarding journey when somebody is hired) and `OnboardingJourneyFactory::fromOffer` do TODAY, written down before anybody moves that code. A test class uses ONLY this
 * trait. The clock is frozen at Monday 2026-12-14 10:00:00 UTC, so a journey code is `OHB-2026-0001` and every stored timestamp is a known string.
 *
 * Real migration files, where they run on in-memory sqlite: the event store and its delivery ledger (`2026_08_10_140000_create_g2g_event_store`), the journey, task and document
 * tables (`2026_07_30_120000_create_talent_onboarding_tables`), and the offers table (`2026_01_12_114331_create_talent_offers_table` plus the later `reportmanager` column).
 * The offers table only declares foreign keys to tables this world does not have; sqlite checks them on every insert, so the world switches the checks off for the whole test.
 *
 * Hand-built tables, each with only the columns the code reads or writes, and why:
 *
 *   - `talent_onboarding_journey_stages`, `talent_onboarding_activity_log`: their migration (`2026_07_31_100000_create_onboarding_module_tables`) asks `SHOW COLUMNS`, which is
 *     MariaDB-only, so on sqlite it dies before it creates them. The columns are the ones the factory inserts.
 *   - `talent_offer_acceptances`: its migration asks `information_schema.TABLES` first, which sqlite does not have.
 *   - `talent_job_applications`: no migration in this repository creates it at all (it predates them); the factory reads names, e-mail, mobile and location from it.
 *   - `tbluser`: only the three name columns the activity feed reads to write an actor's name.
 *
 * THE LEDGER TRAP. `OnboardingLauncher::ledger()` writes the delivery row with `updateOrInsert(..., ['attempts' => DB::raw('attempts + 1')])`. On MariaDB the INSERT form of that reads
 * the column's default (0) and writes 1; sqlite refuses a column name inside VALUES ("no such column: attempts", verified), so the very first delivery row of an event cannot be
 * written there. Every test therefore starts the event's row as `pending` with 0 attempts (what `onbDispatch` does unless told not to), which makes the launcher take the UPDATE form
 * and end at attempts 1, the same state MariaDB reaches. What this world therefore cannot show is the INSERT form itself and `catchUp()` (which only selects events that have NO row).
 *
 * DATES. A `date` cast writes `2027-01-05 00:00:00` into sqlite's untyped column where MariaDB's DATE keeps `2027-01-05`; `onbJourneyRows` cuts the date columns of a journey to
 * the day so the tests state what a person sees, not what sqlite keeps.
 */
trait BuildsOnboardingWorld
{
    protected const ORG = 3;

    protected const OTHER_ORG = 4;

    /** Pins the clock too: `now()` everywhere in the code under test reads this instant. */
    protected const NOW = '2026-12-14 10:00:00';

    protected function buildOnboardingWorld(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC'));
        Schema::disableForeignKeyConstraints();

        $this->buildOnboardingTables(withEventStore: true, withUserTable: true);
    }

    /**
     * The tables of this world. A test that ALSO uses the automation world (BuildsAutomationWorld, which loads the event store itself and builds a fuller `tbluser`) asks for
     * them without those two, so nothing is created twice; it must switch foreign-key checks off itself, as `buildOnboardingWorld` does (see the offers table above).
     */
    protected function buildOnboardingTables(bool $withEventStore, bool $withUserTable): void
    {
        foreach ([
            '2026_08_10_140000_create_g2g_event_store',
            '2026_07_30_120000_create_talent_onboarding_tables',
            '2026_01_12_114331_create_talent_offers_table',
            '2026_05_06_000000_add_reportmanager_punch_times_to_talent_offers_table',
        ] as $migration) {
            if (! $withEventStore && $migration === '2026_08_10_140000_create_g2g_event_store') {
                continue;
            }
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        Schema::create('talent_onboarding_journey_stages', function ($t) {
            $t->id();
            $t->unsignedBigInteger('journey_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('stage_key', 50);
            $t->string('title', 191);
            $t->date('start_date')->nullable();
            $t->date('end_date')->nullable();
            $t->string('status', 20)->default('pending');
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamp('completed_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('talent_onboarding_activity_log', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name', 191)->nullable();
            $t->string('action', 191);
            $t->text('description')->nullable();
            $t->string('subject_type', 100)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name', 191)->nullable();
            $t->longText('changes')->nullable();
            $t->unsignedBigInteger('journey_id')->nullable();
            $t->timestamps();
        });
        Schema::create('talent_offer_acceptances', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('offer_id');
            $t->unsignedBigInteger('application_id')->nullable();   // the real table has it (SHOW COLUMNS); statusChangeRefusal() asks by application
            $t->string('decision', 20)->default('pending');
            $t->unsignedBigInteger('accepted_employee_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('current_location')->nullable();
        });
        // The requisition: the factory reads its work location and its hiring manager (21 Dec 2026). Only those columns, and department_id for the journey form.
        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('title')->nullable();
            $t->string('location')->nullable();
            $t->unsignedBigInteger('hiring_manager_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // Every offer of this world is made for job 1 (see onbOffer). That requisition is ORG's, and the PLACE the new person will work: the journey carries it (it used to carry
        // the candidate's own current location, which is not an office).
        DB::table('talent_job_postings')->insert(['id' => 1, 'sub_institute_id' => self::ORG, 'title' => 'Senior Accountant', 'location' => 'Ahmedabad']);
        if ($withUserTable) {
            Schema::create('tbluser', function ($t) {
                $t->id();
                $t->string('first_name')->nullable();
                $t->string('last_name')->nullable();
                $t->string('user_name')->nullable();
                // The journey's manager falls back to the employee's reporting manager (the Directory is the master), checked inside the organisation.
                $t->unsignedBigInteger('sub_institute_id')->nullable();
                $t->unsignedBigInteger('reporting_manager_id')->nullable();
            });
        }
    }

    protected function tearDownOnboardingWorld(): void
    {
        // Static state that outlives a test: a replay left switched on would make every later reactor test throw.
        ReplayMode::disable();
        DB::disableQueryLog();
        Carbon::setTestNow();
    }

    /** A candidate's application. @param array<string, mixed> $over */
    protected function onbApplication(array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_job_applications')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'first_name' => 'Meera', 'last_name' => 'Joshi', 'email' => 'meera.joshi@example.test', 'mobile' => '9876543210',
            'current_location' => 'Ahmedabad',
        ]);
    }

    /**
     * An offer of an organisation; its application is made for it unless one is passed (pass another organisation's to get an offer whose application the join must not find).
     *
     * @param  array<string, mixed>  $over
     */
    protected function onbOffer(array $over = [], int $tenant = self::ORG, ?int $application = null): int
    {
        $application ??= $this->onbApplication([], $tenant);

        return (int) DB::table('talent_offers')->insertGetId($over + [
            'application_id' => $application, 'job_id' => 1, 'position' => 'Senior Accountant', 'start_date' => '2027-01-05', 'reportmanager' => 41,
            'sub_institute_id' => $tenant, 'created_by' => 1,
        ]);
    }

    /** A candidate's answer to an offer; accepted, by employee 700, unless said otherwise. @param array<string, mixed> $over */
    protected function onbAcceptance(int $offerId, array $over = [], int $tenant = self::ORG): int
    {
        return (int) DB::table('talent_offer_acceptances')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'offer_id' => $offerId, 'decision' => 'accepted', 'accepted_employee_id' => 700, 'deleted_at' => null,
        ]);
    }

    /** What `EmployeeFactory` records on a hire made by accepting an offer (read in `OfferAcceptanceService`): the payload of the `employee.hired` event. @param array<string, mixed> $over */
    protected function onbHirePayload(int $offerId, array $over = []): array
    {
        return $over + [
            'email' => 'meera.joshi@example.test', 'department_id' => 12, 'jobrole_id' => null, 'offer_id' => $offerId, 'source' => 'offer_acceptance', 'via' => 'hr',
            'jobrole_resolved' => false,
        ];
    }

    /**
     * An event as `events:react` hands it to a reactor: the `g2g_event` row itself (id, type, sub_institute_id, entity_id, payload as the stored JSON text).
     * An array payload goes through the real `EventRecorder`; a string is stored as it is, so a payload that is not JSON can be tested.
     *
     * @param  array<string, mixed>|string  $payload
     */
    protected function onbHire(array|string $payload, int $tenant = self::ORG, string $type = 'employee.hired', int $entityId = 700): object
    {
        if (is_array($payload)) {
            $id = (new EventRecorder())->record($type, $tenant, 'employee', $entityId, null, $payload);
        } else {
            $id = (int) DB::table('g2g_event')->insertGetId([
                'event_uuid' => (string) Str::uuid(), 'type' => $type, 'sub_institute_id' => $tenant, 'entity_type' => 'employee', 'entity_id' => $entityId, 'payload' => $payload,
                'occurred_at' => self::NOW . '.000', 'recorded_at' => self::NOW . '.000',
            ]);
        }

        return DB::table('g2g_event')->where('id', $id)->first();
    }

    /** The event's delivery row as the launcher found it before it ran (see THE LEDGER TRAP above). */
    protected function onbSeedLedger(int $eventId, string $status = 'pending', int $attempts = 0, ?string $error = null, ?string $completedAt = null, string $consumer = OnboardingLauncher::CONSUMER): void
    {
        DB::table('g2g_event_delivery')->insert([
            'event_id' => $eventId, 'consumer' => $consumer, 'status' => $status, 'attempts' => $attempts, 'last_error' => $error, 'completed_at' => $completedAt,
        ]);
    }

    /** One launcher, resolved as `events:react` resolves it, given one event; with a fresh pending delivery row unless the event already has one or `$seedLedger` is false. */
    protected function onbDispatch(object $event, bool $seedLedger = true): void
    {
        if ($seedLedger && $this->onbLedger((int) $event->id) === null) {
            $this->onbSeedLedger((int) $event->id);
        }

        app(OnboardingLauncher::class)->dispatch($event);
    }

    /** @return array{status: string, attempts: int, last_error: ?string, completed_at: ?string}|null the launcher's delivery row of an event, or null when it has none */
    protected function onbLedger(int $eventId, string $consumer = OnboardingLauncher::CONSUMER): ?array
    {
        $row = DB::table('g2g_event_delivery')->where('event_id', $eventId)->where('consumer', $consumer)->first();

        return $row === null ? null : ['status' => $row->status, 'attempts' => $row->attempts, 'last_error' => $row->last_error, 'completed_at' => $row->completed_at];
    }

    protected function onbCount(string $table, ?int $tenant = null): int
    {
        $query = DB::table($table);

        return $tenant === null ? $query->count() : $query->where('sub_institute_id', $tenant)->count();
    }

    /** @return list<array<string, mixed>> an organisation's journeys, oldest first, the date columns cut to the day (see DATES above) */
    protected function onbJourneyRows(int $tenant = self::ORG): array
    {
        return DB::table('talent_onboarding_journeys')->where('sub_institute_id', $tenant)->orderBy('id')->get()->map(function ($row) {
            $row = (array) $row;
            foreach (['joining_date', 'completed_at', 'probation_start', 'probation_end', 'extension_end', 'confirmed_on'] as $column) {
                $row[$column] = $row[$column] === null ? null : substr((string) $row[$column], 0, 10);
            }

            return $row;
        })->all();
    }

    /** @return list<object> the events of one type, oldest first */
    protected function onbEvents(string $type): array
    {
        return DB::table('g2g_event')->where('type', $type)->orderBy('id')->get()->all();
    }

    /**
     * The offer as the launcher hands it to the factory: the offer row joined to its application of the SAME organisation, plus the department the hire event carried.
     * Built here for the tests that call `fromOffer` directly, so they do not depend on the launcher's own query.
     *
     * @param  array<string, mixed>  $over
     */
    protected function onbOfferObject(int $offerId, array $over = [], int $tenant = self::ORG): object
    {
        $offer = DB::table('talent_offers')->where('id', $offerId)->first();
        $application = DB::table('talent_job_applications')->where('id', $offer->application_id)->where('sub_institute_id', $tenant)->first();

        return (object) ($over + [
            'id' => (int) $offer->id, 'application_id' => $offer->application_id, 'job_id' => $offer->job_id, 'position' => $offer->position, 'start_date' => $offer->start_date, 'reportmanager' => $offer->reportmanager,
            'first_name' => $application?->first_name, 'last_name' => $application?->last_name, 'email' => $application?->email, 'mobile' => $application?->mobile,
            'current_location' => $application?->current_location, 'department_id' => 12,
        ]);
    }
}
