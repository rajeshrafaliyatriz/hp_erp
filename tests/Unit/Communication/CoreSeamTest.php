<?php

namespace Tests\Unit\Communication;

use App\Domain\Communication\Core\Allowlist;
use App\Domain\Communication\Core\MessageState;
use App\Domain\Communication\Core\Phone;
use App\Domain\Communication\Seam\FloorState;
use App\Domain\Communication\Seam\MailSeam;
use App\Domain\Communication\Seam\Redact;
use App\Support\MailGate;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The pure parts of the Communication seam (Docs/platform-services/communication/CONTRACT.md sections 4 and 6): the rule that a message only moves FORWARD, the one way
 * to write a phone number, who the allowlist lets through, and how the floor decides. Nothing here touches a database, a mailer or the network.
 *
 * Which KIND of check this is: a pure unit test. Every number and address is a fake (`@example.test`, `9000000001`).
 */
class CoreSeamTest extends TestCase
{
    public function test_a_message_only_moves_forward_and_nothing_leaves_a_dead_end(): void
    {
        $allowed = [
            ['waiting', 'sending', 'dispatcher'], ['sending', 'accepted', 'seam'], ['sending', 'failed', 'dispatcher'], ['sending', 'unknown', 'reaper'],
            ['accepted', 'delivered', 'webhook'], ['delivered', 'read', 'webhook'], ['accepted', 'failed', 'webhook'], ['accepted', 'bounced', 'provider'],
            ['waiting', 'not_sent', 'dispatcher'], ['sending', 'not_sent', 'dispatcher'], ['unknown', 'accepted', 'webhook'], ['unknown', 'delivered', 'provider'],
        ];
        $refused = [
            ['read', 'delivered', 'webhook'],   // an out-of-order callback
            ['delivered', 'accepted', 'webhook'],
            ['accepted', 'accepted', 'webhook'],   // a duplicated callback
            ['failed', 'accepted', 'provider'], ['not_sent', 'waiting', 'person'], ['bounced', 'delivered', 'webhook'],   // nothing leaves a dead end
            ['accepted', 'not_sent', 'dispatcher'],   // "not sent" is only said of a message that never left
            ['unknown', 'accepted', 'dispatcher'],   // only the provider can resolve an unknown outcome
            ['unknown', 'sending', 'dispatcher'],
        ];

        foreach ($allowed as [$from, $to, $by]) {
            $this->assertTrue(MessageState::canMove($from, $to, $by), "{$from} -> {$to} by {$by} must be allowed");
        }
        foreach ($refused as [$from, $to, $by]) {
            $this->assertFalse(MessageState::canMove($from, $to, $by), "{$from} -> {$to} by {$by} must be refused");
        }
    }

    public function test_a_retry_is_for_the_dispatcher_and_only_while_attempts_remain(): void
    {
        $this->assertTrue(MessageState::canMove('sending', 'waiting', 'dispatcher', 1));
        $this->assertFalse(MessageState::canMove('sending', 'waiting', 'dispatcher', MessageState::MAX_ATTEMPTS));
        $this->assertFalse(MessageState::canMove('sending', 'waiting', 'person', 1));
    }

    public function test_retry_is_offered_only_when_the_provider_never_took_the_message(): void
    {
        $this->assertTrue(MessageState::retryable('failed', false));
        $this->assertTrue(MessageState::retryable('not_sent', false));
        $this->assertFalse(MessageState::retryable('failed', true));
        $this->assertFalse(MessageState::retryable('unknown', false), 'an unknown outcome may already be on its way');
        $this->assertFalse(MessageState::retryable('accepted', false));
        $this->assertTrue(MessageState::needsCheck('unknown'));
        $this->assertFalse(MessageState::needsCheck('failed'));
    }

    public function test_an_unknown_state_word_is_an_error_not_a_guess(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MessageState::rank('delivred');
    }

    public function test_phone_numbers_have_one_spelling(): void
    {
        foreach (['9000000001', '+91 90000 00001', '09000000001', '919000000001', '+919000000001', '0091 90000 00001', '(+91) 9000-000-001'] as $raw) {
            $this->assertSame('+919000000001', Phone::normalise($raw), $raw);
        }
        $this->assertSame('+12025550100', Phone::normalise('+1 (202) 555-0100'));

        foreach (['', 'abc', '12345', '5550100', '+0123456789', '+12', '1234567890123456789'] as $bad) {
            $this->assertNull(Phone::normalise($bad), "'{$bad}' must not be read as a number");
        }
    }

