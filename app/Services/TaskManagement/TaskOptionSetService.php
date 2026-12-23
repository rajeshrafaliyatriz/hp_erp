<?php

namespace App\Services\TaskManagement;

use App\Domain\MasterSetup\TenantClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A tenant's status and priority vocabularies: the fixed system sets merged
 * with the tenant's custom entries.
 *
 * Every controller that validates a status or priority resolves it here, so
 * "which values are legal" has exactly one answer. System entries are code
 * constants rather than seeded rows - they cannot be renamed or deleted, and
 * a new tenant needs no setup to have a working workflow.
 */
class TaskOptionSetService
{
    public const CATEGORIES = ['PENDING', 'IN-PROGRESS', 'ON HOLD', 'COMPLETED'];

    private const SYSTEM_STATUSES = [
        ['name' => 'PENDING', 'category' => 'PENDING', 'sort_order' => 10],
        ['name' => 'IN-PROGRESS', 'category' => 'IN-PROGRESS', 'sort_order' => 20],
        ['name' => 'ON HOLD', 'category' => 'ON HOLD', 'sort_order' => 30],
        ['name' => 'COMPLETED', 'category' => 'COMPLETED', 'sort_order' => 40],
    ];

    /**
     * Colors mirror the frontend's own semantic tokens (app/globals.css in
     * g2gv0: --destructive hsl(0 84% 50%), --warning hsl(38 92% 50%),
     * --success hsl(142 71% 45%)), converted to hex, so a priority board
     * ships looking correct immediately rather than gray until an admin
     * configures it by hand - deliberately NOT null-by-default the way
     * SYSTEM_STATUSES's color is, a one-line, reversible product decision.
     *
     * The four levels are the owner's one list for everybody (22 Dec 2026):
     * Urgent, High, Medium, Low. Urgent is the purple the product already
     * uses for an urgent or critical task (the priority badge), so it stays apart from High. The hours each
     * level is given are written in Master Setup > Task priorities and
     * deadlines (TaskSla), not here.
     */
    private const SYSTEM_PRIORITIES = [
        ['name' => 'Urgent', 'sort_order' => 5, 'color' => '#7E22CE'],
        ['name' => 'High', 'sort_order' => 10, 'color' => '#EB1414'],
        ['name' => 'Medium', 'sort_order' => 20, 'color' => '#F59F0A'],
        ['name' => 'Low', 'sort_order' => 30, 'color' => '#21C45D'],
    ];

