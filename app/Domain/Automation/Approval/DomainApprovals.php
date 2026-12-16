<?php

namespace App\Domain\Automation\Approval;

use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Service\RunPresenter;
use App\Domain\Automation\Support\InternalPath;
use App\Domain\Automation\Support\Utc;
use App\Services\Leave\LeaveApprovalWorkflow;
use App\Services\Platform\ApprovalEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What is waiting for ME in the OLD approval engines, read only (Stage B, S6): leave, offers, requisitions and the other declared points, so that "My approvals"
 * shows everything an approver has to decide in one place.
 *
 * ── WHAT THIS IS, AND WHAT IT IS NOT ────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * It LISTS. It never decides, never writes, never changes a row, and every item says `can_answer: false`: the answer is given where the old engine's own screen
 * takes it (`open_url`), through that domain's own controller, with that controller's own checks. Nothing here replaces or widens one of them.
 *
 * ── WHOSE ROWS ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Two sources, and in each only what the OLD engine itself says the caller may decide:
 *
 *   (a) `g2g_platform_approval_steps`, every flow EXCEPT `automation.approval` (those are the new workflow engine's own questions, which ApprovalInbox lists with a
 *       way to answer them): status `pending`, this organisation, and ApprovalEngine::roleMayDecide, unchanged and called on the row itself.
 *   (b) `hrms_leave_approval_steps`: status `pending`, this organisation, and LeaveApprovalWorkflow::roleMayDecide, unchanged (it is public, so it is called, not
 *       copied: its role aliasing, `hr` meaning both HR keys, and its escalation rule are not reproduced here and cannot drift from it).
 *
 * The SQL narrows to the rows addressed to the caller (so a person with a few items is not made to read a whole organisation's queue), and the old engine's own rule
 * then has the last word on every row. The narrowing is a superset of that rule by construction, and a test pins that the two agree for every role.
 *
 * A row of another organisation is never read: every query carries the caller's organisation. Rows are not "found" or "forbidden": they are simply not there.
 *
 * ── WHEN A ROW IS STILL OPEN ────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   - Platform rows: the ROW's own status, and nothing else. Every domain closes its steps through the engine (a decision settles the row, a rejection skips the
 *     rest, a withdrawal calls closeOpenSteps), so the row is the engine's single record of "still waiting"; reading the domain record's status as well would make
 *     this list disagree with the engine, and would need one more rule per domain that the next domain forgets.
 *   - Leave: the leave request's OWN status must still be `pending` and the request not deleted. The leave module keeps steps beside a request that was
 *     withdrawn or decided by another route, and its own escalation sweep reads exactly this join (LeaveApprovalWorkflow::escalateOverdue, F-135); a pending step of
 *     a closed request is a leftover, not work.
 *
 * ── ORDER AND SIZE ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Oldest-waiting first, newest LAST (when the step became pending; the step's creation when it was never stamped), ties by row id. At most 200: the 200 that have
 * waited longest. A person with more has a worklist that no inbox page serves, and says so by being full.
 */
final class DomainApprovals
{
    private const LIMIT = 200;

    public function __construct(
        private readonly ?ApprovalEngine $engine = null,
        private readonly ?LeaveApprovalWorkflow $leave = null,
        private readonly ?DomainApprovalPoints $points = null,
    ) {
    }

    private function engine(): ApprovalEngine
    {
        return $this->engine ?? app(ApprovalEngine::class);
    }

    private function leave(): LeaveApprovalWorkflow
    {
        return $this->leave ?? app(LeaveApprovalWorkflow::class);
    }

    private function points(): DomainApprovalPoints
    {
        return $this->points ?? new DomainApprovalPoints();
    }

    /**
     * @return list<array{key: string, kind: string, id: int, title: string, body: string, workflow: array{id: null, name: string}, run_id: null, asked_at: ?array{utc: string, label: string},
     *     reminded: bool, escalated: bool, require_comment: bool, about: ?string, can_answer: false, open_url: ?string}>
     */
    public function for(Caller $by): array
    {
        // Nobody with no role may decide anything, in either engine (roleMayDecide says so too); there is nothing to read.
        if ($by->role === null) {
            return [];
        }

        $waiting = array_merge($this->pointRows($by), $this->leaveRows($by));
        usort($waiting, fn (array $a, array $b) => [$a['since'], (int) $a['row']->id, $a['kind']] <=> [$b['since'], (int) $b['row']->id, $b['kind']]);
        $waiting = array_slice($waiting, 0, self::LIMIT);

        $zone = (new RunPresenter(ProviderRegistry::shared()))->zone($by->tenantId);
        $described = $this->describeAll($waiting, $by->tenantId);

        $authority = null;   // the leave module's gate, asked at most once per list and only when a leave or attendance item is met
        $items = [];
        foreach ($waiting as $entry) {
            $row = $entry['row'];
            $flow = $entry['flow'];
            $subject = $entry['subject'];
            $facts = $described[$entry['kind']][$flow][$subject] ?? null;
            $person = $facts['person_id'] ?? null;

            if (DomainApprovalPoints::usesLeaveGate($flow)) {
                // Leave and attendance corrections are decided through the leave module's gate, and each refusal of it means the item is not waiting for this person:
                // no `approve_leave` in their role's row of the matrix; the person it is about is outside the role's scope (a Team or Department role sees only its own people);
                // or it is their own request ("You cannot decide your own leave request"). Where the person it is about cannot be read, scope cannot be judged and the item
                // stays: the old screen's own check has the last word, and an item must not vanish because a name could not be read.
                $authority ??= new LeaveDecisionAuthority($by->tenantId, $by->userId);
                if (! $authority->mayDecide() || ($person !== null && ! $authority->covers($person))) {
                    continue;
                }
                if ($person === $by->userId) {
                    continue;
                }
            }

            $since = $entry['since'] > 0 ? CarbonImmutable::createFromTimestampUTC($entry['since']) : null;
            $step = DomainApprovalPoints::stepLabel($row);
            $url = DomainApprovalPoints::openUrl($flow);

            $items[] = [
                'key' => ($entry['kind'] === 'leave' ? 'leave:' : 'point:') . (int) $row->id,
                'kind' => $entry['kind'] === 'leave' ? 'leave' : 'approval',
                'id' => (int) $row->id,
                'title' => $facts['title'] ?? DomainApprovalPoints::label($flow) . ' #' . $subject,
                'body' => trim(($facts['body'] ?? '') . ($step !== '' ? ' Step: ' . $step . '.' : '')),
                'workflow' => ['id' => null, 'name' => DomainApprovalPoints::label($flow)],
                'run_id' => null,
                'asked_at' => $since === null ? null : ['utc' => $since->format('Y-m-d\TH:i:s\Z'), 'label' => $this->label($since, $zone)],
                'reminded' => $row->reminded_at !== null,
                'escalated' => $row->escalated_at !== null,
                'require_comment' => ! empty($row->require_comment),
                'about' => $facts['about'] ?? null,
                'can_answer' => false,
                'open_url' => $url !== null && InternalPath::valid($url) ? $url : null,
            ];
        }

        return $items;
    }

    // ─── the two sources ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<array{kind: string, flow: string, subject: int, since: int, row: object}> */
    private function pointRows(Caller $by): array
    {
        $query = DB::table(ApprovalSteps::TABLE)
            ->where('sub_institute_id', $by->tenantId)
            ->where('status', 'pending')
            ->where('flow_key', '!=', ApprovalSteps::FLOW_KEY);

        // An administrator may decide every row of the organisation (roleMayDecide); anyone else only what is put to them, to their role, or escalated to their role.
        if (! $by->isAdministrator()) {
            $query->where(function ($w) use ($by) {
                $w->where('approver_user_id', $by->userId)->orWhere('approver_role', $by->role)->orWhere('escalated_to', $by->role);
            });
        }

        $rows = [];
        foreach ($query->orderByRaw('COALESCE(pending_since, created_at)')->orderBy('id')->lazy(self::LIMIT) as $row) {
            if (! $this->engine()->roleMayDecide((array) $row, $by->role, $by->userId)) {
                continue;
            }
            $rows[] = ['kind' => 'approval', 'flow' => (string) $row->flow_key, 'subject' => (int) $row->subject_id, 'since' => $this->since($row), 'row' => $row];
            if (count($rows) >= self::LIMIT) {
                break;
            }
        }

        return $rows;
    }

    /** @return list<array{kind: string, flow: string, subject: int, since: int, row: object}> */
    private function leaveRows(Caller $by): array
    {
        $query = DB::table('hrms_leave_approval_steps as s')
            ->join('hrms_emp_leaves as l', 'l.id', '=', 's.leave_id')
            ->where('s.sub_institute_id', $by->tenantId)
            ->where('l.sub_institute_id', $by->tenantId)
            ->where('s.status', 'pending')
            ->where('l.status', 'pending')
            ->whereNull('l.deleted_at');

        if (! $by->isAdministrator()) {
            // A step is the caller's by its role as the leave module spells it (`hr` for both HR keys) or as a platform chain stores it (`hr_manager`), by name, or by escalation.
            $accepts = array_values(array_filter(array_unique([$by->role, LeaveApprovalWorkflow::chainRoleFor($by->role)])));
            $query->where(function ($w) use ($by, $accepts) {
                $w->where('s.approver_user_id', $by->userId)->orWhereIn('s.approver_role', $accepts)->orWhereIn('s.escalated_to', $accepts);
            });
        }

        $rows = [];
        foreach ($query->select('s.*')->orderByRaw('COALESCE(s.pending_since, s.created_at)')->orderBy('s.id')->lazy(self::LIMIT) as $row) {
            if (! $this->leave()->roleMayDecide((array) $row, $by->role, $by->userId)) {
                continue;
            }
            $rows[] = ['kind' => 'leave', 'flow' => DomainApprovalPoints::LEAVE, 'subject' => (int) $row->leave_id, 'since' => $this->since($row), 'row' => $row];
            if (count($rows) >= self::LIMIT) {
                break;
            }
        }

        return $rows;
    }

    // ─── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What each waiting row is about, one read per point (not one per row).
     *
     * @param  list<array{kind: string, flow: string, subject: int, since: int, row: object}>  $waiting
     * @return array<string, array<string, array<int, array{title: string, body: string, about: ?string, person_id: ?int}>>>  kind => flow key => subject id => facts (the kind
     *                                                                                                                              keeps a leave id from being read as a platform subject id)
     */
    private function describeAll(array $waiting, int $tenant): array
    {
        $grouped = [];
        foreach ($waiting as $entry) {
            $type = $entry['kind'] === 'leave' ? null : (string) $entry['row']->subject_type;
            $grouped[$entry['kind']][$entry['flow']][$type ?? ''][] = $entry['subject'];
        }

        $out = [];
        foreach ($grouped as $kind => $byFlow) {
            foreach ($byFlow as $flow => $byType) {
                foreach ($byType as $type => $ids) {
                    $out[$kind][$flow] = ($out[$kind][$flow] ?? []) + $this->points()->describe($flow, $type === '' ? null : (string) $type, $ids, $tenant);
                }
            }
        }

        return $out;
    }

    /** When the step became the person's to decide, as an instant: the stamp, or the step's creation when it was never stamped; 0 when neither is readable. */
    private function since(object $row): int
    {
        try {
            $at = Utc::parse((string) ($row->pending_since ?? $row->created_at ?? ''));
        } catch (Throwable) {
            $at = null;
        }

        return $at === null ? 0 : $at->getTimestamp();
    }

    /** The same wording ApprovalInbox gives a time: "Tue 15 Dec 2026, 4:00 PM (Asia/Kolkata)", in the organisation's own zone. */
    private function label(CarbonImmutable $at, string $zone): string
    {
        try {
            $local = $at->setTimezone($zone);
        } catch (Throwable) {
            $local = $at;
        }

        return $local->format('D j M Y, g:i A') . ' (' . $zone . ')';
    }
}
