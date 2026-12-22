<?php

namespace Tests\Unit\Communication\Domain;

use App\Domain\Communication\Core\Allowlist;
use App\Domain\Communication\Resolve\AccountInfo;
use App\Domain\Communication\Resolve\Decision;
use App\Domain\Communication\Resolve\Reason;
use App\Domain\Communication\Resolve\ResolveRequest;
use App\Domain\Communication\Resolve\Resolver;
use App\Domain\Communication\Resolve\TypeInfo;
use App\Domain\Communication\Resolve\World;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Pure: no application, no database, no clock. A World and a ResolveRequest are built by hand and the Decision is read back. The defaults describe a message that
 * simply goes (live organisation, no test list, one connected organisation mailbox, an optional type, a person with no switches off); each case changes ONE thing.
 *
 * The clock in every World is 2026-12-14 06:00 UTC, which is 11:30 in Asia/Kolkata (UTC+05:30, no daylight saving).
 * Addresses and numbers are made up: example.test addresses, and the numbers 9000000001 and 9000000002.
 */
class ResolverTest extends TestCase
{
    /** @param  array<string, mixed>  $o */
    private function type(array $o = []): TypeInfo
    {
        return new TypeInfo(...array_replace([
            'key' => 'leave.submitted', 'module' => 'hrms', 'label' => 'Leave submitted', 'category' => 'optional',
            'channels' => ['email', 'sms', 'whatsapp', 'inapp'], 'sendAsMe' => false, 'workflowOk' => true,
        ], $o));
    }

    /** @param  array<string, mixed>  $o */
    private function account(array $o = []): AccountInfo
    {
        return new AccountInfo(...array_replace([
            'key' => 'smtp:1', 'channel' => 'email', 'driver' => 'smtp', 'ownerKind' => 'organisation', 'ownerRef' => '17',
            'label' => 'School mail', 'state' => 'connected', 'isOrganisationDefault' => true, 'isParentDefault' => false, 'ownerUserId' => null,
        ], $o));
    }

    private function sms(): AccountInfo
    {
        return $this->account(['key' => 'sms:17', 'channel' => 'sms', 'driver' => 'sms_http', 'label' => 'School SMS']);
    }

    private function whatsapp(): AccountInfo
    {
        return $this->account(['key' => 'whatsapp:17', 'channel' => 'whatsapp', 'driver' => 'whatsapp_cloud', 'label' => 'School WhatsApp']);
    }

    /** @param  array<string, mixed>  $o */
    private function world(array $o = []): World
    {
        return new World(...array_replace([
            'tenantId' => 17, 'mode' => 'live', 'floor' => 'off', 'allowlistEmails' => [], 'allowlistPhones' => [], 'inheritFromParent' => false,
            'types' => ['leave.submitted' => $this->type()], 'accounts' => [$this->account()], 'caps' => [], 'usedToday' => [], 'quiet' => null,
            'zone' => 'Asia/Kolkata', 'now' => new DateTimeImmutable('2026-12-14 06:00:00', new DateTimeZone('UTC')),
            'mailGateAllowsTenant' => false, 'suppressed' => [], 'preferences' => [], 'masterEmailOn' => true,
        ], $o));
    }

    /** @param  array<string, mixed>  $o */
    private function request(array $o = []): ResolveRequest
    {
        return new ResolveRequest(...array_replace([
            'typeKey' => 'leave.submitted', 'channel' => 'email', 'recipientAddress' => 'asha@example.test', 'recipientUserId' => 5, 'actorUserId' => 9,
            'module' => 'hrms', 'requestedAccountKey' => null, 'consentOk' => true, 'compliance' => [],
        ], $o));
    }

    /**
     * @param  array<string, mixed>  $world
     * @param  array<string, mixed>  $request
     */
    private function decide(array $world = [], array $request = []): Decision
    {
        return (new Resolver())->resolve($this->world($world), $this->request($request));
    }

    private function codes(Decision $d): string
    {
        return implode(', ', array_map(static fn (Reason $r): string => $r->code . ($r->passed ? '' : ' (stopped)'), $d->reasons));
    }

    private function line(Decision $d, string $code): ?Reason
    {
        foreach ($d->reasons as $reason) {
            if ($reason->code === $code) {
                return $reason;
            }
        }

        return null;
    }

