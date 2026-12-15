<?php

namespace App\Domain\Communication\Resolve;

use App\Domain\Communication\Core\Allowlist;
use App\Domain\Communication\Core\Phone;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * May THIS message go to THIS recipient on THIS channel, through which account, not before when, and why (CONTRACT.md section 5).
 *
 * PURE. It reads a World (a snapshot built elsewhere) and a ResolveRequest and returns a Decision. It touches no database, no configuration and no clock, so the same two
 * inputs always give the same answer and a test needs no application. The same function answers the engine ("may I send?") and the screen ("why this account?"): the
 * Decision's trace IS the "why" a person reads, which is why every line is a plain sentence.
 *
 * THE STEPS, IN THIS ORDER; THE FIRST REFUSAL ENDS THE WALK AND IS THE LAST LINE OF THE TRACE:
 *   1 type and channel    2 address    3 suppression and consent    4 the person's own switches    (an in-app notice stops here and is delivered)
 *   5 quiet hours (text and WhatsApp, optional types: defers, never refuses)    6 the daily cap    7 which account    8 what the channel requires (DLT, WhatsApp approval)
 *   9 the floor, then the organisation's mode
 * The floor is looked at BEFORE the mode on purpose: an address the test-only list holds is held, not "captured", whatever the organisation's mode.
 *
 * Outcomes: send, capture (observe mode: record it, send nothing), hold (the test-only list keeps it back), refuse (a rule says no). `passed` is false ONLY for the line that
 * stopped the message; a candidate account that was passed over is information, not a fault, so its line is a passed one.
 *
 * Sentences never contain the recipient's address or number, or an account key: the trace is stored with the message and outlives the recipient's details.
 * An unreadable floor setting is read as the strict one (enforce) and an unreadable mode as observe, and the Decision says so: it never claims a looser setting than the
 * one that applied.
 */
final class Resolver
{
    /** @var array<string, string> */
    private const WORDS = ['email' => 'e-mail', 'sms' => 'text message', 'whatsapp' => 'WhatsApp message', 'push' => 'push notification', 'inapp' => 'in-app notice'];

    /** "a text message", "an e-mail", "an in-app notice": the right article for the way of sending named in a sentence. */
    private static function withArticle(string $word): string
    {
        return (preg_match('/^[aeiou]/i', $word) === 1 ? 'an ' : 'a ') . $word;
    }

