<?php

namespace App\Services\Fields;

use App\Domain\Audit\Audit;
use App\Domain\Fields\Actor;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE PLACE THE CUSTOM FIELDS WRITE TO THE AUDIT LOG.
 *
 * Two things are recorded, and both are written INSIDE the transaction that makes the change (a rollback then leaves no audit row, and nothing here is wrapped in a try / catch: the Audit
 * Log's own rules decide what happens when it cannot write):
 *
 *   - a DEFINITION changed: a field added, edited, hidden, shown, moved, offered to every organisation, taken back, switched on or off. The subject is the field, named as the administrator
 *     named it, and an edit carries its before and after.
 *   - an ANSWER changed: somebody set, changed or cleared a custom field of a record. One event per changed answer (an answer that is what was already saved is not an event). The subject is the
 *     RECORD, and the field's name is in the sentence. A field its administrator marked sensitive is written as a different type whose change keeps only the fact that it changed (the
 *     value never enters the log, whoever reads it).
 *
 * The events and their words are in `app/Domain/Audit/Catalogue/FieldSettings.php`.
 */
final class FieldAudit
{
    /**
     * A definition changed.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $with
     */
    public function definition(string $type, Actor $actor, int $org, Entity $entity, int $fieldId, string $fieldLabel, array $before = [], array $after = [], array $with = []): void
    {
        $entry = Audit::event($type)
            ->tenant($org)
            ->actor($actor->userId)
            ->subject('custom_field', $fieldId, $fieldLabel)
            ->with($with + ['record' => $entity->label]);

        if ($before !== [] || $after !== []) {
            $entry = $entry->change($before, $after);
        }

        $entry->write();
    }

    /**
     * Answers were written. `$before` is what was saved for these fields (field id to answer) just before, `$clean` what is saved now.
     *
     * @param  array<int, ?string>  $before
     * @param  array<int, ?string>  $clean
     */
    public function answers(Entity $entity, Actor $actor, int $org, int $recordId, array $before, array $clean): void
    {
        $changed = [];

        foreach ($clean as $fieldId => $now) {
            $was = $before[(int) $fieldId] ?? null;

            if (trim((string) $was) !== trim((string) $now)) {
                $changed[(int) $fieldId] = [$was, $now];
            }
        }

        if ($changed === []) {
            return;
        }

        $ids = array_keys($changed);
        $labels = DB::table(FieldRepository::FIELDS)->whereIn('id', $ids)->pluck('field_label', 'id')->all();
        $sensitive = array_map('intval', DB::table(FieldRepository::META)->whereIn('field_id', $ids)->where('sensitive', 1)->pluck('field_id')->all());

        // A record the audit registry already knows how to name (an employee, a lead ...) is named by it; any other is named here.
        $named = array_key_exists($entity->table, (array) config('audit.entity_refs', []));

        foreach ($changed as $fieldId => [$was, $now]) {
            Audit::event(in_array($fieldId, $sensitive, true) ? 'fields.sensitive_answer_changed' : 'fields.answer_changed')
                ->tenant($org)
                ->actor($actor->userId)
                ->subject($entity->table, $recordId, $named ? null : $entity->label . ' #' . $recordId)
                ->subjectUser($entity->table === 'tbluser' ? $recordId : null)
                ->change(['answer' => $was], ['answer' => $now])
                ->with(['field' => (string) ($labels[$fieldId] ?? 'a custom field'), 'record' => $entity->label])
                ->write();
        }
    }
}
