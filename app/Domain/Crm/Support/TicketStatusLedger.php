<?php

namespace App\Domain\Crm\Support;

use Illuminate\Support\Facades\DB;

/**
 * The one place a ticket's status change is written: the status-history row,
 * the status itself and the service-contract hours it settles.
 *
 * Moved out of CrmTicketController (same code, same behaviour) so that a task
 * that is linked to a ticket can close the ticket THROUGH THE SAME RULES. Writing
 * `status = 'Closed'` directly would skip the history row and leave the service
 * contract's used units unchanged - a ticket closed from Task Management would
 * quietly stop consuming the customer's contract.
 */
final class TicketStatusLedger
{
    /** The word of the closed status, as the status list, the contract rule below and the escalation sweep all spell it. */
    public const CLOSED = 'Closed';

    /**
     * When each of these tickets was LAST closed (Master Setup B9, the finish time of a ticket): the latest row of `crm_ticket_status_history` whose new status is Closed. ONE query for any number
     * of tickets, so a page of the Tickets list is one read and never one per ticket. A ticket closed, reopened and closed again answers with its latest close. Only a ticket that is Closed NOW
     * has a finish moment, so the caller asks about those alone (`TicketSlaCalculator::finishMomentsFor`); a ticket the history holds no closing row for (it was entered already Closed, or
     * before the history existed) is simply not in the answer. The ids are tickets the caller has already read inside its own organisation (they are unique across organisations). This only reads:
     * nothing here writes a row.
     *
     * @param  array<int, int|string>  $ticketIds
     * @return array<int, string> ticket id => 'Y-m-d H:i:s' as the history holds it (the application's clock, the same as `crm_tickets.created_at`)
     */
    public static function closedAtFor(array $ticketIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ticketIds), static fn (int $id): bool => $id > 0)));
        $moments = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = DB::table('crm_ticket_status_history')
                ->whereIn('ticket_id', $chunk)
                ->where('to_status', self::CLOSED)
                ->whereNotNull('created_at')
                ->groupBy('ticket_id')
                ->selectRaw('ticket_id, MAX(created_at) as closed_at')
                ->get();

            foreach ($rows as $row) {
                $moments[(int) $row->ticket_id] = (string) $row->closed_at;
            }
        }

        return $moments;
    }

    /**
     * Change one ticket's status the way the status dropdown does.
     *
     * @return array{ok: bool, from: ?string, to: ?string}
     */
    public static function change(int $tenantId, int $ticketId, string $newStatus, int $actorId): array
    {
        $old = DB::table('crm_tickets')
            ->where('id', $ticketId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first();

        if (! $old) {
            return ['ok' => false, 'from' => null, 'to' => null];
        }

        if ((string) $old->status === $newStatus) {
            return ['ok' => true, 'from' => (string) $old->status, 'to' => $newStatus];
        }

        // service_contract_id/hours/days are untouched by a status change, so
        // the merged "new state" reuses the ticket's own current values.
        $merged = [
            'service_contract_id' => $old->service_contract_id,
            'status' => $newStatus,
            'hours' => $old->hours,
            'days' => $old->days,
        ];

        DB::transaction(function () use ($ticketId, $old, $newStatus, $merged, $actorId) {
            self::writeHistory($ticketId, $old->status, $newStatus, $actorId);

            DB::table('crm_tickets')->where('id', $ticketId)->update([
                'status' => $newStatus,
                'updated_by' => $actorId,
                'updated_at' => now(),
            ]);

            self::applyContractConsumption($old, $merged);
        });

        return ['ok' => true, 'from' => (string) $old->status, 'to' => $newStatus];
    }

    /**
     * Writes a crm_ticket_status_history row only when the status genuinely
     * changed - shared by update() and changeStatus() so the two can never
     * drift apart on when a history row is (or isn't) written.
     */
    public static function writeHistory(int $ticketId, ?string $fromStatus, ?string $toStatus, int $userId): void
    {
        if ((string) ($fromStatus ?? '') === (string) ($toStatus ?? '')) {
            return;
        }

        DB::table('crm_ticket_status_history')->insert([
            'ticket_id' => $ticketId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $userId,
            'created_at' => now(),
        ]);
    }

    /**
     * The one place a ticket's Closed/contract/hours/days state is translated
     * into a change to its service contract's used_units bucket - symmetric
     * and diff-based (not transition-triggered), so the exact same call
     * correctly handles a ticket created already Closed ($oldTicket === null,
     * treated as status=null/contract=null/hours=null/days=null), a plain
     * close, a reopen, editing hours/days while staying Closed, and
     * reassigning service_contract_id while staying Closed. Always called
     * from inside a DB::transaction() that also contains the ticket row
     * write itself, so a crash mid-operation can never leave a ticket Closed
     * with its contract never adjusted.
     *
     * @param  array<string,mixed>  $newData
     */
    public static function applyContractConsumption(?object $oldTicket, array $newData): void
    {
        $oldContractId = $oldTicket->service_contract_id ?? null;
        $oldStatus = $oldTicket->status ?? null;
        $oldHours = $oldTicket->hours ?? null;
        $oldDays = $oldTicket->days ?? null;

        $newContractId = $newData['service_contract_id'] ?? null;
        $newStatus = $newData['status'] ?? null;
        $newHours = $newData['hours'] ?? null;
        $newDays = $newData['days'] ?? null;

        if ($oldStatus === 'Closed' && $oldContractId) {
            self::adjustContractUsedUnits((int) $oldContractId, -1, $oldHours, $oldDays);
        }
        if ($newStatus === 'Closed' && $newContractId) {
            self::adjustContractUsedUnits((int) $newContractId, 1, $newHours, $newDays);
        }
    }

    /**
     * $sign is +1 (consuming - a ticket just became/stayed Closed against
     * this contract) or -1 (releasing - a ticket that used to count against
     * this contract no longer does). Unit interpretation depends on the
     * CONTRACT's own tracking_unit, never the ticket's: Incidents is a flat 1
     * per closed ticket regardless of hours/days; Hours uses the ticket's own
     * `hours`, falling back to `days*24` when hours is null; Days uses the
     * ticket's own `days`, falling back to `hours/24` when days is null.
     */
    private static function adjustContractUsedUnits(int $contractId, int $sign, $hours, $days): void
    {
        $contract = DB::table('crm_service_contracts')->where('id', $contractId)->whereNull('deleted_at')->first();
        if (! $contract) {
            return;
        }

        $amount = match ($contract->tracking_unit) {
            'Incidents' => 1,
            'Hours' => $hours !== null ? (float) $hours : ($days !== null ? (float) $days * 24 : 0),
            'Days' => $days !== null ? (float) $days : ($hours !== null ? (float) $hours / 24 : 0),
            default => 0,
        };

        $newUsed = max(0, (float) $contract->used_units + ($sign * $amount));
        $progress = ($contract->total_units !== null && (float) $contract->total_units > 0)
            ? round($newUsed * 100 / (float) $contract->total_units, 2) : 0;

        $updates = ['used_units' => $newUsed, 'progress' => $progress, 'updated_at' => now()];

        if ($contract->total_units !== null && $newUsed >= (float) $contract->total_units && $contract->contract_status !== 'Complete') {
            $updates['contract_status'] = 'Complete';
            $updates['end_date'] = $contract->end_date ?? now()->toDateString();
        }

        DB::table('crm_service_contracts')->where('id', $contractId)->update($updates);
    }
}
