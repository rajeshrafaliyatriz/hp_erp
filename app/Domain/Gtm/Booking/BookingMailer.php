<?php

namespace App\Domain\Gtm\Booking;

use App\Domain\AI\Templates\OrganisationBranding;
use App\Domain\Gtm\GtmContact;
use App\Domain\Gtm\GtmOutreachBooking;
use App\Domain\Gtm\Outreach\EmailLayout;
use App\Domain\Gtm\Outreach\EmailLayoutSettings;
use App\Domain\Gtm\Outreach\EmailLogo;
use App\Domain\Gtm\Outreach\Suppressions;
use App\Domain\Gtm\OutreachMailer;
use App\Support\MailGate;
use App\Support\MailSender;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * The e-mails of a booked call (31 Dec 2026): the CONFIRMATION that goes by itself when a person books (the owner: "the confirmation mail should go automatically") and the CANCELLATION notice
 * when the staff cancel a call. They are the answer to something the person just did or that was done to their call, not marketing, but they keep the same doors as every Outreach mail:
 * the organisation's e-mail switch, a working mailbox, a reachable unsubscribe address, and the suppression list (an address that asked not to be written to is not written to). When a door is shut the call
 * is still booked and the screen says so; nothing throws.
 *
 * Dressed like the organisation's Outreach mail: the template it chose, its own logo (attached to the mail) and name, and an Unsubscribe button. The confirmation carries a calendar file
 * (.ics) and two buttons: "Add to calendar" and "Change or cancel this call".
 */
final class BookingMailer
{
    /** @return array{status: 'sent'|'skipped'|'failed', note: ?string} */
    public static function confirmation(GtmOutreachBooking $b): array
    {
        $tenant = (int) $b->sub_institute_id;
        $token = BookingLinks::token($tenant, (int) $b->contact_id);
        $when = self::when($b);
        $org = self::organisation($tenant);
        $first = self::firstName((string) $b->contact_name);
        $phone = trim((string) GtmContact::where('sub_institute_id', $tenant)->where('id', $b->contact_id)->value('phone'));

        $body = "Hello {$first},\n\n"
            ."Your {$b->minutes}-minute call".($org['name'] !== '' ? " with {$org['name']}" : '')." is booked.\n\n"
            ."**{$when['date']}**\n==".$when['time']."==\n\n"
            .($phone !== '' ? "We will call you on {$phone} at that time.\n\n" : "We will be in touch at that time.\n\n")
            .($b->note ? "Your note: ".$b->note."\n\n" : '')
            ."Add to calendar | ".BookingLinks::icsUrl($token)."\n\n"
            ."Change or cancel this call | ".BookingLinks::pageUrl($token)."\n\n"
            .'See you then.';

        return self::deliver($b, 'Your call is booked: '.$when['short'], $body, withCalendar: true, token: $token);
    }

    /** @return array{status: 'sent'|'skipped'|'failed', note: ?string} */
    public static function cancellation(GtmOutreachBooking $b): array
    {
        $tenant = (int) $b->sub_institute_id;
        $token = BookingLinks::token($tenant, (int) $b->contact_id);
        $when = self::when($b);
        $org = self::organisation($tenant);
        $first = self::firstName((string) $b->contact_name);

        $body = "Hello {$first},\n\n"
            ."We had to cancel your call".($org['name'] !== '' ? " with {$org['name']}" : '')." on {$when['date']} at {$when['time']}. We are sorry for the trouble.\n\n"
            .($b->cancel_reason ? "Reason: ".$b->cancel_reason."\n\n" : '')
            ."You can choose another time that suits you.\n\n"
            ."Choose another time | ".BookingLinks::pageUrl($token);

        return self::deliver($b, 'Your call on '.$when['short'].' was cancelled', $body, withCalendar: false, token: $token);
    }

