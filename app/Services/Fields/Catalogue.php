<?php

namespace App\Services\Fields;

use App\Domain\Fields\Actor;
use App\Domain\Fields\FieldResolver;
use App\Domain\Fields\ResolvedField;
use App\Domain\Fields\Scope;
use App\Domain\Fields\State;
use App\Domain\Fields\Surface;
use App\Services\Group\GroupAccess;
use Illuminate\Support\Facades\DB;

/**
 * What the Field settings screen is built from: which records exist (`GET /catalogue`) and, for one of them, its sections with the fields in place (`GET /forms/{entity}`).
 *
 * Nothing here decides who sees which field: the resolver does (rules R1 to R5). This only asks it in the editor's way (`forEditor`: the organisation's own hidden fields are listed too, so
 * that they can be shown again) and describes the result for the screen.
 */
final class Catalogue
{
    /**
     * The screens the editor draws a tab for, in order: the two FORMS, where a person fills a field in. `detail` (a read-only page), `list` (columns, filter, download) and the rest
     * show the same fields wherever the record's fields apply and have nothing of their own to set, so a tab for them would promise a setting that does not exist; and `form()` below
     * answers only for these two, so a tab for any other would be a card that cannot load. A record can still DECLARE those surfaces: the resolver serves them.
     */
    private const SURFACE_ORDER = ['create', 'edit'];

    public function __construct(
        private readonly EntityRegistry $registry,
        private readonly FieldRepository $fields,
        private readonly ActorFactory $actors,
        private readonly FieldRights $rights,
    ) {
    }

    /**
     * `GET /catalogue`.
     *
     * @return array<string, mixed>
     */
    public function build(Actor $actor, ?string $module = null): array
    {
        $org = $this->requireOrg($actor);
        $modules = [];

        foreach ($this->registry->grouped($module !== null && $module !== '' ? [$module] : null) as $group) {
            $entities = [];

            foreach ($group['entities'] as $entity) {
                if (! $this->rights->allows($actor, 'view', $entity)) {
                    continue;
                }

                $entities[] = [
                    'key' => $entity->key,
                    'label' => $entity->label,
                    'surfaces' => $this->surfaces($entity),
                    'sections' => $this->sections($entity),
                ];
            }

            if ($entities !== []) {
                $modules[] = ['key' => $group['key'], 'label' => $group['label'], 'entities' => $entities];
            }
        }

        return [
            'organisation' => ['id' => $org, 'name' => $this->nameOf($org), 'branch_count' => count(GroupAccess::children($org))],
            'can_manage' => $this->rights->allows($actor, 'add') || $this->rights->allows($actor, 'edit'),
            'can_offer' => $actor->isPlatformOwner,
            'modules' => $modules,
        ];
    }

    /**
     * `GET /forms/{entity}?surface=`: one kind of record, section by section, with this organisation's custom fields in place, the fields the platform offers it, and its hidden ones.
     *
     * @return array<string, mixed>
     */
    public function form(Actor $actor, Entity $entity, string $surface): array
    {
        $org = $this->requireOrg($actor);

        if (! in_array($surface, [Surface::CREATE, Surface::EDIT], true) || ! $entity->hasSurface($surface)) {
            throw FieldRefusal::notFound('That screen has no custom fields.');
        }

        if (! $this->rights->allows($actor, 'view', $entity)) {
            throw FieldRefusal::forbidden('Your role cannot open Field settings for ' . $entity->plural . '.');
        }

        $parent = $this->actors->parentOf($org);
        $candidates = $this->fields->candidates($entity, $org, $parent);
        $states = $this->fields->orgStates($org);
        $resolved = FieldResolver::forEditor($candidates, $org, $parent, $states, $surface, $actor);
        $counts = $this->fields->answerCounts($org, array_map(static fn ($d): int => $d->id, $candidates));
        $mayManage = $this->rights->allows($actor, 'edit', $entity);

        $row = fn ($definition, array $extra = []): array => FieldPresenter::row($definition, $org, $actor, $mayManage, ['answers' => $counts[$definition->id] ?? 0] + $extra);

        $sections = [];
        $hidden = [];

        foreach ($entity->sections as $key => $label) {
            $sections[$key] = [
                'key' => $key,
                'label' => $label,
                'built_in' => array_values(array_map(
                    static fn (array $b): array => ['label' => (string) $b['label']],
                    array_filter($entity->builtIn, static fn (array $b): bool => ($b['section'] ?? null) === $key),
                )),
                'fields' => [],
            ];
        }

        /** @var ResolvedField $r */
        foreach ($resolved as $r) {
            if ($r->definition->state === State::HIDDEN) {
                $hidden[] = $row($r->definition);

                continue;
            }

            $sections[$entity->section($r->definition->section)]['fields'][] = $row($r->definition);
        }

        $offered = [];

        foreach ($candidates as $definition) {
            if ($definition->scope === Scope::PLATFORM && $definition->state === State::ACTIVE) {
                $offered[] = $row($definition, ['org_on' => $states[$definition->id] ?? false]);
            }
        }

        return [
            'entity' => ['key' => $entity->key, 'label' => $entity->label],
            'surface' => $surface,
            'organisation' => ['id' => $org, 'name' => $this->nameOf($org)],
            'sections' => array_values($sections),
            'offered' => $offered,
            'hidden' => $hidden,
        ];
    }

    /** @return list<array{key: string, label: string}> */
    private function surfaces(Entity $entity): array
    {
        $out = [];

        foreach (self::SURFACE_ORDER as $key) {
            if ($entity->hasSurface($key)) {
                $out[] = ['key' => $key, 'label' => $entity->surfaces[$key]];
            }
        }

        return $out;
    }

    /** @return list<array{key: string, label: string}> */
    private function sections(Entity $entity): array
    {
        $out = [];

        foreach ($entity->sections as $key => $label) {
            $out[] = ['key' => (string) $key, 'label' => (string) $label];
        }

        return $out;
    }

    private function requireOrg(Actor $actor): int
    {
        if ($actor->orgId === null) {
            throw FieldRefusal::forbidden('Your account is not part of an organisation, so it cannot use Field settings.');
        }

        return $actor->orgId;
    }

    private function nameOf(int $org): string
    {
        return (string) (DB::table('school_setup')->where('id', $org)->value('SchoolName') ?? ('Organisation ' . $org));
    }
}
