<?php

namespace Tests\Feature;

use App\Services\Events\EventCatalogue;
use App\Services\Notifications\NotificationComposer;
use App\Support\Competency\RatingRequested;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\BuildsNotificationWorld;
use Tests\TestCase;

/**
 * The person asked to rate somebody is told when the assessment is launched (PL5; owner decision DEC15 = A "minimal notifications: ... rating requested").
 *
 * `RatingRequested::announce($assessmentId, $launcherId)` is the one call the lead adds to `AssessmentController::store` (that controller is not this track's file, so THIS TEST
 * CALLS announce() DIRECTLY and does not prove the controller calls it). The REAL notification chain delivers the event on in-memory sqlite; organisation 6521 is a sentinel.
 * Which KIND of check this is: a feature test. It does not prove the scheduler or `events:react` runs anywhere, and it sends nothing.
 *
 * What is pinned, and why:
 *  - launching with an assessor records ONE event (the launcher as actor, the facts the wording needs) and a second call records none;
 *  - nothing is recorded for an assessment with no assessor, one already finished, an assessor who is disabled or belongs to another organisation, a deleted assessment, or while the
 *    template is missing; and announce() never throws, whatever is wrong with the store (it runs inside a request that must succeed on its own);
 *  - the delivery: the assessor gets an in-app row, "yourself" when they are rating themselves, the person being assessed gets nothing, nobody when the assessment finished or changed
 *    assessor before delivery; no e-mail row;
 *  - the wording the template reads is exactly what the emitter writes.
 */
class RatingRequestedNotificationTest extends TestCase
{
    use BuildsNotificationWorld;

    private const T = 6521;

