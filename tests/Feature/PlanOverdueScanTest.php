<?php

namespace Tests\Feature;

use App\Services\Events\EventCatalogue;
use App\Services\Events\NotificationDispatcher;
use App\Services\Notifications\NotificationComposer;
use App\Support\Competency\PlanOverdue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\BuildsNotificationWorld;
use Tests\TestCase;

/**
 * A development plan that is past its due date tells somebody, once (PL5; owner decisions DEC15 = A "minimal notifications", DEC17 = "I do not know" whether the scheduler runs).
 *
 * The REAL command `competency:scan-overdue-plans` and the REAL notification chain (event recorder, recipient resolver, composer, sender, dispatcher) run on in-memory sqlite tables;
 * organisations 6501 and 6502 are sentinels. Which KIND of check this is: a feature test. It does NOT prove the scheduler runs anywhere (unknown, DEC17), that `events:react` delivers
 * on dev or live, or that the screen shows the inbox row: nothing here is scheduled and nothing is sent.
 *
 * What is pinned, and why:
 *  - an overdue plan records ONE event, with the facts the wording needs, no actor, and a second run records none (the unique key is the mechanism);
 *  - the rule: only an open plan (active / overdue, not finished, not on hold, not rejected) whose due date is strictly before today, for an active person of the same organisation;
 *  - a dry run writes nothing and prints what it would do; a real run stops, writing nothing, while the template is missing (the dispatcher would mark the event delivered with
 *    nothing sent and the key would stop it ever being emitted again);
 *  - the delivery: the person gets an inbox row, the approver only while the plan still waits for approval, nobody when the plan stopped being overdue before delivery, nobody from
 *    another organisation; in-app only, no e-mail row even when the organisation is allowed e-mail;
 *  - the wording the template reads is exactly what the emitter writes.
 */
class PlanOverdueScanTest extends TestCase
{
    use BuildsNotificationWorld;

    private const T = 6501;