    public function resolve(World $w, ResolveRequest $r): Decision
    {
        $floor = in_array($w->floor, ['enforce', 'shadow', 'off'], true) ? $w->floor : 'enforce';
        $mode = in_array($w->mode, ['observe', 'sandbox', 'live'], true) ? $w->mode : 'observe';
        $word = self::WORDS[$r->channel] ?? 'message';
        $trace = [];

        // 1. the type exists and may use this channel
        $type = $w->types[$r->typeKey] ?? null;

        if ($type === null) {
            $trace[] = Reason::fail('type', 'type_channel_not_allowed', 'This kind of message is not known to the system.');

            return new Decision(Decision::REFUSE, null, null, $trace, $floor, $mode);
        }

        if (! $type->allowsChannel($r->channel)) {
            $trace[] = Reason::fail('type', 'type_channel_not_allowed', 'This message is never sent as ' . self::withArticle($word) . '.');

            return new Decision(Decision::REFUSE, null, null, $trace, $floor, $mode);
        }

        $trace[] = Reason::pass('type', 'type_ok', 'This message may be sent as ' . self::withArticle($word) . '.');

        // 2. the address is one the channel can use
        $address = trim($r->recipientAddress);
        $normal = null;

        switch ($r->channel) {
            case 'email':
                $ok = filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
                $normal = strtolower($address);
                $bad = 'The e-mail address is not valid.';
                break;
            case 'sms':
            case 'whatsapp':
                $normal = Phone::normalise($address);
                $ok = $normal !== null;
                $bad = 'The phone number cannot be read as a mobile number.';
                break;
            case 'inapp':
            case 'push':
                $ok = $r->recipientUserId !== null && $r->recipientUserId > 0;
                $bad = 'This person has no account to deliver to.';
                break;
            default:
                $ok = false;
                $bad = 'This channel is not supported.';
        }

        if (! $ok) {
            $trace[] = Reason::fail('address', 'bad_address', $bad);

            return new Decision(Decision::REFUSE, null, null, $trace, $floor, $mode);
        }

        $trace[] = Reason::pass('address', 'address_ok', 'The recipient can be reached on this channel.');

        // 3. suppression, then consent
        if ($normal !== null && in_array($normal, array_map(static fn ($entry): string => strtolower(trim((string) $entry)), $w->suppressed), true)) {
            $trace[] = Reason::fail('consent', 'suppressed', 'This recipient is on the list of people who must not be written to.');

            return new Decision(Decision::REFUSE, null, null, $trace, $floor, $mode);
        }

        if (! $r->consentOk) {
            $trace[] = Reason::fail('consent', 'no_consent', 'There is no consent on file to send this message to this person.');

            return new Decision(Decision::REFUSE, null, null, $trace, $floor, $mode);
        }

        $trace[] = Reason::pass('consent', 'consent_ok', 'Nothing stops writing to this person.');

        // 4. the person's own switches (a required type ignores them and says so)
        if ($type->isMandatory()) {
            $trace[] = Reason::pass('preference', 'mandatory_ignores_preference', "This is a required message, so the person's own switches do not apply to it.");
        } else {
            $off = $this->switchedOff($w, $r);

            if ($off !== null) {
                $trace[] = Reason::fail('preference', 'preference_off', $off);

                return new Decision(Decision::REFUSE, null, null, $trace, $floor, $mode);
            }

            $trace[] = Reason::pass('preference', 'preference_ok', 'The person has not switched this message off.');
        }

        // an in-app notice is the product talking to its own user: it is always delivered, to the inbox, through no account
        if ($r->channel === 'inapp') {
            $trace[] = Reason::pass('delivery', 'inapp_delivered', "An in-app notice goes straight to the person's inbox.");

            return new Decision(Decision::SEND, null, null, $trace, $floor, $mode);
        }

        // 5. quiet hours: a text or WhatsApp message of an optional type waits until the window ends
        $notBefore = $this->quiet($w, $r, $type, $trace);

        // 6. the daily cap for this channel
        if (isset($w->caps[$r->channel])) {
            $cap = (int) $w->caps[$r->channel];

            if ((int) ($w->usedToday[$r->channel] ?? 0) >= $cap) {
                $trace[] = Reason::fail('cap', 'cap_reached', "Today's limit for this channel ({$cap}) has been reached.");

                return new Decision(Decision::REFUSE, null, null, $trace, $floor, $mode);
            }

            $trace[] = Reason::pass('cap', 'cap_ok', "Today's limit for this channel has not been reached.");
        }

        // 7. which account
        [$chosen, $why] = $this->chooseAccount($w, $r, $type, $trace);

        if ($chosen === null) {
            $trace[] = Reason::fail('account', 'no_account', 'There is no account to send this through. An account has to be added first.');

            return new Decision(Decision::REFUSE, null, null, $trace, $floor, $mode);
        }

        if (! $chosen->isReady()) {
            $trace[] = Reason::fail('account', 'account_not_ready', "The account \"{$chosen->label}\" is not ready to send ({$this->stateWords($chosen->state)}), so the message was not sent through another one.");

            return new Decision(Decision::REFUSE, $chosen->key, null, $trace, $floor, $mode);
        }

        $trace[] = Reason::pass('account', 'account_chosen', "It goes out through \"{$chosen->label}\": {$why}.");

        // 8. what the channel requires of the template
        $compliance = $r->channel === 'sms' ? ($r->compliance['dlt'] ?? null) : ($r->channel === 'whatsapp' ? ($r->compliance['whatsapp_approved'] ?? null) : null);

        if ($compliance === false) {
            $trace[] = Reason::fail(
                'compliance',
                'missing_compliance',
                $r->channel === 'sms'
                    ? 'The text has no registered template details (DLT), which Indian carriers require, so it cannot be sent.'
                    : 'WhatsApp has not approved this message template, so it cannot be sent.'
            );

            return new Decision(Decision::REFUSE, $chosen->key, null, $trace, $floor, $mode);
        }

        if ($compliance === true) {
            $trace[] = Reason::pass('compliance', 'compliance_ok', 'The message has what this channel requires.');
        }

        // 9. the floor, then the organisation's mode
        $listed = Allowlist::allows($r->channel, $address, $w->allowlistEmails, $w->allowlistPhones);

        if ($floor === 'enforce') {
            if (! $listed) {
                $trace[] = Reason::fail('floor', 'floor_held', 'This server only sends to the test recipients, and this person is not one of them, so the message is held.');

                return new Decision(Decision::HOLD, $chosen->key, null, $trace, $floor, $mode);
            }

            $trace[] = Reason::pass('floor', 'floor_ok', 'This recipient is on the test list.');
        } elseif ($floor === 'shadow' && ! $listed) {
            $trace[] = Reason::pass('floor', 'floor_shadow', 'This server does not hold messages, but this recipient is not on the test list: with the test-only rule on, it would have been held.');
        }

        if ($mode === 'observe') {
            $trace[] = Reason::fail('mode', 'observe_captured', 'This organisation is in watch-only mode: the message is recorded here but not sent.');

            return new Decision(Decision::CAPTURE, $chosen->key, null, $trace, $floor, $mode);
        }

        if ($mode === 'sandbox' && ! $listed) {
            $trace[] = Reason::fail('mode', 'sandbox_not_allowlisted', 'This organisation is in test mode, which only sends to the test list, and this person is not on it, so the message is held.');

            return new Decision(Decision::HOLD, $chosen->key, null, $trace, $floor, $mode);
        }

        $trace[] = Reason::pass('mode', 'mode_ok', 'It may be sent.');

        return new Decision(Decision::SEND, $chosen->key, $notBefore, $trace, $floor, $mode);
    }