    private const T2 = 6522;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildNotificationTables();
        Schema::create('s_competency_assessments', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('assessor_id')->nullable();
            $t->string('status', 30)->default('open');
            $t->date('due_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        $this->addPerson(63, self::T, 'Asha', 'Rao');
        $this->addPerson(42, self::T, 'Rajesh', 'Rafaliya');
        $this->addPerson(28, self::T, 'Admin', 'User');
        $this->addPerson(77, self::T2, 'Other', 'Org');
        $this->seedTemplate(RatingRequested::template());
    }

    /** @param array<string, mixed> $extra */
    private function assessment(string $title, array $extra = []): int
    {
        // $extra first: with `+` the LEFT array wins
        return (int) DB::table('s_competency_assessments')->insertGetId($extra + [
            'sub_institute_id' => self::T, 'title' => $title, 'user_id' => 63, 'assessor_id' => 42, 'status' => 'open', 'due_date' => '2026-12-31',
        ]);
    }

    public function test_launching_with_an_assessor_records_one_event_and_a_second_call_records_none(): void
    {
        $id = $this->assessment('Q4 skills review');

        $first = RatingRequested::announce($id, 28);
        $second = RatingRequested::announce($id, 28);

        $this->assertNotNull($first);
        $this->assertNull($second, 'announced twice, one event');
        $events = $this->eventsOfType('assessment.requested');
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertSame($first, (int) $event->id);
        $this->assertSame('assessment.requested:' . self::T . ':' . $id . ':42', $event->idempotency_key);
        $this->assertSame(self::T, (int) $event->sub_institute_id);
        $this->assertSame('assessment', $event->entity_type);
        $this->assertSame($id, (int) $event->entity_id);
        $this->assertSame(28, (int) $event->actor_id, 'the person who launched it');
        $payload = json_decode((string) $event->payload, true);
        $this->assertSame($id, $payload['assessment_id']);
        $this->assertSame(42, $payload['assessor_id']);
        $this->assertSame(63, $payload['user_id']);
        $this->assertSame('Q4 skills review', $payload['assessment_title']);
        $this->assertSame('Asha Rao', $payload['rating_for']);
        $this->assertSame('31 Dec 2026', $payload['due_label']);
    }

    public function test_nothing_is_recorded_when_nobody_is_asked_and_announce_never_throws(): void
    {
        $this->addPerson(80, self::T, 'Left', 'Company', 0);
        $none = [
            'no assessor' => $this->assessment('A', ['assessor_id' => null]),
            'already finished' => $this->assessment('B', ['status' => 'completed']),
            'assessor from another organisation' => $this->assessment('C', ['assessor_id' => 77]),
            'assessor disabled' => $this->assessment('D', ['assessor_id' => 80]),
            'deleted' => $this->assessment('E', ['deleted_at' => now()->toDateTimeString()]),
        ];

        foreach ($none as $label => $id) {
            $this->assertNull(RatingRequested::announce($id, 28), $label);
        }
        $this->assertNull(RatingRequested::announce(999999, 28), 'no such assessment');
        $this->assertSame(0, DB::table('g2g_event')->count());

        DB::table('g2g_notification_template')->delete();
        $this->assertNull(RatingRequested::announce($this->assessment('F'), 28), 'the template is missing: it would be delivered with nothing sent and could never be recorded again');
        $this->assertSame(0, DB::table('g2g_event')->count());

        $this->seedTemplate(RatingRequested::template());
        Schema::drop('g2g_event');
        $this->assertNull(RatingRequested::announce($this->assessment('G'), 28), 'a broken event store must not break the launch');
    }

    public function test_the_assessor_is_told_the_person_assessed_is_not_and_a_notice_that_stopped_being_true_reaches_nobody(): void
    {
        $other = $this->assessment('Review of Asha');
        $self = $this->assessment('Self review', ['user_id' => 63, 'assessor_id' => 63]);
        $finished = $this->assessment('Finished meanwhile');
        $handed = $this->assessment('Handed over meanwhile');
        foreach ([$other, $self, $finished, $handed] as $id) {
            $this->assertNotNull(RatingRequested::announce($id, 28));
        }
        DB::table('s_competency_assessments')->where('id', $finished)->update(['status' => 'completed']);
        DB::table('s_competency_assessments')->where('id', $handed)->update(['assessor_id' => 28]);
        DB::table('school_setup')->insert(['id' => self::T, 'outbound_email_enabled' => true]);

        $this->assertSame(4, $this->deliverEvents(['assessment.requested']));

        $eventOf = fn (int $id) => (int) DB::table('g2g_event')->where('entity_id', $id)->value('id');
        $rows = $this->inbox('inapp');
        $this->assertCount(2, $rows, 'the finished one and the handed-over one tell nobody');
        $byEvent = $rows->keyBy('event_id');

        $a = $byEvent[$eventOf($other)];
        $this->assertSame(42, (int) $a->user_id, 'the assessor, not the person being assessed (63)');
        $this->assertSame('assessor', $a->recipient_reason);
        $this->assertSame('Assessment requested: Review of Asha', $a->subject);
        $this->assertSame("You have been asked to rate Asha Rao in the Assessment \"Review of Asha\".\n\nDue date: 31 Dec 2026.", $a->body);
        $this->assertNull($a->action_url);

        $b = $byEvent[$eventOf($self)];
        $this->assertSame(63, (int) $b->user_id);
        $this->assertStringContainsString('asked to rate yourself in the', $b->body);

        $this->assertSame('skipped', $this->ledgerStatus($eventOf($finished)));
        $this->assertSame('skipped', $this->ledgerStatus($eventOf($handed)), 'the assessor changed: the old assessor is not asked');
        $this->assertSame(0, $this->inbox('email')->count(), 'no e-mail claim row even though the organisation is allowed e-mail');
        $this->assertNull(app(NotificationComposer::class)->compose(DB::table('g2g_event')->find($eventOf($other)), 'email', self::T), 'there is no e-mail template for this event');
    }

    public function test_a_missing_due_date_reads_as_not_set_and_the_template_reads_only_keys_the_emitter_writes(): void
    {
        $id = $this->assessment('No date', ['due_date' => null]);
        RatingRequested::announce($id, 28);
        $payload = json_decode((string) DB::table('g2g_event')->value('payload'), true);

        $this->assertSame('not set', $payload['due_label']);

        preg_match_all('/\{payload\.([a-z0-9_]+)\}/i', RatingRequested::SUBJECT . ' ' . RatingRequested::BODY, $m);
        $read = array_unique($m[1]);
        sort($read);
        $declared = RatingRequested::PAYLOAD_KEYS;
        sort($declared);
        $this->assertSame($declared, $read, 'PAYLOAD_KEYS names exactly what the template reads');
        foreach ($read as $key) {
            $this->assertNotSame('', trim((string) ($payload[$key] ?? '')), "payload key {$key} is written and not blank");
        }

        $this->assertSame([], EventCatalogue::assertInvariants());
    }
}
