<?php

namespace App\Domain\CustomerPortal;

use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which customer a task is for (docs/customer-portal/CONTRACT.md section 3). It is derived from what the task belongs to, first match wins:
 * an implementation plan, a project of an organisation, a support ticket, a calendar event about a customer; otherwise the one a person set by hand
 * (crm_task_customers), which is the only value that can be edited. Nothing here depends on department names.
 */
final class TaskCustomers
{
    private const FROM = ['implementation' => 'implementation plan', 'project' => 'project', 'ticket' => 'support ticket', 'calendar' => 'calendar event'];

    /** @return array{organizationId: ?string, organizationName: ?string, source: ?string, editable: bool}|null null = no such task here */
    public static function of(int $tenant, int $taskId): ?array
    {
        if (! DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists()) {
            return null;
        }

        $readers = [
            'implementation' => fn () => DB::table('crm_implementation_items as i')
                ->join('crm_customer_products as cp', fn ($join) => $join->on('cp.id', '=', 'i.customer_product_id')->on('cp.sub_institute_id', '=', 'i.sub_institute_id'))
                ->where('i.sub_institute_id', $tenant)->where('i.task_id', $taskId)->whereNull('i.deleted_at')->whereNull('cp.deleted_at')
                ->orderBy('i.id')->pluck('cp.organization_id')->all(),
            'project' => fn () => DB::table('task_management_project_tasks as pt')
                ->join('task_management_projects as p', 'p.id', '=', 'pt.project_id')
                ->where('pt.task_id', $taskId)->where('p.sub_institute_id', $tenant)->whereNotNull('p.crm_organization_id')
                ->orderBy('pt.id')->pluck('p.crm_organization_id')->all(),
            'ticket' => fn () => self::fromTicket($tenant, $taskId),
            'calendar' => fn () => self::fromCalendar($tenant, $taskId),
            'manual' => fn () => DB::table('crm_task_customers')->where('sub_institute_id', $tenant)->where('task_id', $taskId)->pluck('organization_id')->all(),
        ];

        foreach ($readers as $source => $read) {
            foreach ($read() as $organisationId) {
                $name = $organisationId ? self::organisationName($tenant, (int) $organisationId) : null;
                if ($name !== null) {
                    return ['organizationId' => (string) $organisationId, 'organizationName' => $name, 'source' => $source, 'editable' => $source === 'manual'];
                }
            }
        }

        return ['organizationId' => null, 'organizationName' => null, 'source' => null, 'editable' => true];
    }

    /** A task is a person's own when they do it, gave it, or made it: they may say which customer it was for. */
    public static function isOwn(int $tenant, int $taskId, int $userId): bool
    {
        return DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->where(fn ($query) => $query->where('task_allocated_to', $userId)->orWhere('task_allocated', $userId)->orWhere('created_by', $userId))
            ->exists();
    }

    /** Sets or clears (null) the hand-set customer. Refused when the task already gets one from what it belongs to. @return array{ok: bool, code: int, message: string} */
    public static function set(int $tenant, int $actorId, int $taskId, ?int $organizationId): array
    {
        $current = self::of($tenant, $taskId);
        if ($current === null) {
            return ['ok' => false, 'code' => 404, 'message' => 'Task not found.'];
        }
        if (! $current['editable']) {
            return ['ok' => false, 'code' => 422, 'message' => 'This task gets its customer from its ' . self::FROM[$current['source']] . '. Change it there.'];
        }
        $row = ['sub_institute_id' => $tenant, 'task_id' => $taskId];
        if ($organizationId === null) {
            DB::table('crm_task_customers')->where($row)->delete();

            return ['ok' => true, 'code' => 200, 'message' => 'Customer removed from the task.'];
        }
        if (self::organisationName($tenant, $organizationId) === null) {
            return ['ok' => false, 'code' => 422, 'message' => 'Organization not found.'];
        }

        if (DB::table('crm_task_customers')->where($row)->exists()) {
            DB::table('crm_task_customers')->where($row)->update(['organization_id' => $organizationId, 'updated_at' => now()]);
        } else {
            DB::table('crm_task_customers')->insert($row + ['organization_id' => $organizationId, 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['ok' => true, 'code' => 200, 'message' => 'Customer saved on the task.'];
    }

    private static function organisationName(int $tenant, int $organisationId): ?string
    {
        return DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $organisationId)->whereNull('deleted_at')->value('name');
    }

    /** The record a linked task stands for, or null. `task_links` is absent on hosts that have not run it. */
    private static function linkedSource(int $tenant, int $taskId, string $type): ?int
    {
        if (! Schema::hasTable('task_links')) {
            return null;
        }
        $id = DB::table('task_links')->where('sub_institute_id', $tenant)->where('task_id', $taskId)->where('source_type', $type)->value('source_id');

        return $id === null ? null : (int) $id;
    }

    private static function fromTicket(int $tenant, int $taskId): array
    {
        $ticket = self::linkedSource($tenant, $taskId, LinkedTaskService::TICKET);

        return $ticket === null ? [] : [self::organisationOf($tenant, 'crm_tickets', $ticket)];
    }

    private static function fromCalendar(int $tenant, int $taskId): array
    {
        $eventId = self::linkedSource($tenant, $taskId, LinkedTaskService::EVENT);
        if ($eventId === null) {
            return [];
        }
        $event = DB::table('task_management_calendar_events')->where('sub_institute_id', $tenant)->where('id', $eventId)->whereNull('deleted_at')->first(['linked_type', 'linked_id']);
        if ($event === null || $event->linked_id === null) {
            return [];
        }

        return match (strtoupper((string) $event->linked_type)) {
            'ORGANIZATION' => [(int) $event->linked_id],
            'CONTACT' => [self::organisationOf($tenant, 'crm_contacts', (int) $event->linked_id)],
            'OPPORTUNITY' => [self::organisationOf($tenant, 'crm_opportunities', (int) $event->linked_id)],
            'TICKET' => [self::organisationOf($tenant, 'crm_tickets', (int) $event->linked_id)],
            default => [],
        };
    }

    private static function organisationOf(int $tenant, string $table, int $id): ?int
    {
        $organisation = DB::table($table)->where('sub_institute_id', $tenant)->where('id', $id)->whereNull('deleted_at')->value('organization_id');

        return $organisation === null ? null : (int) $organisation;
    }
}
