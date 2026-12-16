<?php

namespace Tests\Feature\Fields;

use App\Domain\Audit\AuditCatalogue;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * CUSTOM FIELDS IN THE AUDIT LOG.
 *
 * The approved prompt asked that every change to a field's definition, and every change to an answer, goes through the Audit Log, with a sensitive value never in the trail. The cold review
 * of 16 Dec 2026 found nothing in the feature wrote to it. These tests drive the real Field settings API as real people, and then SELECT the audit rows: what is written is what the log's
 * screen will say (the sentence, who, which record, the before and the after), written in the same transaction as the change, for the right organisation, and with a sensitive answer's
 * value in no table at all.
 */
final class FieldAuditTest extends TestCase
{
    use BuildsFieldsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    /** The audit events of one type, oldest first. @return list<object> */
    private function events(string $type): array
    {
        return DB::table('g2g_event')->where('type', $type)->orderBy('id')->get()->all();
    }

    /** The change rows of one event, by field key. @return array<string, object> */
    private function changesOf(object $event): array
    {
        $out = [];

        foreach (DB::table('g2g_audit_change')->where('event_id', $event->id)->orderBy('position')->get() as $row) {
            $out[$row->field_key] = $row;
        }

        return $out;
    }

    public function test_every_type_the_feature_writes_is_in_the_catalogue_with_its_words(): void
    {
        foreach (['field_created', 'field_updated', 'field_hidden', 'field_shown', 'field_moved', 'field_offered', 'field_withdrawn', 'field_switched'] as $suffix) {
            $definition = AuditCatalogue::definition('fields.' . $suffix);
            $this->assertNotNull($definition, "fields.{$suffix} is in app/Domain/Audit/Catalogue/FieldSettings.php");
            $this->assertSame('platform', $definition['module']);
            $this->assertSame('Field settings', $definition['sub_module']);
            $this->assertNotSame('', trim((string) $definition['summary']));
        }

        $this->assertSame('changed_only', AuditCatalogue::definition('fields.sensitive_answer_changed')['fields']['answer']['class'], 'a sensitive answer keeps only the fact that it changed');
        $this->assertSame('business', AuditCatalogue::definition('fields.answer_changed')['tier']);
    }

    public function test_adding_a_field_is_recorded_with_the_field_named_as_its_administrator_named_it(): void
    {
        $admin = $this->fieldsAdmin(self::A);

        $id = $this->makeField($admin, ['label' => 'Emergency contact number', 'type' => 'phone', 'required' => true, 'section' => 'personal']);

        $events = $this->events('fields.field_created');
        $this->assertCount(1, $events, 'one event for one field');
        $event = $events[0];
        $this->assertSame(['custom_field', $id, $admin['id'], self::A], [$event->entity_type, (int) $event->entity_id, (int) $event->actor_id, (int) $event->sub_institute_id], 'the field, who made it, and whose organisation it is');
        $this->assertSame('Emergency contact number', $event->subject_label);
        $this->assertSame(['platform', 'Field settings', 'business', 'success'], [$event->module, $event->sub_module, $event->tier, $event->outcome]);
        $this->assertStringContainsString('added the custom field Emergency contact number to Employee', (string) $event->summary);

        $changes = $this->changesOf($event);
        $this->assertSame(['added', 'Emergency contact number'], [$changes['label']->change_kind, $changes['label']->new_raw]);
        $this->assertSame('phone', $changes['type']->new_raw);
        $this->assertSame('personal', $changes['section']->new_raw);
        $this->assertSame('1', $changes['required']->new_raw, 'required, as it was made');
    }

    public function test_editing_a_field_records_only_what_changed_with_before_and_after(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $id = $this->makeField($admin, ['label' => 'Shoe size', 'type' => 'number']);

        // An editor sends the whole form back: only the name changed, and only the name is in the log.
        $this->fapi('PUT', "/fields/{$id}", $admin, ['label' => 'Shoe size (UK)', 'required' => false, 'help_text' => null])->assertOk();

        $events = $this->events('fields.field_updated');
        $this->assertCount(1, $events);
        $changes = $this->changesOf($events[0]);
        $this->assertSame(['label'], array_keys($changes), 'an unchanged value is not in the log');
        $this->assertSame(['Shoe size', 'Shoe size (UK)'], [$changes['label']->old_raw, $changes['label']->new_raw]);
        $this->assertSame('Shoe size', $events[0]->subject_label, 'the subject is named as it was named when the edit began');
    }

