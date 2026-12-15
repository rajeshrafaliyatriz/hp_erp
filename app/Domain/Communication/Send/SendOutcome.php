<?php

namespace App\Domain\Communication\Send;

use App\Domain\Communication\Core\CapabilityMatrix;

/**
 * What happened to one message for one recipient on one channel, in words a person can read (the shape of one result of `POST /send`, CONTRACT.md section 9a).
 *
 * The state label is chosen through CapabilityMatrix, so an e-mail can be "Handed to the mail server" and never "Delivered". `created` is false when this call found the message
 * already made by an earlier call with the same callerKey: nothing was sent a second time.
 */
final class SendOutcome
{
    public function __construct(
        public readonly string $recipientLabel,
        public readonly string $channel,
        public readonly string $state,
        public readonly string $sentence,
        public readonly ?int $messageId = null,
        public readonly bool $created = true,
        public readonly ?string $accountKey = null,
        /** the machine-readable reason a message was not sent (observe_captured, floor_held, preference_off ...), for callers that must tell them apart */
        public readonly ?string $code = null,
    ) {
    }

    public function stateLabel(): string
    {
        try {
            return CapabilityMatrix::label(self::driverFor($this->accountKey, $this->channel), $this->state);
        } catch (\InvalidArgumentException) {
            // a state this driver cannot prove is never drawn as that state: say what we can say
            return 'Needs a check';
        }
    }

    /** The driver name CapabilityMatrix knows, from the account key (or the channel when no account was chosen). */
    public static function driverFor(?string $accountKey, string $channel): string
    {
        $prefix = $accountKey === null ? '' : (string) strstr($accountKey, ':', true);

        return match (true) {
            $channel === 'inapp' => 'inapp',
            $prefix === 'sms' || $channel === 'sms' => 'sms_http',
            $prefix === 'whatsapp' || $channel === 'whatsapp' => 'whatsapp_cloud',
            $channel === 'push' => 'fcm',
            default => 'smtp',
        };
    }

    /** @return array{recipient_label: string, channel: string, state: string, state_label: string, sentence: string, message_id: ?int} */
    public function toArray(): array
    {
        return [
            'recipient_label' => $this->recipientLabel,
            'channel' => $this->channel,
            'state' => $this->state,
            'state_label' => $this->stateLabel(),
            'sentence' => $this->sentence,
            'message_id' => $this->messageId,
        ];
    }
}
