<?php

namespace App\Services\Talent;

use App\Domain\MasterSetup\TenantClock;
use App\Services\Attendance\ShiftSchema;
use App\Services\TaskManagement\TaskOverdue;
use App\Support\CurrentEmployee;
use Illuminate\Support\Facades\DB;

/**
 * WHAT IS STILL WITH A PERSON WHO IS LEAVING: the handover list of an exit case (S2 / E, 30 Dec 2026). READ-ONLY.
 *
 * When somebody leaves, four kinds of work stay behind with their name on it, and each already has an endpoint that hands it to somebody else; this lists what is left and which endpoint
 * to use, so HR can see it before the door closes. Nothing here changes anything.
 *
 *   tasks       open tasks allocated to them (`task.task_allocated_to`; the finished words are `TaskOverdue::FINISHED`)   POST api/task-management/workspace/bulk/reassign
 *   reports     people whose reporting manager is them (current employees only)                                          POST api/reporting-line/bulk
 *   interviews  interviews from today on that they sit on and that are not over or cancelled                             PUT  api/interview-panel/update/{id}
 *   approvals   approval steps waiting for them (no endpoint moves these; once the work access closes the person cannot decide them, and an administrator always can: `ApprovalEngine::roleMayDecide`)
 *
 * Every row has the TRUE count and at most TEN example items (id and a plain title; no names of other people's e-mail addresses, no notes). Every query is inside the organisation and a table
 * a host does not have gives a row with a count of 0 rather than an error. The wording is neutral (`they`): a name never decides a pronoun.
 */
final class ExitHandover
{
    public const ITEMS = 10;

    /** The most ids a row carries for the "hand over" button (a person with more open tasks than this hands over in more than one go). */
    public const IDS = 500;

    /** @return array{person: array{id: int, name: string}, rows: list<array<string, mixed>>} */
    public function forPerson(int $tenant, int $userId, string $name): array
    {
        $today = TenantClock::today($tenant);

        return [
            'person' => ['id' => $userId, 'name' => $name],
            'rows'   => [
                $this->tasks($tenant, $userId),
                $this->reports($tenant, $userId, $today),
                $this->interviews($tenant, $userId, $today),
                $this->approvals($tenant, $userId),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function tasks(int $tenant, int $userId): array
    {
        $row = ['key' => 'tasks', 'title' => 'Open tasks', 'count' => 0, 'can_reassign' => true, 'items' => [], 'ids' => [], 'reassign' => ['method' => 'POST', 'path' => '/api/task-management/workspace/bulk/reassign', 'ids_field' => 'task_ids', 'to_field' => 'assignee_id']];
        if (! ShiftSchema::hasTable('task')) {
            return $row;
        }

        $open = fn () => DB::table('task')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->where('task_allocated_to', $userId)
            ->whereRaw("UPPER(TRIM(COALESCE(status, ''))) NOT IN (" . implode(',', array_map(fn (string $w) => "'" . $w . "'", TaskOverdue::FINISHED)) . ')');

        $row['count'] = (int) $open()->count();
        $row['items'] = $open()->orderByRaw('task_date IS NULL, task_date')->orderBy('id')->limit(self::ITEMS)->get(['id', 'task_title', 'task_date'])
            ->map(fn ($t) => ['id' => (int) $t->id, 'title' => trim((string) $t->task_title) !== '' ? (string) $t->task_title : 'Task ' . $t->id, 'due' => CurrentEmployee::leavingDate($t->task_date)])->all();
        $row['ids'] = $open()->orderBy('id')->limit(self::IDS)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $row;
    }

    /** @return array<string, mixed> */
    private function reports(int $tenant, int $userId, string $today): array
    {
        $row = ['key' => 'reports', 'title' => 'People who report to them', 'count' => 0, 'can_reassign' => true, 'items' => [], 'ids' => [], 'reassign' => ['method' => 'POST', 'path' => '/api/reporting-line/bulk', 'body_hint' => 'assignments[{user_id, manager_id}]']];
        if (! ShiftSchema::hasColumn('tbluser', 'reporting_manager_id')) {
            return $row;
        }

        $query = fn () => CurrentEmployee::constrain(DB::table('tbluser')->where('sub_institute_id', $tenant)->where('reporting_manager_id', $userId), $today);

        $row['count'] = (int) $query()->count();
        $row['items'] = $query()->orderBy('id')->limit(self::ITEMS)->get(['id', 'first_name', 'last_name'])
            ->map(fn ($p) => ['id' => (int) $p->id, 'title' => trim(trim((string) $p->first_name) . ' ' . trim((string) $p->last_name)) ?: 'Employee ' . $p->id])->all();
        $row['ids'] = $query()->orderBy('id')->limit(self::IDS)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $row;
    }

    /** @return array<string, mixed> */
    private function interviews(int $tenant, int $userId, string $today): array
    {
        $row = ['key' => 'interviews', 'title' => 'Interviews they sit on', 'count' => 0, 'can_reassign' => false, 'items' => [], 'note' => 'Change the interviewer on each interview, in Interviews.'];

        // still to come: not cancelled, not finished, and dated today or later (or not dated yet), the way the interviewer's own list groups them
        $coming = InterviewRoster::interviewsFor($tenant, $userId, 0)
            ->filter(fn ($i) => InterviewRoster::groupOf($i->interview_date ?? null, $i->status ?? null, $today) === 'upcoming')
            ->values();

        $row['count'] = $coming->count();
        $row['items'] = $coming->take(self::ITEMS)->map(fn ($i) => [
            'id'    => (int) $i->id,
            'title' => 'Round ' . ((int) ($i->round_no ?? 0) ?: 1) . ' interview',
            'when'  => InterviewRoster::day($i->interview_date ?? null),
        ])->all();

        return $row;
    }

    /** @return array<string, mixed> */
    private function approvals(int $tenant, int $userId): array
    {
        $row = ['key' => 'approvals', 'title' => 'Approvals waiting on them', 'count' => 0, 'can_reassign' => false, 'items' => [], 'note' => 'Nobody can decide these as this person once work access closes. An administrator can still decide them.'];
        if (! ShiftSchema::hasTable('g2g_platform_approval_steps')) {
            return $row;
        }

        $query = fn () => DB::table('g2g_platform_approval_steps')->where('sub_institute_id', $tenant)->where('approver_user_id', $userId)->whereIn('status', ['pending', 'waiting']);

        $row['count'] = (int) $query()->count();
        $row['items'] = $query()->orderBy('id')->limit(self::ITEMS)->get(['id', 'step_name', 'subject_type'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'title' => trim((string) $s->step_name) !== '' ? (string) $s->step_name : ucfirst(str_replace(['_', '.'], ' ', (string) $s->subject_type))])->all();

        return $row;
    }
}
