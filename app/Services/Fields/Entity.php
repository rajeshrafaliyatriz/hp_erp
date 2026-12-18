<?php

namespace App\Services\Fields;

/**
 * One kind of record that can carry custom fields, as `config/fields.php` declares it. Nothing here reads a database; the table and column names are fixed by the registry and are the
 * only names any query in this feature ever interpolates (never a request value).
 */
final readonly class Entity
{
    /**
     * @param  array<string, mixed>  $policy
     * @param  array<string, string>  $surfaces  surface key => the screen's name for a person
     * @param  array<string, string>  $sections  section key => label, in order
     * @param  list<array<string, string>>  $guard
     * @param  list<array{label: string, section: string}>  $builtIn
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $plural,
        public string $module,
        public string $moduleLabel,
        public string $subModule,
        public string $table,
        public string $idColumn,
        public string $orgColumn,
        public ?string $deletedColumn,
        public ?string $excludeWhenSet,
        public array $policy,
        public array $surfaces,
        public array $sections,
        public string $defaultSection,
        public array $guard,
        public array $builtIn,
    ) {
    }

    /** @param array<string, mixed> $c */
    public static function fromConfig(string $key, array $c): self
    {
        return new self(
            key: $key,
            label: (string) ($c['label'] ?? $key),
            plural: (string) ($c['plural'] ?? ($c['label'] ?? $key)),
            module: (string) ($c['module'] ?? ''),
            moduleLabel: (string) ($c['module_label'] ?? ''),
            subModule: (string) ($c['sub_module'] ?? ''),
            table: (string) ($c['table'] ?? $key),
            idColumn: (string) ($c['id_column'] ?? 'id'),
            orgColumn: (string) ($c['org_column'] ?? 'sub_institute_id'),
            deletedColumn: isset($c['deleted_column']) && $c['deleted_column'] !== '' ? (string) $c['deleted_column'] : null,
            excludeWhenSet: isset($c['exclude_when_set']) && $c['exclude_when_set'] !== '' ? (string) $c['exclude_when_set'] : null,
            policy: (array) ($c['policy'] ?? []),
            surfaces: (array) ($c['surfaces'] ?? []),
            sections: (array) ($c['sections'] ?? []),
            defaultSection: (string) ($c['default_section'] ?? array_key_first((array) ($c['sections'] ?? [])) ?? ''),
            guard: array_values((array) ($c['guard'] ?? [])),
            builtIn: array_values((array) ($c['built_in'] ?? [])),
        );
    }

    public function hasSurface(string $surface): bool
    {
        return array_key_exists($surface, $this->surfaces);
    }

    /** A known section key stays; anything else (null, a typo, another entity's section) lands in the default section. */
    public function section(?string $key): string
    {
        return $key !== null && array_key_exists($key, $this->sections) ? $key : $this->defaultSection;
    }

    /** The two surfaces a person types an answer on, with their names. @return array<string, string> */
    public function formSurfaces(): array
    {
        return array_intersect_key($this->surfaces, ['create' => true, 'edit' => true]);
    }
}
