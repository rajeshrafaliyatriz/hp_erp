<?php

/*
|--------------------------------------------------------------------------
| The e-mail safety valve of the event path
|--------------------------------------------------------------------------
|
| WHAT THIS IS. `events:react` turns recorded events into in-app notices and, when the organisation allows it, into e-mail. Before this file the only brake on that e-mail was the
| per-organisation switch (`school_setup.outbound_email_enabled`) and the global `G2G_NOTIFY_EMAIL`: no "off" for the scheduler, no age limit, no preview. Turning the scheduler on
| for the first time would therefore have mailed whatever had piled up, and whatever the sweeps (`gtm:tick`, the credential scan) manufacture in the first hour.
|
| THE VALVE LIVES INSIDE THE E-MAIL STEP, NOT AROUND THE COMMAND. With the mode below `off`, in-app notices, enrolments, certificates and every other reactor behave exactly as
| before; only the e-mail step refuses, BEFORE it claims a delivery row and BEFORE any mail connection is built. This file is read ONLY by the event path
| (App\Support\MailGate::notificationEmailAllowed); invitations, password mail and scheduled reports keep their own gate untouched.
|
| `email_mode`          off | allowlist | on        DEFAULT OFF. Env NOTIFY_EMAIL_MODE. Anything else reads as off.
|                         off        no e-mail from events, whatever else is switched on (in-app only).
|                         allowlist  an e-mail only to an address (or a whole domain) listed in `email_allowlist`, and only for an organisation that is open for e-mail.
|                         on         today's behaviour: any organisation open for e-mail (the second key), any person who has not opted out.
| `email_allowlist`     NOTIFY_EMAIL_ALLOWLIST, comma separated: full addresses (asha@example.com) or domains (@example.com or example.com).
| `max_event_age_days`  NOTIFY_MAX_EVENT_AGE_DAYS, default 7. The dispatcher records an event older than this as `skipped` ("older than N days"): no in-app notice, no e-mail.
|                       THE SKIP IS PERMANENT (a reactor's ledger is never cleared), so read `events:react --dry-run` first. 0 switches the cutoff off.
| `max_email_per_run`   NOTIFY_MAX_EMAIL_PER_RUN, default 25. A circuit breaker for one `events:react` run: the dispatcher stops after this many e-mails and leaves the rest of the
|                       events pending for the next run. 0 means no limit.
|
| A run can override the first two on the command line (`events:react --email=off|allowlist|on --max-age-days=N --max-email=N`).
|
| CONSEQUENCE TO KNOW: while the mode is off, a fresh event is delivered in-app and recorded as done, so its e-mail is NOT sent later when e-mail is opened. That is the point
| (no flood); it means "opening e-mail" only affects events recorded after that moment.
|
| NO CLOSURES, NO OBJECTS: `php artisan config:cache` serialises this file.
*/

$allowlist = array_values(array_filter(array_map(
    static fn ($entry) => strtolower(trim((string) $entry)),
    explode(',', (string) env('NOTIFY_EMAIL_ALLOWLIST', ''))
), static fn ($entry) => $entry !== ''));

return [
    'email_mode' => strtolower(trim((string) env('NOTIFY_EMAIL_MODE', 'off'))),

    'email_allowlist' => $allowlist,

    'max_event_age_days' => max(0, (int) env('NOTIFY_MAX_EVENT_AGE_DAYS', 7)),

    'max_email_per_run' => max(0, (int) env('NOTIFY_MAX_EMAIL_PER_RUN', 25)),
];
