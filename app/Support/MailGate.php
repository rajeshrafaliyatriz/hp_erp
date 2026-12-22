<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * THE SINGLE GATE EVERY OUTBOUND MAIL PATH PASSES THROUGH.
 *
 * WHY THIS EXISTS
 *
 * "Email is off" was treated as a global guarantee for the whole of this
 * engagement. Measured 2026-08-13, it was a property of ONE FILE:
 *
 *     send sites in app/                    9
 *     files containing a send               7
 *       CONSULT G2G_NOTIFY_EMAIL            1   <- NotificationSender only
 *       DO NOT consult it                   6
 *
 * A CONSTRAINT THAT READS AS GLOBAL AND HOLDS LOCALLY IS WORSE THAN NO
 * CONSTRAINT, BECAUSE IT STOPS PEOPLE LOOKING. Six files could send while the
 * flag said off, and nobody checked because the flag looked like the answer.
 *
 * WHY A GATE AND NOT SIX FIXES
 *
 * A per-route fix leaves the same false guarantee in place for whatever is added
 * next. The suite asserts that NO send site bypasses this class, so an eighth
 * file cannot quietly reintroduce the gap - which is the only form of this that
 * survives the codebase growing.
 *
 * THE FLAG'S MEANING IS UNCHANGED. This does not turn email on, weaken the three
 * conditions on G2G_NOTIFY_EMAIL, or add a second switch. It makes the existing
 * switch mean what everyone already believed it meant.
 */
