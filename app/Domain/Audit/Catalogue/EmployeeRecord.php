<?php

use App\Domain\EmployeeRecord\Options;

/**
 * People > Employee record: the emergency contacts, the responsibilities and the level of responsibility of an employee (docs/organization-management/CONTRACT.md, sections 4.2, 4.3 and 5.5).
 *
 * Written by the Employee record's own services (App\Domain\EmployeeRecord), inside the transaction of the change, with `Audit::event(...)`. The registry picks this file up on its own (every
 * file in this folder is registered by AuditCatalogue::all()); nothing else lists it.
 *
 * PERSONAL DATA IS NEVER IN AN ENTRY. An emergency contact is a third person's name, number and address. The entry says that a contact was added, changed or removed, how they are related and
 * whether they are the main contact; a change says WHICH KIND of detail changed ("Name", "Phone number", "Email") with the value hidden: those fields are `class => changed_only`, so only the fact
 * that they changed is stored (the value is compared in memory by ChangeSet and never written). The sentences use the actor and the employee only, never the contact.
 *
 * A responsibility and a level are work facts, not personal data: the title of a responsibility and the NAME of a level (never the row id it is stored under) are in the entry.
 */
$record = ['module' => 'hrms', 'sub_module' => 'Employee record', 'tier' => 'business', 'subject' => 'employee'];

return [
    // ---- Emergency contacts -------------------------------------------------------------------------------------------------------------------------------------------------
    'employee.emergency_contact_added' => $record + [
        'label' => 'Emergency contact added', 'changes' => false,
        'summary' => '{actor} added an emergency contact ({with:relationship|relationship not stated}) for {subject}',
    ],
    'employee.emergency_contact_changed' => $record + [
        'label' => 'Emergency contact changed',
        'summary' => '{actor} changed an emergency contact ({with:relationship|relationship not stated}) of {subject}',
        'fields' => [
            'full_name' => ['label' => 'Name', 'class' => 'changed_only'],
            'relationship' => ['label' => 'Relationship', 'type' => 'status', 'map' => Options::RELATIONSHIPS],
            'relationship_other' => ['label' => 'Relationship (other)', 'class' => 'changed_only'],
            'phone' => ['label' => 'Phone number', 'class' => 'changed_only'],
            'alt_phone' => ['label' => 'Alternate phone number', 'class' => 'changed_only'],
            'email' => ['label' => 'Email', 'class' => 'changed_only'],
            'is_primary' => ['label' => 'Main contact', 'type' => 'bool'],
        ],
    ],
    'employee.emergency_contact_removed' => $record + [
        'label' => 'Emergency contact removed', 'changes' => false,
        'summary' => '{actor} removed an emergency contact ({with:relationship|relationship not stated}) of {subject}',
    ],

    // ---- Responsibilities ---------------------------------------------------------------------------------------------------------------------------------------------------
    'employee.responsibility_added' => $record + [
        'label' => 'Responsibility added', 'changes' => false,
        'summary' => '{actor} added the responsibility "{with:title}" (level {with:level}) for {subject}',
    ],
    'employee.responsibility_changed' => $record + [
        'label' => 'Responsibility changed',
        'summary' => '{actor} changed the responsibility "{with:title}" of {subject}',
        'fields' => [
            'title' => ['label' => 'Title'],
            'level' => ['label' => 'Level', 'type' => 'number'],
            'details' => ['label' => 'Details', 'class' => 'changed_only'],
        ],
    ],
    'employee.responsibility_removed' => $record + [
        'label' => 'Responsibility removed', 'changes' => false,
        'summary' => '{actor} removed the responsibility "{with:title}" (level {with:level}) of {subject}',
    ],

    // ---- Level of responsibility ----------------------------------------------------------------------------------------------------------------------------------------------
    // The values are the NAMES of the levels ("Apply"), never the row id the level is stored under.
    'employee.level_changed' => $record + [
        'label' => 'Level of responsibility changed',
        'summary' => '{actor} changed the level of responsibility of {subject} from {old:level|not set} to {new:level|not set}',
        'fields' => [
            'level' => ['label' => 'Level of responsibility', 'kind' => 'assignment'],
        ],
    ],
];
