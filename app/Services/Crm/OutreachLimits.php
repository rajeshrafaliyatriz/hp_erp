<?php

namespace App\Services\Crm;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Outreach limits (`crm.outreach_limits`): how many messages one contact may get, and when messages may not be sent.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D24): at most 2 messages per contact in 7 days and no messages from 9 PM to 8 AM are the RECOMMENDED starting numbers (a one-click
 * example on the screen, never a silent default) and an organisation may change them. SENDING STAYS OFF: this class only answers "may this message go?"; it holds no mailer, no queue and no
 * transport, and it neither reads nor changes the sending switches (`gtm.outreach.sending_enabled`, `crm.email_sending_enabled`, `MailGate`). Four numbers, each asked HERE so the screen's preview
 * and the mailers can never disagree:
 *   - `daily_cap`            the most messages an organisation sends in a day through one mailer, instead of the installation's own number (`gtm.outreach.daily_cap`, `crm.email_daily_cap`);
 *   - `weekly_per_contact`   the most messages one email address may get in the last 7 days, what Outreach (`gtm_outreach_messages`) and CRM email (`crm_emails`) sent counted TOGETHER;
 *   - `quiet_from`, `quiet_to`  the hours on the ORGANISATION's own clock (`TenantClock`, not the server's) in which nothing is sent; the window may cross midnight (21:00 to 08:00).
 * A message is REFUSED, never queued behind the scenes: `refusal` answers the same `{code, http, message}` the two mailers already refuse with (`quiet_hours`, `contact_cap`; the daily cap
 * stays each mailer's own `daily_cap` check, which only asks `dailyCap` for the number). A refusal changes nothing; the mailers ask it after the recipient, suppression and approved-text checks
 * and before the outreach gate and the claim.
 *
 * Until an organisation saves a version the answer is the DEFAULTS, which are exactly what the code did before this area existed: the installation's daily number, no per-contact limit and no
 * quiet hours. A host that has not made the policy table yet gives the same answer (a missing table is recognised, any other database error is not hidden), so a message is never refused
 * because Master Setup is not there. Not per department: the organisation has one set of limits.
 *
 * ONE LOOKUP PER ORGANISATION PER DAY ASKED, per object: a mailer asks `refusal` and `dailyCap` in one `send`, and the answer is kept for the life of this object (`app()` gives a new one
 * each time, so nothing is ever stale across requests). `forget` empties it (a test that saves a new version and asks again).
 */
final class OutreachLimits
{
    public const AREA = 'crm.outreach_limits';

    /** The fewest and the most messages a day an organisation may set (empty means the installation's own number). */
    public const MIN_DAILY_CAP = 1;

    public const MAX_DAILY_CAP = 10000;

    /** The fewest and the most messages one contact may get in 7 days (empty means no limit). */
    public const MIN_PER_CONTACT = 1;

    public const MAX_PER_CONTACT = 50;

    /** "In the last 7 days": the 168 hours before the message is sent; a message sent exactly 7 days ago no longer counts. */
    public const WINDOW_DAYS = 7;

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** @var array<string, array{daily_cap: ?int, weekly_per_contact: ?int, quiet_from: ?string, quiet_to: ?string, source: string}> the answers already given, by organisation and day */
    private array $memo = [];

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{daily_cap: ?int, weekly_per_contact: ?int, quiet_from: ?string, quiet_to: ?string, source: string} what applies when nothing has been saved: nothing set */
    public static function defaults(): array
    {
        return ['daily_cap' => null, 'weekly_per_contact' => null, 'quiet_from' => null, 'quiet_to' => null, 'source' => self::SOURCE_DEFAULT];
    }

    /**
     * The number of messages a day that applies when an organisation sets none, as the screen words it. Each mailer still asks ITS OWN number (`gtm.outreach.daily_cap` for Outreach,
     * `crm.email_daily_cap` for CRM email, both 50 until an operator says otherwise); the larger of the two is shown so that "at most N a day" is never untrue.
     */
    public static function systemDailyCap(): int
    {
        return max((int) config('gtm.outreach.daily_cap'), (int) config('crm.email_daily_cap'));
    }

    // ── the small checkers (pure) ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** A box that was left empty: nothing, or only spaces. An empty box is a choice here (the installation's number, no limit, no quiet hours), not a mistake. */
    public static function blank(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }

    /** A whole number from `$min` to `$max` (typed-in text is read, " 2 "), or null. A bool, an empty box, a word and a number with a fraction are null. */
    public static function whole(mixed $v, int $min, int $max): ?int
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || (float) $v != (int) (float) $v) {
            return null;
        }
        $n = (int) (float) $v;

        return $n >= $min && $n <= $max ? $n : null;
    }

    /** The most messages a day: a whole number from 1 to 10000, or null. */
    public static function cap(mixed $v): ?int
    {
        return self::whole($v, self::MIN_DAILY_CAP, self::MAX_DAILY_CAP);
    }

    /** The most messages one contact may get in 7 days: a whole number from 1 to 50, or null. */
    public static function perContact(mixed $v): ?int
    {
        return self::whole($v, self::MIN_PER_CONTACT, self::MAX_PER_CONTACT);
    }

    /** A time of day on the 24-hour clock, as `HH:MM` ("9:00" and "21:00:00" are read, "24:00" and "9pm" are not), or null. */
    public static function time(mixed $v): ?string
    {
        if (! is_string($v) || preg_match('/^\s*(\d{1,2}):(\d{2})(?::00)?\s*$/', $v, $m) !== 1) {
            return null;
        }
        $hour = (int) $m[1];
        $minute = (int) $m[2];

        return $hour <= 23 && $minute <= 59 ? sprintf('%02d:%02d', $hour, $minute) : null;
    }

    /**
     * Whether a time of day is inside the quiet window `[from, to)`: the start is quiet, the end is not (21:00 to 08:00 is quiet at 21:00 and at 07:59, and is not at 20:59 or 08:00). A window
     * whose start is after its end crosses midnight. No window (a missing, impossible or zero-length one) is never quiet.
     */
    public static function inQuiet(string $time, ?string $from, ?string $to): bool
    {
        $at = self::time($time);
        $start = self::time($from);
        $end = self::time($to);
        if ($at === null || $start === null || $end === null || $start === $end) {
            return false;
        }

        return $start < $end ? ($at >= $start && $at < $end) : ($at >= $start || $at < $end);
    }

    /** "9:00 PM" for `21:00`, "12:00 AM" for `00:00`: a time as a person says it. */
    public static function say(string $time): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return (($hour % 12) ?: 12) . ':' . sprintf('%02d', $minute) . ' ' . ($hour < 12 ? 'AM' : 'PM');
    }

    /** "between 9:00 PM and 8:00 AM". */
    public static function window(string $from, string $to): string
    {
        return 'between ' . self::say($from) . ' and ' . self::say($to);
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The limits that apply to an organisation on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * The numbers are re-checked on the way out: a stored version that was hand-edited into something impossible (a daily number of 0, a quiet start with no end, two equal times) is not a
     * policy anybody chose, so the DEFAULTS apply to all four (they are one policy), and a bad row can never stop a message from going or refuse every message.
     *
     * @return array{daily_cap: ?int, weekly_per_contact: ?int, quiet_from: ?string, quiet_to: ?string, source: string}  `source` is `organisation`, or `default` when no version applies
     */
    public function for(int $tenant, ?string $onDate = null): array
    {
        if ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate) !== 1) {
            throw new InvalidArgumentException('"' . $onDate . '" is not a date written as year-month-day.');
        }
        if ($tenant <= 0) {
            return self::defaults();
        }

        $day = $onDate ?? TenantClock::today($tenant);
        $key = $tenant . '|' . $day;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        try {
            $resolver = $this->resolver ?? app(Resolver::class);
            $version = $resolver->organisationDefault($tenant, self::AREA, $day);
            $answer = $version === null ? self::defaults() : self::fromPayload($version->payload ?? []);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = self::defaults();
        }

        return $this->memo[$key] = $answer;
    }

    /** The most messages this organisation sends in a day through a mailer: its own number when it saved one, else `$systemNumber`, the mailer's own config number, exactly as before. */
    public function dailyCap(int $tenant, int $systemNumber): int
    {
        return $this->for($tenant)['daily_cap'] ?? $systemNumber;
    }

    /**
     * The quiet window the organisation is IN at this moment (its own clock), or null when it is not in one: `{from, to}` as `HH:MM`.
     *
     * @return array{from: string, to: string}|null
     */
    public function quiet(int $tenant, CarbonImmutable $now): ?array
    {
        $local = $now->setTimezone(TenantClock::timezone($tenant));
        $own = $this->for($tenant, $local->toDateString());

        return self::inQuiet($local->format('H:i'), $own['quiet_from'], $own['quiet_to']) ? ['from' => (string) $own['quiet_from'], 'to' => (string) $own['quiet_to']] : null;
    }

    /**
     * Why this message to this address may not be sent at `$now`, or null when the organisation's limits allow it. The order is the order a person would give the reason: the quiet hours
     * first (they hold every message), then the address's own count. Both answers are the mailers' existing refusal shape and change nothing.
     *
     *   quiet_hours  `$now` on the ORGANISATION's clock is inside its quiet window: "Messages are not sent between 9:00 PM and 8:00 AM."
     *   contact_cap  the address already received `weekly_per_contact` or more SENT messages in the last 7 days from either mailer: "This contact has already had 2 messages in the last 7 days."
     *
     * @return array{code: string, http: int, message: string}|null
     */
    public function refusal(int $tenant, string $email, CarbonImmutable $now): ?array
    {
        $local = $now->setTimezone(TenantClock::timezone($tenant));
        $own = $this->for($tenant, $local->toDateString());

        if (self::inQuiet($local->format('H:i'), $own['quiet_from'], $own['quiet_to'])) {
            return ['code' => 'quiet_hours', 'http' => 429, 'message' => 'Messages are not sent ' . self::window((string) $own['quiet_from'], (string) $own['quiet_to']) . '.'];
        }

        $address = strtolower(trim($email));
        if ($own['weekly_per_contact'] !== null && $address !== '') {
            $had = $this->sentInLastWeek($tenant, $address, $now);
            if ($had >= $own['weekly_per_contact']) {
                return ['code' => 'contact_cap', 'http' => 429, 'message' => 'This contact has already had ' . $had . ' ' . ($had === 1 ? 'message' : 'messages') . ' in the last 7 days.'];
            }
        }

        return null;
    }

    /**
     * How many messages of this organisation were SENT to this address in the 7 days up to `$now` (a message sent exactly 7 days before `$now` is out): Outreach messages with the status
     * `sent` (to the address they were sent to, or to their contact's address) and CRM emails with the status `Sent`, counted together. Another address and another organisation never count; a
     * message that is only approved, queued, sending, failed or cancelled has not gone and does not count. A host without one of the two tables counts that one as none.
     */
    public function sentInLastWeek(int $tenant, string $email, CarbonImmutable $now): int
    {
        $address = strtolower(trim($email));
        if ($tenant <= 0 || $address === '') {
            return 0;
        }

        // `sent_at` is stored by `now()`, in the application's own timezone: the window is asked in it too
        $end = $now->setTimezone((string) config('app.timezone', 'UTC'));
        $since = $end->subDays(self::WINDOW_DAYS)->format('Y-m-d H:i:s');
        $until = $end->format('Y-m-d H:i:s');

        $outreach = $this->countOrNone(function () use ($tenant, $address, $since, $until): int {
            return DB::table('gtm_outreach_messages as m')
                ->leftJoin('gtm_contacts as c', function ($join): void {
                    $join->on('c.id', '=', 'm.contact_id')->on('c.sub_institute_id', '=', 'm.sub_institute_id');
                })
                ->where('m.sub_institute_id', $tenant)->where('m.status', 'sent')->where('m.sent_at', '>', $since)->where('m.sent_at', '<=', $until)
                ->where(function ($w) use ($address): void {
                    $w->whereRaw('lower(m.to_email) = ?', [$address])->orWhereRaw('lower(c.email) = ?', [$address]);
                })->count();
        });

        $crm = $this->countOrNone(function () use ($tenant, $address, $since, $until): int {
            return DB::table('crm_emails')
                ->where('sub_institute_id', $tenant)->where('status', 'Sent')->where('sent_at', '>', $since)->where('sent_at', '<=', $until)
                ->whereRaw('lower(to_address) = ?', [$address])->count();
        });

        return $outreach + $crm;
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
    }

    /** @param callable(): int $count */
    private function countOrNone(callable $count): int
    {
        try {
            return (int) $count();
        } catch (QueryException $e) {
            if (! self::isMissingTable($e)) {
                throw $e;
            }

            return 0;
        }
    }

    /**
     * The four limits of a clean (or stored) payload, checked once more: a payload that is not a policy anybody could have saved gives the defaults for all four. The area uses it for its
     * sentences and its preview, the lookup to decide whether what was stored can be trusted.
     *
     * @param  array<string, mixed>  $payload
     * @return array{daily_cap: ?int, weekly_per_contact: ?int, quiet_from: ?string, quiet_to: ?string, source: string}
     */
    public static function fromPayload(array $payload): array
    {
        $daily = $payload['daily_cap'] ?? null;
        $weekly = $payload['weekly_per_contact'] ?? null;
        $from = $payload['quiet_from'] ?? null;
        $to = $payload['quiet_to'] ?? null;

        $cap = self::blank($daily) ? null : self::cap($daily);
        $perContact = self::blank($weekly) ? null : self::perContact($weekly);
        $start = self::blank($from) ? null : self::time($from);
        $end = self::blank($to) ? null : self::time($to);

        $impossible = (! self::blank($daily) && $cap === null)
            || (! self::blank($weekly) && $perContact === null)
            || (self::blank($from) !== self::blank($to))
            || (! self::blank($from) && ($start === null || $end === null || $start === $end));

        if ($impossible) {
            return self::defaults();
        }

        return ['daily_cap' => $cap, 'weekly_per_contact' => $perContact, 'quiet_from' => $start, 'quiet_to' => $end, 'source' => Scope::ORGANISATION];
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
