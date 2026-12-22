<?php

namespace App\Domain\Communication\Resolve;

/**
 * One kind of message as the resolver needs to know it (CONTRACT.md section 2): who owns it, what a person calls it, whether it is a required notice or one the person
 * may switch off, which channels it may use, and whether it may be sent from the sender's own account.
 *
 * `category` is `mandatory` or `optional`. ONLY the exact word `mandatory` makes a type mandatory: a misspelt or empty category is read as `optional`, so a typo can cost
 * a required notice its priority but can never let an unwanted message past a person's switch.
 */
final class TypeInfo
{
    public const MANDATORY = 'mandatory';

    public const OPTIONAL = 'optional';

    /** @param  list<string>  $channels  the channels this kind of message may use: email, sms, whatsapp, push, inapp */
    public function __construct(
        public readonly string $key,
        public readonly string $module,
        public readonly string $label,
        public readonly string $category,
        public readonly array $channels,
        public readonly bool $sendAsMe,
        public readonly bool $workflowOk,
    ) {
    }

    public function isMandatory(): bool
    {
        return $this->category === self::MANDATORY;
    }

    public function allowsChannel(string $channel): bool
    {
        return in_array($channel, $this->channels, true);
    }
}
