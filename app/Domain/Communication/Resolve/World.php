<?php

namespace App\Domain\Communication\Resolve;

use DateTimeImmutable;

/**
 * Everything the resolver is allowed to know, as one read-only snapshot (CONTRACT.md section 5). One repository builds it; the resolver touches no database, no
 * configuration and no clock, so the same World and the same ResolveRequest always give the same Decision, and a test needs no application.
 *
 * The snapshot is built for ONE recipient: `suppressed`, `preferences`, `masterEmailOn` and `usedToday` describe that recipient and that organisation, not everybody.
 *
 *  - `mode`    observe | sandbox | live, the organisation's own setting. Anything else is read as observe.
 *  - `floor`   enforce | shadow | off, what this server does with the test-only list. Anything else is read as enforce.
 *  - `allowlistEmails` / `allowlistPhones`  the test-only list (full addresses, `@domain` entries, numbers in any common writing).
 *  - `types`   message types by key; `accounts` every account the organisation may use, parents' defaults included (flagged `isParentDefault`).
 *  - `caps`    messages allowed per day, by channel; a channel with no entry has no cap. `usedToday` is what has gone out today, by channel.
 *  - `quiet`   `HH:MM-HH:MM`, the hours when nothing is sent by text or WhatsApp, read in `zone` (an IANA name such as Asia/Kolkata); `now` is the instant, in UTC.
 *  - `suppressed`  addresses and numbers nobody may write to (normalised: lower-case e-mail, E.164 number).
 *  - `preferences` the person's stored switches: `comm_pref.<type>.<channel>` and `notify_event.<type>`, each '0' or '1'; `masterEmailOn` is their master e-mail switch.
 *  - `mailGateAllowsTenant`  what MailGate says about this organisation using the platform's own mail server.
 */
final class World
{
    /**
     * @param  array<int, string>  $allowlistEmails
     * @param  array<int, string>  $allowlistPhones
     * @param  array<string, TypeInfo>  $types
     * @param  list<AccountInfo>  $accounts
     * @param  array<string, int>  $caps
     * @param  array<string, int>  $usedToday
     * @param  array<int, string>  $suppressed
     * @param  array<string, string>  $preferences
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $mode,
        public readonly string $floor,
        public readonly array $allowlistEmails,
        public readonly array $allowlistPhones,
        public readonly bool $inheritFromParent,
        public readonly array $types,
        public readonly array $accounts,
        public readonly array $caps,
        public readonly array $usedToday,
        public readonly ?string $quiet,
        public readonly string $zone,
        public readonly DateTimeImmutable $now,
        public readonly bool $mailGateAllowsTenant,
        public readonly array $suppressed,
        public readonly array $preferences,
        public readonly bool $masterEmailOn,
    ) {
    }
}