    /** A sentence when the person's own switches stop this message, else null. Order: their choice for this message and channel, the master e-mail switch, the old per-event switch. */
    private function switchedOff(World $w, ResolveRequest $r): ?string
    {
        $own = $w->preferences["comm_pref.{$r->typeKey}.{$r->channel}"] ?? null;

        if ($own === '0') {
            return 'The person has switched this message off for this channel.';
        }

        if ($own === '1') {
            return null;
        }

        if ($r->channel === 'email') {
            if (! $w->masterEmailOn) {
                return 'The person has switched off e-mail from this system.';
            }

            if (($w->preferences["notify_event.{$r->typeKey}"] ?? null) === '0') {
                return 'The person has switched off e-mail for this kind of message.';
            }
        }

        return null;
    }

    /**
     * Quiet hours. Returns when the message may go (null: now). Applies only to text and WhatsApp messages of an optional type. The window is `HH:MM-HH:MM` in the organisation's zone,
     * overnight when the end is before the start; the end is exclusive. A setting nobody can read is not applied, and the trace says so.
     *
     * @param  list<Reason>  $trace
     */
    private function quiet(World $w, ResolveRequest $r, TypeInfo $type, array &$trace): ?DateTimeImmutable
    {
        if (! in_array($r->channel, ['sms', 'whatsapp'], true) || $type->isMandatory() || $w->quiet === null || trim($w->quiet) === '') {
            return null;
        }

        $unreadable = 'The quiet hours setting could not be read, so it was not applied.';

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/', trim($w->quiet), $m) !== 1) {
            $trace[] = Reason::pass('quiet', 'quiet_ok', $unreadable);

            return null;
        }

        try {
            $local = $w->now->setTimezone(new DateTimeZone($w->zone));
        } catch (Throwable) {
            $trace[] = Reason::pass('quiet', 'quiet_ok', $unreadable);

            return null;
        }

        $start = (int) $m[1] * 60 + (int) $m[2];
        $end = (int) $m[3] * 60 + (int) $m[4];
        $at = (int) $local->format('G') * 60 + (int) $local->format('i');

        if ($start === $end) {
            $trace[] = Reason::pass('quiet', 'quiet_ok', 'No quiet hours apply.');

            return null;
        }

        $inside = $start < $end ? ($at >= $start && $at < $end) : ($at >= $start || $at < $end);

        if (! $inside) {
            $trace[] = Reason::pass('quiet', 'quiet_ok', 'It is outside the quiet hours.');

            return null;
        }

        $until = $local->setTime(intdiv($end, 60), $end % 60, 0);

        if ($until <= $local) {
            $until = $until->add(new DateInterval('P1D'));
        }

