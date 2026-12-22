<?php

namespace App\Domain\Communication\Api;

use App\Domain\Communication\Core\Phone;
use App\Domain\Communication\Registry\MessageTypes;
use App\Domain\Communication\Store\Ledger;
use App\Domain\Communication\Store\Settings;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The Rules tab: read what an organisation has told Communication, and write it (CONTRACT.md 9a, `GET` and `PUT /rules`).
 *
 * Everything lives in the existing `tenant_setting` table under the keys `Store\Settings` names (`comm.mode`, `comm.inherit_from_parent`, `comm.cap.<channel>`, `comm.quiet`);
 * the zone is read only. The test-recipient list is never written here and is shown MASKED: it is the owner's own address and number, and a screen has no business printing them.
 *
 * A write is checked as a whole before the first row is touched: a form with one bad box saves nothing, so a person never has to wonder which half went in.
 */
final class RulesService
{
    public const CAP_CHANNELS = ['email', 'sms', 'whatsapp'];

    /** @var array<string, array{0: string, 1: string}> mode => [label, what it means] */
    public const MODES = [
        'observe' => ['Watch only', 'Messages sent from the new screens are recorded but not sent. Messages from the older screens go out as they always have.'],
        'sandbox' => ['Test only', 'Messages go only to the test recipients. Everyone else is held back, and the reason is recorded.'],
        'live' => ['Live', 'Messages go to the people they are for.'],
    ];

    /** @var array<string, string> */
    public const FLOORS = [
        'enforce' => 'Only the test recipients can receive anything from this server. Every other message is held back, and the reason is recorded.',
        'shadow' => 'This server holds nothing back. A message that a test-only server would have held is recorded with that reason.',
        'off' => 'The test-recipient rule is switched off on this server.',
    ];

    /** @return array{value: string, sentence: string} */
    public static function mode(int $tenant): array
    {
        $value = Settings::mode($tenant);

        return ['value' => $value, 'sentence' => self::MODES[$value][1]];
    }

    /** @return array{state: string, sentence: string, why: string} */
    public static function floor(): array
    {
        $floor = Settings::floor();

        return [
            'state' => $floor['state'],
            'sentence' => self::FLOORS[$floor['state']] ?? self::FLOORS['enforce'],
            // the setting's own wording names an environment key; a person is told only that it was set on the server
            'why' => str_starts_with($floor['why'], 'COMM_FLOOR') ? 'It was set directly on this server.' : $floor['why'],
        ];
    }

    /**
     * @param  array{view: bool, add: bool, edit: bool, delete: bool}  $can
     * @return array<string, mixed>
     */
    public function read(int $tenant, string $zone, array $can): array
    {
        $mode = self::mode($tenant);

        $caps = [];
        foreach (self::CAP_CHANNELS as $channel) {
            $stored = Settings::value($tenant, Settings::CAP_PREFIX . $channel);

            $caps[$channel] = ['limit' => $stored !== null && ctype_digit($stored) ? (int) $stored : null, 'used_today' => $this->usedToday($tenant, $channel, $zone)];
        }

        $quiet = ['enabled' => false, 'from' => '22:00', 'to' => '07:00'];
        if (preg_match('/^((?:[01]\d|2[0-3]):[0-5]\d)-((?:[01]\d|2[0-3]):[0-5]\d)$/', (string) Settings::value($tenant, Settings::QUIET), $m) === 1) {
            $quiet = ['enabled' => true, 'from' => $m[1], 'to' => $m[2]];
        }

        $allow = Settings::allowlist();

        return [
            'mode' => $mode + ['options' => array_map(
                static fn (string $value, array $text): array => ['value' => $value, 'label' => $text[0], 'sentence' => $text[1]],
                array_keys(self::MODES),
                array_values(self::MODES),
            )],
            'floor' => self::floor(),
            'inherit_from_parent' => Settings::value($tenant, Settings::INHERIT_FROM_PARENT) === '1',
            'caps' => $caps,
            'quiet' => $quiet,
            'allowlist_masked' => [
                'emails' => array_values(array_map([self::class, 'maskEntry'], $allow['emails'])),
                'phones' => array_values(array_filter(array_map([self::class, 'maskPhone'], $allow['phones']))),
            ],
            'mandatory_types' => array_values(array_map(
                static fn ($type): array => ['key' => $type->key, 'label' => $type->label, 'module' => $type->module],
                array_filter(MessageTypes::all(), static fn ($type): bool => $type->category === 'mandatory'),
            )),
            'can' => $can,
        ];
    }

