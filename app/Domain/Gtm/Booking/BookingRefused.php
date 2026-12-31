<?php

namespace App\Domain\Gtm\Booking;

/** A booking that cannot be made, in words for the person and with the code the page reads (`slot_taken` 409, `slot_unavailable` 422, `link_invalid` 404). */
final class BookingRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $http, string $message)
    {
        parent::__construct($message);
    }
}