    /** @return array{status: 'sent'|'skipped'|'failed', note: ?string} */
    private static function deliver(GtmOutreachBooking $b, string $subject, string $body, bool $withCalendar, string $token): array
    {
        $tenant = (int) $b->sub_institute_id;
        $email = trim((string) $b->contact_email);
        try {
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return self::skipped('The person has no valid e-mail address.');
            }
            if (! MailGate::allowedForTenant($tenant)) {
                return self::skipped((string) (MailGate::reasonForTenant($tenant) ?: 'Sending e-mail is switched off for this organisation.'));
            }
            if ($block = app(Suppressions::class)->blocking($tenant, $email)) {
                return self::skipped("This address is on the suppression list ({$block['kind']}, {$block['reason']}).");
            }
            $row = Schema::hasTable('smtp_details') ? MailSender::resolveRow($tenant, 'gtm_outreach') : null;
            if ($row === null && ! config('gtm.outreach.sending_enabled')) {
                return self::skipped('No mailbox is set up for Outreach.');
            }
            if (in_array($row !== null ? 'smtp' : (string) config('mail.default'), ['log', 'array'], true)) {
                return self::skipped('The mail driver does not deliver real email.');
            }
            if ($problem = app(OutreachMailer::class)->unsubscribeProblem()) {
                return self::skipped($problem);
            }

            $brand = app(OrganisationBranding::class)->for($tenant);
            $logo = EmailLogo::load($brand);
            if ($logo !== null) {
                $brand['logo_url'] = 'cid:'.EmailLogo::CID;
            }
            $look = EmailLayoutSettings::for($tenant);
            $unsubscribe = URL::temporarySignedRoute('gtm.unsubscribe', now()->addDays(365), ['contact' => $b->contact_id]);
            $html = EmailLayout::render($brand, $look['design'], $look['accent'], $subject, $body, $unsubscribe, $look['footer_note']);
            $text = preg_replace('/^(.+?)\s*\|\s*(https?:\/\/\S+)$/m', '$1: $2', str_replace(['**', '=='], '', $body))."\n\n--\nIf you would rather not receive emails from us, unsubscribe here: {$unsubscribe}\n";
            $ics = $withCalendar ? BookingCalendarFile::make($b, (string) ($brand['institute_name'] ?? ''), BookingLinks::pageUrl($token)) : null;

            MailSender::mailer($tenant, 'gtm_outreach')->raw($text, function ($message) use ($b, $email, $subject, $html, $logo, $ics) {
                $message->to($email, (string) $b->contact_name)->subject($subject);
                $mail = $message->getSymfonyMessage();
                $mail->html($html);
                if ($logo !== null) {
                    $mail->embed($logo['bytes'], EmailLogo::CID, $logo['mime']);
                }
                if ($ics !== null) {
                    $mail->attach($ics, 'call.ics', 'text/calendar; charset=UTF-8; method=PUBLISH');
                }
            });

            return ['status' => 'sent', 'note' => null];
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'failed', 'note' => mb_substr('The mail server did not accept it: '.trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 280)];
        }
    }

    /** @return array{status: 'skipped', note: string} */
    private static function skipped(string $note): array
    {
        return ['status' => 'skipped', 'note' => mb_substr($note, 0, 290)];
    }

    /** @return array{date: string, time: string, short: string} the call in the organisation's own time zone, in words */
    private static function when(GtmOutreachBooking $b): array
    {
        $start = $b->starts_at->copy()->setTimezone($b->timezone);
        $end = $b->ends_at->copy()->setTimezone($b->timezone);

        return [
            'date' => $start->format('l, j F Y'),
            'time' => $start->format('H:i').' to '.$end->format('H:i').' ('.$start->format('T').')',
            'short' => $start->format('D j M, H:i'),
        ];
    }

    /** @return array{name: string} */
    private static function organisation(int $tenant): array
    {
        return ['name' => trim((string) (app(OrganisationBranding::class)->for($tenant)['institute_name'] ?? ''))];
    }

    private static function firstName(string $name): string
    {
        $first = trim(explode(' ', trim($name))[0] ?? '');

        return $first !== '' ? $first : 'there';
    }
}
