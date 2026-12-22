<?php

namespace App\Domain\Communication\Send;

use App\Domain\Communication\Account\AccountDirectory;
use App\Domain\Communication\Core\When;
use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Resolve\AccountInfo;
use App\Domain\Communication\Resolve\TypeInfo;
use App\Domain\Communication\Resolve\World;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use App\Domain\Gtm\Outreach\Suppressions;
use App\Support\MailGate;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Builds the snapshot the resolver may look at, for ONE recipient (CONTRACT.md section 5): the organisation's settings, its accounts, the message types, what has gone out today,
 * whether the recipient is suppressed, and the recipient's own switches. This is the only class that reads the database on the resolver's behalf, so the resolver stays pure and
 * property-testable.
 *
 * Every read is allowed to fail and every failure is read as the STRICT answer or as "not set" (no caps, no quiet hours, no switches): a missing table never lets a message through
 * that a setting would have stopped, because the settings that stop a message (mode, floor, allowlist) are read by Settings, which fails to observe and enforce.
 */
final class WorldBuilder
{
    public function __construct(private readonly AccountDirectory $accounts = new AccountDirectory())
    {
    }

    /** @param  int|null  $excludeMessageId  a message that is being checked AGAIN at send time must not count against its own daily cap */
    public function build(int $tenant, string $channel, ?int $recipientUserId, string $address, ?DateTimeImmutable $now = null, ?int $excludeMessageId = null): World
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $inherit = Settings::value($tenant, Settings::INHERIT_FROM_PARENT) === '1';
        $zone = Settings::value($tenant, Settings::ZONE) ?? When::DEFAULT_ZONE;
        $allow = Settings::allowlist();

        $accounts = $this->accounts->infos($tenant, $inherit);
        // the platform's own mail server is always OFFERED for e-mail; the resolver uses it only when the mail gate allows this organisation
        $accounts[] = new AccountInfo('platform:smtp', 'email', 'smtp', 'platform', '0', "The platform's own mail server", AccountInfo::CONNECTED);

        $caps = [];
        foreach (['email', 'sms', 'whatsapp', 'push'] as $c) {
            $cap = Settings::value($tenant, Settings::CAP_PREFIX . $c);
            if ($cap !== null && ctype_digit($cap)) {
                $caps[$c] = (int) $cap;
            }
        }

        [$preferences, $masterEmailOn] = $this->switches($recipientUserId);

        return new World(
            $tenant,
            Settings::mode($tenant),
            Settings::floor()['state'],
            $allow['emails'],
            $allow['phones'],
            $inherit,
            $this->types(),
            $accounts,
            $caps,
            $caps === [] ? [] : [$channel => $this->usedToday($tenant, $channel, $now, $zone, $excludeMessageId)],
            Settings::value($tenant, Settings::QUIET),
            $zone,
            $now,
            $this->mailGateAllows($tenant),
            $this->suppressed($tenant, $channel, $address),
            $preferences,
            $masterEmailOn,
        );
    }

    /** @return array<string, TypeInfo> */
    private function types(): array
    {
        $out = [];

        foreach (MessageTypes::all() as $type) {
            $out[$type->key] = new TypeInfo($type->key, $type->module, $type->label, $type->category, $type->channels, $type->sendAsMe, $type->workflowOk);
        }

        return $out;
    }

    /** Messages that went out, or are on their way, today (in the organisation's own day) on this channel. A message that was refused or never left does not count. */
    private function usedToday(int $tenant, string $channel, DateTimeImmutable $now, string $zone, ?int $excludeMessageId): int
    {
        try {
            $start = $now->setTimezone(new DateTimeZone($zone))->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

            return (int) DB::table(Ledger::MESSAGE)
                ->where('sub_institute_id', $tenant)->where('channel', $channel)->where('created_at', '>=', $start)
                ->whereIn('state', ['waiting', 'sending', 'unknown', 'accepted', 'delivered', 'read'])
                ->when($excludeMessageId !== null, static fn ($q) => $q->where('id', '!=', $excludeMessageId))
                ->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /** @return array{0: array<string, string>, 1: bool} the person's `comm_pref.*` and `notify_event.*` switches, and the master e-mail switch (on unless stored as off) */
    private function switches(?int $userId): array
    {
        if ($userId === null || $userId <= 0) {
            return [[], true];
        }

        try {
            $rows = DB::table('user_preferences')
                ->where('user_id', $userId)->where('device_id', '')
                ->where(static fn ($q) => $q->where('pref_key', 'like', 'comm_pref.%')->orWhere('pref_key', 'like', 'notify_event.%')->orWhere('pref_key', 'notify_email'))
                ->pluck('pref_value', 'pref_key')->all();
        } catch (Throwable) {
            return [[], true];
        }

        $master = array_key_exists('notify_email', $rows) ? filter_var($rows['notify_email'], FILTER_VALIDATE_BOOLEAN) : true;
        unset($rows['notify_email']);

        return [array_map('strval', $rows), $master];
    }

    private function mailGateAllows(int $tenant): bool
    {
        try {
            return MailGate::allowedForTenant($tenant);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> the recipient's address when the suppression list blocks it (by address or by domain), else nothing */
    private function suppressed(int $tenant, string $channel, string $address): array
    {
        if ($channel !== 'email' || trim($address) === '') {
            return [];
        }

        try {
            return (new Suppressions())->blocking($tenant, $address) === null ? [] : [strtolower(trim($address))];
        } catch (Throwable) {
            return [];
        }
    }
}
