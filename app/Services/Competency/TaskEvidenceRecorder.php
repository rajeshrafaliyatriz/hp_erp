<?php

namespace App\Services\Competency;

use App\Support\Competency\UsableCompetencies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * A TASK AS COMPETENCY EVIDENCE (Track EV-C, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md sections 2 and 3.3, and the owner's row T1).
 *
 * The owner's words: link a task to competencies; completing it creates an evidence record naming the task and the employee; an optional manager or HR check; verified evidence counts by
 * CONFIGURED rules; no duplicate evidence; an unrelated task never raises a level; a person never verifies their own task. This class is the one place those happen. It writes through
 * EvidenceRecorder (one row per organisation, person, source, competency - the unique key `uq_ce_fact`) and decides levels only through EvidenceRules::forTask and RatingWriter.
 *
 * THE SEQUENCE (all idempotent)
 *   completed   one `recorded` row per linked competency, for the person the task is ASSIGNED TO. A task with no link writes nothing. No level.
 *   approved    the same rows become `verified` (`verified_by`, `verified_at`) - unless the approver IS the assignee: then they stay `recorded` and say so. Only the approve route verifies:
 *               the `approved_by` stamp the legacy screen leaves with no event is never read as a verification (audit hazard H8).
 *   reopened / sent back / link removed / task not completed any more
 *               the positive rows become `withdrawn`. Nothing is deleted; the negative event rows of the projector stay as the history.
 *   level       only when the organisation's rule `task_moves_level` is ON: that many verified, not withdrawn tasks inside the window; the level is min(the highest link level among them, the cap,
 *               Advanced). Written by RatingWriter with source `task_verified` and the VERIFIER as assessor, never lowering, never over a rating a person set. A task never writes level 5.
 *
 * THE ENTRY POINTS A HOOK CALLS (afterCompleted, afterApproved, afterWithdrawn, afterLinksChanged) run AFTER the surrounding transaction commits, catch everything and log it: a failure
 * here must never block completing, approving or reopening a task. The immediate methods (recordCompleted, recordApproved, withdraw, reconcile) are for tests, the back-fill command and
 * the check script; they return a summary and may throw on an unexpected database error.
 *
 * TENANCY. Every query carries the organisation of the identity that called, on BOTH sides of every join (the task's link row and the task itself), because task ids are not organisation-safe
 * (audit hazard H6).
 */
class TaskEvidenceRecorder
{
    public const SOURCE = 'task';

    /** The rating source of a level a verified task wrote. EngineRules reads an assessor other than the person as "not a self-rating", so this is never a self-rating. */
    public const RATING_SOURCE = 'task_verified';

    private EvidenceRecorder $evidence;

    private EvidenceSettings $settings;

    private TaskCompetencyLinks $links;

    public function __construct(?EvidenceRecorder $evidence = null, ?EvidenceSettings $settings = null, ?TaskCompetencyLinks $links = null)
    {
        $this->evidence = $evidence ?? new EvidenceRecorder();
        $this->settings = $settings ?? new EvidenceSettings();
        $this->links = $links ?? new TaskCompetencyLinks();
    }

    /* ── hook entry points: after commit, never throw ──────────────────────── */

    public function afterCompleted(int $tenant, int $taskId, ?int $actorId = null): void
    {
        $this->deferred('completed', $tenant, $taskId, fn () => $this->recordCompleted($tenant, $taskId, $actorId));
    }

    public function afterApproved(int $tenant, int $taskId, int $approverId, ?string $at = null): void
    {
        $this->deferred('approved', $tenant, $taskId, fn () => $this->recordApproved($tenant, $taskId, $approverId, $at));
    }

    public function afterWithdrawn(int $tenant, int $taskId, string $note): void
    {
        $this->deferred('withdrawn', $tenant, $taskId, fn () => $this->withdraw($tenant, $taskId, $note));
    }

    /**
     * The links of a task changed: withdraw the evidence of the competencies taken off, then bring the rest in line with what the task is now.
     *
     * @param  list<int>  $removed
     */
    public function afterLinksChanged(int $tenant, int $taskId, array $removed = []): void
    {
        $this->deferred('links', $tenant, $taskId, function () use ($tenant, $taskId, $removed) {
            foreach ($removed as $competencyId) {
                $this->withdraw($tenant, $taskId, 'The task was unlinked from this competency.', (int) $competencyId);
            }

            return $this->reconcile($tenant, $taskId, true);
        });
    }

    private function deferred(string $what, int $tenant, int $taskId, callable $work): void
    {
        $run = function () use ($what, $tenant, $taskId, $work): void {
            try {
                $work();
            } catch (\Throwable $e) {
                Log::warning('task evidence not recorded', ['step' => $what, 'organisation' => $tenant, 'task_id' => $taskId, 'error' => $e->getMessage()]);
            }
        };

        try {
            DB::afterCommit($run);
        } catch (\Throwable $e) {
            Log::warning('task evidence could not be queued', ['step' => $what, 'task_id' => $taskId, 'error' => $e->getMessage()]);
        }
    }

    /* ── the immediate operations ──────────────────────────────────────────── */

    /**
     * The task was completed: a `recorded` row per linked competency for the assignee. A row that is already `verified` or `recorded` is left as it is (a late replay of the completion
     * must never downgrade a verification); a `withdrawn` row becomes `recorded` again.
     *
     * @return array{rows:int, verified:int, reason:?string}
     */
    public function recordCompleted(int $tenant, int $taskId, ?int $actorId = null): array
    {
        return $this->write($tenant, $taskId, ['kind' => 'completed', 'actor' => $actorId], true, false);
    }

    /**
     * The task was approved by $approverId at $at (default now): verified rows, then the level rule. The approver who is also the assignee verifies nothing.
     *
     * @return array{rows:int, verified:int, reason:?string}
     */
    public function recordApproved(int $tenant, int $taskId, int $approverId, ?string $at = null, bool $moveLevel = true): array
    {
        return $this->write($tenant, $taskId, ['kind' => 'approved', 'actor' => $approverId, 'at' => $at], $moveLevel, false);
    }

    /**
     * The positive rows of the task (all its competencies, or one) become `withdrawn`. Nothing is deleted.
     *
     * @return int rows changed
     */
    public function withdraw(int $tenant, int $taskId, string $note, ?int $competencyId = null): int
    {
        $columns = EvidenceSchema::columns(EvidenceRecorder::TABLE);
        if ($tenant <= 0 || $taskId <= 0 || ! in_array('verification', $columns, true)) {
            return 0;
        }

        $update = ['verification' => 'withdrawn', 'updated_at' => now()];
        if (in_array('applied_note', $columns, true)) {
            $update['applied_note'] = mb_substr($note, 0, 191);
        }
        foreach (['level_allowed', 'rule_key'] as $cleared) {
            if (in_array($cleared, $columns, true)) {
                $update[$cleared] = null;
            }
        }

        return DB::table(EvidenceRecorder::TABLE)
            ->where('sub_institute_id', $tenant)
            ->where('source_type', self::SOURCE)
            ->where('source_id', $taskId)
            ->when($competencyId !== null, fn ($q) => $q->where('competency_id', $competencyId))
            ->whereIn('verification', ['recorded', 'verified'])
            ->update($update);
    }

    /**
     * Bring the evidence in line with what the task IS now: not completed = withdrawn; completed and the newest approval event is an approval = verified (or recorded, when the approver
     * is the assignee); otherwise recorded. Reads the event store for the verifier, never the `approved_by` stamp. $dryRun returns the plan and writes nothing.
     *
     * @return array{rows:int, verified:int, reason:?string, plan:list<array<string, mixed>>}
     */
    public function reconcile(int $tenant, int $taskId, bool $moveLevel = true, bool $dryRun = false): array
    {
        $task = $this->task($tenant, $taskId);
        if ($task === null) {
            return ['rows' => 0, 'verified' => 0, 'reason' => 'task not found in this organisation', 'plan' => []];
        }

        if (strtoupper(trim((string) $task->status)) !== 'COMPLETED') {
            $n = $dryRun ? $this->countPositive($tenant, $taskId) : $this->withdraw($tenant, $taskId, 'The task is not completed.');

            return ['rows' => 0, 'verified' => 0, 'reason' => $n > 0 ? 'withdrew ' . $n . ' row(s): the task is not completed' : 'the task is not completed', 'plan' => []];
        }

        $latest = $this->latestDecision($tenant, $taskId);
        if ($latest !== null && $latest['type'] === 'task.approved' && $latest['actor'] > 0) {
            return $this->write($tenant, $taskId, ['kind' => 'approved', 'actor' => $latest['actor'], 'at' => $latest['at']], $moveLevel, $dryRun);
        }

        return $this->write($tenant, $taskId, ['kind' => 'completed', 'actor' => null], false, $dryRun);
    }

    /* ── the one writer ────────────────────────────────────────────────────── */

    /**
     * @param  array{kind:string, actor:?int, at?:?string}  $how
     * @return array{rows:int, verified:int, reason:?string, plan:list<array<string, mixed>>}
     */
    private function write(int $tenant, int $taskId, array $how, bool $moveLevel, bool $dryRun): array
    {
        $none = fn (string $reason) => ['rows' => 0, 'verified' => 0, 'reason' => $reason, 'plan' => []];

        $task = $this->task($tenant, $taskId);
        if ($task === null) {
            return $none('task not found in this organisation');
        }
        $assignee = (int) $task->task_allocated_to;
        if ($assignee <= 0) {
            return $none('the task is assigned to nobody, so nobody is credited');
        }
        $links = $this->links->active($tenant, $taskId);
        if ($links === []) {
            return $none('the task is not linked to a competency');
        }
        if (! EvidenceSchema::hasTable(EvidenceRecorder::TABLE)) {
            return $none('the evidence table is not there');
        }

        $approving = $how['kind'] === 'approved';
        $approver = (int) ($how['actor'] ?? 0);
        $verified = $approving && $approver > 0 && $approver !== $assignee;
        $when = $this->at($how['at'] ?? null);

        $plan = [];
        $written = 0;
        foreach (array_keys($links) as $competencyId) {
            $existing = DB::table(EvidenceRecorder::TABLE)
                ->where('sub_institute_id', $tenant)->where('user_id', $assignee)->where('source_type', self::SOURCE)->where('source_id', $taskId)->where('competency_id', $competencyId)->first();

            if ($approving) {
                $fact = [
                    'verification' => $verified ? 'verified' : 'recorded',
                    'verified_by' => $verified ? $approver : null,
                    'verified_at' => $verified ? $when : null,
                    'outcome' => 'task_approved',
                    'applied_note' => $verified ? null : ($approver > 0 ? 'Approved by the person themselves, so it is not verified.' : 'The approver is not named, so it is not verified.'),
                ];
            } else {
                if ($existing && in_array($existing->verification ?? 'system', ['verified', 'recorded'], true)) {
                    $plan[] = ['competency_id' => $competencyId, 'action' => 'unchanged', 'verification' => (string) $existing->verification];

                    continue;
                }
                $fact = ['verification' => 'recorded', 'verified_by' => null, 'verified_at' => null, 'outcome' => 'task_completed', 'applied_note' => null];
            }

            $plan[] = [
                'competency_id' => $competencyId,
                'action' => $existing === null ? 'created' : ($this->differs($existing, $fact) ? 'updated' : 'unchanged'),
                'verification' => $fact['verification'],
            ];
            if ($dryRun) {
                continue;
            }

            $row = $fact + [
                'tenant' => $tenant, 'user_id' => $assignee, 'competency_id' => $competencyId, 'source_type' => self::SOURCE, 'source_id' => $taskId, 'task_id' => $taskId,
                'direction' => 'positive',
            ];
            if ($existing === null) {
                $row['recorded_by'] = $how['actor'] ?? null;
            }
            // a row that moved to `recorded` or `verified` carries no leftover decision of an earlier life
            if ($existing !== null && ($existing->verification ?? null) === 'withdrawn') {
                $row += ['level_allowed' => null, 'rule_key' => null];
            }
            $result = $this->evidence->record($row);
            $written += $result['status'] === 'skipped' ? 0 : 1;
        }

        if (! $dryRun && $verified && $moveLevel) {
            foreach (array_keys($links) as $competencyId) {
                $this->decide($tenant, $assignee, $competencyId, $taskId, $approver);
            }
        }

        return ['rows' => $written, 'verified' => $verified ? count($links) : 0, 'reason' => null, 'plan' => $plan];
    }

    /**
     * The level rule for one person and competency after a verified task: count, ask EvidenceRules, write through RatingWriter when it allows a level, and keep the answer - and why -
     * on this task's evidence row so "why is my level 3" has a sentence.
     */
    private function decide(int $tenant, int $userId, int $competencyId, int $taskId, int $verifier): void
    {
        $settings = $this->settings->for($tenant);
        $stats = $this->verifiedStats($tenant, $userId, $competencyId, (int) $settings[EvidenceSettings::TASK_WINDOW_DAYS]);
        $hidden = UsableCompetencies::hiddenIds($tenant, [$competencyId]);

        $decision = EvidenceRules::forTask($settings, [
            'verified_count' => $stats['count'],
            'link_level' => $stats['top'],
            'competency_usable' => $hidden === [],
        ]);

        $held = '';
        if ($decision['level'] !== null) {
            $result = app(RatingWriter::class)->writeCompetency([
                'tenant' => $tenant,
                'user_id' => $userId,
                'competency_id' => $competencyId,
                'rating' => $decision['level'],
                'source' => self::RATING_SOURCE,
                'assessor_id' => $verifier,
                'source_ref_id' => $taskId,
                'note' => sprintf('%d verified task%s within %d days (the latest is task #%d).', $stats['count'], $stats['count'] === 1 ? '' : 's', (int) $settings[EvidenceSettings::TASK_WINDOW_DAYS], $taskId),
                // a task raises; a person lowers
                'allow_lower' => false,
            ]);
            $held = EvidenceRules::heldNote($result['items']);
        }

        $this->evidence->record([
            'tenant' => $tenant,
            'user_id' => $userId,
            'competency_id' => $competencyId,
            'source_type' => self::SOURCE,
            'source_id' => $taskId,
            'level_allowed' => $decision['level'],
            'rule_key' => $decision['rule_key'],
            'applied_note' => EvidenceRules::fit(trim($decision['note'] . ' ' . $held)),
        ]);
    }

    /**
     * Verified, not withdrawn tasks of one person on one competency inside the window, and the highest link level among them.
     *
     * @return array{count:int, top:?int}
     */
    public function verifiedStats(int $tenant, int $userId, int $competencyId, int $windowDays): array
    {
        $since = now()->subDays(max(1, $windowDays))->toDateTimeString();

        $row = DB::table(EvidenceRecorder::TABLE . ' as e')
            ->join('task as t', function ($join) {
                $join->on('t.id', '=', 'e.source_id')->on('t.sub_institute_id', '=', 'e.sub_institute_id')->on('t.task_allocated_to', '=', 'e.user_id');
            })
            ->join(TaskCompetencyLinks::TABLE . ' as l', function ($join) {
                $join->on('l.task_id', '=', 'e.source_id')->on('l.sub_institute_id', '=', 'e.sub_institute_id')->on('l.competency_id', '=', 'e.competency_id');
            })
            ->where('e.sub_institute_id', $tenant)
            ->where('e.user_id', $userId)
            ->where('e.competency_id', $competencyId)
            ->where('e.source_type', self::SOURCE)
            ->where('e.verification', 'verified')
            ->where('e.verified_at', '>=', $since)
            ->whereNull('t.deleted_at')
            ->whereNull('l.deleted_at')
            ->whereRaw("UPPER(COALESCE(t.status, '')) = 'COMPLETED'")
            ->selectRaw('COUNT(DISTINCT e.source_id) as n, MAX(l.level) as top')
            ->first();

        return ['count' => (int) ($row->n ?? 0), 'top' => ($row->top ?? null) !== null ? (int) $row->top : null];
    }

    /**
     * What My capability shows next to each competency: how many of the person's tasks are verified evidence for it and how many are waiting for somebody to check them. Withdrawn rows
     * count for nothing. Empty (never an exception) when the evidence table is not there.
     *
     * @param  list<int>  $competencyIds
     * @return array<int, array{verified:int, awaiting:int, last_verified_at:?string, line:string}>
     */
    public function strengthFor(int $tenant, int $userId, array $competencyIds): array
    {
        if ($tenant <= 0 || $userId <= 0 || $competencyIds === [] || ! EvidenceSchema::hasColumn(EvidenceRecorder::TABLE, 'verification')) {
            return [];
        }

        try {
            $rows = DB::table(EvidenceRecorder::TABLE . ' as e')
                ->join('task as t', function ($join) {
                    $join->on('t.id', '=', 'e.source_id')->on('t.sub_institute_id', '=', 'e.sub_institute_id')->on('t.task_allocated_to', '=', 'e.user_id');
                })
                ->where('e.sub_institute_id', $tenant)
                ->where('e.user_id', $userId)
                ->whereIn('e.competency_id', array_map('intval', $competencyIds))
                ->where('e.source_type', self::SOURCE)
                ->whereIn('e.verification', ['recorded', 'verified'])
                ->whereNull('t.deleted_at')
                ->whereRaw("UPPER(COALESCE(t.status, '')) = 'COMPLETED'")
                ->groupBy('e.competency_id', 'e.verification')
                ->get(['e.competency_id', 'e.verification', DB::raw('COUNT(DISTINCT e.source_id) as n'), DB::raw('MAX(e.verified_at) as last_at')]);
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $cid = (int) $row->competency_id;
            $out[$cid] ??= ['verified' => 0, 'awaiting' => 0, 'last_verified_at' => null, 'line' => ''];
            if ($row->verification === 'verified') {
                $out[$cid]['verified'] = (int) $row->n;
                $out[$cid]['last_verified_at'] = $row->last_at;
            } else {
                $out[$cid]['awaiting'] = (int) $row->n;
            }
        }
        foreach ($out as $cid => $entry) {
            $out[$cid]['line'] = self::line($entry['verified'], $entry['awaiting']);
        }

        return $out;
    }

    /** "3 verified tasks" - the strength line, in the words the screen uses. Empty when there is nothing to say. */
    public static function line(int $verified, int $awaiting): string
    {
        $parts = [];
        if ($verified > 0) {
            $parts[] = $verified . ' verified task' . ($verified === 1 ? '' : 's');
        }
        if ($awaiting > 0) {
            $parts[] = $awaiting . ' completed task' . ($awaiting === 1 ? '' : 's') . ' waiting to be checked';
        }

        return implode(', ', $parts);
    }

    /* ── reading the facts ─────────────────────────────────────────────────── */

    private function task(int $tenant, int $taskId): ?object
    {
        if ($tenant <= 0 || $taskId <= 0) {
            return null;
        }

        return DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id', 'status', 'task_allocated_to', 'sub_institute_id']) ?: null;
    }

    private function countPositive(int $tenant, int $taskId): int
    {
        return (int) DB::table(EvidenceRecorder::TABLE)->where('sub_institute_id', $tenant)->where('source_type', self::SOURCE)->where('source_id', $taskId)->whereIn('verification', ['recorded', 'verified'])->count();
    }

    /**
     * The newest approval-ish event of the task in this organisation: type, who did it and when. The approve route is the only writer of `task.approved`, so its actor is the verifier.
     *
     * @return array{type:string, actor:int, at:string}|null
     */
    private function latestDecision(int $tenant, int $taskId): ?array
    {
        $event = DB::table('g2g_event')
            ->where('sub_institute_id', $tenant)->where('entity_type', 'task')->where('entity_id', $taskId)
            ->whereIn('type', ['task.approved', 'task.rejected', 'task.reopened'])
            ->orderByDesc('id')
            ->first(['type', 'actor_id', 'occurred_at']);

        return $event ? ['type' => (string) $event->type, 'actor' => (int) $event->actor_id, 'at' => substr((string) $event->occurred_at, 0, 19)] : null;
    }

    private function at(?string $at): string
    {
        if ($at === null || trim($at) === '') {
            return now()->toDateTimeString();
        }

        try {
            return \Illuminate\Support\Carbon::parse($at)->toDateTimeString();
        } catch (\Throwable) {
            return now()->toDateTimeString();
        }
    }

    /** Would saving $fact change the stored row? */
    private function differs(object $existing, array $fact): bool
    {
        foreach ($fact as $column => $value) {
            $old = $existing->{$column} ?? null;
            if ($column === 'verified_at' && $old !== null && $value !== null) {
                $old = substr((string) $old, 0, 19);
            }
            if ((string) $old !== (string) $value || ($old === null) !== ($value === null)) {
                return true;
            }
        }

        return false;
    }
}
