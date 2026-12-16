<?php

namespace App\Domain\Fields;

/**
 * One custom field as defined, before anybody has decided whether a given person may see it. The caller builds it from `tblcustom_fields` (+ `tblfields_data`,
 * `g2g_field_meta`); nothing here reads a database.
 *
 * Identity is `id`, never `key` (rule R3): two definitions may share a key, and an answer belongs to one id.
 *
 * - `scope` / `ownerOrgId` / `originOrgId`: see `Scope`. A platform field has no owner; `originOrgId` is the organisation it was promoted from.
 * - `legacyCommonToAll` is the old `common_to_all = 1` flag: on for every organisation, and nobody can change it (rule R1).
 * - `options`: the choices of a dropdown / pickmany / checkbox; `active = false` is a choice that was taken away (kept so old answers still read, refused for new ones).
 * - `numberMin` / `numberMax` are strings on purpose, so a bound is compared exactly and never rounded through a float.
 * - `preset` is one of `Presets`; `pattern` is the legacy free-form rule, still honoured for the rows that have one.
 * - `viewRoles` / `editRoles`: role keys. Empty means "whoever may view / edit the record" (the record's own policy decides).
 */
final readonly class FieldDefinition
{
    /**
     * @param  list<array{value: string, label: string, active: bool}>  $options
     * @param  list<string>  $viewRoles
     * @param  list<string>  $editRoles
     */
    public function __construct(
        public int $id,
        public string $entity,
        public string $key,
        public string $label,
        public string $type,
        public string $scope,
        public ?int $ownerOrgId,
        public string $state,
        public bool $required,
        public int $sortOrder,
        public ?string $helpText,
        public array $options,
        public ?string $numberMin,
        public ?string $numberMax,
        public ?string $preset,
        public ?string $pattern,
        public array $viewRoles,
        public array $editRoles,
        public bool $sensitive,
        public ?string $section,
        public bool $legacyCommonToAll,
        public ?int $originOrgId,
    ) {
    }

    public function isActive(): bool
    {
        return $this->state === State::ACTIVE;
    }
}
