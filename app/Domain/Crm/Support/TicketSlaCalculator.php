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
 *
 * Master Setup B9 (owner's answer of 24 Dec 2026): a priority can also have a time to FINISH a ticket, `crm_sla_policies.resolution_hours`, counted on the SAME clock as the response time
 * (`dueAtFor`, so the working-hours switch covers it too). `forTicket()` adds it to its answer (`resolutionDueAt`, `resolutionStatus`, `resolutionHours`) and it is VISIBLE ONLY: a badge and a
 * "finish by" line on the Tickets screens. Nothing here tells anybody, escalates or reassigns: the escalation sweep reads `status` and `dueAt` of the response time and nothing of the finish
 * time, and `status`, `dueAt` and `responseHours` are exactly what they were. A priority with no finish hours (the column empty, or missing on a host the migration has not reached) answers
 * `no_target` and nothing else about the ticket changes.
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
     * The moments the CLOSED tickets of one page were last closed, for `forTicket()`'s `$closedAt`: ONE batched read of the status history for the whole list (or one ticket's detail), and no
     * read at all when nothing on the page needs it. A ticket is asked about only when it is Closed AND its priority has finish hours, so an organisation that saves none, or a page of open tickets,
     * costs not one query. `TicketSlaEscalator` never asks: its candidates are open tickets.
     *
     * @param  iterable<object>  $tickets  rows of `crm_tickets` (id, priority and status are read)
     * @param  array<string, object>  $policies  From policiesFor().
     * @return array<int, string> ticket id => the moment it was last closed; a Closed ticket the history holds no closing row for is not in it
     */
    public static function finishMomentsFor(iterable $tickets, array $policies): array
    {
        $ids = [];

        foreach ($tickets as $ticket) {
            $policy = self::policyOf($ticket, $policies);

            if ($policy !== null && self::finishHoursOf($policy) > 0 && self::isClosed($ticket)) {
                $ids[] = (int) $ticket->id;
            }
        }

        return $ids === [] ? [] : TicketStatusLedger::closedAtFor($ids);
    }

    /**
     * @param  array<string, object>  $policies  From policiesFor() - passed in, not refetched per ticket.
     * @param  array<int|string, string>  $closedAt  From finishMomentsFor() - ticket id => the moment it was last closed. Optional: without it a Closed ticket has no close moment to
     *                                               read and counts as finished when it was made (see finishFor()). Only the FINISH answer reads it; the response answer never does.
     * @return array{dueAt: ?string, status: 'no_policy'|'within_sla'|'breached'|'met', responseHours: ?float, resolutionDueAt: ?string, resolutionStatus: 'no_target'|'within'|'met'|'breached', resolutionHours: ?float}
     */
    public static function forTicket(object $ticket, array $policies, array $closedAt = []): array
    {
        $policy = self::policyOf($ticket, $policies);

        if (! $policy) {
            return ['dueAt' => null, 'status' => 'no_policy', 'responseHours' => null] + self::noFinishTarget();
        }

        $created = Carbon::parse($ticket->created_at);
        $dueAt = self::dueAtFor($created, (float) $policy->response_hours, $policy->ticket_clock ?? null);

        if ($ticket->first_response_at !== null) {
            $status = Carbon::parse($ticket->first_response_at)->lte($dueAt) ? 'met' : 'breached';
        } else {
            $status = now()->gt($dueAt) ? 'breached' : 'within_sla';
        }

        return ['dueAt' => $dueAt->toDateTimeString(), 'status' => $status, 'responseHours' => (float) $policy->response_hours] + self::finishFor($ticket, $policy, $created, $closedAt);
    }

    /**
     * THE FINISH TIME of one ticket, counted from the moment it was made on the same clock as its response time (`dueAtFor`: working hours when the organisation says so):
     *   - the priority has no finish hours (empty, zero, or no such column on this host) -> `no_target`, no due moment;
     *   - the ticket is Closed -> `met` when it was last closed at or before the due moment, else `breached` (a ticket closed, reopened and closed again counts from its LATEST close);
     *   - the ticket is not Closed (open, waiting, reopened) -> it has no finish moment yet: `breached` once now is past the due moment, else `within`.
     * A Closed ticket with no close moment on record (it was entered already Closed, or before the history existed) counts as finished when it was made, so `met`: nobody can be shown "late" for a close
     * nobody can date, and its `updated_at` is never used (every later edit moves it).
     *
     * @param  array<int|string, string>  $closedAt
     * @return array{resolutionDueAt: ?string, resolutionStatus: 'no_target'|'within'|'met'|'breached', resolutionHours: ?float}
     */
    private static function finishFor(object $ticket, object $policy, Carbon $created, array $closedAt): array
    {
        $hours = self::finishHoursOf($policy);

        if ($hours <= 0) {
            return self::noFinishTarget();
        }

        $due = self::dueAtFor($created, $hours, $policy->ticket_clock ?? null);

        if (self::isClosed($ticket)) {
            $closed = $closedAt[(int) ($ticket->id ?? 0)] ?? null;
            $status = $closed === null || Carbon::parse($closed)->lte($due) ? 'met' : 'breached';
        } else {
            $status = now()->gt($due) ? 'breached' : 'within';
        }

        return ['resolutionDueAt' => $due->toDateTimeString(), 'resolutionStatus' => $status, 'resolutionHours' => $hours];
    }

    /** @return array{resolutionDueAt: null, resolutionStatus: 'no_target', resolutionHours: null} */
    private static function noFinishTarget(): array
    {
        return ['resolutionDueAt' => null, 'resolutionStatus' => 'no_target', 'resolutionHours' => null];
    }

    /** The policy row of the ticket's priority, or null when the ticket has no priority or its priority has no policy. */
    private static function policyOf(object $ticket, array $policies): ?object
    {
        return $ticket->priority !== null ? ($policies[$ticket->priority] ?? null) : null;
    }

    /** The finish hours of a policy row: 0 when the column is empty or missing (a host the migration has not reached: the row simply has no such property). */
    private static function finishHoursOf(object $policy): float
    {
        return isset($policy->resolution_hours) ? (float) $policy->resolution_hours : 0.0;
    }

    private static function isClosed(object $ticket): bool
    {
        return ($ticket->status ?? null) === TicketStatusLedger::CLOSED;
    }
}
