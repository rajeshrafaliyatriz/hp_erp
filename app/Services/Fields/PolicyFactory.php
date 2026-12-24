<?php

namespace App\Services\Fields;

use App\Domain\Fields\Policy\RecordPolicy;
use App\Domain\Fields\Policy\RoleSetPolicy;
use App\Services\Fields\Policies\DenyPolicy;
use App\Services\Fields\Policies\DocumentFolderPolicy;
use App\Services\Fields\Policies\LeavePolicy;
use App\Services\Fields\Policies\MenuRightPolicy;

/**
 * The access rule of a kind of record, built from its registry entry. An entry that names a rule this class does not know gets the rule that refuses everybody: a typo in the registry
 * must fail closed, never open.
 */
final class PolicyFactory
{
    public function for(Entity $entity): RecordPolicy
    {
        $policy = $entity->policy;

        return match ($policy['type'] ?? null) {
            'role_set' => new RoleSetPolicy(
                array_values((array) ($policy['view'] ?? [])),
                array_values((array) ($policy['edit'] ?? [])),
                (bool) ($policy['self_view'] ?? false),
            ),
            'menu_right' => new MenuRightPolicy(
                array_values(array_map('strval', (array) ($policy['links'] ?? []))),
                array_values(array_map('intval', (array) ($policy['menu_ids'] ?? []))),
            ),
            'leave' => new LeavePolicy(),
            'document_folder' => new DocumentFolderPolicy(),
            default => new DenyPolicy(),
        };
    }
}