    /** @return list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>, 3: string, 4: string, 5: bool}> label, world, request, outcome, code, passed */
    private function cases(): array
    {
        $phone = ['channel' => 'sms', 'recipientAddress' => '9000000001'];

        return [
            ['unknown type', [], ['typeKey' => 'no.such.type'], 'refuse', 'type_channel_not_allowed', false],
            ['a channel the type does not use', ['types' => ['leave.submitted' => $this->type(['channels' => ['email']])]], $phone, 'refuse', 'type_channel_not_allowed', false],
            ['an e-mail address that cannot be one', [], ['recipientAddress' => 'not-an-address'], 'refuse', 'bad_address', false],
            ['a number that cannot be read', ['accounts' => [$this->sms()]], ['channel' => 'sms', 'recipientAddress' => '12345'], 'refuse', 'bad_address', false],
            ['an in-app notice for nobody with an account', [], ['channel' => 'inapp', 'recipientAddress' => '', 'recipientUserId' => null], 'refuse', 'bad_address', false],
            ['a suppressed address, written in capitals', ['suppressed' => ['asha@example.test']], ['recipientAddress' => 'ASHA@Example.test'], 'refuse', 'suppressed', false],
            ['no consent', [], ['consentOk' => false], 'refuse', 'no_consent', false],
            ['the person switched this off', ['preferences' => ['comm_pref.leave.submitted.email' => '0']], [], 'refuse', 'preference_off', false],
            ['the daily cap is reached', ['caps' => ['email' => 5], 'usedToday' => ['email' => 5]], [], 'refuse', 'cap_reached', false],
            ['no account at all', ['accounts' => []], [], 'refuse', 'no_account', false],
            ['the chosen account has to be reconnected', ['accounts' => [$this->account(['state' => 'needs_reconnect'])]], [], 'refuse', 'account_not_ready', false],
            ['an SMS template without its DLT details', ['accounts' => [$this->sms()]], $phone + ['compliance' => ['dlt' => false]], 'refuse', 'missing_compliance', false],
            ['a WhatsApp template WhatsApp has not approved', ['accounts' => [$this->whatsapp()]], ['channel' => 'whatsapp', 'recipientAddress' => '9000000001', 'compliance' => ['whatsapp_approved' => false]], 'refuse', 'missing_compliance', false],
            ['the floor holds an address that is not on the test list', ['floor' => 'enforce'], [], 'hold', 'floor_held', false],
            ['an organisation in observe mode', ['mode' => 'observe'], [], 'capture', 'observe_captured', false],
            ['a sandbox organisation, address not on the test list', ['mode' => 'sandbox'], [], 'hold', 'sandbox_not_allowlisted', false],
            ['a required type whose switch is off', ['types' => ['leave.submitted' => $this->type(['category' => 'mandatory'])], 'preferences' => ['comm_pref.leave.submitted.email' => '0'], 'masterEmailOn' => false], [], 'send', 'mandatory_ignores_preference', true],
            ['an account is chosen', [], [], 'send', 'account_chosen', true],
            ['quiet hours', ['accounts' => [$this->sms()], 'quiet' => '21:00-07:00', 'now' => new DateTimeImmutable('2026-12-14 17:00:00', new DateTimeZone('UTC'))], $phone, 'send', 'quiet_deferred', true],
            ['the floor only records (shadow)', ['floor' => 'shadow'], [], 'send', 'floor_shadow', true],
        ];
    }

    public function test_every_reason_code_has_its_case_and_the_first_refusal_ends_the_walk(): void
    {
        foreach ($this->cases() as [$label, $world, $request, $outcome, $code, $passed]) {
            $d = $this->decide($world, $request);

            $this->assertSame($outcome, $d->outcome, "{$label}: outcome (trace: {$this->codes($d)})");

            $line = $this->line($d, $code);
            $this->assertNotNull($line, "{$label}: no trace line with code '{$code}' (trace: {$this->codes($d)})");
            $this->assertSame($passed, $line->passed, "{$label}: '{$code}' passed flag");
            $this->assertNotSame('', $line->sentence, "{$label}: the line has a sentence");

            if (! $passed) {
                $this->assertSame($code, $d->reasons[array_key_last($d->reasons)]->code, "{$label}: nothing after the refusal (trace: {$this->codes($d)})");
                $this->assertSame($code, $d->code(), "{$label}: Decision::code()");
                $this->assertSame($line->sentence, $d->sentence(), "{$label}: Decision::sentence()");
            }
        }
    }

