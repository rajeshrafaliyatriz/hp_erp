<?php

/**
 * Platform Services > Field settings: the custom fields an organisation asks of its records, and the answers people give to them.
 *
 * Two kinds of event. A DEFINITION changed (a field was added, edited, hidden, offered, switched on or off, moved): the subject is the field, in the words an administrator knows. An ANSWER
 * changed (somebody set or changed a custom field of an employee, a lead, a leave request ...): the subject is the RECORD, and the field's name is in the sentence. A field its administrator
 * marked sensitive has its own type whose change keeps only the fact that it changed: the value never enters the log (`changed_only`), whoever reads the log.
 *
 * The writer is `App\Services\Fields\FieldAudit`, called inside the transaction that makes the change.
 */

$definition = [
    'module' => 'platform', 'sub_module' => 'Field settings', 'tier' => 'business', 'subject' => 'custom_field',
];

return [
    'fields.field_created' => $definition + [
        'label' => 'Custom field added',
        'summary' => '{actor} added the custom field {subject} to {with:record|a record}',
        'fields' => [
            'label' => ['label' => 'Name'],
            'type' => ['label' => 'Kind of answer'],
            'required' => ['label' => 'Required', 'type' => 'bool'],
            'scope' => ['label' => 'Who gets it'],
            'section' => ['label' => 'Where it shows'],
            'sensitive' => ['label' => 'Answers hidden in lists and downloads', 'type' => 'bool'],
        ],
    ],

    'fields.field_updated' => $definition + [
        'label' => 'Custom field changed',
        'summary' => '{actor} changed the custom field {subject} on {with:record|a record}',
        'fields' => [
            'label' => ['label' => 'Name'],
            'help_text' => ['label' => 'Help text'],
            'required' => ['label' => 'Required', 'type' => 'bool'],
            'section' => ['label' => 'Where it shows'],
            'sensitive' => ['label' => 'Answers hidden in lists and downloads', 'type' => 'bool'],
            'view_roles' => ['label' => 'Who can see it'],
            'edit_roles' => ['label' => 'Who can change it'],
            'number_min' => ['label' => 'Smallest allowed'],
            'number_max' => ['label' => 'Largest allowed'],
            'preset' => ['label' => 'Format'],
            'options' => ['label' => 'Choices'],
        ],
    ],

    'fields.field_hidden' => $definition + [
        'label' => 'Custom field hidden', 'changes' => false,
        'summary' => '{actor} hid the custom field {subject} on {with:record|a record}; the answers already saved were kept',
    ],

    'fields.field_shown' => $definition + [
        'label' => 'Custom field shown again', 'changes' => false,
        'summary' => '{actor} showed the custom field {subject} again on {with:record|a record}',
    ],

    // `array_replace`, not `+`: on a key clash `+` keeps the LEFT side, which would have silently kept the base tier ("business") for an event that is only activity.
    'fields.field_moved' => array_replace($definition, [
        'label' => 'Custom field moved', 'tier' => 'activity', 'changes' => false,
        'summary' => '{actor} moved the custom field {subject} {with:direction|up} on {with:record|a record}',
    ]),

    'fields.field_offered' => $definition + [
        'label' => 'Custom field offered to every organisation', 'changes' => false,
        'summary' => '{actor} offered the custom field {subject} on {with:record|a record} to every organisation; each decides for itself whether to use it',
    ],

    'fields.field_withdrawn' => $definition + [
        'label' => 'Offered custom field taken back', 'changes' => false,
        'summary' => '{actor} took the offered custom field {subject} on {with:record|a record} back to the organisation that made it',
    ],

    'fields.field_switched' => $definition + [
        'label' => 'Offered custom field switched on or off', 'changes' => false,
        'summary' => '{actor} switched the offered custom field {subject} on {with:record|a record} {with:state|on} for their organisation',
    ],

    'fields.answer_changed' => [
        'module' => 'platform', 'sub_module' => 'Field settings', 'tier' => 'business', 'label' => 'Custom field answer changed',
        'summary' => '{actor} changed {with:field|an answer} on {subject}',
        'fields' => ['answer' => ['label' => 'Answer']],
    ],

    'fields.sensitive_answer_changed' => [
        'module' => 'platform', 'sub_module' => 'Field settings', 'tier' => 'business', 'label' => 'Sensitive custom field answer changed',
        'summary' => '{actor} changed the sensitive answer {with:field|} on {subject} (the value is not kept in this log)',
        'fields' => ['answer' => ['label' => 'Answer', 'class' => 'changed_only']],
    ],
];
