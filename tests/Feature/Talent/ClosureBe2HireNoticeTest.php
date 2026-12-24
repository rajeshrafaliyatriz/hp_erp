<?php

namespace Tests\Feature\Talent;

use App\Services\Events\EventRecorder;
use App\Services\Events\NotificationDispatcher;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Notifications\RecipientResolver;
use App\Services\Talent\OfferAcceptanceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\BuildsNotificationWorld;
use Tests\TestCase;

/**
 * T-C16 (closure run of 24 Dec 2026, track BE-2): "...and the team has been notified." is now TRUE.
 *
 * The candidate's own answer on the public offer link says "Thank you. Your acceptance has been recorded and the team has been notified." and nothing notified anybody. A hire made by
 * accepting an offer records `employee.hired` (EmployeeFactory), and that event is now ALSO read by the notification dispatcher: the new employee's REPORTING MANAGER and the
 * RECRUITER of the application are told, in the app only, "<name> accepted the offer and joins on <date>".
 *
 * WHAT RUNS HERE IS THE REAL CHAIN, end to end, on in-memory sqlite: the real OfferAcceptanceService and the real EmployeeFactory (only its invitation, which would e-mail the new person,
 * is replaced), the real event store, the real dispatcher, resolver, composer and sender, and the words from the migration that seeds them (it is read from the file, not copied). Nothing
 * is sent anywhere. Organisation 6421 and the person ids are sentinels.
 *
 * What is pinned: who is told and why; that nobody is told twice, or told in the wrong organisation, or when they are disabled or deleted; that a person added by hand through Add Employee is
 * NOT announced as "accepted the offer"; that no e-mail row is written even where the organisation's mail is open; and the exact words, with no e-mail address in them.
 */
class ClosureBe2HireNoticeTest extends TestCase
{
    use BuildsNotificationWorld;

    private const T = 6421;

    private const T2 = 6422;

    private const MANAGER = 41;

    private const RECRUITER = 42;

    private const BYSTANDER = 43;

    private EmployeeFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildNotificationTables();

