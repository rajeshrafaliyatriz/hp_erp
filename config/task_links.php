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

    /*
     * A task made from a CRM record that has no real due date of its own gets "the day it was assigned + this many days" as its due date (owner's decision, 9 Dec 2026: 3).
     * Without a grace period it was due on the assignment day and overdue the next morning, so a person holding 100 leads showed 100 overdue tasks a day later. An entry of
     * config/task_link_sources.php can override it with its own `grace_days` (a support ticket uses 0: it is urgent).
     */
    'grace_days' => (int) env('TASK_LINKS_GRACE_DAYS', 3),
];
