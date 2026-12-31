<?php

namespace App\Domain\Gtm\Booking;

use App\Support\CandidateLink;
use Carbon\CarbonImmutable;

/**
 * The link of the "Book a call" button, one per person (31 Dec 2026, docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md, section 5).
 *
 * `{{booking_link}}` in the text of an Outreach message becomes `<front end>/book/<token>` at SEND time, for that one person. The token is `tenant.contact.expiry.signature`: the signature is an
 * HMAC of the other three with the application key, so a link only works for the person it was made for, nobody can guess another, and it stops working after 45 days. The ids in it are not secret
 * (the signature is); every wrong, changed or expired token is the same "link did not work" to the page.
 */
final class BookingLinks
{
    /** The text the writer puts in a message; filled in per person when the message is sent. */
    public const TOKEN = '{{booking_link}}';

    public const DAYS_VALID = 45;

    public static function token(int $tenant, int $contact, ?CarbonImmutable $expires = null): string
    {
        $exp = ($expires ?? CarbonImmutable::now()->addDays(self::DAYS_VALID))->getTimestamp();

        return $tenant.'.'.$contact.'.'.$exp.'.'.self::sign($tenant, $contact, $exp);
    }

    /** @return array{tenant: int, contact: int}|null null for anything that is not a live token we made */
    public static function parse(string $token, ?CarbonImmutable $now = null): ?array
    {
        if (preg_match('/^(\d{1,12})\.(\d{1,12})\.(\d{9,11})\.([a-f0-9]{32})$/', $token, $m) !== 1) {
            return null;
        }
        [, $tenant, $contact, $exp, $sig] = $m;
        if (! hash_equals(self::sign((int) $tenant, (int) $contact, (int) $exp), $sig)) {
            return null;
        }
        if ((int) $exp < ($now ?? CarbonImmutable::now())->getTimestamp()) {
            return null;
        }

        return ['tenant' => (int) $tenant, 'contact' => (int) $contact];
    }

    /** The page the person opens: the front end's `/book/<token>`. */
    public static function url(int $tenant, int $contact): string
    {
        return self::pageUrl(self::token($tenant, $contact));
    }

    public static function pageUrl(string $token): string
    {
        return CandidateLink::base().'/book/'.$token;
    }

    /** The calendar file of a person's call (an address of the API, public, the token is the key). */
    public static function icsUrl(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/api/gtm/booking/'.$token.'/calendar.ics';
    }

    /** Every `{{booking_link}}` in a text becomes this person's own link. A text without it is returned as it is. */
    public static function expand(string $text, int $tenant, int $contact): string
    {
        return str_contains($text, self::TOKEN) ? str_replace(self::TOKEN, self::url($tenant, $contact), $text) : $text;
    }

    private static function sign(int $tenant, int $contact, int $exp): string
    {
        return substr(hash_hmac('sha256', 'gtm-book|'.$tenant.'|'.$contact.'|'.$exp, (string) config('app.key')), 0, 32);
    }
}