        $tomorrow = $until->format('Y-m-d') !== $local->format('Y-m-d');
        $trace[] = Reason::pass('quiet', 'quiet_deferred', 'It is inside the quiet hours, so this message waits until ' . $until->format('H:i') . ($tomorrow ? ' tomorrow' : '') . '.');

        return $until;
    }

    /**
     * The account chain: the account asked for, the sender's own, the module's, the organisation's default, the group's default (only when the switch is on), the platform's own mail
     * server (e-mail only, only when the mail gate allows this organisation). Every candidate passed over is named, with the reason, in the trace. The FIRST candidate that exists
     * is the one used: if it is not ready the message is refused, it does not quietly leave through the next one.
     *
     * @param  list<Reason>  $trace
     * @return array{0: ?AccountInfo, 1: string}
     */
    private function chooseAccount(World $w, ResolveRequest $r, TypeInfo $type, array &$trace): array
    {
        $accounts = array_values(array_filter($w->accounts, static fn (AccountInfo $a): bool => $a->channel === $r->channel));
        $first = static function (callable $test) use ($accounts): ?AccountInfo {
            foreach ($accounts as $account) {
                if ($test($account)) {
                    return $account;
                }
            }

            return null;
        };
        $skip = static function (string $what, string $because) use (&$trace): void {
            $trace[] = Reason::pass('account', 'account_skipped', "{$what} was skipped: {$because}.");
        };

        // the account that was asked for
        if ($r->requestedAccountKey !== null && $r->requestedAccountKey !== '') {
            $asked = $first(static fn (AccountInfo $a): bool => $a->key === $r->requestedAccountKey);

            if ($asked === null) {
                $skip('The account that was asked for', 'this organisation has no such account for this channel');
            } elseif ($asked->ownerKind === 'person' && $asked->ownerUserId !== $r->actorUserId) {
                $skip('The account that was asked for', 'it belongs to another person');
            } else {
                return [$asked, 'it is the account that was asked for'];
            }
        }

        // the sender's own account, only when this kind of message may be sent as a person
        if (! $type->sendAsMe) {
            $skip("The sender's own account", 'this kind of message is not sent as a person');
        } elseif ($r->actorUserId === null) {
            $skip("The sender's own account", 'nobody personally asked for this message');
        } else {
            $own = $first(static fn (AccountInfo $a): bool => $a->ownerKind === 'person' && $a->ownerUserId === $r->actorUserId);

            if ($own !== null) {
                return [$own, "it is the sender's own account"];
            }

            $skip("The sender's own account", 'the sender has none for this channel');
        }

        // the module's own account
        $module = $first(static fn (AccountInfo $a): bool => $a->ownerKind === 'module' && $a->ownerRef === $r->module);

        if ($module !== null) {
            return [$module, 'this part of the product has its own account'];
        }

        $skip("This part of the product's own account", 'it has none for this channel');

        // the organisation's default
        $default = $first(static fn (AccountInfo $a): bool => $a->isOrganisationDefault && ! $a->isParentDefault);

        if ($default !== null) {
            return [$default, "it is the organisation's default account"];
        }

        $skip("The organisation's default account", 'it has none for this channel');

        // the group's default, only when this organisation chose to use it
        if (! $w->inheritFromParent) {
            $skip("The group's default account", "using the group's account is switched off for this organisation");
        } else {
            $parent = $first(static fn (AccountInfo $a): bool => $a->isParentDefault);

            if ($parent !== null) {
                return [$parent, "this organisation has none of its own, and it uses the group's default account"];
            }

            $skip("The group's default account", 'the group has none for this channel');
        }

        // the platform's own mail server
        $platform = $first(static fn (AccountInfo $a): bool => str_starts_with($a->key, 'platform:'));

        if ($platform === null) {
            $skip("The platform's own mail server", 'it is for e-mail only');
        } elseif (! $w->mailGateAllowsTenant) {
            $skip("The platform's own mail server", 'the platform does not send e-mail for this organisation');
        } else {
            return [$platform, "the platform's own mail server is allowed for this organisation"];
        }

        return [null, ''];
    }

    private function stateWords(string $state): string
    {
        return match ($state) {
            'needs_reconnect' => 'its connection has expired and has to be made again',
            'needs_attention' => 'it needs attention',
            'disabled' => 'it is switched off',
            default => $state,
        };
    }
}
