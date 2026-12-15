<?php

/**
 * The audit log's own events and the security events every module shares: signing in, being refused, changing permissions.
 * One file per module group; a type may be defined in ONE file only (AuditCatalogue::all() refuses a duplicate).
 */
return [
    'auth.signed_in' => [
        'module' => 'auth', 'sub_module' => 'Sign-in', 'tier' => 'security', 'label' => 'Signed in',
        'subject' => 'user', 'changes' => false,
        'summary' => '{actor} signed in',
    ],
    'auth.sign_in_failed' => [
        'module' => 'auth', 'sub_module' => 'Sign-in', 'tier' => 'security', 'label' => 'Sign-in failed',
        'subject' => 'user', 'changes' => false,
        'summary' => 'A sign-in to the account of {subject|an unknown person} failed ({with:reason|wrong details})',
    ],
    'auth.signed_out' => [
        'module' => 'auth', 'sub_module' => 'Sign-in', 'tier' => 'activity', 'label' => 'Signed out',
        'subject' => 'user', 'changes' => false,
        'summary' => '{actor} signed out',
    ],
    'auth.password_changed' => [
        'module' => 'auth', 'sub_module' => 'Password', 'tier' => 'security', 'label' => 'Password changed',
        'subject' => 'user', 'changes' => false,
        'summary' => '{actor} changed the password of {subject|their own account}',
    ],
    'access.denied' => [
        'module' => 'auth', 'sub_module' => 'Access', 'tier' => 'security', 'label' => 'Access refused',
        'changes' => false,
        'summary' => '{actor} was refused: {with:what|a protected action}',
    ],

    // The coverage floor (App\Domain\Audit\Floor\ChangeFloor): a successful change request whose module wrote no event of its own. It says THAT something was changed, by whom,
    // where and how, and nothing about the values: it is `partial` on purpose, and the module is set per event (the type names no module).
    'http.change' => [
        'sub_module' => 'Change recorded by the platform', 'tier' => 'activity', 'label' => 'Change made',
        'summary' => '{actor} made a change in {with:area|the system}: {with:what|a change was saved}',
    ],

    // The audit log auditing itself.
    'audit.exported' => [
        'module' => 'audit', 'sub_module' => 'Export', 'tier' => 'security', 'label' => 'Audit log exported',
        'changes' => false,
        'summary' => '{actor} exported {with:rows|some} audit records',
    ],
    // Sealing and verifying are platform-wide (they cover every organisation), and an event needs an organisation: their results live in `g2g_audit_seal` and
    // `storage/app/audit-verify.json`, shown on the health strip, and are not events.

    // Permissions. Older events of this type carry a JSON payload that RightsChangeText already turns into a sentence.
    'rights.changed' => [
        'module' => 'rbac', 'sub_module' => 'Permissions', 'tier' => 'security', 'label' => 'Permissions changed',
        'subject' => 'role', 'changes' => false,
        'summary_payload' => 'App\Support\RightsChangeText::describe',
    ],
];
