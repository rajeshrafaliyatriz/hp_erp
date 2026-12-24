<?php

namespace App\Domain\Crm\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales & Marketing gap-closure, Wave 4: computes a ticket's SLA due-by time
 * and status on every read - never stored, see the migration's own docblock
 * for why. `policiesFor()` fetches every configured policy for a tenant
 * ONCE per request (a plain `keyBy('priority')` map) so `index()` listing 50
 * tickets does one query, not fifty.
 *
 * Master Setup, owner's answer D17 (22 Dec 2026): an organisation can ask for the response time to
 * be counted in WORKING hours only (Task priorities and deadlines > `tickets_working_hours`, off
 * until it is turned on). `policiesFor()` hands every row it returns the organisation's
 * `TicketSlaClock`, which says so and counts, and `dueAtFor()` is the one place the due moment is
 * worked out; the status, the breach badge and the escalation sweep all follow because they read
 * `dueAt`. With the switch off nothing here changes: the due moment is `created_at` plus the
 * response hours on the plain clock, exactly as before.
 */
final class TicketSlaCalculator
{
    /**
     * @return array<string, object> priority => policy row. Each row also carries `ticket_clock`, the organisation's `TicketSlaClock` (the same one for every row; it reads Master Setup
     *                               only when the first ticket asks).
     */
    public static function policiesFor(int $tenantId): array
    {
        $policies = DB::table('crm_sla_policies')->where('sub_institute_id', $tenantId)->get()->keyBy('priority')->all();

        $clock = TicketSlaClock::forOrganisation($tenantId);
        foreach ($policies as $policy) {
            $policy->ticket_clock = $clock;
        }

        return $policies;
    }

    /**
     * The moment a ticket made at `$created` is due, `$hours` of response time later: on the plain clock (what it always was) unless the organisation's `$clock` counts working hours, and
     * then in working hours. The ONE place this is worked out: the Tickets list and detail, the escalation sweep and the preview of Master Setup all come here, so none can disagree.
     * `$created` is not changed, and the answer is in the same clock as `$created`.
     */
    public static function dueAtFor(Carbon $created, float $hours, ?TicketSlaClock $clock): Carbon
    {
        return $clock?->dueAt($created, $hours) ?? $created->copy()->addHours($hours);
    }

    /**
     * @param  array<string, object>  $policies  From policiesFor() - passed in, not refetched per ticket.
     * @return array{dueAt: ?string, status: 'no_policy'|'within_sla'|'breached'|'met', responseHours: ?float}
     */
    public static function forTicket(object $ticket, array $policies): array
    {
        $policy = $ticket->priority !== null ? ($policies[$ticket->priority] ?? null) : null;

        if (! $policy) {
            return ['dueAt' => null, 'status' => 'no_policy', 'responseHours' => null];
        }

        $dueAt = self::dueAtFor(Carbon::parse($ticket->created_at), (float) $policy->response_hours, $policy->ticket_clock ?? null);

        if ($ticket->first_response_at !== null) {
            $status = Carbon::parse($ticket->first_response_at)->lte($dueAt) ? 'met' : 'breached';
        } else {
            $status = now()->gt($dueAt) ? 'breached' : 'within_sla';
        }

        return ['dueAt' => $dueAt->toDateTimeString(), 'status' => $status, 'responseHours' => (float) $policy->response_hours];
    }
}