    public function test_the_allowlist_lets_through_exactly_what_it_names(): void
    {
        $emails = ['Tester@Example.test', '@safe.test'];

        $this->assertTrue(Allowlist::emailAllowed('tester@example.test', $emails));
        $this->assertTrue(Allowlist::emailAllowed('anyone@safe.test', $emails));
        $this->assertFalse(Allowlist::emailAllowed('other@example.test', $emails), 'a full address matches only itself');
        $this->assertFalse(Allowlist::emailAllowed('x@evil-safe.test', $emails));
        $this->assertFalse(Allowlist::emailAllowed('x@safe.test.evil.net', $emails));
        $this->assertFalse(Allowlist::emailAllowed('not-an-address', $emails));
        $this->assertFalse(Allowlist::emailAllowed('tester@example.test', []), 'an empty list allows nobody');

        $this->assertTrue(Allowlist::phoneAllowed('90000 00001', ['+919000000001']));
        $this->assertFalse(Allowlist::phoneAllowed('9000000002', ['+919000000001']));
        $this->assertFalse(Allowlist::phoneAllowed('garbage', ['+919000000001']));

        $this->assertTrue(Allowlist::allows('inapp', 'anything', [], []));
        $this->assertFalse(Allowlist::allows('push', 'token', ['@safe.test'], ['+919000000001']), 'push has no address an allowlist can recognise');
        $this->assertFalse(Allowlist::allows('carrier-pigeon', 'x', ['@safe.test'], []));
    }

    public function test_the_domain_layer_agrees_with_the_existing_mail_gate_on_who_is_allowed(): void
    {
        $entries = ['asha@example.test', '@safe.test', 'bare.test'];

        foreach (['asha@example.test', 'ASHA@EXAMPLE.TEST', 'x@safe.test', 'x@bare.test', 'x@evil-safe.test', 'x@safe.test.evil.net', 'nope', '@safe.test', 'a@'] as $address) {
            $this->assertSame(
                MailGate::addressOnAllowlist($address, $entries),
                Allowlist::emailAllowed($address, $entries),
                "the two must agree on '{$address}'"
            );
        }
    }

    public function test_the_floor_is_decided_by_the_setting_or_by_the_address_the_request_arrived_on(): void
    {
        $this->assertSame('enforce', FloorState::resolve('enforce', 'hp.triz.co.in')['state']);
        $this->assertSame('shadow', FloorState::resolve('SHADOW', 'localhost')['state']);
        $this->assertSame('off', FloorState::resolve('off', 'localhost')['state']);

        foreach (['localhost', '127.0.0.1', '192.168.1.20', '10.0.0.4', '172.16.5.1', 'app.local', 'x.test', 'dev.localhost', '[::1]'] as $host) {
            $this->assertSame('enforce', FloorState::resolve('auto', $host)['state'], "{$host} is a developer address");
        }
        foreach (['hp.triz.co.in', 'g2gv0.vercel.app', '8.8.8.8'] as $host) {
            $this->assertSame('shadow', FloorState::resolve('auto', $host)['state'], "{$host} is a public address");
        }
        // a command-line run has no host: it must never be guessed into a block that stops a server's real mail
        $this->assertSame('shadow', FloorState::resolve('auto', null)['state']);
        $this->assertSame('shadow', FloorState::resolve(null, '')['state']);
        $this->assertNotSame('', FloorState::resolve('auto', 'localhost')['why']);
    }

    public function test_a_mailer_name_tells_whose_mail_it_is_and_a_stranger_name_tells_nothing(): void
    {
        $this->assertSame([6, 'crm', 12], MailSeam::parseName('g2g|6|crm|12'));
        $this->assertSame([0, '', 0], MailSeam::parseName('smtp'));
        $this->assertSame([0, '', 0], MailSeam::parseName('ondemand'));
        $this->assertSame([0, '', 0], MailSeam::parseName('g2g|6|crm'), 'a truncated stamp is not trusted');
    }

    public function test_provider_text_loses_addresses_numbers_and_keys_before_it_is_stored(): void
    {
        $text = Redact::text('550 rejected asha@example.test for +91 90000 00001 apikey=SECRET123 Bearer abc.def.ghi');

        $this->assertStringNotContainsString('asha@example.test', $text);
        $this->assertStringNotContainsString('90000', $text);
        $this->assertStringNotContainsString('SECRET123', $text);
        $this->assertStringNotContainsString('abc.def.ghi', $text);
        $this->assertStringContainsString('rejected', $text);
        $this->assertNull(Redact::text(null));
        $this->assertSame(10, mb_strlen(Redact::text(str_repeat('x', 50), 10)));
    }
}