    public function test_the_account_chain_goes_requested_then_own_then_module_then_organisation_then_parent_then_platform(): void
    {
        $org = $this->account(['key' => 'smtp:1']);
        $module = $this->account(['key' => 'smtp:2', 'ownerKind' => 'module', 'ownerRef' => 'hrms', 'isOrganisationDefault' => false]);
        $mine = $this->account(['key' => 'smtp:3', 'ownerKind' => 'person', 'ownerRef' => '9', 'ownerUserId' => 9, 'isOrganisationDefault' => false]);
        $theirs = $this->account(['key' => 'smtp:4', 'ownerKind' => 'person', 'ownerRef' => '77', 'ownerUserId' => 77, 'isOrganisationDefault' => false]);
        $all = ['accounts' => [$org, $module, $mine, $theirs]];
        $sendAsMe = ['types' => ['leave.submitted' => $this->type(['sendAsMe' => true])]];

        // the module's account beats the organisation's default, but only for that module
        $this->assertSame('smtp:2', $this->decide($all)->accountKey);
        $this->assertSame('smtp:1', $this->decide($all, ['module' => 'lms'])->accountKey);

        // the sender's own account, only when the type allows "send as me" and the sender owns it
        $this->assertSame('smtp:3', $this->decide($all + $sendAsMe)->accountKey);
        $this->assertSame('smtp:2', $this->decide($all + $sendAsMe, ['actorUserId' => 10])->accountKey);
        $this->assertSame('smtp:2', $this->decide($all)->accountKey);

        // the account asked for wins when the sender may use it (an organisation account, or their own) and is skipped, by name, when it is somebody else's
        $this->assertSame('smtp:1', $this->decide($all, ['requestedAccountKey' => 'smtp:1'])->accountKey);
        $this->assertSame('smtp:3', $this->decide($all, ['requestedAccountKey' => 'smtp:3'])->accountKey);
        $someoneElses = $this->decide($all, ['requestedAccountKey' => 'smtp:4']);
        $this->assertSame('smtp:2', $someoneElses->accountKey);
        $skippedWhy = array_map(static fn (Reason $r): string => $r->sentence, array_filter($someoneElses->reasons, static fn (Reason $r): bool => $r->code === 'account_skipped'));
        $this->assertStringContainsString('belongs to another person', implode(' | ', $skippedWhy));
        $this->assertSame('smtp:2', $this->decide($all, ['requestedAccountKey' => 'smtp:3', 'actorUserId' => 10])->accountKey);

        // the parent organisation's default only when the switch is on
        $parent = $this->account(['key' => 'smtp:5', 'ownerRef' => '1', 'isOrganisationDefault' => false, 'isParentDefault' => true]);
        $this->assertSame('no_account', $this->decide(['accounts' => [$parent]])->code());
        $this->assertSame('smtp:5', $this->decide(['accounts' => [$parent], 'inheritFromParent' => true])->accountKey);
        $this->assertSame('smtp:1', $this->decide(['accounts' => [$parent, $org], 'inheritFromParent' => true])->accountKey, 'the organisation\'s own default comes before the parent\'s');

        // the platform's own mail server only when the mail gate allows this organisation, and only for e-mail
        $platform = $this->account(['key' => 'platform:smtp', 'ownerRef' => '0', 'label' => 'Platform mail', 'isOrganisationDefault' => false]);
        $this->assertSame('no_account', $this->decide(['accounts' => [$platform]])->code());
        $this->assertSame('platform:smtp', $this->decide(['accounts' => [$platform], 'mailGateAllowsTenant' => true])->accountKey);
        $this->assertSame('no_account', $this->decide(['accounts' => [$platform], 'mailGateAllowsTenant' => true], ['channel' => 'sms', 'recipientAddress' => '9000000001'])->code());
    }

    public function test_every_candidate_that_was_passed_over_is_named_and_a_chosen_account_that_is_not_ready_is_not_passed_over(): void
    {
        // nothing at all: own account, module, organisation default, parent, platform: five candidates, each skipped with its reason
        $none = $this->decide(['accounts' => []]);
        $skipped = array_values(array_filter($none->reasons, static fn (Reason $r): bool => $r->code === 'account_skipped'));
        $this->assertCount(5, $skipped, $this->codes($none));
        foreach ($skipped as $line) {
            $this->assertStringContainsString('skipped', $line->sentence);
            $this->assertTrue($line->passed, 'a skipped candidate is information, not a refusal');
        }

        // the module's own mailbox needs reconnecting: the message does NOT quietly leave through another mailbox
        $broken = $this->account(['key' => 'smtp:2', 'ownerKind' => 'module', 'ownerRef' => 'hrms', 'isOrganisationDefault' => false, 'state' => 'needs_reconnect']);
        $d = $this->decide(['accounts' => [$broken, $this->account()]]);
        $this->assertSame('refuse', $d->outcome);
        $this->assertSame('account_not_ready', $d->code());
        $this->assertSame('smtp:2', $d->accountKey);
    }

