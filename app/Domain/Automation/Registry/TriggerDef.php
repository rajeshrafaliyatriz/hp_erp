<?php

namespace App\Domain\Automation\Registry;

/**
 * An event type that may start a workflow, as a module declares it.
 *
 * `subjectPath` says where the PERSON the event is about is named (a user id): a dotted path into the event's payload (`user_id`, `learner.id`), or the word
 * `entity_id` when the event's own entity IS the person (a hire is recorded against the new employee). It decides which scopes may listen: a personal, team or
 * department workflow is about people, so it can only use a trigger that names one; a trigger without a subject path is offered to tenant and role scope only.
 */
final class TriggerDef
{
    /** @param  list<FieldDef>  $fields */
    public function __construct(
        public readonly string $type,
        public readonly string $label,
        public readonly string $module,
        public readonly array $fields = [],
        public readonly ?string $subjectPath = null,
        public readonly string $description = '',
    ) {
    }

    public function field(string $key): ?FieldDef
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'label' => $this->label,
            'module' => $this->module,
            'description' => $this->description,
            'has_subject' => $this->subjectPath !== null,
            'fields' => array_values(array_map(static fn (FieldDef $f) => $f->toArray(), array_filter($this->fields, static fn (FieldDef $f) => ! $f->internal))),
        ];
    }
}
