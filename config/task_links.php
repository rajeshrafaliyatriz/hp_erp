<?php

/*
 * Linked tasks: one `task` row for a piece of work that also lives in another
 * module (a support ticket, a CRM follow-up, a CRM record someone was assigned).
 *
 * The switch is OFF unless it is turned on in the environment, so the code can
 * be deployed before the `task_links` table exists on a host and nothing
 * changes until the owner decides. See Docs/task-integration/CONTRACT.md.
 */
return [
    'enabled' => (bool) env('TASK_LINKS_ENABLED', false),
];
