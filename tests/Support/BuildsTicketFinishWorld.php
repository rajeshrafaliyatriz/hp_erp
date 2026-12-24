<?php

namespace Tests\Support;

use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Events\EventRecorder;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE WORLD OF THE FINISH TIME OF A SUPPORT TICKET (Master Setup B9, owner's answer of 24 Dec 2026), on in-memory sqlite.
 *
 * Every table the Tickets screens, the policy editor and the escalation sweep touch is made from its REAL migration file (`crm_tickets`, `crm_ticket_status_history`, `crm_sla_policies` with
 * the two columns the escalation added), so the tests start from the shape a host has before this change; `buildTicketFinishWorld(true)` then runs the new migration, which adds
 * `resolution_hours`, and `buildTicketFinishWorld(false)` stays on the old shape (a host the migration has not reached). The calendar and the Master Setup tables are the ones the working-hours
 * clock reads.
 *
 * "NOW" is Mon 11 Jan 2027 06:00 UTC (11:30 in Kolkata). Organisation `FW_T` (10) is in Kolkata (UTC+5:30) and works Monday to Friday 09:00 to 18:00, Saturday and Sunday off, no holiday;
 * organisation `FW_OTHER` (11) is another organisation, there to prove that nothing crosses between them. Weekdays checked with a calendar function: Mon 4, Fri 8, Sat 9, Sun 10, Mon 11 Jan 2027.
 *
 * `seedFinishStory()` is the story most tests read (all times UTC, the plain clock, "due" is made + the finish hours):
 *
 *   policies of organisation 10   reply / finish:  Urgent 4 / 8 hours, High 2 / 24 hours, Normal 24 / none
 *
 *   id  priority   status               made              what happened                                    finish due        finish answer
 *   1   Urgent     Open                 Fri 08 12:00      nothing                                          Fri 08 20:00      breached (open, past it)
 *   2   Urgent     Closed               Fri 08 12:30      closed Fri 18:00 (answered Mon 05:30)            Fri 08 20:30      met
 *   3   Urgent     Closed               Fri 08 13:00      closed Sat 09 08:00                              Fri 08 21:00      breached (closed late)
 *   4   High       Open                 Mon 11 04:00      nothing                                          Tue 12 04:00      within
 *   5   Normal     Open                 Fri 08 13:00      reply escalated Sat 09 10:00                     none              no_target
 *   6   Whenever   Open                 Fri 08 13:30      a priority with no policy at all                 none              no_target
 *   7   High       Closed               Mon 04 05:00      closed Mon 06:00, reopened Tue 07:00, closed     Tue 05 05:00      breached (the LATEST close counts)
 *                                                          again Wed 06 12:00
 *   8   Urgent     Closed               Mon 04 04:00      entered already Closed: no history row at all    Mon 04 12:00      met (no close recorded: counted when it was made)
 *   9   Urgent     Wait For Response    Mon 11 03:00      nothing                                          Mon 11 11:00      within
 *   10  Urgent     Open                 Mon 11 01:00      closed 02:00, reopened 03:00 (open again)        Mon 11 09:00      within (an open ticket has no finish moment)
 *   11  Urgent     Closed (org 11)      Fri 08 12:00      closed Fri 18:00; org 11 has its own Urgent      -                 not in organisation 10's list
 */
trait BuildsTicketFinishWorld
{
    protected const FW_T = 10;

    protected const FW_OTHER = 11;

    protected PolicyStore $fwStore;

    protected function buildTicketFinishWorld(bool $finishColumn = true): void
    {
        Carbon::setTestNow('2027-01-11 06:00:00');   // Mon 11 Jan 2027, 11:30 in Kolkata

        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $this->fwStore = new PolicyStore();
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($p) => (string) $p, $parts)), -1);

        // what the Tickets list joins to show names (the real migration of `crm_tickets` points at the first five)
        foreach (['crm_organizations' => 'name', 'crm_products' => 'name', 'crm_assets' => 'asset_name', 'crm_service_contracts' => 'contract_no'] as $table => $column) {
            Schema::create($table, function (Blueprint $t) use ($column) {
                $t->bigIncrements('id');
                $t->string($column)->nullable();
            });
        }
        Schema::create('crm_contacts', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });

        foreach ([
            '2026_11_24_083400_create_crm_tickets_table',
            '2026_11_24_083600_create_crm_ticket_status_history_table',
            '2026_11_30_110000_create_crm_sla_policies_and_ticket_response',
            '2026_12_01_080000_add_sla_escalation_to_crm_sla_policies_and_tickets',
        ] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        if ($finishColumn) {
            (require base_path('database/migrations/2027_01_28_100000_add_resolution_hours_to_crm_sla_policies.php'))->up();
        }

        // the calendar and the zone of the working-hours clock
        Schema::create('hrms_weekdays', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('day', 50)->nullable();
            $t->string('day_type', 50)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name', 191)->nullable();
            $t->string('department', 191)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 191);
            $t->text('setting_value')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        foreach ([self::FW_T, self::FW_OTHER] as $tenant) {
            foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
                DB::table('hrms_weekdays')->insert(['sub_institute_id' => $tenant, 'day' => $day, 'day_type' => 'full']);
            }
            DB::table('hrms_weekdays')->insert([['sub_institute_id' => $tenant, 'day' => 'Saturday', 'day_type' => 'weekend'], ['sub_institute_id' => $tenant, 'day' => 'Sunday', 'day_type' => 'weekend']]);
        }

        // the priorities the policy editor lists next to its rows (the seeded picklist of the Tickets module)
        Schema::create('crm_picklist_values', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('module', 50);
            $t->string('field_key', 50);
            $t->string('value', 100);
            $t->unsignedInteger('sort_order')->default(0);
        });
        foreach (['Normal', 'High', 'Urgent'] as $order => $value) {
            DB::table('crm_picklist_values')->insert(['module' => 'tickets', 'field_key' => 'priority', 'value' => $value, 'sort_order' => $order]);
        }
    }

    /** The organisation's own rule for the ticket clock (working hours or the plain clock), saved the way a person saves it: cleaned by the area itself. */
    protected function fwClock(bool $workingHours, int $tenant = self::FW_T, string $start = '09:00', string $end = '18:00'): void
    {
        $clean = (new TaskPrioritySlaArea())->normalise($tenant, ['work_start' => $start, 'work_end' => $end, 'tickets_working_hours' => $workingHours]);
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();   // the test's own reset: the application never deletes a version
        $this->fwStore->append($tenant, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2027-01-01', '2027-01-01', null, 1);
    }

    /** One policy row, as a person would have saved it. The finish hours are written only when the host has the column. */
    protected function fwPolicy(string $priority, float $reply, ?float $finish = null, int $tenant = self::FW_T): int
    {
        $row = ['sub_institute_id' => $tenant, 'priority' => $priority, 'response_hours' => $reply, 'created_by' => 1, 'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00'];
        if (Schema::hasColumn('crm_sla_policies', 'resolution_hours')) {
            $row['resolution_hours'] = $finish;
        }

        return (int) DB::table('crm_sla_policies')->insertGetId($row);
    }

    /** One ticket, made at `$madeUtc` (what the database holds). @param array<string, mixed> $over */
    protected function fwTicket(int $id, string $priority, string $status, string $madeUtc, array $over = [], int $tenant = self::FW_T): void
    {
        DB::table('crm_tickets')->insert($over + [
            'id' => $id, 'sub_institute_id' => $tenant, 'ticket_no' => 'T-' . $id, 'title' => 'Ticket ' . $id, 'priority' => $priority, 'status' => $status,
            'created_at' => $madeUtc, 'updated_at' => $madeUtc,
        ]);
    }

    /** One row of the status history, as `TicketStatusLedger::writeHistory` writes it. */
    protected function fwHistory(int $ticketId, ?string $from, string $to, string $atUtc): void
    {
        DB::table('crm_ticket_status_history')->insert(['ticket_id' => $ticketId, 'from_status' => $from, 'to_status' => $to, 'changed_by' => 1, 'created_at' => $atUtc]);
    }

    /**
     * A recorder that remembers what would have been written to the event store (the escalation sweep and the ticket audit trail write there), so no event table is needed and nothing leaves the test.
     *
     * @return EventRecorder&object{recorded: list<array<string, mixed>>}
     */
    protected function fwRecorder(): EventRecorder
    {
        $recorder = new class extends EventRecorder {
            /** @var list<array<string, mixed>> */
            public array $recorded = [];

            public function record(
                string $type, int $subInstituteId, string $entityType, ?int $entityId, ?int $actorId, array $payload, ?array $metadata = null, ?string $idempotencyKey = null,
                ?string $correlationId = null, ?string $causationId = null, ?int $actingForId = null, ?string $occurredAt = null
            ): int {
                $this->recorded[] = ['type' => $type, 'tenant' => $subInstituteId, 'entity' => $entityType . ':' . $entityId, 'payload' => $payload, 'key' => $idempotencyKey];

                return count($this->recorded);
            }
        };
        app()->instance(EventRecorder::class, $recorder);

        return $recorder;
    }

    /** The story in the docblock of this trait. */
    protected function seedFinishStory(): void
    {
        $this->fwPolicy('Urgent', 4, 8);
        $this->fwPolicy('High', 2, 24);
        $this->fwPolicy('Normal', 24, null);
        $this->fwPolicy('Urgent', 4, 2, self::FW_OTHER);   // organisation 11 has a much tighter finish time of its own

        $this->fwTicket(1, 'Urgent', 'Open', '2027-01-08 12:00:00');
        $this->fwTicket(2, 'Urgent', 'Closed', '2027-01-08 12:30:00', ['first_response_at' => '2027-01-11 05:30:00']);
        $this->fwHistory(2, 'Open', 'Closed', '2027-01-08 18:00:00');
        $this->fwTicket(3, 'Urgent', 'Closed', '2027-01-08 13:00:00');
        $this->fwHistory(3, 'Open', 'Closed', '2027-01-09 08:00:00');
        $this->fwTicket(4, 'High', 'Open', '2027-01-11 04:00:00');
        $this->fwTicket(5, 'Normal', 'Open', '2027-01-08 13:00:00', ['sla_escalated_at' => '2027-01-09 10:00:00']);
        $this->fwTicket(6, 'Whenever', 'Open', '2027-01-08 13:30:00');
        $this->fwTicket(7, 'High', 'Closed', '2027-01-04 05:00:00');
        $this->fwHistory(7, 'Open', 'Closed', '2027-01-04 06:00:00');
        $this->fwHistory(7, 'Closed', 'Open', '2027-01-05 07:00:00');
        $this->fwHistory(7, 'Open', 'Closed', '2027-01-06 12:00:00');
        $this->fwTicket(8, 'Urgent', 'Closed', '2027-01-04 04:00:00', ['updated_at' => '2027-01-10 09:00:00']);   // edited long after it was made: never used as the close
        $this->fwTicket(9, 'Urgent', 'Wait For Response', '2027-01-11 03:00:00');
        $this->fwHistory(9, 'Open', 'Wait For Response', '2027-01-11 03:30:00');
        $this->fwTicket(10, 'Urgent', 'Open', '2027-01-11 01:00:00');
        $this->fwHistory(10, 'Open', 'Closed', '2027-01-11 02:00:00');
        $this->fwHistory(10, 'Closed', 'Open', '2027-01-11 03:00:00');
        $this->fwTicket(11, 'Urgent', 'Closed', '2027-01-08 12:00:00', [], self::FW_OTHER);
        $this->fwHistory(11, 'Open', 'Closed', '2027-01-08 18:00:00');
    }
}
