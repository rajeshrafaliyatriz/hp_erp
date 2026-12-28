<?php

namespace Tests\Unit\Events;

use App\Domain\Communication\Registry\MessageTypes;
use App\Services\Events\EventCatalogue;
use App\Services\Events\NotificationDispatcher;
use App\Services\Talent\InterviewNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The two notices of the interviewer programme (wave 3, 26 Dec 2026, slice S6) are declared the way the event catalogue demands, and the lists, the words and the payload agree with each other. What
 * each does (who is told, when, in which words) is pinned by InterviewNoticeResolverTest, InterviewPanelNoticeTest and InterviewSweepTest; this file is the cross-check of the LISTS, which is what drifts
 * first when somebody adds an event to one list and forgets another:
 *
 *   - NotificationDispatcher::NOTIFIES lists both, the catalogue (SHIPPED) names the dispatcher as their reactor and nothing else, and no deferral (NOT_NOTIFIED / NOT_SHIPPED) contradicts it;
 *   - the pinned seven `recruitment.*` workflow events are untouched: the `talent.` prefix is why (decision D11);
 *   - every `{payload.x}` of the words the migration seeds is a key the payload carries (a placeholder nothing fills reads as an em dash to a person), and the rows are in-app only;
 *   - the migration runs twice to the same two rows and its `down()` removes exactly those two;
 *   - the Communication registry lists both as in-app messages.
 */
class InterviewNoticeConsistencyTest extends TestCase
{
    private const EVENTS = ['talent.interview_panel_notice', 'talent.interview_feedback_due'];

    private const MIGRATION = 'database/migrations/2027_02_04_140000_add_interview_notice_templates.php';

