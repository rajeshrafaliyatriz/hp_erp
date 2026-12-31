<?php

namespace App\Domain\Gtm\Booking;

use App\Domain\Gtm\GtmActivity;
use App\Domain\Gtm\GtmAudit;
use App\Domain\Gtm\GtmContact;
use App\Domain\Gtm\GtmOutreachBooking;
use App\Domain\Gtm\GtmOutreachMessage;
use App\Domain\Gtm\Outreach\Suppressions;
use App\Domain\Gtm\OutreachMailer;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Booking, cancelling and listing the 15-minute calls of the Outreach calendar (31 Dec 2026, docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md).
 *
 * `book` asks BookingSlots whether the time is one it would have offered right now (so the earliest day, the office days and hours, the holidays and the taken slots all apply here, not only on the
 * page), then writes the row; the database's two unique indexes (one call per slot, one call per person) decide a race, so two people clicking the same time give one booking and one "just taken".
 * A person booking again replaces their earlier call in the same transaction.
 *
 * Booking is also the person's answer: it is recorded in the CRM as an inbound meeting (which also stops the rest of an Outreach sequence, the gate's own "the contact has replied" rule), the messages
 * still waiting for that person are cancelled, and the confirmation e-mail goes. None of those side effects can make a booking fail or throw.
 */
final class Bookings
{
    /** The person a link is for, or null when it cannot be used (not found, deleted, bounced, unsubscribed, do not contact, or their address is on the suppression list). */
    public static function contactFor(array $link): ?GtmContact
    {
        $tenant = (int) $link['tenant'];
        $contact = GtmContact::where('sub_institute_id', $tenant)->find((int) $link['contact']);
        if (! $contact || in_array($contact->status, OutreachMailer::BLOCKED_CONTACT, true)) {
            return null;
        }
        $email = trim((string) $contact->email);
        if ($email !== '' && app(Suppressions::class)->blocking($tenant, $email)) {
            return null;
        }

        return $contact;
    }

    /** The call this person has booked that has not ended yet, or null. */
    public static function current(int $tenant, int $contactId): ?GtmOutreachBooking
    {
        return GtmOutreachBooking::where('sub_institute_id', $tenant)->where('active_contact', $contactId)->where('status', GtmOutreachBooking::BOOKED)
            ->where('ends_at', '>', now())->first();
    }

