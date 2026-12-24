<?php

namespace App\Services\Fields;

/**
 * Every kind of record that can carry custom fields, read from `config/fields.php` (CONTRACT.md section 2). The editor's record picker, the forms, the guard and the value routes all ask
 * THIS, so adding a kind of record is one config entry and nothing else has to be told.
 */
final class EntityRegistry
{
    /** The rule types `PolicyFactory` can build; an entry naming any other would fail closed (nobody may see or change its records), and `problems()` says so. */
    public const POLICY_TYPES = ['role_set', 'menu_right', 'leave', 'document_folder'];

    /** @var array<string, Entity> */
    private array $entities = [];

    /** @param array<string, array<string, mixed>>|null $config */
    public function __construct(?array $config = null)
    {
        foreach ($config ?? (array) config('fields.entities', []) as $key => $entry) {
            $this->entities[(string) $key] = Entity::fromConfig((string) $key, (array) $entry);
        }
    }

    /** @return array<string, Entity> */
    public function all(): array
    {
        return $this->entities;
    }

    public function find(?string $key): ?Entity
    {
        return $key === null ? null : ($this->entities[$key] ?? null);
    }

    public function findByTable(string $table): ?Entity
    {
        foreach ($this->entities as $entity) {
            if ($entity->table === $table) {
                return $entity;
            }
        }

        return null;
    }

    /**
     * The entity and the guard entry that a request on a host route belongs to, or null. Matched on the HTTP method and the route's own URI pattern (`api/employees-management/{id}`),
     * which is what `route:list` prints and what `$request->route()->uri()` returns: nothing is parsed out of the URL the caller typed.
     *
     * @return array{entity: Entity, entry: array<string, string>}|null
     */
    public function guardMatch(string $method, string $uri): ?array
    {
        $method = strtoupper($method);
        $uri = trim($uri, '/');

        foreach ($this->entities as $entity) {
            foreach ($entity->guard as $entry) {
                if (strtoupper((string) ($entry['method'] ?? '')) === $method && trim((string) ($entry['uri'] ?? ''), '/') === $uri) {
                    return ['entity' => $entity, 'entry' => $entry];
                }
            }
        }

        return null;
    }

    /**
     * The entities grouped by their Platform Services module, for the editor's record picker. The group's key IS the module key (`organization`, `hrms`, `crm`): the one `?module=` and the
     * modules' own rights rows use, so a module's page can pin the editor to its records and the editor can match them. Its label is `config('fields.modules')`.
     *
     * @param  list<string>|null  $onlyModules  keep only entities of these module keys (`?module=`); null keeps all
     * @return list<array{key: string, label: string, module: string, entities: list<Entity>}>
     */
    public function grouped(?array $onlyModules = null): array
    {
        $labels = (array) config('fields.modules', []);
        $groups = [];

        foreach ($this->entities as $entity) {
            if ($onlyModules !== null && ! in_array($entity->module, $onlyModules, true)) {
                continue;
            }

            $groups[$entity->module] ??= [
                'key' => $entity->module,
                'label' => (string) ($labels[$entity->module] ?? ($entity->moduleLabel !== '' ? $entity->moduleLabel : $entity->module)),
                'module' => $entity->module,
                'entities' => [],
            ];
            $groups[$entity->module]['entities'][] = $entity;
        }

        return array_values($groups);
    }

    /**
     * What is wrong with the registry as written: an entry without an owner check, without a table, without a surface. Used by the registry test; an empty list is a healthy registry.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];

        foreach ($this->entities as $entity) {
            $at = $entity->key . ': ';

            if (! in_array($entity->policy['type'] ?? null, self::POLICY_TYPES, true)) {
                $problems[] = $at . 'no known access rule (policy.type)';
            }
            if ($entity->surfaces === [] || ! $entity->hasSurface('create') && ! $entity->hasSurface('edit') && ! $entity->hasSurface('detail')) {
                $problems[] = $at . 'no create, edit or detail surface';
            }
            if ($entity->sections === [] || ! array_key_exists($entity->defaultSection, $entity->sections)) {
                $problems[] = $at . 'the default section is not one of its sections';
            }
            if ($entity->table === '' || ! FieldSchema::hasTable($entity->table)) {
                $problems[] = $at . 'the table "' . $entity->table . '" does not exist here';
                continue;
            }
            if (! FieldSchema::hasColumn($entity->table, $entity->orgColumn)) {
                $problems[] = $at . 'no organisation column "' . $entity->orgColumn . '" on ' . $entity->table;
            }
            if (! FieldSchema::hasColumn($entity->table, $entity->idColumn)) {
                $problems[] = $at . 'no id column "' . $entity->idColumn . '" on ' . $entity->table;
            }
            if ($entity->deletedColumn !== null && ! FieldSchema::hasColumn($entity->table, $entity->deletedColumn)) {
                $problems[] = $at . 'no soft-delete column "' . $entity->deletedColumn . '" on ' . $entity->table;
            }
            foreach ($entity->guard as $entry) {
                if (empty($entry['method']) || empty($entry['uri']) || ! $entity->hasSurface((string) ($entry['surface'] ?? ''))) {
                    $problems[] = $at . 'a guard entry needs a method, a route and one of the entity\'s surfaces';
                }
            }
        }

        return $problems;
    }
}