    private function templates(): void
    {
        Schema::create('g2g_notification_template', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('locale', 10)->default('en');
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_path', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['event_type', 'channel', 'locale'], 'g2g_tpl_unique');
        });
    }

    public function test_the_catalogue_is_coherent_and_names_the_dispatcher_as_the_only_reactor_of_each_notice(): void
    {
        $this->assertSame([], EventCatalogue::assertInvariants());

        foreach (self::EVENTS as $event) {
            $this->assertContains($event, NotificationDispatcher::NOTIFIES, "{$event} is notified");
            $this->assertSame(['NotificationDispatcher' => EventCatalogue::REACTOR], EventCatalogue::SHIPPED[$event] ?? null, "{$event}: the dispatcher, a reactor, and nobody else");
            $this->assertArrayNotHasKey($event, EventCatalogue::NOT_NOTIFIED);
            $this->assertArrayNotHasKey($event, EventCatalogue::NOT_SHIPPED);
            $this->assertTrue(app(NotificationDispatcher::class)->handles($event));
            $this->assertContains($event, app(NotificationDispatcher::class)->handledTypes(), "{$event}: one of the types `events:react` asks the event store for");
        }

        $this->assertSame(InterviewNotices::PANEL_EVENT, self::EVENTS[0]);
        $this->assertSame(InterviewNotices::DUE_EVENT, self::EVENTS[1]);
    }

    public function test_the_seven_recruitment_workflow_events_are_still_exactly_seven_and_none_is_notified(): void
    {
        $recruitment = array_values(array_filter(array_keys(EventCatalogue::SHIPPED), fn (string $type) => str_starts_with($type, 'recruitment.')));

        $this->assertCount(7, $recruitment, 'the interviewer programme added nothing to the recruitment family');

        foreach ($recruitment as $type) {
            $this->assertNotContains($type, NotificationDispatcher::NOTIFIES);
        }

        foreach (self::EVENTS as $event) {
            $this->assertStringStartsWith('talent.', $event, 'the prefix that keeps them out of the pinned family');
        }
    }

    public function test_every_placeholder_of_the_seeded_words_is_a_key_the_payload_carries_and_the_rows_are_in_app_only(): void
    {
        $this->templates();
        (require base_path(self::MIGRATION))->up();

        $rows = DB::table('g2g_notification_template')->get()->keyBy('event_type');
        $this->assertSame(self::EVENTS, array_values(array_intersect(array_keys($rows->all()), self::EVENTS)));
        $this->assertCount(2, $rows);

        $facts = array_keys(InterviewNotices::facts((object) ['id' => 1, 'applicant_id' => null, 'job_id' => null, 'interview_date' => '2027-03-10', 'time' => '10:30'], 6));
        $panel = array_merge($facts, ['participant_id', 'change'], array_keys(InterviewNotices::words('assigned', [])));
        $due = array_merge($facts, ['participant_id', 'late_hours', 'ended_label', 'reminder_no']);

        foreach ([self::EVENTS[0] => $panel, self::EVENTS[1] => $due] as $event => $carried) {
            $row = $rows[$event];
            preg_match_all('/\{payload\.([a-z0-9_]+)\}/i', $row->subject . ' ' . $row->body . ' ' . $row->action_path, $m);

            $this->assertNotSame([], $m[1], "{$event} reads something of the payload");
            foreach (array_unique($m[1]) as $key) {
                $this->assertContains($key, $carried, "{$event}: {payload.{$key}} is filled by nothing the notice carries");
            }

            $this->assertSame(['inapp', 'en', 1], [$row->channel, $row->locale, (int) $row->is_active], $event);
            $this->assertSame('/module/talent-management/my-interviews', $row->action_path, 'the real, static address of My interviews');
            $this->assertStringNotContainsString('{term:', $row->subject . $row->body, 'no terminology placeholder: the words are the same everywhere');
            $this->assertStringNotContainsString('!', $row->subject . $row->body, 'plain, no exclamation mark');
        }

        $this->assertSame([], DB::table('g2g_notification_template')->where('channel', '!=', 'inapp')->pluck('event_type')->all(), 'no e-mail row: an employee is told in the app only');
        $this->assertStringContainsString('{payload.headline}', $rows[self::EVENTS[0]]->subject, 'the four sentences of the panel notice come from one function, pinned by a test');
        $this->assertStringContainsString('{payload.message}', $rows[self::EVENTS[0]]->body);
        $this->assertStringContainsString('is waiting', $rows[self::EVENTS[1]]->body);
    }

    public function test_the_migration_runs_twice_to_the_same_rows_never_touches_another_event_and_down_removes_exactly_its_two(): void
    {
        $this->templates();
        DB::table('g2g_notification_template')->insert(['event_type' => 'employee.hired', 'channel' => 'inapp', 'locale' => 'en', 'subject' => 'kept', 'body' => 'kept', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('g2g_notification_template')->insert(['event_type' => self::EVENTS[1], 'channel' => 'email', 'locale' => 'en', 'subject' => 'an e-mail row somebody added', 'body' => 'kept', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $migration = require base_path(self::MIGRATION);
        $migration->up();
        $migration->up();

        $this->assertSame(4, DB::table('g2g_notification_template')->count(), 'two rows made once, and the two that were there');
        $this->assertSame('kept', DB::table('g2g_notification_template')->where('event_type', 'employee.hired')->value('subject'));

        $migration->down();

        $left = DB::table('g2g_notification_template')->orderBy('id')->get(['event_type', 'channel'])->map(fn ($r) => $r->event_type . '/' . $r->channel)->all();
        $this->assertSame(['employee.hired/inapp', 'talent.interview_feedback_due/email'], $left, 'only the two in-app rows of this migration are gone');
    }

    public function test_a_host_without_the_template_table_runs_and_reverses_the_migration_without_a_word(): void
    {
        $migration = require base_path(self::MIGRATION);

        $migration->up();
        $migration->down();

        $this->assertFalse(Schema::hasTable('g2g_notification_template'));
    }

    public function test_the_communication_registry_lists_both_as_in_app_messages(): void
    {
        $this->templates();
        (require base_path(self::MIGRATION))->up();
        MessageTypes::forget();

        foreach (self::EVENTS as $event) {
            $type = MessageTypes::find($event);
            $this->assertNotNull($type, "{$event} is a message type of Platform Services > Communication");
            $this->assertSame(['inapp'], $type->channels, $event);
        }

        MessageTypes::forget();
    }
}
