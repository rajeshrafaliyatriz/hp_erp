<?php

namespace Tests\Unit\Events;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Automation\Registry\FieldDef;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\TalentProvider;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Services\Events\EventCatalogue;
use App\Services\Events\NotificationDispatcher;
use App\Services\Talent\RecruitmentEvents;
use Tests\TestCase;

/**
 * THE LISTS OF D11 AGREE WITH EACH OTHER (finish run of 24 Dec 2026, track BE-9): the seven `recruitment.*` moments are in the event catalogue with no notice consumer, in the registry of
 * the workflow builder as triggers with only ids and plain words behind them, and in the one class that writes them. These are the lists that drift first, so they are cross-checked here;
 * what each write does is pinned by Finish9RecruitmentEventsTest.
 */
class Finish9RecruitmentCatalogueTest extends TestCase
{
    private const SEVEN = [
        'recruitment.application_stage_changed', 'recruitment.interview_scheduled', 'recruitment.interview_cancelled',
        'recruitment.offer_sent', 'recruitment.offer_accepted', 'recruitment.offer_declined', 'recruitment.requisition_decided',
    ];

    protected function tearDown(): void
    {
        ProviderRegistry::flush();
        parent::tearDown();
    }

    public function test_the_catalogue_is_coherent_and_lists_the_seven_with_the_audit_projector_and_no_notice(): void
    {
        $this->assertSame([], EventCatalogue::assertInvariants(), 'the named-consumer test, the kinds, the lists: nothing the catalogue forbids');

        foreach (self::SEVEN as $type) {
            $this->assertSame(['AuditLogProjector' => EventCatalogue::PROJECTOR], EventCatalogue::SHIPPED[$type] ?? null, "{$type}: audit projector only, never a notice");
            $this->assertNotContains($type, NotificationDispatcher::NOTIFIES, "{$type} is not notified: workflows listen to it, nobody is told");
            $this->assertArrayNotHasKey($type, EventCatalogue::NOT_SHIPPED);
            $this->assertArrayNotHasKey($type, EventCatalogue::NOT_NOTIFIED);
        }

        $recruitment = array_values(array_filter(array_keys(EventCatalogue::SHIPPED), fn (string $type) => str_starts_with($type, 'recruitment.')));
        $this->assertEqualsCanonicalizing(self::SEVEN, $recruitment, 'the catalogue holds these seven recruitment events and no other');
    }

    public function test_the_writer_the_catalogue_and_the_workflow_triggers_name_the_same_seven(): void
    {
        $this->assertEqualsCanonicalizing(self::SEVEN, RecruitmentEvents::TYPES);

        $triggers = collect((new TalentProvider())->triggers())->keyBy('type');
        $this->assertEqualsCanonicalizing(self::SEVEN, $triggers->keys()->filter(fn ($type) => str_starts_with($type, 'recruitment.'))->values()->all(), 'one TriggerDef each');
        $this->assertTrue($triggers->has('performance_goal.changed'), 'the goal trigger that was there stays');

        // the registry builds with them (no second provider declares the same type) and the builder is offered each
        $registry = new ProviderRegistry([new TalentProvider(), new \App\Domain\Automation\Registry\Providers\HrmsProvider()]);
        foreach (self::SEVEN as $type) {
            $this->assertNotNull($registry->trigger($type), $type);
            $this->assertContains($type, $registry->eventTypes());
        }
    }

    public function test_every_trigger_reads_ids_and_plain_words_from_the_row_and_names_no_person(): void
    {
        foreach ((new TalentProvider())->triggers() as $trigger) {
            if (!str_starts_with($trigger->type, 'recruitment.')) {
                continue;
            }

            $this->assertSame('talent', $trigger->module);
            $this->assertNull($trigger->subjectPath, "{$trigger->type}: a candidate is not an employee, so no person is named (organisation and role workflows only)");
            $this->assertNotSame('', $trigger->description, "{$trigger->type} says in words what it is");
            $this->assertNotSame([], $trigger->fields);

            foreach ($trigger->fields as $field) {
                /** @var FieldDef $field */
                $this->assertStringStartsWith('with.', (string) $field->path, "{$trigger->type}.{$field->key}: the facts are in the audit row's `with`");
                $this->assertDoesNotMatchRegularExpression('/name|mail|phone|mobile|salary|ctc|note|reason|remark|address|resume|comment/i', $field->key . ' ' . $field->path, "{$trigger->type}.{$field->key}: nothing a person typed");

                if (str_ends_with($field->key, '_id')) {
                    $this->assertTrue($field->internal, "{$trigger->type}.{$field->key}: an id is for a step, never for a condition or a word");
                }
            }
        }
    }

    public function test_the_stage_words_are_the_ones_the_application_controller_uses_and_the_payload_keys_are_the_ones_the_writer_writes(): void
    {
        $this->assertEqualsCanonicalizing(array_merge(talent_jobapplicationcontroller::STATUSES, ['inactive']), TalentProvider::STAGES);

        $trigger = collect((new TalentProvider())->triggers())->firstWhere('type', 'recruitment.application_stage_changed');
        $this->assertSame(['to_stage', 'from_stage', 'application_id', 'job_id'], array_map(fn (FieldDef $f) => $f->key, $trigger->fields));

        // every key a trigger reads is written by RecruitmentEvents (a typo would make a condition that never matches)
        $source = (string) file_get_contents(base_path('app/Services/Talent/RecruitmentEvents.php'));
        foreach ((new TalentProvider())->triggers() as $t) {
            if (!str_starts_with($t->type, 'recruitment.')) {
                continue;
            }
            foreach ($t->fields as $field) {
                $this->assertStringContainsString("'" . substr((string) $field->path, strlen('with.')) . "'", $source, "{$t->type}.{$field->key} is written by the recorder");
            }
        }
    }

    public function test_the_audit_catalogue_still_names_the_types_it_named_and_the_two_new_ones_read_as_generic_lines(): void
    {
        // the first four and the last are typed audit lines of their own (the floor writes them for the declared routes; RecruitmentEvents writes the same row from the controller)
        foreach (['recruitment.application_stage_changed', 'recruitment.interview_scheduled', 'recruitment.interview_cancelled', 'recruitment.offer_accepted', 'recruitment.requisition_decided'] as $type) {
            $this->assertTrue(AuditCatalogue::has($type), $type);
            $this->assertSame('recruitment', AuditCatalogue::definition($type)['module']);
        }

        // `offer_sent` and `offer_declined` have no typed entry (they would be a second owner of Domain/Audit/Catalogue/Recruitment.php): the audit log reads them by their type and module
        foreach (['recruitment.offer_sent', 'recruitment.offer_declined'] as $type) {
            $this->assertSame('recruitment', AuditCatalogue::moduleFor($type));
            $this->assertFalse(AuditCatalogue::failsClosed($type), "{$type} fails open, like every Talent event");
        }
    }
}
