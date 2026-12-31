<?php

namespace App\Domain\Gtm\Booking;

use App\Domain\Gtm\GtmOutreachBooking;

/**
 * The calendar file (.ics) of a booked call: attached to the confirmation e-mail and downloadable from the booking page ("Add to calendar"). A plain VEVENT in UTC, the way every mail program and
 * phone reads it; lines are folded at 75 bytes and the text is escaped as RFC 5545 asks.
 */
final class BookingCalendarFile
{
    public static function make(GtmOutreachBooking $b, string $organisation, string $manageUrl): string
    {
        $uid = 'gtm-booking-'.$b->id.'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'g2g');
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//G2G//Outreach calls//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:'.$uid,
            'DTSTAMP:'.gmdate('Ymd\THis\Z'),
            'DTSTART:'.$b->starts_at->copy()->utc()->format('Ymd\THis\Z'),
            'DTEND:'.$b->ends_at->copy()->utc()->format('Ymd\THis\Z'),
            'SUMMARY:'.self::escape($b->minutes.'-minute call with '.($organisation !== '' ? $organisation : 'us')),
            'DESCRIPTION:'.self::escape("To change or cancel this call, open:\n".$manageUrl),
            'STATUS:CONFIRMED',
            'TRANSP:OPAQUE',
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", array_map([self::class, 'fold'], $lines))."\r\n";
    }

    private static function escape(string $text): string
    {
        return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ['\\', '\;', '\,', '\n', '\n', '\n'], $text);
    }

    /** A content line is at most 75 bytes; the rest continues on the next line after one space (never splitting a UTF-8 character). */
    private static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $current = '';
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > ($out === '' ? 75 : 74)) {
                $out .= ($out === '' ? '' : "\r\n ").$current;
                $current = '';
            }
            $current .= $char;
        }

        return $out."\r\n ".$current;
    }
}
