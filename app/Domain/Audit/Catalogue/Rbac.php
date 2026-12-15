<?php

/**
 * Roles and Permissions: what a role may see and who holds it. (The permission matrix itself is recorded by RoleRightsService as `rights.changed`; see Core.php.)
 */
return [
    'role.data_scope_changed' => [
        'module' => 'rbac', 'sub_module' => 'Data scope', 'tier' => 'security', 'label' => 'Role data scope changed', 'subject' => 'role',
        'summary' => '{actor} changed what the role "{subject}" can see, from "{old:data_scope}" to "{new:data_scope}"',
        'fields' => [
            'data_scope' => [
                'label' => 'What the role can see', 'type' => 'status', 'kind' => 'status',
                'map' => [
                    'self' => 'Their own records only',
                    'team' => 'Their own, and the people who report to them',
                    'department' => 'Everybody in their department',
                    'organization' => 'Everybody in the organisation',
                ],
            ],
        ],
    ],
];