    public function test_the_floor_holds_what_is_not_on_the_test_list_and_lets_the_listed_through_however_they_are_written(): void
    {
        $emails = ['floor' => 'enforce', 'allowlistEmails' => ['qa@example.test', '@sandbox.example.test']];

        $this->assertSame('send', $this->decide($emails, ['recipientAddress' => 'qa@example.test'])->outcome);
        $this->assertSame('send', $this->decide($emails, ['recipientAddress' => 'QA@Example.TEST'])->outcome);
        $this->assertSame('send', $this->decide($emails, ['recipientAddress' => 'anyone@sandbox.example.test'])->outcome, 'a @domain entry');
        $held = $this->decide($emails, ['recipientAddress' => 'stranger@example.com']);
        $this->assertSame('hold', $held->outcome);
        $this->assertSame('floor_held', $held->code());

        $phones = ['floor' => 'enforce', 'allowlistPhones' => ['+919000000001'], 'accounts' => [$this->sms()]];
        foreach (['9000000001', '+91 90000 00001', '09000000001'] as $written) {
            $this->assertSame('send', $this->decide($phones, ['channel' => 'sms', 'recipientAddress' => $written])->outcome, "the number written as {$written}");
        }
        $this->assertSame('hold', $this->decide($phones, ['channel' => 'sms', 'recipientAddress' => '9000000002'])->outcome);

        // shadow never holds, but says what it would have done; off says nothing
        $shadow = $this->decide(['floor' => 'shadow'], ['recipientAddress' => 'stranger@example.com']);
        $this->assertSame('send', $shadow->outcome);
        $this->assertNotNull($this->line($shadow, 'floor_shadow'));
        $this->assertNull($this->line($this->decide(['floor' => 'off'], ['recipientAddress' => 'stranger@example.com']), 'floor_shadow'));

        // an unreadable floor setting is read as the strict one
        $this->assertSame('hold', $this->decide(['floor' => 'whatever'])->outcome);
        $this->assertSame('enforce', $this->decide(['floor' => 'whatever'])->floor);
    }

    public function test_observe_captures_sandbox_holds_and_live_sends(): void
    {
        $listed = ['allowlistEmails' => ['asha@example.test']];

        $this->assertSame('capture', $this->decide(['mode' => 'observe'])->outcome);
        $this->assertSame('capture', $this->decide(['mode' => 'something else'])->outcome, 'an unreadable mode is read as observe');
        $this->assertSame('hold', $this->decide(['mode' => 'sandbox'])->outcome);
        $this->assertSame('send', $this->decide(['mode' => 'sandbox'] + $listed)->outcome);
        $this->assertSame('send', $this->decide(['mode' => 'live'])->outcome);

        // the floor is looked at first: a held address is held, not captured
        $this->assertSame('hold', $this->decide(['mode' => 'observe', 'floor' => 'enforce'])->outcome);
    }

    public function test_a_required_type_ignores_a_switch_that_is_off_and_an_optional_one_obeys_it(): void
    {
        $off = ['preferences' => ['comm_pref.leave.submitted.email' => '0', 'notify_event.leave.submitted' => '0'], 'masterEmailOn' => false];

        $required = $this->decide($off + ['types' => ['leave.submitted' => $this->type(['category' => 'mandatory'])]]);
        $this->assertSame('send', $required->outcome);
        $this->assertTrue($this->line($required, 'mandatory_ignores_preference')->passed);

        $optional = $this->decide($off);
        $this->assertSame('refuse', $optional->outcome);
        $this->assertSame('preference_off', $optional->code());

        // the master e-mail switch and the old per-event switch each stop an optional e-mail, and neither touches a text message
        $this->assertSame('preference_off', $this->decide(['masterEmailOn' => false])->code());
        $this->assertSame('preference_off', $this->decide(['preferences' => ['notify_event.leave.submitted' => '0']])->code());
        $this->assertSame('send', $this->decide(['masterEmailOn' => false, 'accounts' => [$this->sms()]], ['channel' => 'sms', 'recipientAddress' => '9000000001'])->outcome);

        // the person's own choice for this type and channel comes before the master switch, as CONTRACT section 5 orders them
        $this->assertSame('send', $this->decide(['masterEmailOn' => false, 'preferences' => ['comm_pref.leave.submitted.email' => '1']])->outcome);
    }

