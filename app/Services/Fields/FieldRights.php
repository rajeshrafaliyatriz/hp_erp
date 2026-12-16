<?php

namespace App\Services\Fields;

use App\Domain\Fields\Actor;
use App\Support\MenuRight;

/**
 * Who may open and who may change FIELD SETTINGS (not the answers: those follow the record, see `RecordPolicy`).
 *
 * The routes are gated by `platformright:<module row>|<fixed row>,<verb>` (routes/fields.php). That gate is only the DOOR: with no `?module=` it lets in anybody who holds the verb on ANY
 * module row, so it cannot tell "may manage the fields of an employee" from "may manage the fields of a CRM lead". This class asks the same question of the same rights matrix
 * (`MenuRight::can`) PER KIND OF RECORD, and every controller calls it before it touches a definition (finding FS-022: a holder of only the CRM row used to be able to define a field
 * on `tbluser`).
 *
 * Two rows can grant a verb: the hidden Field settings row (`config('fields.rights.link')`, granted to administrators) or the Platform Services row of the record's module (the row the old
 * screen was gated by, so an administrator who could open the old page can still open the new one).
 */
final class FieldRights
{
    public const VERBS = ['view', 'add', 'edit', 'delete'];

    public const MODULES = ['organization', 'hrms', 'talent', 'lms', 'competency', 'task', 'crm'];

    public function __construct(
        private readonly string $fixedLink = '/platform-services/fields-configuration',
        private readonly string $moduleTemplate = '/platform-services/workflow?module={module}',
    ) {
    }

    public static function make(): self
    {
        return new self(
            (string) config('fields.rights.link', '/platform-services/fields-configuration'),
            (string) config('fields.rights.module_template', '/platform-services/workflow?module={module}'),
        );
    }

    /** May the actor do `$verb` to the fields of this kind of record (null: to Field settings in general, i.e. on any kind of record)? */
    public function allows(Actor $actor, string $verb, ?Entity $entity = null): bool
    {
        $profile = (int) ($actor->profileId ?? 0);

        if ($actor->orgId === null || $profile <= 0 || ! in_array($verb, self::VERBS, true)) {
            return false;
        }

        $fixed = MenuRight::idForAccessLink($this->fixedLink);

        if ($fixed !== null && MenuRight::can($profile, (int) $fixed, $actor->orgId, $verb)) {
            return true;
        }

        foreach ($entity !== null ? [$entity->module] : self::MODULES as $module) {
            $id = MenuRight::idForAccessLink(str_replace('{module}', $module, $this->moduleTemplate));

            if ($id !== null && MenuRight::can($profile, (int) $id, $actor->orgId, $verb)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{view: bool, add: bool, edit: bool, delete: bool} */
    public function of(Actor $actor, ?Entity $entity = null): array
    {
        $out = [];

        foreach (self::VERBS as $verb) {
            $out[$verb] = $this->allows($actor, $verb, $entity);
        }

        return $out;
    }
}