    /**
     * @param  array<string, mixed>  $in  the body of `PUT /rules`
     *
     * @throws Refusal
     */
    public function write(int $tenant, ?int $userId, array $in): void
    {
        $errors = [];
        $set = [];   // setting key => new value, or null to remove the setting

        if (array_key_exists('mode', $in)) {
            if (! is_string($in['mode']) || ! in_array($in['mode'], Settings::MODES, true)) {
                $errors['mode'] = ['Choose watch only, test only or live.'];
            } elseif ($in['mode'] === 'live' && filter_var($in['confirm_live'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
                // the screen asks first; this is the same question asked again by the server, so a request that skips the screen cannot skip it
                $errors['confirm_live'] = ['Going live sends real messages to real people. Please confirm that you want this.'];
            } else {
                $set['comm.mode'] = $in['mode'];
            }
        }

        if (array_key_exists('inherit_from_parent', $in)) {
            // a missing value reads as false in filter_var, and false here would switch the fallback OFF: only a real yes or no is accepted
            $flag = $in['inherit_from_parent'] === null ? null : filter_var($in['inherit_from_parent'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($flag === null) {
                $errors['inherit_from_parent'] = ['Choose yes or no.'];
            } else {
                $set[Settings::INHERIT_FROM_PARENT] = $flag ? '1' : '0';
            }
        }

        if (array_key_exists('caps', $in)) {
            if (! is_array($in['caps'])) {
                $errors['caps'] = ['The daily limits could not be read.'];
            } else {
                foreach ($in['caps'] as $channel => $limit) {
                    if (! in_array($channel, self::CAP_CHANNELS, true)) {
                        $errors['caps'] = ['A daily limit can be set for e-mail, text messages and WhatsApp only.'];
                    } elseif ($limit === null || $limit === '') {
                        $set[Settings::CAP_PREFIX . $channel] = null;
                    } elseif (! (is_int($limit) || (is_string($limit) && ctype_digit($limit))) || (int) $limit < 1 || (int) $limit > 1000000) {
                        $errors["caps.{$channel}"] = ['A daily limit is a whole number from 1 to 1,000,000. Leave it empty for no limit.'];
                    } else {
                        $set[Settings::CAP_PREFIX . $channel] = (string) (int) $limit;
                    }
                }
            }
        }

        if (array_key_exists('quiet', $in)) {
            $quiet = $in['quiet'];

            if (! is_array($quiet)) {
                $errors['quiet'] = ['The quiet hours could not be read.'];
            } elseif (! array_key_exists('enabled', $quiet) || $quiet['enabled'] === null || filter_var($quiet['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
                $errors['quiet'] = ['Say whether quiet hours are on or off.'];
            } elseif (filter_var($quiet['enabled'], FILTER_VALIDATE_BOOLEAN) !== true) {
                $set[Settings::QUIET] = null;
            } else {
                $hhmm = '/^([01]\d|2[0-3]):[0-5]\d$/';
                $from = is_string($quiet['from'] ?? null) ? trim($quiet['from']) : '';
                $to = is_string($quiet['to'] ?? null) ? trim($quiet['to']) : '';

                if (preg_match($hhmm, $from) !== 1 || preg_match($hhmm, $to) !== 1) {
                    $errors['quiet'] = ['Write both times as hours and minutes, like 21:30.'];
                } elseif ($from === $to) {
                    $errors['quiet'] = ['Quiet hours cannot start and end at the same time.'];
                } else {
                    $set[Settings::QUIET] = $from . '-' . $to;
                }
            }
        }

        if ($errors !== []) {
            throw Refusal::invalid('Nothing was saved. Please check the settings below.', $errors);
        }

        DB::transaction(function () use ($tenant, $set): void {
            $now = now();

            foreach ($set as $key => $value) {
                if ($value === null) {
                    DB::table('tenant_setting')->where('sub_institute_id', $tenant)->where('setting_key', $key)->delete();

                    continue;
                }

                DB::table('tenant_setting')->updateOrInsert(
                    ['sub_institute_id' => $tenant, 'setting_key' => $key],
                    ['setting_value' => $value, 'updated_at' => $now, 'created_at' => $now],
                );
            }
        });

        // the mode is remembered for the length of a request; the next read must see this write
        Settings::forget();

        if ($set !== []) {
            // who changed which rules, never the values of the test recipients (they are not here at all)
            Log::info('communication.rules.changed', ['tenant' => $tenant, 'by' => $userId, 'keys' => array_keys($set), 'mode' => $set['comm.mode'] ?? null]);
        }
    }

    /** Messages that went out or are on their way today, in the organisation's own day: the same count the resolver checks the limit against. */
    private function usedToday(int $tenant, string $channel, string $zone): int
    {
        try {
            $start = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zone))->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

            return (int) DB::table(Ledger::MESSAGE)
                ->where('sub_institute_id', $tenant)->where('channel', $channel)->where('created_at', '>=', $start)
                ->whereIn('state', ['waiting', 'sending', 'unknown', 'accepted', 'delivered', 'read'])
                ->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /** `asha@example.com` becomes `a***@example.com`; a whole-domain entry is not a person and is shown as it is. */
    public static function maskEntry(string $entry): string
    {
        $entry = trim($entry);
        $at = strrpos($entry, '@');

        if ($at === false || $at === 0) {
            return $entry;
        }

        return substr($entry, 0, 1) . '***' . substr($entry, $at);
    }

    /** `+919000000123` becomes `+91 ••••• ••123`: the country, then only the last three digits. Anything unreadable is left out rather than shown. */
    public static function maskPhone(string $entry): ?string
    {
        $number = Phone::normalise($entry);

        if ($number === null) {
            return null;
        }

        $digits = substr($number, 1);
        $national = strlen($digits) > 10 ? substr($digits, -10) : $digits;
        $country = substr($digits, 0, strlen($digits) - strlen($national));
        $hidden = max(0, strlen($national) - 3);
        $first = min(5, $hidden);

        return ($country !== '' ? '+' . $country . ' ' : '') . str_repeat('•', $first) . ($hidden > $first ? ' ' . str_repeat('•', $hidden - $first) : '') . substr($national, -3);
    }
}
