<?php

namespace App\Domain\Communication\Core;

use InvalidArgumentException;

/**
 * What each way of sending can honestly tell us about a message, and the plain words for each answer (CONTRACT.md section 4).
 *
 * THE RULE THIS CLASS EXISTS FOR: a message may only be described by a state its driver is able to PROVE. A mail server's "250 OK" proves the server TOOK the mail; it
 * says nothing about the inbox, so an e-mail row can be "accepted" and never "delivered". Showing "Delivered" for something nobody confirmed is the one lie the Messages
 * screen must not tell. So label() REFUSES (it throws) to word a state the driver cannot report: there is no path by which an e-mail row, however it came to hold the
 * wrong state, is ever drawn as "Delivered".
 *
 * reports() is what the PROVIDER can tell us. Four more states are about OUR side of the hand-over and any driver can be in them (waiting, sending, not_sent, unknown),
 * so canReport() says yes to those as well and reports() does not list them.
 *
 * `bounced` is in no driver's list on purpose: a bounce comes back to a mailbox we never read, and none of the drivers we run has a bounce report wired. label() therefore
 * refuses it for every driver today; the day a driver can report it, add it to that driver's list below and its words ("Bounced back") are already here.
 */
final class CapabilityMatrix
{
    /**
     * The states each driver's PROVIDER can tell us (the table in CONTRACT.md section 4).
     *
     * @var array<string, list<string>>
     */
    private const FROM_PROVIDER = [
        'smtp' => [MessageState::ACCEPTED, MessageState::FAILED],
        'google_send' => [MessageState::ACCEPTED, MessageState::FAILED],
        'sms_http' => [MessageState::ACCEPTED, MessageState::FAILED],
        'whatsapp_cloud' => [MessageState::ACCEPTED, MessageState::DELIVERED, MessageState::READ, MessageState::FAILED],
        'fcm' => [MessageState::ACCEPTED, MessageState::FAILED],
        'inapp' => [MessageState::DELIVERED, MessageState::READ],
    ];

    /** @var list<string> states about OUR side: any driver can be in them */
    private const OUR_SIDE = [MessageState::WAITING, MessageState::SENDING, MessageState::NOT_SENT, MessageState::UNKNOWN];

    /**
     * What "accepted" means is different for each driver, and saying so is the point: the words name the hand-over, never an arrival.
     *
     * @var array<string, string>
     */
    private const HANDED_TO = [
        'smtp' => 'Handed to the mail server',
        'google_send' => 'Handed to the mail server',
        'sms_http' => 'Handed to the SMS gateway',
        'whatsapp_cloud' => 'Handed to WhatsApp',
        'fcm' => 'Handed to the push service',
    ];

    /** @var array<string, string> every other state, in words that are the same for every driver that can report it */
    private const WORDS = [
        MessageState::WAITING => 'Waiting to be sent',
        MessageState::SENDING => 'Sending',
        MessageState::DELIVERED => 'Delivered',
        MessageState::READ => 'Read',
        MessageState::FAILED => 'Failed',
        MessageState::BOUNCED => 'Bounced back',
        MessageState::NOT_SENT => 'Not sent',
        MessageState::UNKNOWN => 'Needs a check: we cannot tell if it left',
    ];

    /**
     * The states this driver's provider can honestly report.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException for a driver this system does not run
     */
    public static function reports(string $driver): array
    {
        if (! isset(self::FROM_PROVIDER[$driver])) {
            throw new InvalidArgumentException("Unknown sending driver: {$driver}");
        }

        return self::FROM_PROVIDER[$driver];
    }

    /** May a message sent through this driver be shown in this state? False for a state the driver cannot prove and for a driver nobody runs. */
    public static function canReport(string $driver, string $state): bool
    {
        if (! isset(self::FROM_PROVIDER[$driver])) {
            return false;
        }

        return in_array($state, self::FROM_PROVIDER[$driver], true) || in_array($state, self::OUR_SIDE, true);
    }

    /**
     * The words a person reads for this state of a message sent through this driver.
     *
     * @throws InvalidArgumentException when the driver cannot report the state (so "Delivered" can never be printed for an e-mail)
     */
    public static function label(string $driver, string $state): string
    {
        if (! self::canReport($driver, $state)) {
            throw new InvalidArgumentException("A message sent through '{$driver}' can never be shown as '{$state}': that driver cannot prove it.");
        }

        if ($state === MessageState::ACCEPTED) {
            return self::HANDED_TO[$driver];
        }

        // For the in-app inbox "delivered" means the row is in the person's inbox, which is a fact we hold ourselves; it is not a claim about a provider.
        if ($driver === 'inapp' && $state === MessageState::DELIVERED) {
            return "In the person's inbox";
        }

        return self::WORDS[$state];
    }
}
