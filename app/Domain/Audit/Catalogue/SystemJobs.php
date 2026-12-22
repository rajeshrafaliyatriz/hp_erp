<?php

/**
 * Things the PLATFORM does by itself, on a schedule, without a person pressing anything: the audit trail of an automated action. The actor of every event here is the system
 * (kind `schedule`, named after the command that ran), so a person reading "who deleted this?" gets an honest answer, not a gap.
 *
 * Only the jobs that DELETE or WITHDRAW something are here: a person cannot get a permanently deleted document back, and a withdrawn group access changes who may sign in as whom.
 * The writers are `App\Console\Commands\DocumentsPurgeTrash`, `PurgeIdmsTrash` and `App\Services\Group\GroupDelegates::reap()`.
 */
return [
    'documents.trash_purged' => [
        'module' => 'documents', 'sub_module' => 'Automatic clean-up', 'tier' => 'business', 'label' => 'Trash emptied by the system', 'subject' => 'document_library', 'changes' => false,
        'summary' => '{actor} permanently deleted {with:count} documents from the {with:library|document library} trash (they had been there more than {with:days} days)',
    ],

    'group.delegate_revoked' => [
        'module' => 'rbac', 'sub_module' => 'Group access', 'tier' => 'security', 'label' => 'Group access withdrawn by the system', 'subject' => 'user', 'changes' => false,
        'summary' => '{actor} withdrew the group access of {subject}: {with:why|the group grant no longer covers them}',
    ],
];
