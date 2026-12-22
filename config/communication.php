<?php

/*
 * Communication (Platform Services): Docs/platform-services/communication/CONTRACT.md.
 *
 * The two allowlist keys are the owner's own test recipients. They live ONLY in the local .env (never in git, never in a doc); this file reads them and nothing
 * else. Every other number here is a default the contract names, in code on purpose: a limit that changes with a stray .env line is a limit nobody reviewed.
 */
$list = fn (string $key): array => array_values(array_filter(array_map('trim', explode(',', (string) env($key, '')))));

return [

    /*
     * The safety floor: enforce | shadow | off | auto.
     *   enforce  only the allowlist below may receive anything, on every channel, for every organisation.
     *   shadow   nothing is held; the ledger records what WOULD have been held.
     *   off      the floor does not look at all.
     *   auto     (default) enforce when the web request itself arrives on a developer address (localhost, a private IP, .local, .test), else shadow. A command-line
     *            run cannot tell, so it stays in shadow: SET COMM_FLOOR=enforce ON EVERY DEVELOPER MACHINE. It is never decided from APP_ENV (the live site says
     *            "local") or from APP_URL (Laravel defaults it to http://localhost when it is not set).
     */
    'floor' => env('COMM_FLOOR', 'auto'),

    /*
     * Who may receive a message while the floor is enforcing or an organisation is in sandbox mode. E-mail entries are addresses or @domains; phone entries are
     * any common writing of a mobile number (+91 is assumed for a bare ten-digit Indian mobile).
     */
    'allowlist' => [
        'emails' => $list('COMM_TEST_ALLOWLIST_EMAIL'),
        'phones' => $list('COMM_TEST_ALLOWLIST_PHONE'),
    ],

    // When true the floor also judges the `array` and `log` mail transports (they cannot deliver anything, so by default it leaves them alone and the existing tests run
    // untouched). A test of the floor itself sets this.
    'judge_harmless_transports' => false,

    // A connection tester may reach a host inside our own network only when this is true (a developer testing against a local capture server).
    'allow_private_targets' => (bool) env('COMM_ALLOW_PRIVATE_TARGETS', false),

    // A message the old senders handed over and never reported on becomes `unknown` after this many minutes (they cannot see a failure).
    'legacy_unknown_after_minutes' => 10,

    // At most this many ledger rows for one legacy mail (one per recipient); the rest are counted in the first row.
    'max_legacy_rows_per_mail' => 20,

    // A waiting message older than this is not sent: a clock that starts late must never flood.
    'expire_days' => 7,

    // To-address and body of finished messages are cleared after this many days (the row, its state and its events stay).
    'retention_days' => 180,

    /*
     * Google sign-in for a personal or shared mailbox (send-only scope `gmail.send`), HIDDEN until the owner supplies a Google Cloud OAuth client (Web). With these two keys empty the driver
     * refuses to send, in a sentence, and the Accounts screen lists no Google account. The client is the owner's, kept only in the local .env: never in git.
     */
    'google' => [
        'client_id' => env('COMM_GOOGLE_CLIENT_ID'),
        'client_secret' => env('COMM_GOOGLE_CLIENT_SECRET'),
    ],

    'dispatch' => [
        'max_seconds' => 50,
        'batch' => 25,
        'lease_seconds' => 300,
        // attempt 1 failed: wait the first number, and so on (four attempts in all: MessageState::MAX_ATTEMPTS)
        'backoff_minutes' => [2, 10, 60],
    ],
];
