<?php

namespace App\Domain\Fields;

/**
 * A definition as one particular person sees it on one particular screen.
 *
 * `editable` is true only on `create` and `edit` and only when the person's role may edit the field. `required` is true only when the definition is required AND the field is
 * editable (a field nobody can type in must never block a save). `masked` says the value is to be shown hidden (the trail and downloads), `reason` is one plain sentence on
 * why the field is here, for the screen to show next to it.
 */
final readonly class ResolvedField
{
    public function __construct(
        public FieldDefinition $definition,
        public bool $editable,
        public bool $required,
        public bool $masked,
        public string $reason,
    ) {
    }
}