    /** @throws BookingRefused */
    public static function book(GtmContact $contact, CarbonImmutable $start, ?string $note): GtmOutreachBooking
    {
        $tenant = (int) $contact->sub_institute_id;
        $zone = OfficeHours::for($tenant)['timezone'];
        $start = $start->setTimezone($zone);
        if (! BookingSlots::isOpenTime($tenant, $start)) {
            throw new BookingRefused('slot_unavailable', 422, 'That time is not available. Please choose another.');
        }
        // A real time of the office that somebody already has: the page was showing it a moment ago.
        if (! BookingSlots::isOffered($tenant, $start)) {
            throw new BookingRefused('slot_taken', 409, 'That time was just taken. Please choose another.');
        }
        $end = $start->addMinutes(BookingSlots::MINUTES);
        $note = $note === null ? '' : mb_substr(trim((string) preg_replace('/\s+/u', ' ', $note)), 0, 500);
        $company = $contact->account_id ? DB::table('gtm_accounts')->where('sub_institute_id', $tenant)->where('id', $contact->account_id)->value('name') : null;

        try {
            $booking = DB::transaction(function () use ($contact, $tenant, $start, $end, $zone, $note, $company) {
                $earlier = GtmOutreachBooking::where('sub_institute_id', $tenant)->where('active_contact', $contact->id)->lockForUpdate()->first();
                if ($earlier) {
                    // A call still to come is replaced; one that already happened just stops being "their" call, it stays as the record it is.
                    $earlier->starts_at->isFuture() ? self::release($earlier, 'contact', 'Replaced by a new time') : $earlier->forceFill(['active_contact' => null])->save();
                }

                return GtmOutreachBooking::create([
                    'sub_institute_id' => $tenant, 'contact_id' => $contact->id, 'account_id' => $contact->account_id,
                    'starts_at' => $start->utc()->format('Y-m-d H:i:s'), 'ends_at' => $end->utc()->format('Y-m-d H:i:s'),
                    'minutes' => BookingSlots::MINUTES, 'timezone' => $zone, 'status' => GtmOutreachBooking::BOOKED,
                    'active_slot' => BookingSlots::key($start), 'active_contact' => $contact->id,
                    'contact_name' => (string) $contact->full_name, 'contact_email' => $contact->email, 'company_name' => $company,
                    'note' => $note !== '' ? $note : null,
                ]);
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23000') {
                throw new BookingRefused('slot_taken', 409, 'That time was just taken. Please choose another.');
            }
            throw $e;
        }

        self::afterBooked($booking, $contact);

        return $booking->fresh();
    }

    /** Cancels a booked call. `$by` is `contact` (the page) or `staff` (the Calls view); the person is told by e-mail only when the staff cancel. A call already cancelled is returned as it is. */
    public static function cancel(GtmOutreachBooking $booking, string $by, ?string $reason = null, ?int $actorId = null): GtmOutreachBooking
    {
        if ($booking->status !== GtmOutreachBooking::BOOKED) {
            return $booking;
        }
        self::release($booking, $by, $reason);
        $booking = $booking->fresh();
        try {
            GtmActivity::create([
                'sub_institute_id' => $booking->sub_institute_id, 'account_id' => $booking->account_id, 'contact_id' => $booking->contact_id, 'type' => 'meeting',
                'direction' => $by === 'staff' ? 'outbound' : 'inbound', 'subject' => 'Call cancelled: '.self::short($booking).($by === 'staff' ? ' (by us)' : ' (by the person)'),
                'body' => $reason ?: null, 'occurred_at' => now(), 'user_id' => $actorId,
            ]);
            GtmAudit::record('gtm.outreach.call_cancelled', (int) $booking->sub_institute_id, 'gtm_outreach_bookings', (int) $booking->id, $actorId, ['by' => $by]);
            if ($by === 'staff') {
                $sent = BookingMailer::cancellation($booking);
                GtmAudit::record('gtm.outreach.call_cancel_mail', (int) $booking->sub_institute_id, 'gtm_outreach_bookings', (int) $booking->id, $actorId, ['mail' => $sent['status'], 'note' => $sent['note']]);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $booking->fresh();
    }

    /**
     * The calls that start between two dates (inclusive, in the organisation's time zone), earliest first.
     *
     * @return Collection<int, GtmOutreachBooking>
     */
    public static function between(int $tenant, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $zone = OfficeHours::for($tenant)['timezone'];
        $a = $from->setTimezone($zone)->startOfDay()->utc()->format('Y-m-d H:i:s');
        $b = $to->setTimezone($zone)->endOfDay()->utc()->format('Y-m-d H:i:s');

        return GtmOutreachBooking::where('sub_institute_id', $tenant)->where('starts_at', '>=', $a)->where('starts_at', '<=', $b)->orderBy('starts_at')->limit(1000)->get();
    }

    /** The call in words for a person ("Tuesday 5 January 2027, 10:15 to 10:30 (IST)"). */
    public static function label(GtmOutreachBooking $b): string
    {
        $start = $b->starts_at->copy()->setTimezone($b->timezone);
        $end = $b->ends_at->copy()->setTimezone($b->timezone);

        return $start->format('l j F Y').', '.$start->format('H:i').' to '.$end->format('H:i').' ('.$start->format('T').')';
    }

    private static function short(GtmOutreachBooking $b): string
    {
        return $b->starts_at->copy()->setTimezone($b->timezone)->format('D j M, H:i');
    }

    /** Frees the slot and the person. */
    private static function release(GtmOutreachBooking $b, string $by, ?string $reason): void
    {
        $b->forceFill([
            'status' => GtmOutreachBooking::CANCELLED, 'active_slot' => null, 'active_contact' => null, 'cancelled_at' => now(),
            'cancelled_by' => $by, 'cancel_reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 200) : null,
        ])->save();
    }

    private static function afterBooked(GtmOutreachBooking $booking, GtmContact $contact): void
    {
        $tenant = (int) $booking->sub_institute_id;
        try {
            GtmActivity::create([
                'sub_institute_id' => $tenant, 'account_id' => $contact->account_id, 'contact_id' => $contact->id, 'type' => 'meeting', 'direction' => 'inbound',
                'subject' => 'Booked a call: '.self::short($booking), 'body' => $booking->note, 'occurred_at' => now(),
            ]);
            GtmOutreachMessage::where('sub_institute_id', $tenant)->where('contact_id', $contact->id)->whereIn('status', ['draft', 'pending_approval', 'approved'])
                ->update(['status' => 'cancelled', 'decision_note' => 'The person booked a call', 'updated_at' => now()]);
            GtmAudit::record('gtm.outreach.call_booked', $tenant, 'gtm_outreach_bookings', (int) $booking->id, null, ['contact_id' => $contact->id, 'starts_at' => $booking->starts_at->toIso8601String()]);
        } catch (Throwable $e) {
            report($e);
        }
        $sent = ['status' => 'failed', 'note' => 'The confirmation e-mail could not be built.'];
        try {
            $sent = BookingMailer::confirmation($booking);
        } catch (Throwable $e) {
            report($e);
        }
        $booking->forceFill([
            'confirmation_status' => $sent['status'], 'confirmation_note' => $sent['note'], 'confirmation_sent_at' => $sent['status'] === 'sent' ? now() : null,
        ])->save();
    }
}
