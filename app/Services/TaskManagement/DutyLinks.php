<?php

namespace App\Services\TaskManagement;

use App\Domain\Audit\Audit;
use App\Http\Controllers\Concerns\ResolvesTaskDuty;
use App\Support\Performance\PerformanceTeam;
use Illuminate\Support\Facades\DB;

/**
 * WHICH JOB-ROLE DUTY IS THIS TASK AN INSTANCE OF? Suggestions while a task is made, proposals for the tasks that were made without one, and the one place that writes a link when a person says yes
 * (S1, 30 Dec 2026, item B of the week plan).
 *
 * WHAT IT NEVER DOES: write a link on its own. `suggest` and `proposals` only READ; `link` is called by a person's click (an approval in the "Duty links" tab, or the Edit Task form) and writes exactly
 * one task and one audit entry. A wrong link is worse than none: it attaches somebody else's procedure to their work and looks normal on screen (the reason `ResolvesTaskDuty` leaves an ambiguous title
 * unlinked), so every proposal shows the task's words beside the duty's words and waits.
 *
 * THE CANDIDATES of a task are the duties of the roles its ASSIGNEE holds: `tbluser.jobtitle_id` and every id in `tbluser.allocated_standards` (BOTH columns: most people have only the second), in the
 * assignee's own organisation, not deleted. The rule for "which roles does the assignee hold" is `ResolvesTaskDuty::assigneeRoleIds`, used as it is (this class uses the trait for it), so the three
 * places that create a task and this one cannot disagree. The ranking is `DutyMatcher` (words, no model). TWO CUT-OFFS, chosen from the hit rate against the 645 links that already exist on organisation 6 (Docs/week-2026-12-28/_evidence/S1/duty-match-hitrate-org6.txt):
 * `SUGGEST_THRESHOLD` for the hint under a title being typed (a person reads it and may ignore it: at 0.40 the first suggestion was the linked duty 78% of the time), and the stricter `PROPOSAL_THRESHOLD` for the
 * manager's list, where a click writes a link (at 0.50: 90%). Wording finds few links on its own: only 153 of the 645 titles share a word with their duty, so the list is short by design.
 *
 * WHO MAY SEE AND APPROVE PROPOSALS: the roles of `SubjectAuthority::TASK_PRIVILEGED` (administrator, HR, executive, reporting manager, department head), and within that only for people the caller reaches
 * (`PerformanceTeam`: everybody for HR and executives, the team for a line manager). Anybody else gets a 403 from the controller; a task of another organisation does not exist for the caller (404).
 */
final class DutyLinks
{
    use ResolvesTaskDuty;

    /** The lowest `DutyMatcher` score at which a duty is shown as a HINT while a title is typed. */
    public const SUGGEST_THRESHOLD = 0.4;

    /** The lowest score at which a duty is PROPOSED to a manager for approval. */
    public const PROPOSAL_THRESHOLD = 0.5;

    /** At most this many suggestions for one task. */
    public const LIMIT = 3;

    /** The most tasks one proposals call reads, so a large organisation cannot make one request do an unbounded amount of work. */
    public const SCAN_LIMIT = 1500;

    public const TYPE_LINKED = 'task.duty_linked';

    public const TYPE_UNLINKED = 'task.duty_unlinked';

    public const TYPE_SKIPPED = 'task.duty_link_skipped';

    /** @var array<string, list<array{id: int, task: string, jobrole_id: int, jobrole: string}>> candidates by organisation and assignee, kept for the length of one call */
    private array $memo = [];

