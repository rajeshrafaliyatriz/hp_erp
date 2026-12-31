<?php

namespace App\Http\Controllers\Api\Gtm;

use App\Domain\AI\Templates\OrganisationBranding;
use App\Domain\Gtm\Booking\BookingCalendarFile;
use App\Domain\Gtm\Booking\BookingLinks;
use App\Domain\Gtm\Booking\BookingRefused;
use App\Domain\Gtm\Booking\Bookings;
use App\Domain\Gtm\Booking\BookingSlots;
use App\Domain\Gtm\GtmContact;
use App\Domain\Gtm\GtmOutreachBooking;
use App\Domain\Gtm\Outreach\EmailLogo;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * The public side of "Book a call" (31 Dec 2026, docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md, section 3): what the page behind the e-mail button asks. No sign-in: the token in the address is the
 * only key (BookingLinks), it names one person of one organisation, and every problem with it is the SAME answer, so nobody can learn from the answer whether a person exists.
 *
 * Envelope: `{ success, message, code, data }`. The organisation is never read from the request.
 */
class BookingPublicController extends Controller
{
    private const INVALID = 'This link did not work, or it has ended. Please ask us for a new one.';

    public function show(string $token): JsonResponse
    {
        $contact = $this->contact($token);
        if ($contact === null) {
            return $this->invalid();
        }
        $tenant = (int) $contact->sub_institute_id;
        $offer = BookingSlots::days($tenant);
        $brand = app(OrganisationBranding::class)->for($tenant);
        $now = CarbonImmutable::now($offer['timezone']);

        return $this->ok('Times resolved.', [
            // The name and the logo of the Organisation Profile (OrganisationBranding). The logo travels inside the answer when its file can be read, else it is the web address.
            'organisation' => ['name' => $brand['institute_name'], 'logo_url' => EmailLogo::dataUri($brand) ?? $brand['logo_url']],
            'contact' => ['first_name' => $this->firstName((string) $contact->full_name)],
            'minutes' => BookingSlots::MINUTES,
            'timezone' => $offer['timezone'],
            'timezone_label' => $now->format('T').' (UTC'.$now->format('P').')',
            'office' => ['summary' => $offer['office']['summary'], 'source' => $offer['office']['source']],
            'earliest_date' => $offer['earliest_date'],
            'days' => $offer['days'],
            'booking' => $this->present(Bookings::current($tenant, (int) $contact->id)),
        ]);
    }

    public function book(Request $request, string $token): JsonResponse
    {
        $contact = $this->contact($token);
        if ($contact === null) {
            return $this->invalid();
        }
        $v = Validator::make($request->all(), ['start' => 'required|string|max:40', 'note' => 'nullable|string|max:500']);
        if ($v->fails()) {
            return $this->fail(422, 'slot_unavailable', 'Please choose one of the times shown.');
        }
        try {
            $start = CarbonImmutable::parse((string) $request->input('start'));
        } catch (Throwable) {
            return $this->fail(422, 'slot_unavailable', 'Please choose one of the times shown.');
        }
        try {
            $booking = Bookings::book($contact, $start, $request->input('note'));
        } catch (BookingRefused $e) {
            return $this->fail($e->http, $e->reason, $e->getMessage());
        }

        return $this->ok('Your call is booked.', ['booking' => $this->present($booking), 'confirmation' => $booking->confirmation_status === 'sent' ? 'sent' : 'skipped'], 201);
    }

    public function cancel(string $token): JsonResponse
    {
        $contact = $this->contact($token);
        $booking = $contact ? Bookings::current((int) $contact->sub_institute_id, (int) $contact->id) : null;
        if ($booking === null) {
            return $this->invalid();
        }
        Bookings::cancel($booking, 'contact');

        return $this->ok('Your call was cancelled.', ['booking' => null]);
    }

    public function calendar(string $token): Response|JsonResponse
    {
        $contact = $this->contact($token);
        $booking = $contact ? Bookings::current((int) $contact->sub_institute_id, (int) $contact->id) : null;
        if ($booking === null) {
            return $this->invalid();
        }
        $org = (string) (app(OrganisationBranding::class)->for((int) $booking->sub_institute_id)['institute_name'] ?? '');

        return response(BookingCalendarFile::make($booking, $org, BookingLinks::pageUrl($token)), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="call.ics"', 'Cache-Control' => 'no-store',
        ]);
    }

    private function contact(string $token): ?GtmContact
    {
        $link = BookingLinks::parse($token);

        return $link === null ? null : Bookings::contactFor($link);
    }

    /** @return array{id: int, status: string, starts_at: string, ends_at: string, label: string}|null */
    private function present(?GtmOutreachBooking $b): ?array
    {
        if ($b === null) {
            return null;
        }

        return [
            'id' => (int) $b->id, 'status' => $b->status,
            'starts_at' => $b->starts_at->copy()->setTimezone($b->timezone)->toIso8601String(), 'ends_at' => $b->ends_at->copy()->setTimezone($b->timezone)->toIso8601String(),
            'label' => Bookings::label($b),
        ];
    }

    private function firstName(string $name): string
    {
        $first = trim(explode(' ', trim($name))[0] ?? '');

        return $first !== '' ? $first : 'there';
    }

    private function ok(string $message, array $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'code' => null, 'data' => $data], $status);
    }

    private function fail(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'code' => $code, 'data' => null], $status);
    }

    private function invalid(): JsonResponse
    {
        return $this->fail(404, 'link_invalid', self::INVALID);
    }
}