    /** @return array<int, array{id: ?string, name: string, category: string, color: ?string, sort_order: int, is_system: bool}> */
    public function statuses(int $sid, bool $activeOnly = true): array
    {
        $query = DB::table('task_management_statuses')->where('sub_institute_id', $sid);
        if ($activeOnly) {
            $query->where('active', true);
        }

        $custom = $query->orderBy('sort_order')->get()->map(fn ($row) => [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'category' => (string) $row->category,
            'color' => $row->color,
            'sort_order' => (int) $row->sort_order,
            'is_system' => false,
            'active' => (bool) $row->active,
        ])->all();

        $system = array_map(fn (array $status) => $status + [
            'id' => null, 'color' => null, 'is_system' => true, 'active' => true,
        ], self::SYSTEM_STATUSES);

        $merged = array_merge($system, $custom);
        usort($merged, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        return $merged;
    }

    /**
     * The four system priority names, Urgent first. They are reserved: a tenant cannot add a custom priority with one of these names.
     *
     * @return list<string>
     */
    public static function systemPriorityNames(): array
    {
        return array_column(self::SYSTEM_PRIORITIES, 'name');
    }

    /**
     * Each system level carries the SLA hours of the Master Setup policy in force TODAY for the organisation (`TaskSla`; null where the organisation filled none in, which is
     * every level until it does), so the screens can show them as they show the custom rows' own hours.
     *
     * EVERY row carries a `label`, the word a person reads (the owner's answers D17 and D34): a system level has the organisation's own word for it ("P1" for Urgent) or its name when the
     * organisation named none, a custom priority is its own name. `name` is always the KEY, the word that is stored in `task.task_type` and sent back when a priority is picked; the label is never stored.
     *
     * @return array<int, array{id: ?string, name: string, sort_order: int, sla_hours: ?int, is_system: bool, label: string}>
     */
    public function priorities(int $sid, bool $activeOnly = true): array
    {
        $sla = app(TaskSla::class);
        $hours = $sla->policyFor($sid, null, TenantClock::today($sid))['levels'];
        $labels = $sla->labelsFor($sid);

        // A host without the custom priorities table has the four system levels only (as `priorityNames` has always said): the lists of the Projects and Backlog screens now ask this too.
        try {
            $customRows = $this->customPriorityRows($sid, $activeOnly);
        } catch (QueryException $e) {
            if (! TaskSla::isMissingSchema($e)) {
                throw $e;
            }
            $customRows = [];
        }

        $custom = array_map(fn ($row) => [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'sort_order' => (int) $row->sort_order,
            'color' => $row->color,
            'sla_hours' => $row->sla_hours !== null ? (int) $row->sla_hours : null,
            'is_system' => false,
            'active' => (bool) $row->active,
            'label' => (string) $row->name,
        ], $customRows);

        $system = array_map(fn (array $priority) => $priority + [
            'id' => null, 'sla_hours' => $hours[TaskSla::levelKey($priority['name'])] ?? null, 'is_system' => true, 'active' => true, 'label' => $labels[$priority['name']] ?? $priority['name'],
        ], self::SYSTEM_PRIORITIES);

        $merged = array_merge($system, $custom);
        usort($merged, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        return $merged;
    }

    /**
     * The names a task may be given, in the order `priorities()` lists them: the four system levels and the tenant's ACTIVE custom priorities. This is the one answer the validators of
     * the Task Management controllers use for "which priority values are legal" (no policy is read: only the names). A host without the custom priorities table has the four system names,
     * as it had the three before: a project or a backlog item can still be saved there.
     *
     * @return list<string>
     */
    public function priorityNames(int $sid): array
    {
        try {
            $custom = $this->customPriorityRows($sid, true);
        } catch (QueryException $e) {
            if (! TaskSla::isMissingSchema($e)) {
                throw $e;
            }
            $custom = [];
        }

        $merged = array_merge(
            array_map(fn (array $priority) => ['name' => $priority['name'], 'sort_order' => $priority['sort_order']], self::SYSTEM_PRIORITIES),
            array_map(fn ($row) => ['name' => (string) $row->name, 'sort_order' => (int) $row->sort_order], $custom),
        );
        usort($merged, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        return array_column($merged, 'name');
    }

    /**
     * The tenant's custom priority rows. A row named like a system level (an "Urgent" made before Urgent was a system level) is the system level now and is not listed twice: the tasks
     * that carry its name keep it, and `resolvePriority` already answered with the system name first.
     *
     * @return list<object>
     */
    private function customPriorityRows(int $sid, bool $activeOnly): array
    {
        $query = DB::table('task_management_priorities')->where('sub_institute_id', $sid);
        if ($activeOnly) {
            $query->where('active', true);
        }

        $reserved = array_map('strtolower', self::systemPriorityNames());

        return $query->orderBy('sort_order')->get()
            ->filter(fn ($row) => ! in_array(strtolower(trim((string) $row->name)), $reserved, true))
            ->values()->all();
    }

    /**
     * Resolve a submitted status to what the row should store.
     *
     * A system category stores itself with no label. A tenant's custom name
     * stores its CATEGORY in task.status (so every board, summary and
     * transition keeps working) and the name in task.status_label.
     *
     * @return array{status: string, label: ?string}|null null = not a legal value
     */
    public function resolveStatus(int $sid, string $value): ?array
    {
        $value = trim($value);

        foreach (self::CATEGORIES as $category) {
            if (strcasecmp($value, $category) === 0) {
                return ['status' => $category, 'label' => null];
            }
        }

        $custom = DB::table('task_management_statuses')
            ->where('sub_institute_id', $sid)
            ->where('active', true)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])
            ->first();

        return $custom
            ? ['status' => (string) $custom->category, 'label' => (string) $custom->name]
            : null;
    }

    /**
     * The stored priority name, or null when the value is not legal.
     *
     * A typed word is read in three steps: one of the four levels in any capitals, else one of the organisation's ACTIVE custom priorities, else the organisation's own word for one of the four
     * ("P1" is Urgent, the owner's answers D17 and D34), which is answered with the KEY ("Urgent"). So a word a person reads on screen can be typed back, and what is written is always the key:
     * a label can never reach `task.task_type`. A host without the custom priorities table has no custom priority (as `priorityNames` has always said).
     */
    public function resolvePriority(int $sid, string $value): ?string
    {
        $value = trim($value);

        foreach (self::SYSTEM_PRIORITIES as $priority) {
            if (strcasecmp($value, $priority['name']) === 0) {
                return $priority['name'];
            }
        }

        try {
            $custom = DB::table('task_management_priorities')
                ->where('sub_institute_id', $sid)
                ->where('active', true)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])
                ->value('name');
        } catch (QueryException $e) {
            if (! TaskSla::isMissingSchema($e)) {
                throw $e;
            }
            $custom = null;
        }
        if ($custom !== null) {
            return (string) $custom;
        }

        foreach (app(TaskSla::class)->labelsFor($sid) as $key => $label) {
            if ($label !== $key && mb_strtolower($label) === mb_strtolower($value)) {
                return $key;
            }
        }

        return null;
    }
}
