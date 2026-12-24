<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Crm\CrmTicketController;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE ANSWER OF THE TICKETS SCREENS carries the working-hours due moment (owner's answer D17, Master Setup > Task priorities and deadlines > `tickets_working_hours`).
 *
 * The REAL `CrmTicketController` answers (`show` for one ticket, `index` for the list: the `slaDueAt`, `slaStatus`, `slaResponseHours` and `slaEscalatedAt` of every ticket), against the
 * in-memory database with the real tables the clock reads. Only the token step is replaced: the identity is organisation 10's. The route's rights are not what is proved here.
 *
 * THE WORLD. Organisation 10 (Kolkata, UTC+5:30) works Monday to Friday 09:00 to 18:00, Saturday and Sunday are off, no holiday. Its Urgent response time is 4 hours and its Normal one 24.
 * Weekdays checked with a calendar function: Fri 8 Jan 2027, Sat 9, Sun 10, Mon 11, Tue 12 January 2027. The tickets are made on Friday 8 Jan 2027 at 17:30 in Kolkata (12:00 UTC, the time
 * the database holds): on the plain clock the Urgent one is due that evening, Fri 21:30 Kolkata = 16:00 UTC, and in working hours Mon 11 Jan 12:30 Kolkata = 07:00 UTC.
 */
class TicketSlaAnswerTest extends TestCase
{
    private const T = 10;

    private PolicyStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-11 06:00:00');   // Mon 11 Jan 2027, 11:30 in Kolkata

        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        $this->store = new PolicyStore();
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($p) => (string) $p, $parts)), -1);

        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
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
        Schema::create('crm_tickets', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('legacy_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('ticket_no', 50)->nullable();
            $t->string('title', 255)->nullable();
            $t->unsignedBigInteger('organization_id')->nullable();
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            $t->unsignedBigInteger('asset_id')->nullable();
            $t->unsignedBigInteger('service_contract_id')->nullable();
            $t->string('status', 50)->default('Open');
            $t->string('priority', 50)->nullable();
            $t->string('severity', 50)->nullable();
            $t->string('category', 50)->nullable();
            $t->text('description')->nullable();
            $t->text('solution')->nullable();
            $t->decimal('hours', 8, 2)->nullable();
            $t->decimal('days', 8, 2)->nullable();
            $t->timestamp('first_response_at')->nullable();
            $t->timestamp('sla_escalated_at')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('crm_sla_policies', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('priority', 50);
            $t->decimal('response_hours', 8, 2);
            $t->unsignedBigInteger('escalate_to_user_id')->nullable();
            $t->boolean('auto_reassign_on_breach')->default(false);
            $t->unsignedBigInteger('sub_institute_id');
        });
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

        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
            DB::table('hrms_weekdays')->insert(['sub_institute_id' => self::T, 'day' => $day, 'day_type' => 'full']);
        }
        DB::table('hrms_weekdays')->insert([['sub_institute_id' => self::T, 'day' => 'Saturday', 'day_type' => 'weekend'], ['sub_institute_id' => self::T, 'day' => 'Sunday', 'day_type' => 'weekend']]);
        DB::table('crm_sla_policies')->insert([
            ['sub_institute_id' => self::T, 'priority' => 'Urgent', 'response_hours' => 4],
            ['sub_institute_id' => self::T, 'priority' => 'Normal', 'response_hours' => 24],
        ]);
        foreach ([
            ['id' => 1, 'sub_institute_id' => self::T, 'ticket_no' => 'T-1', 'title' => 'Printer', 'priority' => 'Urgent', 'created_at' => '2027-01-08 12:00:00', 'updated_at' => '2027-01-08 12:00:00'],
            ['id' => 2, 'sub_institute_id' => self::T, 'ticket_no' => 'T-2', 'title' => 'Login', 'priority' => 'Urgent', 'created_at' => '2027-01-08 12:30:00', 'updated_at' => '2027-01-08 12:30:00', 'first_response_at' => '2027-01-11 05:30:00'],
            ['id' => 3, 'sub_institute_id' => self::T, 'ticket_no' => 'T-3', 'title' => 'Invoice', 'priority' => 'Normal', 'created_at' => '2027-01-08 13:00:00', 'updated_at' => '2027-01-08 13:00:00'],
            ['id' => 4, 'sub_institute_id' => self::T, 'ticket_no' => 'T-4', 'title' => 'No policy', 'priority' => 'Whenever', 'created_at' => '2027-01-08 13:30:00', 'updated_at' => '2027-01-08 13:30:00'],
        ] as $ticket) {
            DB::table('crm_tickets')->insert($ticket);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rule(bool $on): void
    {
        $clean = (new TaskPrioritySlaArea())->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00', 'tickets_working_hours' => $on]);
        $this->store->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2027-01-01', '2027-01-01', null, 1);
    }

    /** The real controller, with the token step answered: organisation 10 is asking. */
    private function controller(): CrmTicketController
    {
        return new class extends CrmTicketController {
            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => 10, 'user_id' => 1, 'user' => null];
            }
        };
    }

    /** @return array<string, mixed> */
    private function show(int $id): array
    {
        $response = $this->controller()->show(Request::create('/api/crm/tickets/' . $id, 'GET'), $id);
        $this->assertSame(200, $response->getStatusCode());

        return $response->getData(true)['data'];
    }

    /** @return array<int, array<string, mixed>> the tickets of the list by id */
    private function listed(): array
    {
        $response = $this->controller()->index(Request::create('/api/crm/tickets', 'GET', ['per_page' => 50]));
        $this->assertSame(200, $response->getStatusCode());

        $out = [];
        foreach ($response->getData(true)['data']['items'] as $item) {
            $out[(int) $item['id']] = $item;
        }

        return $out;
    }

    // ── one ticket ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_ticket_answer_carries_the_working_hours_due_moment_when_the_switch_is_yes(): void
    {
        $this->rule(true);

        $answer = $this->show(1);

        // made Fri 8 Jan 17:30 in Kolkata: 30 minutes of Friday, then Mon 11 Jan 09:00 + 3 hours 30 minutes = 12:30 in Kolkata = 07:00 UTC; now is Mon 11:30 in Kolkata
        $this->assertSame('2027-01-11 07:00:00', $answer['slaDueAt']);
        $this->assertSame('within_sla', $answer['slaStatus']);
        $this->assertEquals(4, $answer['slaResponseHours'], 'a whole number of hours reads as 4 in the answer, as it always did');
        $this->assertNull($answer['slaEscalatedAt']);
    }

    public function test_the_same_ticket_answer_with_the_switch_at_no_is_the_plain_clocks_as_it_always_was(): void
    {
        $this->rule(false);

        $answer = $this->show(1);

        $this->assertSame('2027-01-08 16:00:00', $answer['slaDueAt']);
        $this->assertSame('breached', $answer['slaStatus'], 'on the plain clock it ran out on Friday evening');
        $this->assertEquals(4, $answer['slaResponseHours']);
    }

    public function test_with_no_rule_at_all_the_answer_is_the_plain_clocks(): void
    {
        $answer = $this->show(1);

        $this->assertEquals(['2027-01-08 16:00:00', 'breached', 4], [$answer['slaDueAt'], $answer['slaStatus'], $answer['slaResponseHours']]);
    }

    public function test_a_ticket_answered_in_time_in_working_hours_is_met_where_the_plain_clock_called_it_breached(): void
    {
        // ticket 2 was answered on Mon 11 Jan 05:30 UTC (11:00 in Kolkata), before its working-hours due moment of 07:30 UTC (13:00 in Kolkata, made at 18:00 Kolkata on Friday)
        $this->rule(true);
        $on = $this->show(2);
        $this->assertSame(['2027-01-11 07:30:00', 'met'], [$on['slaDueAt'], $on['slaStatus']]);

        $this->rule(false);
        $off = $this->show(2);
        $this->assertSame(['2027-01-08 16:30:00', 'breached'], [$off['slaDueAt'], $off['slaStatus']]);
    }

    // ── the list ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_answers_every_ticket_with_its_own_working_hours_due_moment(): void
    {
        $this->rule(true);

        $items = $this->listed();

        $this->assertSame([1, 2, 3, 4], array_keys($items));
        // ticket 1: made Fri 17:30 Kolkata, 4 hours: Mon 12:30 Kolkata (07:00 UTC)
        $this->assertSame(['2027-01-11 07:00:00', 'within_sla'], [$items[1]['slaDueAt'], $items[1]['slaStatus']]);
        // ticket 2: made Fri 18:00 Kolkata (exactly at closing: the clock starts Monday), 4 hours: Mon 13:00 Kolkata (07:30 UTC), answered Mon 11:00 Kolkata
        $this->assertSame(['2027-01-11 07:30:00', 'met'], [$items[2]['slaDueAt'], $items[2]['slaStatus']]);
        // ticket 3: made Fri 18:30 Kolkata (after closing), Normal: 24 working hours = 2 days 6 hours: Mon 9 hours, Tue 9 hours, the last 6 hours are Wed 13 Jan 09:00 to 15:00 Kolkata (09:30 UTC)
        $this->assertSame(['2027-01-13 09:30:00', 'within_sla'], [$items[3]['slaDueAt'], $items[3]['slaStatus']]);
        // ticket 4: no policy for its priority
        $this->assertSame([null, 'no_policy', null], [$items[4]['slaDueAt'], $items[4]['slaStatus'], $items[4]['slaResponseHours']]);
    }

    public function test_the_list_with_the_switch_at_no_is_every_ticket_on_the_plain_clock(): void
    {
        $this->rule(false);

        $items = $this->listed();

        $this->assertSame(['2027-01-08 16:00:00', '2027-01-08 16:30:00', '2027-01-09 13:00:00', null], array_column($items, 'slaDueAt'));
    }

    public function test_the_answer_keeps_every_key_it_always_had(): void
    {
        $this->rule(true);

        $answer = $this->show(1);

        foreach (['firstResponseAt', 'slaDueAt', 'slaStatus', 'slaResponseHours', 'slaEscalatedAt', 'ticketNo', 'priority', 'createdAt'] as $key) {
            $this->assertArrayHasKey($key, $answer);
        }
        $this->assertSame(['T-1', 'Urgent', '2027-01-08 12:00:00'], [$answer['ticketNo'], $answer['priority'], $answer['createdAt']], 'the ticket itself is untouched: only the due moment moved');
    }
}
