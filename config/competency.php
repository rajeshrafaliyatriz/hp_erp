<?php

/*
|--------------------------------------------------------------------------
| Capability Intelligence (competency) settings
|--------------------------------------------------------------------------
|
| THE MATRIX LOCK ON THE CAPABILITY WRITE ENDPOINTS (QF20, decisions DEC22 / DEC22b, 5 Dec 2026).
|
| Routes marked `capgate:/<screen access link>@<add|edit|delete>` (App\Http\Middleware\RequireMatrixGate) accept a write only from an administrator or from a profile
| that holds that right on that screen in Role & Permissions. By the owner's choice they are ENFORCED EVERYWHERE the moment the code is deployed.
|
| The two settings below are an EMERGENCY LEVER for deploy day, not a mode to live in. They are not set by default.
|
|   COMPETENCY_MATRIX_GATES_OFF=true                 every organisation passes (the lock behaves as if it were not there)
|   COMPETENCY_MATRIX_GATES_EXEMPT_TENANTS=3,7       only these organisations pass; everyone else stays locked
|
| Before relying on the lock in an organisation, its HR Manager profile must hold add / edit / delete on the screens it works in (measured 5 Dec: HR holds view-only
| everywhere, 18 HR Manager profiles). See Docs/capability-intelligence/09-GATE-SWEEP-PROPOSAL.md.
*/

return [
    'matrix_gates_off' => (bool) env('COMPETENCY_MATRIX_GATES_OFF', false),

    'matrix_gates_exempt_tenants' => array_values(array_filter(array_map('intval', explode(',', (string) env('COMPETENCY_MATRIX_GATES_EXEMPT_TENANTS', ''))))),
];
