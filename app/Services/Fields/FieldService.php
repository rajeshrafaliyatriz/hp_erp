<?php

namespace App\Services\Fields;

use App\Domain\Fields\Actor;
use App\Domain\Fields\AnswerValidator;
use App\Domain\Fields\FieldAuthority;
use App\Domain\Fields\FieldDefinition;
use App\Domain\Fields\FieldType;
use App\Domain\Fields\Presets;
use App\Domain\Fields\Scope;
use App\Domain\Fields\State;
use App\Services\Group\GroupAccess;
use App\Support\RoleKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Making, changing, hiding, ordering and offering field DEFINITIONS (CONTRACT.md sections 1, 4, 5). Answers are `ValueStore`'s.
 *
 * RULES THIS CLASS KEEPS
 * - An update changes only the keys it was sent. Nothing is written from a missing key: that is how dragging a field to a new position once erased its help text and its limits (FS-027).
 * - A field's key, type and scope never change. The key is what its answers mean, the type is what they are, the scope is who owns it; changing one would orphan or reinterpret saved data.
 * - Nothing is deleted. Hiding a field keeps it, its choices and every answer; a choice taken away is hidden, not deleted, so old answers still read.
 * - Only the owner changes a definition (rule R4, `FieldAuthority`), and only a person whose Field settings right covers this kind of record (`FieldRights`).
 * - A name can be used once per organisation and kind of record while the field is active: the unique `live_key` makes that true even when two requests race.
 * - Offering a field to the platform moves no answer: every answer already carries its record's own organisation.
 */