    public function test_hiding_showing_moving_offering_and_switching_are_each_recorded(): void
    {
        $owner = $this->fieldsAdmin(self::A);
        $this->makePlatformOwner($owner);
        $a = $this->makeField($owner, ['label' => 'First', 'type' => 'text']);
        $b = $this->makeField($owner, ['label' => 'Second', 'type' => 'text']);

        $this->fapi('POST', "/fields/{$b}/move", $owner, ['direction' => 'up'])->assertOk();
        $this->fapi('POST', "/fields/{$a}/hide", $owner)->assertOk();
        $this->fapi('POST', "/fields/{$a}/show", $owner)->assertOk();
        $this->fapi('POST', "/fields/{$b}/offer", $owner)->assertOk();
        $other = $this->fieldsAdmin(self::C);
        $this->fapi('POST', "/fields/{$b}/org-state", $other, ['enabled' => true])->assertOk();

        $this->assertCount(1, $this->events('fields.field_moved'));
        $this->assertSame(['activity', 'up'], [$this->events('fields.field_moved')[0]->tier, json_decode((string) $this->events('fields.field_moved')[0]->payload, true)['with']['direction'] ?? null]);
        $this->assertCount(1, $this->events('fields.field_hidden'));
        $this->assertStringContainsString('hid the custom field First on Employee; the answers already saved were kept', (string) $this->events('fields.field_hidden')[0]->summary);
        $this->assertCount(1, $this->events('fields.field_shown'));
        $this->assertCount(1, $this->events('fields.field_offered'));
        $this->assertStringContainsString('offered the custom field Second', (string) $this->events('fields.field_offered')[0]->summary);

        $switched = $this->events('fields.field_switched');
        $this->assertCount(1, $switched);
        $this->assertSame(self::C, (int) $switched[0]->sub_institute_id, 'the switch is recorded for the organisation that made it, not for the one that offered the field');
        $this->assertStringContainsString('on for their organisation', (string) $switched[0]->summary);
    }

    public function test_a_change_of_an_answer_is_recorded_on_the_record_with_before_and_after_and_an_unchanged_answer_is_not(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['label' => 'Emergency contact number', 'type' => 'phone']);
        $employee = $this->employee(self::A, ['first_name' => 'Ravi', 'last_name' => 'Shah']);

        $this->fapi('POST', "/values/tbluser/{$employee}", $admin, ['values' => [(string) $field => '+91 98200 11111']])->assertOk();
        $this->fapi('POST', "/values/tbluser/{$employee}", $admin, ['values' => [(string) $field => '+91 98200 11111']])->assertOk();   // the same again: nothing changed
        $this->fapi('POST', "/values/tbluser/{$employee}", $admin, ['values' => [(string) $field => '+91 98200 22222']])->assertOk();

        $events = $this->events('fields.answer_changed');
        $this->assertCount(2, $events, 'two real changes; the repeat is not an event');

        $first = $events[0];
        $this->assertSame(['tbluser', $employee, $admin['id'], self::A, $employee], [$first->entity_type, (int) $first->entity_id, (int) $first->actor_id, (int) $first->sub_institute_id, (int) $first->subject_user_id]);
        $this->assertStringContainsString('changed Emergency contact number on', (string) $first->summary);
        $change = $this->changesOf($first)['answer'];
        $this->assertSame(['added', null, '+91 98200 11111', 'full'], [$change->change_kind, $change->old_raw, $change->new_raw, $change->classification]);

        $second = $this->changesOf($events[1])['answer'];
        $this->assertSame(['changed', '+91 98200 11111', '+91 98200 22222'], [$second->change_kind, $second->old_raw, $second->new_raw]);
    }

    public function test_a_sensitive_answer_is_recorded_as_a_change_and_its_value_is_in_no_table(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['label' => 'Union number', 'type' => 'text', 'sensitive' => true]);
        $employee = $this->employee(self::A);

        $this->fapi('POST', "/values/tbluser/{$employee}", $admin, ['values' => [(string) $field => 'SECRET-UNION-4471']])->assertOk();
        $this->fapi('POST', "/values/tbluser/{$employee}", $admin, ['values' => [(string) $field => 'SECRET-UNION-9988']])->assertOk();

        $this->assertSame([], $this->events('fields.answer_changed'), 'a sensitive answer is not written as an ordinary one');
        $events = $this->events('fields.sensitive_answer_changed');
        $this->assertCount(2, $events);

        foreach ($events as $event) {
            $change = $this->changesOf($event)['answer'];
            $this->assertSame('changed_only', $change->classification);
            $this->assertNull($change->old_raw);
            $this->assertNull($change->new_raw);
            $this->assertNull($change->old_display);
            $this->assertNull($change->new_display);
        }

        $everything = json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
        $this->assertStringNotContainsString('SECRET-UNION-4471', (string) $everything, 'the value is in no audit table');
        $this->assertStringNotContainsString('SECRET-UNION-9988', (string) $everything);
    }

    public function test_an_answer_saved_with_the_record_through_the_guard_is_recorded_on_the_new_record(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['label' => 'Blood group', 'type' => 'text']);
        $employee = $this->employee(self::A);
        $actor = app(\App\Services\Fields\ActorFactory::class)->fromToken(substr($admin['h']['Authorization'], strlen('Bearer ')));
        $this->assertNotNull($actor, 'the token resolves to a person');

        // The guard saves what a host's own request carried, after the host answered: `created` is true for a create route.
        $store = app(\App\Services\Fields\ValueStore::class);
        $entity = app(\App\Services\Fields\EntityRegistry::class)->find('tbluser');
        $written = $store->persistForRecord($entity, $actor, $employee, [$field => 'O+'], true);

        $this->assertSame(1, $written);
        $events = $this->events('fields.answer_changed');
        $this->assertCount(1, $events);
        $this->assertSame([$employee, self::A], [(int) $events[0]->entity_id, (int) $events[0]->sub_institute_id]);
    }

    public function test_an_answer_that_cannot_be_saved_leaves_no_event(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin, ['label' => 'Count', 'type' => 'number', 'number_max' => '10']);
        $employee = $this->employee(self::A);

        $this->fapi('POST', "/values/tbluser/{$employee}", $admin, ['values' => [(string) $field => '99']])->assertStatus(422);

        $this->assertSame([], $this->events('fields.answer_changed'));
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
    }
}
