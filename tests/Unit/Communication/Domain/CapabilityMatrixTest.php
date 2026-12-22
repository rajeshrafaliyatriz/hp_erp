<?php

namespace Tests\Unit\Communication\Domain;

use App\Domain\Communication\Core\CapabilityMatrix;
use App\Domain\Communication\Core\MessageState;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The matrix is the one place that decides which words may be printed for a message, so the cases that matter are the refusals: a driver that cannot prove a state must
 * never get words for it, and above all an e-mail must never read "Delivered".
 */
class CapabilityMatrixTest extends TestCase
{
    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function drivers(): array
    {
        return [
            'smtp' => ['smtp', ['accepted', 'failed']],
            'google_send' => ['google_send', ['accepted', 'failed']],
            'sms_http' => ['sms_http', ['accepted', 'failed']],
            'whatsapp_cloud' => ['whatsapp_cloud', ['accepted', 'delivered', 'read', 'failed']],
            'fcm' => ['fcm', ['accepted', 'failed']],
            'inapp' => ['inapp', ['delivered', 'read']],
        ];
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function words(): array
    {
        return [
            'smtp accepted' => ['smtp', 'accepted', 'Handed to the mail server'],
            'google accepted' => ['google_send', 'accepted', 'Handed to the mail server'],
            'sms accepted' => ['sms_http', 'accepted', 'Handed to the SMS gateway'],
            'whatsapp accepted' => ['whatsapp_cloud', 'accepted', 'Handed to WhatsApp'],
            'push accepted' => ['fcm', 'accepted', 'Handed to the push service'],
            'inapp delivered' => ['inapp', 'delivered', "In the person's inbox"],
            'whatsapp delivered' => ['whatsapp_cloud', 'delivered', 'Delivered'],
            'whatsapp read' => ['whatsapp_cloud', 'read', 'Read'],
            'inapp read' => ['inapp', 'read', 'Read'],
            'waiting' => ['smtp', 'waiting', 'Waiting to be sent'],
            'sending' => ['sms_http', 'sending', 'Sending'],
            'failed' => ['smtp', 'failed', 'Failed'],
            'not sent' => ['whatsapp_cloud', 'not_sent', 'Not sent'],
            'unknown' => ['smtp', 'unknown', 'Needs a check: we cannot tell if it left'],
        ];
    }

    #[DataProvider('drivers')]
    public function test_each_driver_reports_exactly_its_list(string $driver, array $list): void
    {
        $this->assertSame($list, CapabilityMatrix::reports($driver));
    }

    public function test_an_unknown_driver_has_no_list_and_can_report_nothing(): void
    {
        $this->assertFalse(CapabilityMatrix::canReport('carrier_pigeon', 'accepted'));

        $this->expectException(InvalidArgumentException::class);
        CapabilityMatrix::reports('carrier_pigeon');
    }

    public function test_an_email_driver_can_never_be_labelled_delivered(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CapabilityMatrix::label('smtp', 'delivered');
    }

    #[DataProvider('words')]
    public function test_the_words_for_a_state_a_driver_can_report(string $driver, string $state, string $expected): void
    {
        $this->assertTrue(CapabilityMatrix::canReport($driver, $state));
        $this->assertSame($expected, CapabilityMatrix::label($driver, $state));
    }

    public function test_every_driver_and_state_either_has_words_or_is_refused(): void
    {
        foreach (array_keys(self::drivers()) as $driver) {
            $canProveDelivery = in_array('delivered', CapabilityMatrix::reports($driver), true);

            foreach (MessageState::ALL as $state) {
                if (! CapabilityMatrix::canReport($driver, $state)) {
                    try {
                        CapabilityMatrix::label($driver, $state);
                        $this->fail("label('{$driver}', '{$state}') returned words for a state that driver cannot prove");
                    } catch (InvalidArgumentException) {
                        $this->addToAssertionCount(1);
                    }

                    continue;
                }

                $words = CapabilityMatrix::label($driver, $state);
                $this->assertNotSame('', $words, "{$driver} / {$state} has no words");
                if (str_contains($words, 'Delivered')) {
                    $this->assertTrue($canProveDelivery, "'{$words}' is printed for {$driver} / {$state}, but {$driver} cannot prove delivery");
                }
            }
        }
    }

    public function test_the_states_about_our_own_side_are_open_to_every_driver_and_a_bounce_to_none(): void
    {
        foreach (array_keys(self::drivers()) as $driver) {
            foreach (['waiting', 'sending', 'not_sent', 'unknown'] as $state) {
                $this->assertTrue(CapabilityMatrix::canReport($driver, $state), "{$driver} / {$state}");
            }
            $this->assertFalse(CapabilityMatrix::canReport($driver, 'bounced'), "{$driver} / bounced: no driver we run has a bounce report");
        }
    }
}