final class FieldService
{
    public function __construct(
        private readonly FieldRepository $fields,
        private readonly ActorFactory $actors,
        private readonly FieldRights $rights,
        private readonly FieldAudit $audit,
    ) {
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────────────────── create

    /** @param array<string, mixed> $in */
    public function create(Actor $actor, Entity $entity, array $in): int
    {
        $this->requireReady();
        $org = $this->requireOrg($actor);
        $this->requireRight($actor, 'add', $entity);

        $type = trim((string) ($in['type'] ?? ''));

        if (! in_array($type, FieldType::offeredForNew(), true)) {
            throw FieldRefusal::field('type', 'Pick what kind of answer this field takes.');
        }

        $clean = $this->clean($entity, $in, $type, true);
        $scope = $this->scopeForNew($actor, $org, $in);
        $this->requireRoom($entity, $org);

        $label = $clean['label'];
        $key = $this->makeKey($entity, $org, $label);
        $now = now();

        try {
            return DB::transaction(function () use ($actor, $entity, $org, $type, $clean, $scope, $key, $now): int {
                $help = $clean['help_text'] ?? null;
                $number = $type === FieldType::NUMBER;

                $row = [
                    'table_name' => $entity->table,
                    'field_name' => $key,
                    'field_label' => $clean['label'],
                    'field_type' => $type,
                    // The older screens read the one-line help from this column (and cut it at 50): keep it in step.
                    'field_message' => $help !== null ? mb_substr($help, 0, 50) : null,
                    'required' => ! empty($clean['required']) ? 1 : 0,
                    'min_value' => $number ? ($clean['number_min'] ?? null) : null,
                    'max_value' => $number ? ($clean['number_max'] ?? null) : null,
                    'validation_pattern' => null,
                    'common_to_all' => 0,
                    'sort_order' => $this->nextSortOrder($entity, $org),
                    'status' => 1,
                    'is_deleted' => 'N',
                    'sub_institute_id' => $org,
                    'created_by' => $actor->userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                    'scope' => $scope,
                    'help_text' => $help,
                    'live_key' => $this->liveKey($scope, $org, $entity->table, $key),
                ];

                $id = (int) DB::table(FieldRepository::FIELDS)->insertGetId($row);

                if (FieldType::hasChoices($type)) {
                    $this->writeNewChoices($id, $clean['options']);
                }

                DB::table(FieldRepository::META)->insert([
                    'field_id' => $id,
                    'view_roles' => self::csv($clean['view_roles'] ?? []),
                    'edit_roles' => self::csv($clean['edit_roles'] ?? []),
                    'sensitive' => ! empty($clean['sensitive']) ? 1 : 0,
                    'section_key' => $entity->section($clean['section'] ?? null),
                    'preset' => $clean['preset'] ?? null,
                    'origin_sub_institute_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->audit->definition('fields.field_created', $actor, $org, $entity, $id, $clean['label'], [], [
                    'label' => $clean['label'],
                    'type' => $type,
                    'required' => ! empty($clean['required']),
                    'scope' => $scope,
                    'section' => $entity->section($clean['section'] ?? null),
                    'sensitive' => ! empty($clean['sensitive']),
                ]);

                return $id;
            });
        } catch (QueryException $e) {
            throw $this->clashOrRethrow($e, $entity, $org, $label);
        }
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────────────────── update

    /** @param array<string, mixed> $in */
    public function update(Actor $actor, int $id, array $in): int
    {
        $this->requireReady();
        [$entity, $def] = $this->manageable($actor, $id, 'edit');

        // The things a field IS. Sending the same value back is fine (an editor sends the whole form); sending a different one is refused in words.
        foreach (['entity' => $def->entity, 'key' => $def->key, 'type' => $def->type, 'scope' => $def->scope] as $name => $current) {
            if (array_key_exists($name, $in) && (string) $in[$name] !== (string) $current) {
                throw FieldRefusal::field($name, 'The ' . $name . ' of a field cannot be changed, because saved answers depend on it. Make a new field instead.');
            }
        }

        $clean = $this->clean($entity, $in, $def->type, false, $def);

        if (isset($clean['label']) && $this->labelTaken($entity, (int) $def->ownerOrgId, $clean['label'], $def->id)) {
            throw FieldRefusal::field('label', 'You already have a field called "' . $clean['label'] . '" on ' . $entity->label . '. Open it, or pick another name.');
        }

        DB::transaction(function () use ($actor, $entity, $def, $clean): void {
            $now = now();
            $set = ['updated_by' => $actor->userId, 'updated_at' => $now];

            if (isset($clean['label'])) {
                $set['field_label'] = $clean['label'];
            }
            if (array_key_exists('help_text', $clean)) {
                $set['help_text'] = $clean['help_text'];
                $set['field_message'] = $clean['help_text'] !== null ? mb_substr($clean['help_text'], 0, 50) : null;
            }
            if (array_key_exists('required', $clean)) {
                $set['required'] = $clean['required'] ? 1 : 0;
            }
            if ($def->type === FieldType::NUMBER) {
                foreach (['number_min' => 'min_value', 'number_max' => 'max_value'] as $from => $column) {
                    if (array_key_exists($from, $clean)) {
                        $set[$column] = $clean[$from];
                    }
                }
            }

            DB::table(FieldRepository::FIELDS)->where('id', $def->id)->update($set);

            $meta = [];
            foreach (['view_roles', 'edit_roles'] as $roles) {
                if (array_key_exists($roles, $clean)) {
                    $meta[$roles] = self::csv($clean[$roles]);
                }
            }
            if (array_key_exists('sensitive', $clean)) {
                $meta['sensitive'] = $clean['sensitive'] ? 1 : 0;
            }
            if (array_key_exists('section', $clean)) {
                $meta['section_key'] = $clean['section'];
            }
            if (array_key_exists('preset', $clean)) {
                $meta['preset'] = $clean['preset'];
            }
            if ($meta !== []) {
                $this->touchMeta($def->id, $meta);
            }

            if (array_key_exists('options', $clean)) {
                $this->reconcileChoices($def->id, $clean['options']);
            }

            // What the edit CHANGED, before and after, for the keys it sent (an editor sends the whole form; an unchanged value is not a change and the log leaves it out).
            $was = [
                'label' => $def->label, 'help_text' => $def->helpText, 'required' => $def->required, 'section' => $def->section, 'sensitive' => $def->sensitive,
                'view_roles' => $def->viewRoles, 'edit_roles' => $def->editRoles, 'number_min' => $def->numberMin, 'number_max' => $def->numberMax, 'preset' => $def->preset,
            ];
            $before = [];
            $after = [];

            foreach ($was as $key => $value) {
                if (array_key_exists($key, $clean)) {
                    $before[$key] = $value;
                    $after[$key] = $clean[$key];
                }
            }

            if (array_key_exists('options', $clean)) {
                $before['options'] = array_values(array_map(static fn (array $o): string => (string) $o['label'], array_filter($def->options, static fn (array $o): bool => (bool) $o['active'])));
                $after['options'] = array_values(array_map(static fn ($o): string => (string) (is_array($o) ? ($o['label'] ?? '') : $o), (array) $clean['options']));
            }

            $this->audit->definition('fields.field_updated', $actor, (int) $actor->orgId, $entity, $def->id, $def->label, $before, $after);
        });

        return $def->id;
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────── hide, show, order

    public function hide(Actor $actor, int $id): int
    {
        $this->requireReady();
        [$entity, $def] = $this->manageable($actor, $id, 'edit');

        if ($def->state === State::ACTIVE) {
            DB::transaction(function () use ($actor, $entity, $def, $id): void {
                // Hidden keeps the field, its choices and every answer. The live key is let go so the name can be used by a new field.
                DB::table(FieldRepository::FIELDS)->where('id', $id)->update(['status' => 0, 'live_key' => null, 'updated_by' => $actor->userId, 'updated_at' => now()]);
                $this->audit->definition('fields.field_hidden', $actor, (int) $actor->orgId, $entity, $id, $def->label);
            });
        }

        return $id;
    }

    public function show(Actor $actor, int $id): int
    {
        $this->requireReady();
        [$entity, $def] = $this->manageable($actor, $id, 'edit');

        if ($def->state === State::ACTIVE) {
            return $id;
        }

        try {
            DB::transaction(function () use ($actor, $entity, $def, $id): void {
                DB::table(FieldRepository::FIELDS)->where('id', $id)->update([
                    'status' => 1,
                    'live_key' => $this->liveKey($def->scope, $def->ownerOrgId, $entity->table, $def->key),
                    'updated_by' => $actor->userId,
                    'updated_at' => now(),
                ]);
                $this->audit->definition('fields.field_shown', $actor, (int) $actor->orgId, $entity, $id, $def->label);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw FieldRefusal::field('label', 'You have made a new field called "' . $def->label . '" since this one was hidden. Rename or hide the new one first, then show this one again.');
            }

            throw $e;
        }

        return $id;
    }

    /**
     * Moves the field one place among the fields its owner made in the SAME SECTION of this kind of record. A field already first or last in its section stays where it is.
     *
     * The editor draws a section's fields together, so the neighbour is the next field of that section: a field of another section that happens to sit between two of them in the record's
     * own order is stepped over, and so is a hidden one. Choosing it would swap two fields whose order the person cannot see, change nothing on screen, and still say "moved".
     */
    public function move(Actor $actor, int $id, string $direction): int
    {
        $this->requireReady();

        if (! in_array($direction, ['up', 'down'], true)) {
            throw FieldRefusal::field('direction', 'Move a field up or down.');
        }

        [$entity, $def] = $this->manageable($actor, $id, 'edit');

        if ($def->scope === Scope::PLATFORM || $def->legacyCommonToAll || $def->ownerOrgId === null) {
            throw new FieldRefusal('The order of this field is set by whoever owns it.', 422);
        }

        DB::transaction(function () use ($actor, $entity, $def, $direction): void {
            $rows = DB::table(FieldRepository::FIELDS)
                ->where('table_name', $entity->table)
                ->where('sub_institute_id', $def->ownerOrgId)
                ->where('is_deleted', 'N')
                ->where('common_to_all', 0)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'status', 'sort_order']);

            $ids = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->all();
            $active = $rows->mapWithKeys(static fn ($r): array => [(int) $r->id => (int) $r->status === 1])->all();
            $at = array_search($def->id, $ids, true);

            if ($at === false) {
                return;
            }

            $sections = DB::table(FieldRepository::META)->whereIn('field_id', $ids)->pluck('section_key', 'field_id')->all();
            $sectionOf = static fn (int $fieldId): string => $entity->section($sections[$fieldId] ?? null);
            $mine = $sectionOf($def->id);

            // The nearest ACTIVE neighbour IN THE SAME SECTION in that direction: hidden fields hold their numbers but are never stepped over visibly, and a field of another section is not a neighbour.
            $step = $direction === 'up' ? -1 : 1;
            $to = $at + $step;

            while (isset($ids[$to]) && (empty($active[$ids[$to]]) || $sectionOf($ids[$to]) !== $mine)) {
                $to += $step;
            }

            if (isset($ids[$to])) {
                [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            }

            // Whatever happened, number the rows 1..n so two fields never share a position again.
            foreach ($ids as $position => $fieldId) {
                $wanted = $position + 1;
                $current = (int) ($rows->firstWhere('id', $fieldId)->sort_order ?? 0);

                if ($current !== $wanted) {
                    DB::table(FieldRepository::FIELDS)->where('id', $fieldId)->update(['sort_order' => $wanted]);
                }
            }

            $this->audit->definition('fields.field_moved', $actor, (int) $actor->orgId, $entity, $def->id, $def->label, [], [], ['direction' => $direction]);
        });

        return $id;
    }

    // ──────────────────────────────────────────────────────────────────────────────────── offering to the platform

    /**
     * Offers an organisation's field to every organisation (platform owners only; each organisation then switches it on or off for itself).
     *
     * `$dry` changes nothing and says what would happen. Otherwise the definition's owner becomes the platform, the origin organisation is remembered and switched on, and no answer
     * moves.
     *
     * @return array{organisations: int, key_clashes: list<array{organisation: string}>}|int
     */
    public function offer(Actor $actor, int $id, bool $dry): array|int
    {
        $this->requireReady();
        [$entity, $def] = $this->manageable($actor, $id, 'edit');

        if (! $actor->isPlatformOwner) {
            throw FieldRefusal::forbidden('Only a platform owner can offer a field to every organisation.');
        }
        if ($def->scope !== Scope::ORG || $def->legacyCommonToAll || $def->ownerOrgId === null) {
            throw new FieldRefusal('Only a field that one organisation made can be offered to everybody.', 422);
        }
        if ($def->state !== State::ACTIVE) {
            throw new FieldRefusal('Show the field again before offering it.', 422);
        }

        $org = $def->ownerOrgId;

        $takenByPlatform = DB::table(FieldRepository::FIELDS)
            ->where('table_name', $entity->table)->where('field_name', $def->key)->where('scope', Scope::PLATFORM)
            ->where('is_deleted', 'N')->where('status', 1)->where('id', '<>', $id)->exists();

        if ($takenByPlatform) {
            throw FieldRefusal::field('label', 'The platform already offers a field called "' . $def->label . '" on ' . $entity->label . '.');
        }

        if ($dry) {
            return $this->offerPreview($entity, $def, $org);
        }

        try {
            DB::transaction(function () use ($actor, $entity, $def, $org): void {
                $now = now();

                DB::table(FieldRepository::FIELDS)->where('id', $def->id)->update([
                    'scope' => Scope::PLATFORM,
                    // The platform owns it: NULL (the table's foreign key to `school_setup` forbids 0). `common_to_all` stays 0: other readers take 1 to mean "on for everybody", which is NOT what an offer is.
                    'sub_institute_id' => null,
                    'live_key' => $this->liveKey(Scope::PLATFORM, null, $entity->table, $def->key),
                    'updated_by' => $actor->userId,
                    'updated_at' => $now,
                ]);

                $this->touchMeta($def->id, ['origin_sub_institute_id' => $org]);
                $this->putState($def->id, $org, true, $actor->userId);
                $this->audit->definition('fields.field_offered', $actor, (int) $actor->orgId, $entity, $def->id, $def->label);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw FieldRefusal::field('label', 'The platform already offers a field called "' . $def->label . '" on ' . $entity->label . '.');
            }

            throw $e;
        }

        return $id;
    }

    /**
     * Takes an offered field back to the organisation it came from, but only while nobody else has saved an answer to it. Platform owners only.
     */
    public function withdraw(Actor $actor, int $id): int
    {
        $this->requireReady();
        [$entity, $def] = $this->manageable($actor, $id, 'edit');

        if (! $actor->isPlatformOwner) {
            throw FieldRefusal::forbidden('Only a platform owner can take an offered field back.');
        }
        if ($def->scope !== Scope::PLATFORM || $def->originOrgId === null) {
            throw new FieldRefusal('This field is not an offered field with a known origin.', 422);
        }

        $others = (int) DB::table(FieldRepository::VALUES)
            ->where('field_id', $id)->where('sub_institute_id', '<>', $def->originOrgId)->whereNotNull('value')->where('value', '<>', '')->count();

        if ($others > 0) {
            throw new FieldRefusal('Other organisations have saved ' . $others . ' answer(s) to this field, so it cannot be taken back. Hide it instead; their answers are kept.', 422);
        }

        try {
            DB::transaction(function () use ($actor, $entity, $def, $id): void {
                DB::table(FieldRepository::FIELDS)->where('id', $id)->update([
                    'scope' => Scope::ORG,
                    'sub_institute_id' => $def->originOrgId,
                    'live_key' => $def->state === State::ACTIVE ? $this->liveKey(Scope::ORG, $def->originOrgId, $entity->table, $def->key) : null,
                    'updated_by' => $actor->userId,
                    'updated_at' => now(),
                ]);
                $this->audit->definition('fields.field_withdrawn', $actor, (int) $actor->orgId, $entity, $id, $def->label);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw FieldRefusal::field('label', 'The organisation that made this field has since made another called "' . $def->label . '", so it cannot be taken back.');
            }

            throw $e;
        }

        return $id;
    }

    /** An organisation switches a field the platform offers on or off for ITSELF (the organisation is always the token owner's). @return array{id: int, enabled: bool} */
    public function setOrgState(Actor $actor, int $id, bool $enabled): array
    {
        $this->requireReady();
        $org = $this->requireOrg($actor);
        $found = $this->fields->find($id);

        if ($found === null || $found['definition']->scope !== Scope::PLATFORM || $found['definition']->state !== State::ACTIVE) {
            throw FieldRefusal::notFound('That offered field no longer exists.');
        }

        $this->requireRight($actor, 'edit', $found['entity']);

        DB::transaction(function () use ($actor, $found, $id, $org, $enabled): void {
            $this->putState($id, $org, $enabled, $actor->userId);
            $this->audit->definition('fields.field_switched', $actor, $org, $found['entity'], $id, $found['definition']->label, [], [], ['state' => $enabled ? 'on' : 'off']);
        });

        return ['id' => $id, 'enabled' => $enabled];
    }

    /** How many saved answers hiding the field keeps, in THIS organisation. */
    public function impact(Actor $actor, int $id): int
    {
        $org = $this->requireOrg($actor);
        $found = $this->fields->find($id);

        if ($found === null || ! $this->visibleTo($found['definition'], $org, $this->actors->parentOf($org))) {
            throw FieldRefusal::notFound();
        }

        $this->requireRight($actor, 'view', $found['entity']);

        return $this->fields->answerCounts($org, [$id])[$id] ?? 0;
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────────── guards

    /**
     * The field and its kind of record, once the actor is proven to be allowed to change it. A field the actor's organisation cannot see at all is "not found" (it says nothing about
     * another organisation); one it can see but not change is refused in words.
     *
     * @return array{0: Entity, 1: FieldDefinition}
     */
    private function manageable(Actor $actor, int $id, string $verb): array
    {
        $org = $this->requireOrg($actor);
        $found = $this->fields->find($id);

        if ($found === null) {
            throw FieldRefusal::notFound();
        }

        /** @var Entity $entity */
        $entity = $found['entity'];
        /** @var FieldDefinition $def */
        $def = $found['definition'];

        if (! $this->visibleTo($def, $org, $this->actors->parentOf($org))) {
            throw FieldRefusal::notFound();
        }

        $this->requireRight($actor, $verb, $entity);

        if (! FieldAuthority::canManage($def, $org, $actor)) {
            throw FieldRefusal::forbidden(match (true) {
                $def->legacyCommonToAll => 'This is an older field that applies to every organisation. It cannot be changed here.',
                $def->scope === Scope::PLATFORM => 'This field is offered by the platform. Only a platform owner can change it; you can switch it on or off for your organisation.',
                $def->scope === Scope::GROUP && $actor->isDelegate => 'This field belongs to your group. Change it from the group\'s own account.',
                default => 'This field belongs to your group. Ask the group\'s administrator to change it.',
            });
        }

        return [$entity, $def];
    }

    /** May this organisation know the field exists (its own, its parent's group field, a platform field, an older "for everyone" field)? */
    private function visibleTo(FieldDefinition $d, int $orgId, ?int $parentId): bool
    {
        return $d->legacyCommonToAll
            || $d->scope === Scope::PLATFORM
            || $d->ownerOrgId === $orgId
            || ($d->scope === Scope::GROUP && $parentId !== null && $d->ownerOrgId === $parentId);
    }

    private function requireReady(): void
    {
        if (! FieldSchema::editorReady()) {
            throw new FieldRefusal('Field settings needs a database update before it can save changes. Nothing was changed.', 503);
        }
    }

    private function requireOrg(Actor $actor): int
    {
        if ($actor->orgId === null) {
            throw FieldRefusal::forbidden('Your account is not part of an organisation, so it cannot use Field settings.');
        }

        return $actor->orgId;
    }

    private function requireRight(Actor $actor, string $verb, Entity $entity): void
    {
        if (! $this->rights->allows($actor, $verb, $entity)) {
            throw FieldRefusal::forbidden($verb === 'view'
                ? 'Your role cannot open Field settings for ' . $entity->plural . '.'
                : 'Your role can look at Field settings for ' . $entity->plural . ' but not change them. Ask your administrator.');
        }
    }

    private function requireRoom(Entity $entity, int $org): void
    {
        $limit = (int) config('fields.limits.fields_per_entity', 40);
        $have = (int) DB::table(FieldRepository::FIELDS)->where('table_name', $entity->table)->where('sub_institute_id', $org)->where('is_deleted', 'N')->where('common_to_all', 0)->count();

        if ($have >= $limit) {
            throw new FieldRefusal('You have reached the limit of ' . $limit . ' custom fields for ' . $entity->plural . '. Hide one you no longer use first.', 422);
        }
    }

    /** @param array<string, mixed> $in */
    private function scopeForNew(Actor $actor, int $org, array $in): string
    {
        $scope = (string) ($in['scope'] ?? Scope::ORG);

        if (! in_array($scope, [Scope::ORG, Scope::GROUP], true)) {
            throw FieldRefusal::field('scope', 'A new field is made for your organisation, or for it and its branches. Offering to everybody is a separate step.');
        }

        if ($scope === Scope::GROUP) {
            if ($actor->isDelegate) {
                throw FieldRefusal::forbidden('A field for a whole group is made from the group\'s own account.');
            }
            if (GroupAccess::children($org) === []) {
                throw FieldRefusal::field('scope', 'This organisation has no branches yet, so there is nobody to share the field with.');
            }
        }

        return $scope;
    }

    // ─────────────────────────────────────────────────────────────────────────────────────────── input cleaning

    /**
     * Validates and normalises what the editor sent. On create every required key must be there; on update only the keys that were sent are looked at (and returned).
     *
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function clean(Entity $entity, array $in, string $type, bool $creating, ?FieldDefinition $existing = null): array
    {
        $limits = (array) config('fields.limits', []);
        $out = [];
        $errors = [];

        if ($creating || array_key_exists('label', $in)) {
            $label = trim((string) ($in['label'] ?? ''));

            if ($label === '') {
                $errors['label'][] = 'Give the field a name.';
            } elseif (mb_strlen($label) > (int) ($limits['label'] ?? 50)) {
                $errors['label'][] = 'Keep the name to ' . (int) ($limits['label'] ?? 50) . ' characters or fewer.';
            } else {
                $out['label'] = $label;
            }
        }

        if (array_key_exists('help_text', $in)) {
            $help = trim((string) ($in['help_text'] ?? ''));

            if (mb_strlen($help) > (int) ($limits['help'] ?? 255)) {
                $errors['help_text'][] = 'Keep the help line to ' . (int) ($limits['help'] ?? 255) . ' characters or fewer.';
            } else {
                $out['help_text'] = $help === '' ? null : $help;
            }
        }

        foreach (['required', 'sensitive'] as $flag) {
            if (array_key_exists($flag, $in)) {
                $out[$flag] = filter_var($in[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }

        if (array_key_exists('section', $in)) {
            $out['section'] = $entity->section(is_string($in['section']) ? $in['section'] : null);
        } elseif ($creating) {
            $out['section'] = $entity->defaultSection;
        }

        foreach (['view_roles', 'edit_roles'] as $list) {
            if (! array_key_exists($list, $in)) {
                continue;
            }

            $roles = array_values(array_unique(array_filter(array_map(static fn ($r): string => strtolower(trim((string) $r)), (array) ($in[$list] ?? [])), static fn (string $r): bool => $r !== '')));
            $unknown = array_values(array_diff($roles, RoleKey::ALL));

            if ($unknown !== []) {
                $errors[$list][] = 'Unknown role: ' . implode(', ', $unknown) . '.';
            } else {
                $out[$list] = $roles;
            }
        }

        $this->cleanNumbers($in, $type, $out, $errors);

        if (array_key_exists('preset', $in)) {
            $preset = Presets::clean(is_scalar($in['preset'] ?? null) ? (string) $in['preset'] : null);

            if ($preset === null) {
                $out['preset'] = null;
            } elseif (! in_array($type, [FieldType::TEXT, FieldType::TEXTAREA], true)) {
                $errors['preset'][] = 'A ready-made format only applies to a text field. A phone number and an email address have their own kinds of field.';
            } elseif (! Presets::isKnown($preset)) {
                $errors['preset'][] = 'Pick one of the ready-made formats.';
            } else {
                $out['preset'] = $preset;
            }
        }

        if (FieldType::hasChoices($type) && ($creating || array_key_exists('options', $in))) {
            $out['options'] = $this->cleanChoices($in['options'] ?? null, $limits, $errors);
        } elseif (! FieldType::hasChoices($type) && ! empty($in['options'])) {
            $errors['options'][] = 'Only a pick-one or pick-several field has choices.';
        }

        if ($errors !== []) {
            throw new FieldRefusal((string) (reset($errors)[0] ?? 'Check the highlighted fields.'), 422, $errors);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $out
     * @param  array<string, list<string>>  $errors
     */
    private function cleanNumbers(array $in, string $type, array &$out, array &$errors): void
    {
        foreach (['number_min' => 'smallest', 'number_max' => 'largest'] as $key => $word) {
            if (! array_key_exists($key, $in)) {
                continue;
            }

            $raw = trim((string) ($in[$key] ?? ''));

            if ($raw === '') {
                $out[$key] = null;
            } elseif ($type !== FieldType::NUMBER) {
                $errors[$key][] = 'A limit only applies to a number field.';
            } elseif (! AnswerValidator::isDecimal($raw) || mb_strlen($raw) > 32) {
                // The same plain form an answer is read in: a limit that is saved has to be one the check of an answer can apply (`.5`, `5.` and `1e2` are numbers to PHP, and limit nothing).
                $errors[$key][] = 'The ' . $word . ' number must be a number such as 5, -5 or 2.5.';
            } else {
                $out[$key] = $raw;
            }
        }

        $min = $out['number_min'] ?? null;
        $max = $out['number_max'] ?? null;

        if ($min !== null && $max !== null && (float) $min > (float) $max) {
            $errors['number_min'][] = 'The smallest number cannot be larger than the largest.';
        }
    }

    /**
     * @param  array<string, mixed>  $limits
     * @param  array<string, list<string>>  $errors
     * @return list<array{value: ?string, label: string}>
     */
    private function cleanChoices(mixed $raw, array $limits, array &$errors): array
    {
        $max = (int) ($limits['choices_per_field'] ?? 50);
        $labelMax = (int) ($limits['choice_label'] ?? 50);
        $valueMax = (int) ($limits['choice_value'] ?? 50);
        $items = [];
        $seen = [];

        foreach (is_array($raw) ? array_values($raw) : [] as $position => $choice) {
            $label = trim((string) (is_array($choice) ? ($choice['label'] ?? $choice['display_text'] ?? '') : $choice));

            if ($label === '') {
                continue;   // the editor leaves an empty row at the end of the list
            }
            if (mb_strlen($label) > $labelMax) {
                $errors['options'][] = 'Choice ' . ($position + 1) . ' is longer than ' . $labelMax . ' characters.';

                continue;
            }

            $same = mb_strtolower($label);

            if (isset($seen[$same])) {
                $errors['options'][] = 'Two choices are called "' . $label . '".';

                continue;
            }

            $seen[$same] = true;
            $given = is_array($choice) ? trim((string) ($choice['value'] ?? $choice['display_value'] ?? '')) : '';
            $items[] = ['value' => $given === '' ? null : mb_substr($given, 0, $valueMax), 'label' => $label];
        }

        if ($items === []) {
            $errors['options'][] = 'Add at least one choice.';
        } elseif (count($items) > $max) {
            $errors['options'][] = 'A field can have at most ' . $max . ' choices.';
        }

        return $items;
    }

    // ────────────────────────────────────────────────────────────────────────────────────── writing the parts

    /** @param list<array{value: ?string, label: string}> $choices */
    private function writeNewChoices(int $fieldId, array $choices): void
    {
        $used = [];

        foreach ($choices as $choice) {
            $value = $choice['value'] ?? self::uniqueValue($choice['label'], $used);
            $used[$value] = true;

            DB::table(FieldRepository::OPTIONS)->insert(['field_id' => $fieldId, 'display_text' => $choice['label'], 'display_value' => $value, 'is_active' => 1]);
        }
    }

    /**
     * Brings the stored choices to the list the editor sent WITHOUT losing any: a choice that is still listed keeps its stored value (its label may change), a new one is added, and one
     * that is no longer listed is hidden, so answers that used it still have a label to show.
     *
     * @param  list<array{value: ?string, label: string}>  $choices
     */
    private function reconcileChoices(int $fieldId, array $choices): void
    {
        $existing = DB::table(FieldRepository::OPTIONS)->where('field_id', $fieldId)->orderBy('id')->get();
        $byValue = [];
        $byLabel = [];
        $used = [];

        foreach ($existing as $row) {
            $byValue[(string) $row->display_value] = $row;
            $byLabel[mb_strtolower((string) $row->display_text)] ??= (string) $row->display_value;
            $used[(string) $row->display_value] = true;
        }

        $kept = [];

        foreach ($choices as $choice) {
            // A client that sends a choice by name only, with no stored value, means the choice of that name if there is one: it must not become a second copy.
            $value = $choice['value'] ?? ($byLabel[mb_strtolower($choice['label'])] ?? null);

            if ($value !== null && isset($byValue[$value])) {
                $row = $byValue[$value];
                $kept[$value] = true;

                if ((string) $row->display_text !== $choice['label'] || (int) ($row->is_active ?? 1) !== 1) {
                    DB::table(FieldRepository::OPTIONS)->where('id', $row->id)->update(['display_text' => $choice['label'], 'is_active' => 1]);
                }

                continue;
            }

            $value ??= self::uniqueValue($choice['label'], $used);
            $used[$value] = true;
            $kept[$value] = true;
            DB::table(FieldRepository::OPTIONS)->insert(['field_id' => $fieldId, 'display_text' => $choice['label'], 'display_value' => $value, 'is_active' => 1]);
        }

        foreach ($existing as $row) {
            if (! isset($kept[(string) $row->display_value]) && (int) ($row->is_active ?? 1) === 1) {
                DB::table(FieldRepository::OPTIONS)->where('id', $row->id)->update(['is_active' => 0]);
            }
        }
    }

    /** @param array<string, mixed> $values */
    private function touchMeta(int $fieldId, array $values): void
    {
        $now = now();

        if (DB::table(FieldRepository::META)->where('field_id', $fieldId)->exists()) {
            DB::table(FieldRepository::META)->where('field_id', $fieldId)->update($values + ['updated_at' => $now]);

            return;
        }

        DB::table(FieldRepository::META)->insert($values + ['field_id' => $fieldId, 'sensitive' => 0, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function putState(int $fieldId, int $orgId, bool $enabled, int $userId): void
    {
        $now = now();
        $where = ['field_id' => $fieldId, 'sub_institute_id' => $orgId];

        if (DB::table(FieldRepository::STATE)->where($where)->exists()) {
            DB::table(FieldRepository::STATE)->where($where)->update(['enabled' => $enabled ? 1 : 0, 'updated_by' => $userId, 'updated_at' => $now]);

            return;
        }

        try {
            DB::table(FieldRepository::STATE)->insert($where + ['enabled' => $enabled ? 1 : 0, 'updated_by' => $userId, 'created_at' => $now, 'updated_at' => $now]);
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            // Two requests raced to make the row: the other one won, this one is just the update.
            DB::table(FieldRepository::STATE)->where($where)->update(['enabled' => $enabled ? 1 : 0, 'updated_by' => $userId, 'updated_at' => $now]);
        }
    }

    /**
     * @return array{organisations: int, key_clashes: list<array{organisation: string}>}
     */
    private function offerPreview(Entity $entity, FieldDefinition $def, int $origin): array
    {
        $others = DB::table('school_setup')->where('id', '<>', $origin);

        if (FieldSchema::hasColumn('school_setup', 'deleted_at')) {
            $others->whereNull('deleted_at');
        }

        $clashing = DB::table(FieldRepository::FIELDS)
            ->where('table_name', $entity->table)->where('field_name', $def->key)->where('is_deleted', 'N')->where('common_to_all', 0)
            ->where('scope', Scope::ORG)->whereNotNull('sub_institute_id')->where('sub_institute_id', '<>', $origin)
            ->pluck('sub_institute_id')->unique()->all();

        $names = $clashing === [] ? [] : DB::table('school_setup')->whereIn('id', $clashing)->pluck('SchoolName', 'id')->all();

        return [
            'organisations' => (int) $others->count(),
            'key_clashes' => array_values(array_map(static fn ($id): array => ['organisation' => (string) ($names[$id] ?? ('#' . $id))], $clashing)),
        ];
    }

    // ───────────────────────────────────────────────────────────────────────────────────────────── keys, names

    private function nextSortOrder(Entity $entity, int $org): int
    {
        return 1 + (int) DB::table(FieldRepository::FIELDS)->where('table_name', $entity->table)->where('sub_institute_id', $org)->where('is_deleted', 'N')->max('sort_order');
    }

    /** The name a field answers to inside one organisation and kind of record: lower case letters, digits and underscores, from its label. Unique, or the call is refused in words. */
    private function makeKey(Entity $entity, int $org, string $label): string
    {
        if ($this->labelTaken($entity, $org, $label, 0)) {
            throw FieldRefusal::field('label', 'You already have a field called "' . $label . '" on ' . $entity->label . '. Open it, or pick another name.');
        }

        // A label with no Latin letters (Gujarati, Chinese ...) has no ASCII spelling: its key is "field", and a second one is "field_2", never a refusal that names somebody else's field.
        $base = self::slug($label, 44);
        $base = $base === '' ? 'field' : $base;
        $key = $base;

        for ($n = 2; $n < 500 && DB::table(FieldRepository::FIELDS)
            ->where('table_name', $entity->table)->where('sub_institute_id', $org)->where('field_name', $key)->where('is_deleted', 'N')->exists(); $n++) {
            $key = $base . '_' . $n;
        }

        return $key;
    }

    private function labelTaken(Entity $entity, int $org, string $label, int $exceptId): bool
    {
        return DB::table(FieldRepository::FIELDS)
            ->where('table_name', $entity->table)->where('sub_institute_id', $org)->where('is_deleted', 'N')->where('id', '<>', $exceptId)
            ->whereRaw('LOWER(field_label) = ?', [mb_strtolower($label)])->exists();
    }

    private function liveKey(string $scope, ?int $org, string $table, string $key): string
    {
        return ($scope === Scope::PLATFORM || $org === null ? 'platform' : (string) $org) . '|' . $table . '|' . $key;
    }

    private function clashOrRethrow(QueryException $e, Entity $entity, int $org, string $label): \Throwable
    {
        return $this->isUniqueViolation($e)
            ? FieldRefusal::field('label', 'You already have a field called "' . $label . '" on ' . $entity->label . '. Open it, or pick another name.')
            : $e;
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000' || str_contains(strtolower($e->getMessage()), 'unique constraint failed');
    }

    public static function slug(string $text, int $max): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii($text))), '_');

        return mb_substr($slug, 0, $max);
    }

    /** @param array<string, true> $used */
    private static function uniqueValue(string $label, array $used): string
    {
        $base = self::slug($label, 45);
        $base = $base === '' ? 'choice' : $base;
        $value = $base;

        for ($n = 2; isset($used[$value]); $n++) {
            $value = $base . '_' . $n;
        }

        return $value;
    }

    /** @param list<string> $roles */
    private static function csv(array $roles): ?string
    {
        return $roles === [] ? null : implode(',', $roles);
    }
}
