<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Gtm\Booking\BookingSlots;
use App\Domain\Gtm\Booking\Bookings;
use App\Domain\Gtm\Booking\OfficeHours;
use App\Domain\Gtm\GtmContact;
use App\Domain\Gtm\GtmOutreachBooking;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * The Calls view of the Outreach tab (31 Dec 2026, docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md, section 4): the calls people booked from the e-mail button, on the organisation's common calendar,
 * and cancelling one. Envelope as the other Outreach calls: `{ status: 1, data }` or `{ status: 0, message, code? }`. Tenant and user come from the token only.
 */
class SignalOutreachCallsController extends Controller
{
    use ResolvesApiIdentity;

    /** The longest range one call returns (a month view plus the days around it). */
    private const MAX_DAYS = 70;

    public function index(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (! Schema::hasTable('gtm_outreach_bookings')) {
            return $this->notSetUp();
        }
        $tenant = (int) $identity['sub_institute_id'];
        $office = OfficeHours::for($tenant);
        $v = Validator::make($request->all(), ['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => $v->errors()->first()], 422);
        }
        $today = CarbonImmutable::now($office['timezone']);
        $from = $request->filled('from') ? CarbonImmutable::createFromFormat('Y-m-d', (string) $request->input('from'), $office['timezone']) : $today->startOfMonth();
        $to = $request->filled('to') ? CarbonImmutable::createFromFormat('Y-m-d', (string) $request->input('to'), $office['timezone']) : $today->endOfMonth();
        if ($to < $from || $from->diffInDays($to) > self::MAX_DAYS) {
            return response()->json(['status' => 0, 'code' => 'bad_range', 'message' => 'Ask for at most '.self::MAX_DAYS.' days at a time.'], 422);
        }

        $rows = Bookings::between($tenant, $from, $to);
        $phones = $rows->isEmpty() ? collect() : GtmContact::withTrashed()->where('sub_institute_id', $tenant)->whereIn('id', $rows->pluck('contact_id')->unique())->pluck('phone', 'id');

        return response()->json(['status' => 1, 'data' => [
            'calls' => $rows->map(fn (GtmOutreachBooking $b): array => $this->present($b, (string) ($phones[$b->contact_id] ?? '')))->values()->all(),
            'office' => ['summary' => $office['summary'], 'source' => $office['source'], 'timezone' => $office['timezone'], 'business_hours' => $office['business_hours']],
            'minutes' => BookingSlots::MINUTES,
            'earliest_date' => $today->startOfDay()->addDay()->toDateString(),
        ]]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (! Schema::hasTable('gtm_outreach_bookings')) {
            return $this->notSetUp();
        }
        $tenant = (int) $identity['sub_institute_id'];
        $v = Validator::make($request->all(), ['reason' => 'nullable|string|max:200']);
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => $v->errors()->first()], 422);
        }
        $call = GtmOutreachBooking::where('sub_institute_id', $tenant)->find($id);
        if (! $call) {
            return response()->json(['status' => 0, 'code' => 'not_found', 'message' => 'Call not found.'], 404);
        }
        try {
            $call = Bookings::cancel($call, 'staff', $request->input('reason'), (int) $identity['user_id']);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['status' => 0, 'code' => 'failed', 'message' => 'The call could not be cancelled. Try again.'], 500);
        }
        $phone = (string) (GtmContact::withTrashed()->where('sub_institute_id', $tenant)->where('id', $call->contact_id)->value('phone') ?? '');

        return response()->json(['status' => 1, 'data' => ['call' => $this->present($call, $phone)]]);
    }

    /** @return array<string, mixed> */
    private function present(GtmOutreachBooking $b, string $phone): array
    {
        $at = fn ($t) => $t?->copy()->setTimezone($b->timezone)->toIso8601String();

        return [
            'id' => (int) $b->id, 'status' => $b->status,
            'starts_at' => $at($b->starts_at), 'ends_at' => $at($b->ends_at), 'minutes' => (int) $b->minutes,
            'note' => $b->note,
            'contact' => ['id' => (int) $b->contact_id, 'name' => $b->contact_name, 'email' => $b->contact_email, 'phone' => $phone !== '' ? $phone : null, 'company' => $b->company_name],
            'confirmation' => $b->confirmation_status, 'confirmation_note' => $b->confirmation_note,
            'created_at' => $at($b->created_at), 'cancelled_at' => $at($b->cancelled_at), 'cancelled_by' => $b->cancelled_by,
        ];
    }

    private function notSetUp(): JsonResponse
    {
        return response()->json(['status' => 0, 'code' => 'not_set_up', 'message' => 'Calls are not set up on this server yet (its database change has not been applied).'], 503);
    }
}