    private const T2 = 6502;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildNotificationTables();
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status', 30)->default('active');
            $t->string('approval_status', 30)->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $this->addPerson(63, self::T, 'Asha', 'Rao');
        $this->addPerson(42, self::T, 'Rajesh', 'Rafaliya');
        $this->addPerson(77, self::T2, 'Other', 'Org');
        $this->seedTemplate(PlanOverdue::template());
    }

    /** @param array<string, mixed> $extra */
    private function plan(string $title, ?int $daysAgo, array $extra = []): int
    {
        // $extra first: with `+` the LEFT array wins, so a status or a person given by the test must come before the defaults
        return (int) DB::table('s_competency_development_plans')->insertGetId($extra + [
            'sub_institute_id' => self::T,
            'title' => $title,
            'user_id' => 63,
            'status' => 'active',
            'due_date' => $daysAgo === null ? null : now()->subDays($daysAgo)->toDateString(),
        ]);
    }

    private function key(int $planId, int $daysAgo, int $tenant = self::T): string
    {
        return 'development_plan.overdue:' . $tenant . ':' . $planId . ':' . now()->subDays($daysAgo)->toDateString();
    }

    public function test_an_overdue_plan_records_one_event_and_a_second_run_records_none(): void
    {
        $id = $this->plan('Learn Python', 45, ['approval_status' => 'pending_approval', 'approver_id' => 42]);

        Artisan::call('competency:scan-overdue-plans', ['--within-days' => 0]);
        Artisan::call('competency:scan-overdue-plans', ['--within-days' => 0]);

        $events = $this->eventsOfType('development_plan.overdue');
        $this->assertCount(1, $events, 'run twice, one event');
        $event = $events[0];
        $this->assertSame([$this->key($id, 45)], $this->eventKeys('development_plan.overdue'));
        $this->assertSame(self::T, (int) $event->sub_institute_id);
        $this->assertSame('development_plan', $event->entity_type);
        $this->assertSame($id, (int) $event->entity_id);
        $this->assertNull($event->actor_id, 'the passage of time is not somebody\'s action');

        $payload = json_decode((string) $event->payload, true);
        $this->assertSame($id, $payload['plan_id']);
        $this->assertSame(63, $payload['user_id']);
        $this->assertSame('Learn Python', $payload['plan_title']);
        $this->assertSame('Asha Rao', $payload['person_name']);
        $this->assertSame(now()->subDays(45)->toDateString(), $payload['due_date']);
        $this->assertSame(now()->subDays(45)->format('j M Y'), $payload['due_date_label']);
        $this->assertSame(45, $payload['days_overdue']);
        $this->assertSame('pending_approval', $payload['approval_status']);
        $this->assertSame(42, $payload['approver_id']);
        $this->assertContains($event->type, \App\Services\Events\NotificationDispatcher::NOTIFIES);
    }

    public function test_only_an_open_plan_past_its_due_date_for_an_active_person_of_the_same_organisation_is_announced(): void
    {
        $yes = [
            'active' => $this->plan('Active', 10),
            'status overdue' => $this->plan('Stored as overdue', 400, ['status' => 'overdue']),
            'waiting for approval' => $this->plan('Waiting', 3, ['approval_status' => 'pending_approval', 'approver_id' => 42]),
            'approved' => $this->plan('Approved', 3, ['approval_status' => 'approved', 'approver_id' => 42]),
        ];
        $no = [
            'completed' => $this->plan('Completed', 10, ['status' => 'completed']),
            'finished (completed_at)' => $this->plan('Finished', 10, ['completed_at' => now()->subDay()->toDateTimeString()]),
            'on hold' => $this->plan('On hold', 10, ['status' => 'on_hold']),
            'cancelled' => $this->plan('Cancelled', 10, ['status' => 'cancelled']),
            'unknown status' => $this->plan('Unknown', 10, ['status' => 'archived']),
            'rejected' => $this->plan('Rejected', 10, ['approval_status' => 'rejected', 'approver_id' => 42]),
            'due today' => $this->plan('Due today', 0),
            'due tomorrow' => $this->plan('Due tomorrow', -1),
            'no due date' => $this->plan('No date', null),
            'deleted' => $this->plan('Deleted', 10, ['deleted_at' => now()->toDateTimeString()]),
            'no person' => $this->plan('No person', 10, ['user_id' => null]),
            'person from another organisation' => $this->plan('Wrong org person', 10, ['user_id' => 77]),
        ];
        $this->addPerson(80, self::T, 'Left', 'Company', 0);
        $this->addPerson(81, self::T, 'Gone', 'Person', 1, now()->toDateTimeString());
        $no['person disabled'] = $this->plan('Disabled', 10, ['user_id' => 80]);
        $no['person deleted'] = $this->plan('Soft deleted person', 10, ['user_id' => 81]);

        Artisan::call('competency:scan-overdue-plans', ['--within-days' => 0]);

        $recorded = DB::table('g2g_event')->pluck('entity_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $expected = array_values($yes);
        sort($expected);
        $this->assertSame($expected, $recorded, 'exactly the open, overdue plans of active people: ' . json_encode(array_keys($yes)) . ' and none of ' . json_encode(array_keys($no)));

        // the pure rule and the query agree on every row that has an active person of the organisation
        $today = now()->toDateString();
        foreach (DB::table('s_competency_development_plans')->whereIn('user_id', [63])->whereNull('deleted_at')->get() as $row) {
            $this->assertSame(
                in_array((int) $row->id, $yes, true),
                PlanOverdue::isOverdue($row->status, $row->approval_status, (string) $row->due_date, $row->completed_at, $today),
                "the rule for plan '{$row->title}'"
            );
        }
    }

    public function test_a_dry_run_writes_nothing_says_what_it_would_do_and_knows_what_is_already_recorded(): void
    {
        $a = $this->plan('Learn Python', 20);
        $this->plan('Learn SQL', 5);

        $before = [DB::table('g2g_event')->count(), DB::table('g2g_notification')->count()];
        $exit = Artisan::call('competency:scan-overdue-plans', ['--dry-run' => true, '--within-days' => 0]);
        $out = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertSame($before, [DB::table('g2g_event')->count(), DB::table('g2g_notification')->count()], 'a dry run records nothing');
        $this->assertStringContainsString('2 event(s) would be emitted, 0 already known', $out);
        $this->assertStringContainsString('The development plan "Learn Python" for Asha Rao was due on ' . now()->subDays(20)->format('j M Y') . ' and is not complete.', $out);

        // one plan is recorded for real; the dry run now says so truthfully
        DB::table('g2g_event')->insert([
            'event_uuid' => 'x', 'type' => 'development_plan.overdue', 'sub_institute_id' => self::T, 'entity_type' => 'development_plan', 'entity_id' => $a,
            'payload' => '{}', 'idempotency_key' => $this->key($a, 20), 'occurred_at' => 'x', 'recorded_at' => 'x',
        ]);
        Artisan::call('competency:scan-overdue-plans', ['--dry-run' => true, '--within-days' => 0]);
        $this->assertStringContainsString('1 event(s) would be emitted, 1 already known', Artisan::output());
    }

    public function test_with_no_option_a_run_announces_only_plans_that_fell_due_in_the_last_30_days_never_a_backlog(): void
    {
        $recent = $this->plan('Recent', 5);
        $edge = $this->plan('Edge', 30);
        $old = $this->plan('Old', 200);

        Artisan::call('competency:scan-overdue-plans', ['--tenant' => self::T]);

        $keys = $this->eventKeys('development_plan.overdue');
        $this->assertContains($this->key($recent, 5), $keys);
        $this->assertContains($this->key($edge, 30), $keys, 'a plan that fell due exactly 30 days ago is inside the default window');
        $this->assertNotContains($this->key($old, 200), $keys, 'the default window is 30 days: the first scheduled run must not announce a months-old backlog');
    }

    public function test_the_tenant_option_and_the_window_option_limit_a_run(): void
    {
        $this->addPerson(78, self::T2, 'Second', 'Org');
        $mine = $this->plan('Mine', 10);
        $this->plan('Theirs', 10, ['sub_institute_id' => self::T2, 'user_id' => 78]);

        Artisan::call('competency:scan-overdue-plans', ['--tenant' => self::T, '--within-days' => 0]);
        $this->assertSame([$this->key($mine, 10)], $this->eventKeys('development_plan.overdue'), 'only the organisation asked for');

        DB::table('g2g_event')->delete();
        $recent = $this->plan('Recent', 5);
        $old = $this->plan('Old', 200);
        Artisan::call('competency:scan-overdue-plans', ['--tenant' => self::T, '--within-days' => 30]);
        $out = Artisan::output();
        $this->assertSame($this->sorted([$this->key($mine, 10), $this->key($recent, 5)]), $this->eventKeys('development_plan.overdue'), 'the plan due 200 days ago is left out of a 30-day run');
        $this->assertStringContainsString('1 left out as due more than 30 day(s) ago', $out);
        $this->assertNotContains($this->key($old, 200), $this->eventKeys('development_plan.overdue'));

        $this->assertSame(1, Artisan::call('competency:scan-overdue-plans', ['--tenant' => 'abc']));
    }

    public function test_a_real_run_refuses_to_record_while_the_template_is_missing_and_a_dry_run_only_warns(): void
    {
        DB::table('g2g_notification_template')->delete();
        $this->plan('Learn Python', 20);

        $exit = Artisan::call('competency:scan-overdue-plans', ['--within-days' => 0]);
        $this->assertSame(1, $exit);
        $this->assertSame(0, DB::table('g2g_event')->count(), 'nothing recorded: the event would be delivered with nothing sent and could never be recorded again');
        $this->assertStringContainsString('template for development_plan.overdue is missing', Artisan::output());

        $this->assertSame(0, Artisan::call('competency:scan-overdue-plans', ['--dry-run' => true, '--within-days' => 0]));
        $this->assertStringContainsString('1 event(s) would be emitted', Artisan::output());
    }

    public function test_the_person_is_told_and_the_approver_only_while_the_plan_waits_for_approval(): void
    {
        $waiting = $this->plan('Waiting plan', 12, ['approval_status' => 'pending_approval', 'approver_id' => 42]);
        $approved = $this->plan('Approved plan', 11, ['approval_status' => 'approved', 'approver_id' => 42, 'user_id' => 63]);
        $own = $this->plan('Own approver', 10, ['approval_status' => 'pending_approval', 'approver_id' => 63]);

        Artisan::call('competency:scan-overdue-plans', ['--within-days' => 0]);
        $handled = $this->deliverEvents(['development_plan.overdue']);

        $this->assertSame(3, $handled);
        $rows = $this->inbox('inapp');
        $byEvent = [];
        foreach ($rows as $row) {
            $byEvent[(int) $row->event_id][] = $row->user_id . ':' . $row->recipient_reason;
        }
        $eventOf = fn (int $planId) => (int) DB::table('g2g_event')->where('entity_id', $planId)->value('id');

        $this->assertEqualsCanonicalizing(['42:development_plan_approver', '63:development_plan_owner'], $byEvent[$eventOf($waiting)], 'waiting for approval: the person and the approver');
        $this->assertSame(['63:development_plan_owner'], $byEvent[$eventOf($approved)], 'already approved: the person only');
        $this->assertSame(['63:development_plan_owner'], $byEvent[$eventOf($own)], 'a person who is their own approver is told once');

        $mine = $rows->firstWhere('event_id', $eventOf($waiting));
        $this->assertSame('Development Plan overdue: Waiting plan', $mine->subject);
        $this->assertSame(
            "The Development Plan \"Waiting plan\" for Asha Rao was due on " . now()->subDays(12)->format('j M Y') . " and is not complete.\n\nOpen the plan to see what is left.",
            $mine->body
        );
        $this->assertNull($mine->action_url);
        $this->assertSame('done', $this->ledgerStatus($eventOf($waiting)));
        $this->assertSame(0, $this->inbox('email')->count(), 'in-app only');
    }

    public function test_a_plan_that_stopped_being_overdue_before_delivery_tells_nobody_and_another_organisations_approver_is_never_told(): void
    {
        $closed = $this->plan('Closed meanwhile', 12, ['approval_status' => 'pending_approval', 'approver_id' => 42]);
        $moved = $this->plan('Date moved', 12);
        $foreign = $this->plan('Foreign approver', 12, ['approval_status' => 'pending_approval', 'approver_id' => 77]);

        Artisan::call('competency:scan-overdue-plans', ['--within-days' => 0]);
        DB::table('s_competency_development_plans')->where('id', $closed)->update(['status' => 'completed']);
        DB::table('s_competency_development_plans')->where('id', $moved)->update(['due_date' => now()->addDays(30)->toDateString()]);
        $this->deliverEvents(['development_plan.overdue']);

        $eventOf = fn (int $planId) => (int) DB::table('g2g_event')->where('entity_id', $planId)->value('id');
        $this->assertSame('skipped', $this->ledgerStatus($eventOf($closed)), 'the plan was finished: skipped, not "done"');
        $this->assertSame('skipped', $this->ledgerStatus($eventOf($moved)), 'the due date moved to the future: skipped');
        $this->assertSame([], $this->inbox('inapp')->where('event_id', $eventOf($closed))->all());
        $this->assertSame([], $this->inbox('inapp')->where('event_id', $eventOf($moved))->all());
        $this->assertSame(['63'], $this->inbox('inapp')->where('event_id', $eventOf($foreign))->pluck('user_id')->map(fn ($v) => (string) $v)->all(), 'the approver of another organisation is not told');
    }

    public function test_no_mail_is_attempted_even_when_the_organisation_is_allowed_e_mail(): void
    {
        $this->plan('Learn Python', 20);
        DB::table('school_setup')->insert(['id' => self::T, 'outbound_email_enabled' => true]);

        Artisan::call('competency:scan-overdue-plans', ['--within-days' => 0]);
        $this->deliverEvents(['development_plan.overdue']);

        $this->assertSame(1, $this->inbox('inapp')->count());
        $this->assertSame(0, $this->inbox('email')->count(), 'no e-mail claim row: the send path claims one BEFORE it sends, so none means no attempt');
        $eventId = (int) DB::table('g2g_event')->value('id');
        $this->assertNull(app(NotificationComposer::class)->compose(DB::table('g2g_event')->find($eventId), 'email', self::T), 'there is no e-mail template for this event');
    }

    public function test_the_template_reads_only_keys_the_emitter_writes_and_the_catalogue_is_coherent(): void
    {
        $this->plan('Learn Python', 20, ['approval_status' => 'pending_approval', 'approver_id' => 42]);
        Artisan::call('competency:scan-overdue-plans', ['--within-days' => 0]);
        $payload = json_decode((string) DB::table('g2g_event')->value('payload'), true);

        preg_match_all('/\{payload\.([a-z0-9_]+)\}/i', PlanOverdue::SUBJECT . ' ' . PlanOverdue::BODY, $m);
        $read = array_unique($m[1]);
        sort($read);
        $declared = PlanOverdue::PAYLOAD_KEYS;
        sort($declared);
        $this->assertSame($declared, $read, 'PAYLOAD_KEYS names exactly what the template reads');
        foreach ($read as $key) {
            $this->assertArrayHasKey($key, $payload);
            $this->assertNotSame('', trim((string) $payload[$key]), "payload key {$key} is not blank");
        }

        $this->assertSame([], EventCatalogue::assertInvariants());
        $this->assertTrue((new NotificationDispatcher(app(\App\Services\Notifications\RecipientResolver::class), app(\App\Services\Notifications\NotificationSender::class)))->handles('development_plan.overdue'));
    }

    /** @param list<string> $keys @return list<string> */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }
}