    public function test_quiet_hours_move_a_text_to_the_end_of_the_window_and_leave_e_mail_alone(): void
    {
        $sms = ['accounts' => [$this->sms()], 'quiet' => '21:00-07:00'];
        $phone = ['channel' => 'sms', 'recipientAddress' => '9000000001'];
        $at = static fn (string $utc): DateTimeImmutable => new DateTimeImmutable($utc, new DateTimeZone('UTC'));

        // 22:30 in Kolkata, before midnight: waits until 07:00 tomorrow = 01:30 UTC on the 15th
        $late = $this->decide($sms + ['now' => $at('2026-12-14 17:00:00')], $phone);
        $this->assertSame('send', $late->outcome);
        $this->assertSame('2026-12-15T01:30:00Z', $late->toArray()['not_before']);
        $this->assertStringContainsString('tomorrow', $this->line($late, 'quiet_deferred')->sentence);

        // 03:00 in Kolkata, after midnight: the same 07:00, today
        $early = $this->decide($sms + ['now' => $at('2026-12-14 21:30:00')], $phone);
        $this->assertSame('2026-12-15T01:30:00Z', $early->toArray()['not_before']);
        $this->assertStringNotContainsString('tomorrow', $this->line($early, 'quiet_deferred')->sentence);

        // 07:00 sharp is outside (the end is exclusive), 21:00 sharp is inside
        $this->assertNull($this->decide($sms + ['now' => $at('2026-12-15 01:30:00')], $phone)->notBefore);
        $this->assertNotNull($this->decide($sms + ['now' => $at('2026-12-14 15:30:00')], $phone)->notBefore);

        // 11:30 in Kolkata: outside; e-mail and required types ignore the window; a setting nobody can read is not applied
        $inside = ['now' => $at('2026-12-14 17:00:00')];
        $this->assertNull($this->decide($sms, $phone)->notBefore);
        $this->assertNull($this->decide(['quiet' => '21:00-07:00'] + $inside)->notBefore, 'e-mail');
        $this->assertNull($this->decide($sms + $inside + ['types' => ['leave.submitted' => $this->type(['category' => 'mandatory'])]], $phone)->notBefore, 'a required type');
        $unreadable = $this->decide(['accounts' => [$this->sms()], 'quiet' => 'banana'] + $inside, $phone);
        $this->assertNull($unreadable->notBefore);
        $this->assertStringContainsString('could not be read', $this->line($unreadable, 'quiet_ok')->sentence);
    }

    public function test_the_daily_cap_is_per_channel_and_a_channel_without_one_has_none(): void
    {
        $this->assertSame('send', $this->decide(['caps' => ['email' => 5], 'usedToday' => ['email' => 4]])->outcome);
        $this->assertSame('cap_reached', $this->decide(['caps' => ['email' => 5], 'usedToday' => ['email' => 5]])->code());
        $this->assertSame('send', $this->decide(['caps' => ['sms' => 1], 'usedToday' => ['sms' => 99]])->outcome, 'the e-mail channel has no cap');
        $this->assertSame('cap_reached', $this->decide(['caps' => ['email' => 0]])->code(), 'a cap of zero lets nothing out');
    }

    public function test_an_in_app_notice_is_always_delivered_but_still_obeys_the_person(): void
    {
        $inApp = ['channel' => 'inapp', 'recipientAddress' => '', 'recipientUserId' => 5];
        $strictest = ['mode' => 'observe', 'floor' => 'enforce', 'accounts' => [], 'quiet' => '00:00-23:59', 'caps' => ['inapp' => 0]];

        $d = $this->decide($strictest, $inApp);
        $this->assertSame('send', $d->outcome);
        $this->assertNull($d->accountKey);
        $this->assertSame('inapp_delivered', $d->code());

        $this->assertSame('preference_off', $this->decide($strictest + ['preferences' => ['comm_pref.leave.submitted.inapp' => '0']], $inApp)->code());
        $this->assertSame('no_consent', $this->decide($strictest, $inApp + ['consentOk' => false])->code());
    }