        // the columns the real EmployeeFactory writes, on top of the minimal person table the notification world has
        Schema::table('tbluser', function ($t) {
            $t->string('middle_name')->nullable();
            $t->string('mobile')->nullable();
            $t->string('password')->nullable();
            $t->string('user_name')->nullable();
            $t->string('employee_no', 50)->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('allocated_standards')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
            $t->date('joined_date')->nullable();
            $t->unsignedBigInteger('reporting_manager_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('talent_offers', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->unsignedBigInteger('job_id')->nullable();
            $t->string('position')->nullable();
            $t->string('status')->nullable();
            $t->date('start_date')->nullable();
            $t->unsignedBigInteger('reportmanager')->nullable();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('mobile')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('recruiter_id')->nullable();
            $t->timestamps();
        });
        Schema::create('talent_offer_acceptances', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear')->nullable();
            $t->unsignedBigInteger('offer_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('decision')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decided_via')->nullable();
            $t->unsignedBigInteger('accepted_employee_id')->nullable();
            $t->string('candidate_email')->nullable();
            $t->text('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('role_key')->nullable();
        });
        Schema::create('talent_job_postings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->unsignedBigInteger('hiring_manager_id')->nullable();
        });
        Schema::create('s_user_jobrole', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('jobrole')->nullable();
            $t->softDeletes();
        });

        // The words, exactly as the migration seeds them.
        (require base_path('database/migrations/2027_01_27_100000_add_talent_hire_and_review_notification_templates.php'))->up();

        DB::table('tbluserprofilemaster')->insert(['id' => 7, 'sub_institute_id' => self::T, 'role_key' => 'employee']);
        DB::table('talent_job_postings')->insert(['id' => 1, 'sub_institute_id' => self::T, 'department_id' => null, 'title' => 'Full Stack Developer']);

        $this->addPerson(self::MANAGER, self::T, 'Kalpesh', 'Shah');
        $this->addPerson(self::RECRUITER, self::T, 'Priya', 'Nair');
        $this->addPerson(self::BYSTANDER, self::T, 'Bystander', 'Person');
        $this->addPerson(77, self::T2, 'Outsider', 'Elsewhere');

        // The REAL factory: only the invitation (which would e-mail the new person) is replaced.
        $this->factory = new class(app(EventRecorder::class)) extends EmployeeFactory {
            public function issueInvite(?string $email, ?int $tenantId = null, string $purpose = 'invite'): array
            {
                return ['delivered' => 'none', 'link' => null, 'error' => null, 'expires_hours' => 0, 'sent' => false];
            }
        };
    }

    /**
     * The candidate accepts an offer (or HR records it). Returns what the service answered.
     *
     * @param  array<string, mixed>  $offerOver
     * @param  array<string, mixed>  $applicationOver
     * @return array<string, mixed>
     */
    private function accept(array $offerOver = [], array $applicationOver = [], ?int $actor = null, string $via = 'candidate'): array
    {
        $application = (int) DB::table('talent_job_applications')->insertGetId($applicationOver + [
            'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'asha.patel@example.test', 'mobile' => '9999999999', 'status' => 'Offer',
            'recruiter_id' => self::RECRUITER, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $offerId = (int) DB::table('talent_offers')->insertGetId($offerOver + [
            'sub_institute_id' => self::T, 'application_id' => $application, 'job_id' => 1, 'position' => 'Full Stack Developer', 'status' => 'sent', 'start_date' => '2026-12-15',
            'reportmanager' => self::MANAGER,
        ]);
        $offer = (object) (array) DB::table('talent_offers')->where('id', $offerId)->first();

        return (new OfferAcceptanceService($this->factory))->accept($offer, self::T, '2026', $actor, $via);
    }

    /** @return list<int> the people who have a row in the inbox, in id order */
    private function told(string $channel = 'inapp'): array
    {
        return $this->inbox($channel)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    // ── who is told, and how ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_candidates_answer_tells_the_reporting_manager_and_the_recruiter_in_the_app_and_nobody_else(): void
    {
        $result = $this->accept();

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertTrue($result['created']);
        $events = $this->eventsOfType('employee.hired');
        $this->assertCount(1, $events);
        $payload = json_decode((string) $events[0]->payload, true);
        $this->assertSame('offer_acceptance', $payload['source'], 'the payload says it came from an accepted offer');
        $this->assertGreaterThan(0, (int) $payload['offer_id']);

        $this->assertSame(1, $this->deliverEvents(['employee.hired']));

        $rows = $this->inbox('inapp');
        $this->assertSame([self::MANAGER, self::RECRUITER], $this->told(), 'the reporting manager and the recruiter; not the new person, not a bystander');
        $byUser = $rows->keyBy('user_id');
        $this->assertSame('hire_reporting_manager', $byUser[self::MANAGER]->recipient_reason);
        $this->assertSame('hire_recruiter', $byUser[self::RECRUITER]->recipient_reason);
        foreach ($rows as $row) {
            $this->assertSame('Asha Patel accepted the offer', $row->subject);
            $this->assertSame('Asha Patel accepted the offer and joins on 15 Dec 2026.', $row->body);
            $this->assertNull($row->action_url);
            $this->assertSame((int) $events[0]->id, (int) $row->event_id);
            $this->assertSame('employee.hired', $row->event_type);
        }
        $this->assertSame('done', $this->ledgerStatus((int) $events[0]->id));
        $this->assertSame([], $this->told('email'), 'in the app only');
        $this->assertStringNotContainsString('asha.patel@example.test', (string) json_encode(DB::table('g2g_notification')->get()), 'no address in a notice');
    }

    public function test_the_same_notice_follows_when_hr_records_the_answer_on_the_candidates_behalf(): void
    {
        $result = $this->accept([], [], 28, 'hr');

        $this->assertTrue($result['ok']);
        $this->deliverEvents(['employee.hired']);

        $this->assertSame([self::MANAGER, self::RECRUITER], $this->told());
    }

    public function test_a_person_who_is_both_the_manager_and_the_recruiter_is_told_once(): void
    {
        $this->accept(['reportmanager' => self::MANAGER], ['recruiter_id' => self::MANAGER]);

        $this->deliverEvents(['employee.hired']);

        $this->assertSame([self::MANAGER], $this->told());

        // the resolver's own answer, which the inbox's unique key would hide: one entry, and the first reason wins
        $people = app(RecipientResolver::class)->forEvent(DB::table('g2g_event')->where('type', 'employee.hired')->first());
        $this->assertSame([['user_id' => self::MANAGER, 'reason' => 'hire_reporting_manager']], $people);
    }

    public function test_only_the_recruiter_is_told_when_the_hire_has_no_manager_and_only_the_manager_when_there_is_no_recruiter(): void
    {
        $this->accept(['reportmanager' => null], ['recruiter_id' => self::RECRUITER]);
        $this->deliverEvents(['employee.hired']);
        $this->assertSame([self::RECRUITER], $this->told());

        DB::table('g2g_notification')->delete();
        DB::table('g2g_event_delivery')->delete();
        DB::table('g2g_event')->delete();
        DB::table('talent_offer_acceptances')->delete();
        DB::table('tbluser')->where('email', 'asha.patel@example.test')->delete();

        $this->accept(['reportmanager' => self::MANAGER], ['recruiter_id' => null]);
        $this->deliverEvents(['employee.hired']);
        $this->assertSame([self::MANAGER], $this->told());
    }

    public function test_nobody_is_told_when_there_is_no_manager_and_no_recruiter_and_the_ledger_says_so(): void
    {
        $this->accept(['reportmanager' => null], ['recruiter_id' => null]);
        $eventId = (int) $this->eventsOfType('employee.hired')[0]->id;

        $this->deliverEvents(['employee.hired']);

        $this->assertSame([], $this->told());
        $this->assertSame('skipped', $this->ledgerStatus($eventId), '"nobody to tell" is not the same fact as "told everybody"');
    }

    public function test_a_manager_or_recruiter_who_is_disabled_deleted_or_in_another_organisation_is_not_told(): void
    {
        $this->addPerson(51, self::T, 'Disabled', 'Manager', 0);
        $this->addPerson(52, self::T, 'Deleted', 'Recruiter', 1, '2026-12-01 10:00:00');
        $result = $this->accept();
        $employee = (int) $result['employee_id'];

        // between the hire and the delivery, the people on the record changed
        DB::table('tbluser')->where('id', $employee)->update(['reporting_manager_id' => 51]);
        DB::table('talent_job_applications')->update(['recruiter_id' => 52]);
        $this->deliverEvents(['employee.hired']);
        $this->assertSame([], $this->told(), 'a disabled manager and a deleted recruiter are nobody');

        DB::table('g2g_notification')->delete();
        DB::table('g2g_event_delivery')->delete();
        DB::table('tbluser')->where('id', $employee)->update(['reporting_manager_id' => 77]);
        DB::table('talent_job_applications')->update(['recruiter_id' => 77]);
        $this->deliverEvents(['employee.hired']);
        $this->assertSame([], $this->told(), 'a person of another organisation is never told about this one\'s hire');
    }

    public function test_a_person_added_by_hand_is_not_announced_as_an_accepted_offer(): void
    {
        // What the Add Employee form records: no offer, no source. (It has no application, so no recruiter, and it never accepted anything.)
        $employee = (int) DB::table('tbluser')->insertGetId([
            'sub_institute_id' => self::T, 'first_name' => 'Direct', 'last_name' => 'Hire', 'email' => 'direct.hire@example.test', 'status' => 1,
            'reporting_manager_id' => self::MANAGER, 'joined_date' => '2026-12-20',
        ]);
        $eventId = app(EventRecorder::class)->record('employee.hired', self::T, 'employee', $employee, 28, ['email' => 'direct.hire@example.test', 'department_id' => null, 'jobrole_id' => null]);

        $this->deliverEvents(['employee.hired']);

        $this->assertSame([], $this->told());
        $this->assertSame('skipped', $this->ledgerStatus($eventId));
    }

    /**
     * The offer an `employee.hired` event names is looked up inside the event's own organisation, and so is its application: data that should not exist (an offer that points at another
     * organisation's application, an event that names another organisation's offer) must not hand this organisation's people to a stranger's record.
     */
    public function test_a_recruiter_is_read_from_the_offers_application_of_the_same_organisation_only(): void
    {
        $employee = (int) DB::table('tbluser')->insertGetId(['sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'x1@example.test', 'status' => 1, 'joined_date' => '2026-12-15']);
        // an offer of THIS organisation whose application belongs to ANOTHER one, and names a person of this organisation as recruiter
        $foreignApplication = (int) DB::table('talent_job_applications')->insertGetId(['sub_institute_id' => self::T2, 'first_name' => 'Foreign', 'last_name' => 'Candidate', 'email' => 'f@example.test', 'recruiter_id' => self::RECRUITER]);
        $offer = (int) DB::table('talent_offers')->insertGetId(['sub_institute_id' => self::T, 'application_id' => $foreignApplication, 'job_id' => 1, 'position' => 'P', 'status' => 'sent']);
        app(EventRecorder::class)->record('employee.hired', self::T, 'employee', $employee, null, ['email' => 'x1@example.test', 'department_id' => null, 'jobrole_id' => null, 'offer_id' => $offer, 'source' => 'offer_acceptance', 'via' => 'candidate']);

        $this->deliverEvents(['employee.hired']);

        $this->assertSame([], $this->told());
    }

    public function test_an_offer_of_another_organisation_names_nobody_here(): void
    {
        $employee = (int) DB::table('tbluser')->insertGetId(['sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Patel', 'email' => 'x2@example.test', 'status' => 1, 'joined_date' => '2026-12-15']);
        // an offer and its application, both of ANOTHER organisation, whose recruiter is a person of this one: the event of THIS organisation names that offer
        $application = (int) DB::table('talent_job_applications')->insertGetId(['sub_institute_id' => self::T2, 'first_name' => 'Foreign', 'last_name' => 'Candidate', 'email' => 'f2@example.test', 'recruiter_id' => self::RECRUITER]);
        $offer = (int) DB::table('talent_offers')->insertGetId(['sub_institute_id' => self::T2, 'application_id' => $application, 'job_id' => 1, 'position' => 'P', 'status' => 'sent']);
        app(EventRecorder::class)->record('employee.hired', self::T, 'employee', $employee, null, ['email' => 'x2@example.test', 'department_id' => null, 'jobrole_id' => null, 'offer_id' => $offer, 'source' => 'offer_acceptance', 'via' => 'candidate']);

        $this->deliverEvents(['employee.hired']);

        $this->assertSame([], $this->told());
    }

    public function test_a_hire_of_another_organisation_never_reaches_this_ones_people(): void
    {
        $result = $this->accept();
        // the event is rewritten as if it were another organisation's: the people are looked up inside the event's own organisation only
        DB::table('g2g_event')->where('type', 'employee.hired')->update(['sub_institute_id' => self::T2]);

        $this->deliverEvents(['employee.hired']);

        $this->assertTrue($result['ok']);
        $this->assertSame([], $this->told());
    }

    public function test_it_is_in_the_app_only_even_where_the_organisations_mail_is_open_and_nobody_is_told_twice(): void
    {
        DB::table('school_setup')->insert(['id' => self::T, 'outbound_email_enabled' => true]);
        $this->accept();
        $event = DB::table('g2g_event')->where('type', 'employee.hired')->first();
        $this->deliverEvents(['employee.hired']);

        $this->assertSame([self::MANAGER, self::RECRUITER], $this->told());
        $this->assertSame([], $this->told('email'), 'no e-mail template exists for this notice');

        // the same event handed over again (a retry): the ledger says done, nothing more is written
        app(NotificationDispatcher::class)->dispatch($event);
        $this->assertCount(2, $this->inbox());
    }

    // ── the words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_hire_with_no_start_date_says_so_in_plain_words(): void
    {
        $this->accept(['start_date' => null]);

        $this->deliverEvents(['employee.hired']);

        $this->assertSame('Asha Patel accepted the offer and joins on a date that is not set yet.', $this->inbox('inapp')->first()->body);
    }

    public function test_the_words_come_from_the_person_and_cannot_be_turned_into_template_code(): void
    {
        $this->accept([], ['first_name' => '{term:assessment}', 'last_name' => '{payload.email}']);

        $this->deliverEvents(['employee.hired']);

        $body = (string) $this->inbox('inapp')->first()->body;
        $this->assertStringContainsString('{term:assessment} {payload.email} accepted the offer', $body, 'a name is data: it is written as it is, never expanded');
        $this->assertStringNotContainsString('asha.patel@example.test', $body);
    }

    // ── the migration that seeds the words ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_migration_seeds_exactly_three_in_app_rows_can_run_twice_and_is_undone_by_down(): void
    {
        $migration = require base_path('database/migrations/2027_01_27_100000_add_talent_hire_and_review_notification_templates.php');
        $migration->up();   // a second time (setUp ran it once)

        $rows = DB::table('g2g_notification_template')->orderBy('event_type')->get();
        $this->assertSame(['employee.hired', 'performance.self_review_passed_on', 'performance.self_review_sent'], $rows->pluck('event_type')->all(), 'one row each: running it twice made no second row');
        foreach ($rows as $row) {
            $this->assertSame(['inapp', 'en', 1], [$row->channel, $row->locale, (int) $row->is_active], $row->event_type . ': in the app, in English, switched on');
            $this->assertNull($row->action_path);
        }

        DB::table('g2g_notification_template')->insert(['event_type' => 'leave.decided', 'channel' => 'inapp', 'locale' => 'en', 'subject' => 'x', 'body' => 'y', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $migration->down();

        $this->assertSame(['leave.decided'], DB::table('g2g_notification_template')->pluck('event_type')->all(), 'down() removes these three and nothing else');
    }
}
