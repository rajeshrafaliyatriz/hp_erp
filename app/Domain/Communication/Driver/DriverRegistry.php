<?php

namespace App\Domain\Communication\Driver;

/**
 * The driver for an account key: `smtp:` and `platform:` are e-mail, `google:` is e-mail through a Google account, `sms:` is the SMS gateway, `whatsapp:` the WhatsApp Cloud number. A key of any other shape has no driver, and a
 * message for it is refused with a sentence instead of being guessed at. (`google:` is the Google send driver: built, but it refuses to send until the owner supplies a Google Cloud OAuth client, and no screen lists a Google account until one exists.)
 *
 * A test may hand in its own drivers by prefix; nothing else changes how a key is read.
 */
final class DriverRegistry
{
    /** @param  array<string, Driver>  $overrides  prefix (`smtp`, `platform`, `sms`, `whatsapp`) => driver */
    public function __construct(private readonly array $overrides = [])
    {
    }

    public function for(string $accountKey): ?Driver
    {
        $prefix = strstr($accountKey, ':', true);

        if ($prefix === false) {
            return null;
        }

        if (isset($this->overrides[$prefix])) {
            return $this->overrides[$prefix];
        }

        return match ($prefix) {
            'smtp', 'platform' => new SmtpDriver(),
            'sms' => new SmsDriver(),
            'whatsapp' => new WhatsappDriver(),
            'google' => new GoogleSendDriver(),
            default => null,
        };
    }
}