    public function test_the_sentence_about_the_way_of_sending_has_the_right_article(): void
    {
        $email = $this->line($this->decide(), 'type_ok');
        $inApp = $this->line($this->decide([], ['channel' => 'inapp', 'recipientAddress' => '', 'recipientUserId' => 5]), 'type_ok');
        $sms = $this->line($this->decide([], ['channel' => 'sms', 'recipientAddress' => '+15550100']), 'type_ok');

        $this->assertSame('This message may be sent as an e-mail.', $email?->sentence);
        $this->assertSame('This message may be sent as an in-app notice.', $inApp?->sentence);
        $this->assertSame('This message may be sent as a text message.', $sms?->sentence);
    }

    public function test_the_same_world_and_request_always_give_the_same_decision_and_the_trace_holds_no_address(): void
    {
        $scenarios = [
            [['floor' => 'enforce'], []],
            [['suppressed' => ['asha@example.test']], []],
            [['accounts' => []], []],
            [['accounts' => [$this->sms()], 'quiet' => '21:00-07:00', 'now' => new DateTimeImmutable('2026-12-14 17:00:00', new DateTimeZone('UTC'))], ['channel' => 'sms', 'recipientAddress' => '+91 90000 00001']],
            [[], ['recipientAddress' => 'not-an-address']],
        ];

        foreach ($scenarios as $n => [$world, $request]) {
            $first = $this->decide($world, $request)->toArray();
            $second = $this->decide($world, $request)->toArray();
            $this->assertSame($first, $second, "scenario {$n}");

            $text = json_encode($first);
            foreach (['asha@example.test', '9000000001', '90000 00001'] as $private) {
                $this->assertStringNotContainsString($private, (string) $text, "scenario {$n}: the trace is stored with the message and must not carry the recipient's details");
            }
        }
    }

    public function test_nothing_outside_the_test_list_goes_out_where_the_floor_or_a_sandbox_holds_it(): void
    {
        mt_srand(20261214);
        $emails = ['qa@example.test', '@sandbox.example.test'];
        $phones = ['+919000000001'];
        $numbers = ['9000000001', '+91 90000 00001', '09000000001', '9000000002', '123'];
        $pool = [
            'email' => ['qa@example.test', 'QA@Example.TEST', 'x@sandbox.example.test', 'stranger@example.com', 'not-an-address'],
            'sms' => $numbers,
            'whatsapp' => $numbers,
            'inapp' => [''],
        ];
        $pick = static fn (array $list): mixed => $list[mt_rand(0, count($list) - 1)];

        $sends = $enforcedSends = $enforcedNotListedNotSent = $sandboxSends = 0;
        for ($i = 0; $i < 200; $i++) {
            $channel = $pick(['email', 'sms', 'whatsapp', 'inapp']);
            $address = $pick($pool[$channel]);
            $floor = $pick(['enforce', 'shadow', 'off']);
            $mode = $pick(['observe', 'sandbox', 'live', 'live']);
            $d = $this->decide([
                'mode' => $mode, 'floor' => $floor, 'allowlistEmails' => $emails, 'allowlistPhones' => $phones,
                'accounts' => [$this->account(), $this->sms(), $this->whatsapp()],
                'types' => ['leave.submitted' => $this->type(['category' => mt_rand(0, 2) === 0 ? 'mandatory' : 'optional'])],
                'preferences' => mt_rand(0, 3) === 0 ? ['comm_pref.leave.submitted.' . $channel => '0'] : [],
            ], ['channel' => $channel, 'recipientAddress' => $address, 'recipientUserId' => $channel === 'inapp' || mt_rand(0, 1) === 1 ? 5 : null]);

            $listed = Allowlist::allows($channel, $address, $emails, $phones);
            $context = "#{$i} {$channel} '{$address}' floor={$floor} mode={$mode}: {$this->codes($d)}";

            if ($d->outcome === 'send') {
                $sends++;
                if ($d->floor === 'enforce') {
                    $enforcedSends++;
                    $this->assertTrue($listed, "the floor enforces, so a send must be to the test list. {$context}");
                }
                if ($d->mode === 'sandbox') {
                    $sandboxSends++;
                    $this->assertTrue($listed, "the organisation is a sandbox, so a send must be to the test list. {$context}");
                }
            } elseif ($d->floor === 'enforce' && ! $listed) {
                $enforcedNotListedNotSent++;
            }
        }

        // the property above must not pass for want of anything to test
        $this->assertGreaterThan(30, $sends, 'sends');
        $this->assertGreaterThan(5, $enforcedSends, 'sends under an enforced floor');
        $this->assertGreaterThan(5, $sandboxSends, 'sends from a sandbox organisation');
        $this->assertGreaterThan(5, $enforcedNotListedNotSent, 'unlisted recipients under an enforced floor that were not sent');
    }
}