    /**
     * The duties the assignee's roles hold, as the matcher wants them.
     *
     * @return list<array{id: int, task: string, jobrole_id: int, jobrole: string}>
     */
    public function candidates(int $tenantId, ?int $assigneeId): array
    {
        if ($tenantId <= 0 || ! $assigneeId || $assigneeId <= 0) {
            return [];
        }

        $key = $tenantId . ':' . $assigneeId;
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $roleIds = $this->assigneeRoleIds($tenantId, $assigneeId);
        if ($roleIds === []) {
            return $this->memo[$key] = [];
        }

        $rows = DB::table('s_user_jobrole_task')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereIn('jobrole_id', $roleIds)
            ->orderBy('id')
            ->get(['id', 'task', 'jobrole_id', 'jobrole']);

        return $this->memo[$key] = $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'task' => (string) $r->task, 'jobrole_id' => (int) $r->jobrole_id, 'jobrole' => (string) $r->jobrole,
        ])->all();
    }

    /**
     * Up to `LIMIT` duties of the assignee's roles that look like this title, best first, each with its role and score, at or above `$threshold` (the hint's by default). Reads only.
     *
     * @return list<array{id: int, duty: string, jobrole: string, score: float, exact: bool}>
     */
    public function suggest(int $tenantId, string $title, ?int $assigneeId, float $threshold = self::SUGGEST_THRESHOLD): array
    {
        $duties = $this->candidates($tenantId, $assigneeId);
        if ($duties === [] || trim($title) === '') {
            return [];
        }

        $byId = [];
        foreach ($duties as $duty) {
            $byId[$duty['id']] = $duty;
        }

        return array_map(fn (array $hit): array => [
            'id' => $hit['id'], 'duty' => $byId[$hit['id']]['task'], 'jobrole' => $byId[$hit['id']]['jobrole'], 'score' => $hit['score'], 'exact' => $hit['exact'],
        ], DutyMatcher::suggest($title, $duties, $threshold, self::LIMIT));
    }

    /**
     * The tasks of the people the caller reaches that carry no duty, each with its best duty at or above the threshold: the list a manager goes through. Open work first, then the newest.
     * Tasks the caller already skipped are left out. Reads only; nothing here is a link until `link` is called.
     *
     * `$callerId` null means the whole organisation and is for the dry-run command only (`tasks:duty-link-proposals`); the controller always passes the person who asked.
     *
     * @return array{items: list<array<string, mixed>>, scanned: int, more: bool}
     */
    public function proposals(int $tenantId, ?int $callerId, int $limit = 25, int $offset = 0, int $scanLimit = self::SCAN_LIMIT): array
    {
        $reach = $callerId === null ? null : PerformanceTeam::reach($callerId, $tenantId);
        if ($reach === []) {
            return ['items' => [], 'scanned' => 0, 'more' => false];
        }

        $query = DB::table('task')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('jobrole_task_id')->orWhere('jobrole_task_id', 0))
            ->where('task_allocated_to', '>', 0)
            ->whereNotIn('id', $this->skippedTaskIds($tenantId))
            ->orderByRaw("CASE WHEN UPPER(TRIM(COALESCE(status, ''))) IN ('COMPLETED', 'COMPLETE', 'DONE', 'CLOSED') THEN 1 ELSE 0 END")
            ->orderByDesc('id')
            ->limit($scanLimit);
        if ($reach !== null) {
            $query->whereIn('task_allocated_to', $reach);
        }

        $tasks = $query->get(['id', 'task_title', 'task_allocated_to', 'status', 'task_date']);

        $items = [];
        $skippedOver = 0;
        $more = false;
        foreach ($tasks as $task) {
            $best = $this->suggest($tenantId, (string) $task->task_title, (int) $task->task_allocated_to, self::PROPOSAL_THRESHOLD)[0] ?? null;
            if ($best === null) {
                continue;
            }
            if ($skippedOver < $offset) {
                $skippedOver++;

                continue;
            }
            if (count($items) >= $limit) {
                $more = true;

                break;
            }
            $items[] = [
                'task_id' => (int) $task->id,
                'title' => (string) $task->task_title,
                'status' => (string) $task->status,
                'due_date' => $task->task_date !== null ? substr((string) $task->task_date, 0, 10) : null,
                'assignee_id' => (int) $task->task_allocated_to,
                'duty_id' => $best['id'],
                'duty' => $best['duty'],
                'jobrole' => $best['jobrole'],
                'score' => $best['score'],
            ];
        }

        // the assignees' names, in one read, so the list can say whose task it is
        $names = $items === [] ? collect() : DB::table('tbluser')->whereIn('id', array_values(array_unique(array_column($items, 'assignee_id'))))->where('sub_institute_id', $tenantId)->get(['id', 'first_name', 'last_name'])->keyBy('id');
        foreach ($items as &$item) {
            $who = $names->get($item['assignee_id']);
            $item['assignee'] = $who ? trim(trim((string) $who->first_name) . ' ' . trim((string) $who->last_name)) : '';
        }
        unset($item);

        return ['items' => $items, 'scanned' => $tasks->count(), 'more' => $more];
    }

    /**
     * A PERSON SAID YES: one task gets one duty, and one audit entry says who did it. Atomic, and only for a task that has no duty yet (a second approval of the same pair changes nothing and writes
     * nothing). The caller has already been checked for reach; this checks the task and the duty belong to the organisation.
     *
     * @return array{status: string, task_id: int, duty_id: int}  status: `linked`, `already` (the task already carries a duty), `no_task`, `no_duty`
     */
    public function link(int $tenantId, int $actorId, int $taskId, int $dutyId, string $via): array
    {
        return DB::transaction(function () use ($tenantId, $actorId, $taskId, $dutyId, $via): array {
            $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->lockForUpdate()->first(['id', 'jobrole_task_id']);
            if ($task === null) {
                return ['status' => 'no_task', 'task_id' => $taskId, 'duty_id' => $dutyId];
            }
            $duty = DB::table('s_user_jobrole_task')->where('id', $dutyId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['id', 'task', 'jobrole']);
            if ($duty === null) {
                return ['status' => 'no_duty', 'task_id' => $taskId, 'duty_id' => $dutyId];
            }
            if ((int) $task->jobrole_task_id > 0) {
                return ['status' => 'already', 'task_id' => $taskId, 'duty_id' => (int) $task->jobrole_task_id];
            }

            DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)
                ->where(fn ($q) => $q->whereNull('jobrole_task_id')->orWhere('jobrole_task_id', 0))
                ->update(['jobrole_task_id' => $dutyId, 'updated_by' => $actorId, 'updated_at' => now()]);

            Audit::event(self::TYPE_LINKED)->tenant($tenantId)->actor($actorId)->subject('task', $taskId)
                ->change(['duty' => null], ['duty' => (string) $duty->task])
                ->with(['duty_id' => $dutyId, 'role' => (string) $duty->jobrole, 'via' => $via])
                ->write();

            return ['status' => 'linked', 'task_id' => $taskId, 'duty_id' => $dutyId];
        });
    }

    /** A PERSON SAID NO to a proposal: nothing is changed, the task leaves the list, and the audit log says who decided. */
    public function skip(int $tenantId, int $actorId, int $taskId): bool
    {
        return DB::transaction(function () use ($tenantId, $actorId, $taskId): bool {
            if (! DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->exists()) {
                return false;
            }
            Audit::event(self::TYPE_SKIPPED)->tenant($tenantId)->actor($actorId)->subject('task', $taskId)->write();

            return true;
        });
    }

    /** @return list<int> the tasks whose proposal somebody of this organisation turned down */
    private function skippedTaskIds(int $tenantId): array
    {
        try {
            return DB::table('g2g_event')->where('sub_institute_id', $tenantId)->where('type', self::TYPE_SKIPPED)->where('entity_type', 'task')
                ->pluck('entity_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        } catch (\Throwable) {
            return [];   // a host with no event store has no skips to honour; the list is simply complete
        }
    }
}
