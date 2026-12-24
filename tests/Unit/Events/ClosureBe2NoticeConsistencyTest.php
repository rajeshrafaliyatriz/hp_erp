<?php

namespace Tests\Unit\Events;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Communication\Registry\MessageTypes;
use App\Services\Events\EventCatalogue;
use App\Services\Events\NotificationDispatcher;
use App\Services\Notifications\NotificationComposer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The three notices of the closure run of 24 Dec 2026 (track BE-2) are declared the way the event catalogue demands, and the words, the facts the composer supplies and the audit
 * catalogue agree with each other. The behaviour itself (who is told, in which words) is pinned by ClosureBe2HireNoticeTest and ClosureBe2SelfReviewNoticeTest; this file is the cross-check
 * of the LISTS, which is what drifts first when somebody adds an event to one and forgets another:
 *
 *   - NotificationDispatcher::NOTIFIES lists the event, and the catalogue (SHIPPED) names the dispatcher as one of its consumers, kind R, and no deferral (NOT_NOTIFIED) contradicts it;
 *   - `employee.hired` KEEPS the consumer it had (the onboarding launcher): a new reader must not displace the old one;
 *   - every `{payload.x}` of the seeded words is a fact the composer supplies (a placeholder nothing fills reads as an em dash to a person);
 *   - the two performance events are typed audit events too (they are the line the audit log shows for the click), with the same tracked fields, and nothing a review holds back.
 */
class ClosureBe2NoticeConsistencyTest extends TestCase
{
    private const EVENTS = ['employee.hired', 'performance.self_review_sent', 'performance.self_review_passed_on'];

    public function test_the_catalogue_is_coherent_and_names_the_dispatcher_as_a_consumer_of_each_new_notice(): void
    {
        $this->assertSame([], EventCatalogue::assertInvariants());

        foreach (self::EVENTS as $event) {
            $this->assertContains($event, NotificationDispatcher::NOTIFIES, "{$event} is notified");
            $this->assertSame(EventCatalogue::REACTOR, EventCatalogue::SHIPPED[$event]['NotificationDispatcher'] ?? null, "{$event}: the dispatcher is a reactor of it in the catalogue");
            $this->assertArrayNotHasKey($event, EventCatalogue::NOT_NOTIFIED, "{$event} is not recorded as a deferred notice");
            $this->assertArrayNotHasKey($event, EventCatalogue::NOT_SHIPPED, "{$event} is not both shipped and not shipped");
        }
    }

    public function test_the_hire_event_keeps_the_reader_it_already_had(): void
    {
        $this->assertSame(EventCatalogue::REACTOR, EventCatalogue::SHIPPED['employee.hired']['OnboardingLauncher'] ?? null, 'the onboarding launcher still reads employee.hired');
    }

    public function test_every_placeholder_of_the_seeded_words_is_a_fact_the_composer_supplies(): void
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
        });
        (require base_path('database/migrations/2027_01_27_100000_add_talent_hire_and_review_notification_templates.php'))->up();

        $supplied = array_merge(NotificationComposer::HIRE_FACTS, NotificationComposer::REVIEW_FACTS);
        $rows = DB::table('g2g_notification_template')->get();
        $this->assertCount(3, $rows);

        foreach ($rows as $row) {
            preg_match_all('/\{payload\.([a-z0-9_]+)\}/i', $row->subject . ' ' . $row->body . ' ' . $row->action_path, $m);
            foreach (array_unique($m[1]) as $key) {
                $this->assertContains($key, $supplied, "{$row->event_type}: {payload.{$key}} is filled by nothing");
            }
            $this->assertStringNotContainsString('{term:', $row->subject . $row->body, 'no terminology placeholder: the words are the same in every organisation');
        }

        // and the facts are meant for the event they are meant for
        $byEvent = $rows->keyBy('event_type');
        $this->assertStringContainsString('{payload.joining_label}', $byEvent['employee.hired']->body);
        $this->assertStringContainsString('{payload.moved_by_name}', $byEvent['performance.self_review_passed_on']->body);
        $this->assertStringNotContainsString('{payload.moved_by_name}', $byEvent['performance.self_review_sent']->body . ' ' . $byEvent['performance.self_review_sent']->subject, 'the person who sent it is the person: no second name, in the subject or the body');
        $this->assertStringContainsString('{payload.person_name}', $byEvent['performance.self_review_sent']->subject);
    }

    public function test_the_two_performance_events_are_typed_audit_events_with_the_fields_of_the_lines_they_replace(): void
    {
        foreach (['performance.self_review_sent', 'performance.self_review_passed_on'] as $type) {
            $definition = AuditCatalogue::definition($type);
            $this->assertNotNull($definition, "{$type} is in the audit catalogue");
            $this->assertSame('performance', $definition['module']);
            $this->assertSame('Reviews', $definition['sub_module']);
            $this->assertSame('business', $definition['tier']);
            $this->assertSame('performance_review', $definition['subject']);
            $this->assertStringContainsString('{actor}', $definition['summary']);
            $this->assertFalse(AuditCatalogue::failsClosed($type), "{$type} fails open, like every Talent event");
        }

        $this->assertSame(['stage', 'status', 'self_submitted_at'], array_keys(AuditCatalogue::definition('performance.self_review_sent')['fields']), 'what the line of the persons own click tracked: no rating, it is held back from the person');
        $this->assertSame(['stage', 'status', 'overall_rating', 'self_submitted_at'], array_keys(AuditCatalogue::definition('performance.self_review_passed_on')['fields']), 'what the line review_advanced tracked for this step, plus when it was sent: the line it replaces must not know less');

        $this->assertStringContainsString('sent their self-review', AuditCatalogue::definition('performance.self_review_sent')['summary']);
        $this->assertStringContainsString('passed the self-review of {subject} on', AuditCatalogue::definition('performance.self_review_passed_on')['summary']);
    }

    public function test_the_communication_registry_lists_the_three_notices(): void
    {
        MessageTypes::forget();

        foreach (self::EVENTS as $event) {
            $type = MessageTypes::find($event);
            $this->assertNotNull($type, "{$event} is a message type of Platform Services > Communication");
            $this->assertContains('inapp', $type->channels);
        }

        MessageTypes::forget();
    }
}