final class MailGate
{
    /**
     * May this process send mail at all?
     *
     * Reads the same env var, the same way, as NotificationSender did when it was
     * the only file consulting it - so nothing about the flag's semantics moves.
     */
    public static function allowed(): bool
    {
        return filter_var(env('G2G_NOTIFY_EMAIL', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Why a send was refused, for logs and for API responses.
     *
     * Callers are expected to report this rather than to fail silently: a send
     * that is dropped without a word is indistinguishable from one that was
     * delivered, which is the shape of defect this codebase has produced twice
     * already (a 200 with no row, and a 200 with no email).
     */
    public static function reason(): string
    {
        return 'Outbound email is disabled for this environment (G2G_NOTIFY_EMAIL).';
    }

    /**
     * May this process send mail FOR ONE ORGANISATION?
     *
     * ── WHY A SECOND SWITCH, WHEN THE DOCBLOCK ABOVE WARNS AGAINST ONE ──────
     *
     * The warning is against a constraint that reads as global and holds only
     * locally. This is the opposite: a NARROWER gate that can only ever permit
     * less than the global flag would, never more, and that is visible in the
     * same class rather than hidden in a caller.
     *
     * It exists because turning G2G_NOTIFY_EMAIL on is all-or-nothing, and the
     * environment carries hundreds of real addresses at real companies. Enabling
     * mail for one test organisation should not be the same act as enabling it
     * for every organisation.
     *
     * The relationship is deliberately OR, not AND: the master flag stays off,
     * so `allowed() && inList()` would be permanently false and useless. That
     * means mail CAN leave the building while `allowed()` still reports false —
     * which is exactly the drift this class exists to prevent. So the tripwire in
     * Docs/phase3/_evidence/phase3-smoke.php asserts this allowlist too - still
     * true below, just read from a different place. If you widen the list,
     * widen the tripwire.
     *
     * ── WHY THIS IS A DATABASE COLUMN NOW, NOT `G2G_NOTIFY_EMAIL_TENANTS` ───────
     *
     * The env-var list meant approving one more organisation required editing a
     * file on whichever server happens to be running and then clearing config
     * cache - an operation only whoever has server access could do, for
     * something that needs to happen every time a new customer is trusted with
     * real sending. `school_setup.outbound_email_enabled` is the same OR-gate,
     * same default-nobody semantics, toggled instead through
     * PlatformOrganizationController under the existing `platform.owner` gate -
     * see 2026_11_27_090000_add_outbound_email_enabled_to_school_setup_table for
     * the migration that carries over whatever the env list already held.
     */
    public static function allowedForTenant(?int $tenantId): bool
    {
        if (self::allowed()) {
            return true;
        }

        if ($tenantId === null) {
            return false;
        }

        return (bool) DB::table('school_setup')
            ->where('id', $tenantId)
            ->value('outbound_email_enabled');
    }

    /** The organisations mail may currently leave for. Empty by default. */
    public static function allowedTenants(): array
    {
        return DB::table('school_setup')
            ->where('outbound_email_enabled', true)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }

    // ── THE EVENT PATH'S OWN VALVE (config/notify.php) ──────────────────────────────────────────────────────────────────────────────
    //
    // Used ONLY by NotificationSender (events:react). Invitations, password mail and scheduled reports keep `allowedForTenant()` exactly as it was: a process-wide "off" for the
    // scheduler must not stop a person from being invited or from resetting a password.

    /** The three modes `config/notify.php` knows. Anything else is read as `off`. */
    public const NOTIFICATION_EMAIL_MODES = ['off', 'allowlist', 'on'];

    /**
     * The mode in force: the per-run value (`events:react --email=`) when one is given, else `config('notify.email_mode')`.
     *
     * FAILS CLOSED: a per-run value that is not one of the three is `off`, it does not fall back to the configured mode (which may be `on`), and an unreadable configured value is `off`.
     */
    public static function notificationEmailMode(?string $runMode = null): string
    {
        $candidate = $runMode !== null ? $runMode : config('notify.email_mode', 'off');
        $candidate = strtolower(trim((string) $candidate));

        return in_array($candidate, self::NOTIFICATION_EMAIL_MODES, true) ? $candidate : 'off';
    }

    /**
     * May an event notice go by e-mail to THIS address of THIS organisation? Asked by NotificationSender BEFORE it claims a delivery row, so a refusal leaves no trace.
     *
     * off        never.
     * allowlist  only when the organisation is open for e-mail AND the address (or its domain) is on `notify.email_allowlist`.
     * on         when the organisation is open for e-mail (today's behaviour; the organisation switch stays the second key).
     */
    public static function notificationEmailAllowed(int $tenantId, string $address, ?string $runMode = null): bool
    {
        return self::notificationEmailRefusal($tenantId, $address, $runMode) === null;
    }

    /** Why the event path may not e-mail this address, as a short code (`mode_off`, `organisation_closed`, `not_on_allowlist`), or null when it may. */
    public static function notificationEmailRefusal(int $tenantId, string $address, ?string $runMode = null): ?string
    {
        $mode = self::notificationEmailMode($runMode);

        if ($mode === 'off') {
            return 'mode_off';
        }

        if (! self::allowedForTenant($tenantId)) {
            return 'organisation_closed';
        }

        if ($mode === 'allowlist' && ! self::addressOnAllowlist($address, (array) config('notify.email_allowlist', []))) {
            return 'not_on_allowlist';
        }

        return null;
    }

    /**
     * An allowlist entry is a full address (`asha@example.com`) or a domain (`@example.com` or `example.com`). Case does not matter. A domain entry matches that exact domain only:
     * `example.com` does not match `evil-example.com` or `example.com.evil.net`.
     *
     * @param  array<int, string>  $allowlist
     */
    public static function addressOnAllowlist(string $address, array $allowlist): bool
    {
        $address = strtolower(trim($address));
        $at = strrpos($address, '@');

        if ($at === false || $at === 0 || $at === strlen($address) - 1) {
            return false;
        }

        $domain = substr($address, $at + 1);

        foreach ($allowlist as $entry) {
            $entry = strtolower(trim((string) $entry));

            if ($entry === '') {
                continue;
            }

            if (str_contains($entry, '@') && ! str_starts_with($entry, '@')) {
                if ($entry === $address) {
                    return true;
                }

                continue;
            }

            if (ltrim($entry, '@') === $domain) {
                return true;
            }
        }

        return false;
    }

    /** Why a send was refused for this organisation, or null when it was not. */
    public static function reasonForTenant(?int $tenantId): ?string
    {
        if (self::allowedForTenant($tenantId)) {
            return null;
        }

        return 'Outbound email is disabled for this organisation '
            . '(G2G_NOTIFY_EMAIL is off and this tenant is not in G2G_NOTIFY_EMAIL_TENANTS).';
    }
}
