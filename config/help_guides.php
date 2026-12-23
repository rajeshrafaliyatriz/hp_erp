<?php

/*
|--------------------------------------------------------------------------
| Help Guide / Support (Platform Services)
|--------------------------------------------------------------------------
|
| Docs/platform-services/help-guide/02-CONTRACT.md section 3. A GUIDE is one PDF in the Document Library (`document_type = help_guide`); an ENTRY (`help_guide_entries`) places it
| in a module, and optionally on a screen. Everything a person can read, and what they may write, is decided in App\Services\Help (HelpGuideAccess is the one place of the read rules).
*/

return [

    // The organisation that holds the PLATFORM guides, which every organisation reads. 6 is the owner's own company ("Scholar Clone"); the lead confirms it with the owner before the
    // first write on db3.
    'master_sub_institute_id' => (int) env('HELP_GUIDES_MASTER_SUB_INSTITUTE_ID', 6),

    // What the library row of a guide carries in `document_library.document_type`. Deliberately NOT listed in config/documents.php `types` (contract 5.6): a guide is made through
    // the Help section so that every guide has an entry.
    'document_type' => 'help_guide',

    // The access_link of the hidden Platform Services row that carries the rights (view / add / edit / delete) of this screen.
    'menu_link' => '/platform-services/help-guide',

    // The organisation-wide library folder an uploaded guide is filed in when the person chose none (and the root of the seeded tree: "Help Guides" > module name).
    'folder_name' => 'Help Guides',

    // Places that are not a level-1 row of the menu but can still hold guides.
    'extra_modules' => [
        ['link' => '/platform-services', 'label' => 'Platform Services', 'sort' => 900],
        ['link' => '/documents', 'label' => 'Document Library', 'sort' => 910],
    ],

    // content_type => the words a person sees
    'content_types' => [
        'start_here' => 'Start here',
        'task' => 'How to',
        'reference' => 'Reference',
    ],

    // null: use documents.max_upload_kb (read at the moment of use, see App\Services\Help\HelpGuides::maxUploadKb)
    'max_upload_kb' => null,

    // How far back the author's insights look.
    'insights_days' => 90,

    // help:seed-guides. The connections the command will work on at all (the PHPUnit database is added by its own tests) and the ones that are the shared production database and need
    // the extra --i-confirm-db3 flag to write.
    'seed_connections' => ['mysql', 'live', 'db3'],
    'db3_connections' => ['live', 'db3'],
    // Where the seed command's undo files and the menu migration's snapshot go. null: storage/app/help-guides
    'work_dir' => null,
    'manifest' => 'Docs/platform-services/help-guide/output/manifest.json',
];
