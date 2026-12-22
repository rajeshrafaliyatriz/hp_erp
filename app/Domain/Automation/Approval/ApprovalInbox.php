<?php

namespace App\Domain\Automation\Approval;

use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Service\AutomationConflict;
use App\Domain\Automation\Service\AutomationInvalid;
use App\Domain\Automation\Service\AutomationNotFound;
use App\Domain\Automation\Service\RunPresenter;
use App\Domain\Automation\Support\Audit;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Template;
use App\Domain\Automation\Support\Utc;
use App\Services\Platform\ApprovalEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What is waiting for ME, and my answer to it (Stage B, S1).
 *
 * ── WHO MAY SEE AND DECIDE ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The routes are gated by the right to open the "My approvals" screen (a menu row, opt-in per role like every Platform Services screen). That right says "you may
 * look at this page"; it does not say WHICH questions are yours. That is decided per question, by the OLD engine's own rule, unchanged:
 * ApprovalEngine::roleMayDecide (an administrator always may; a question put to a named person only that person; a question put to a role, anyone holding it;
 * an escalated question also the role it was escalated to). A question that is not yours is "not found", exactly like another organisation's: whoever may not
 * decide it must not learn that it exists.
 *
 * The inbox lists ONLY questions of this organisation whose run is still waiting. The decision is ApprovalEngine::recordDecision, which claims the question with a
 * compare-and-set, so two people deciding at once is one decision and one "somebody has already decided".
 */
final class ApprovalInbox
{
    public function __construct(private readonly ?ApprovalEngine $engine = null)
    {
    }

    private function engine(): ApprovalEngine
    {
        return $this->engine ?? app(ApprovalEngine::class);
    }

    /** The most a person is shown: the page is a worklist, and a person with more has a worklist that no inbox page serves. */
    private const LIMIT = 200;

    /**
     * Everything that waits for the caller, oldest first: the workflows' questions (answered HERE) and, read-only, what waits in the older engines (leave, offers,
     * requisitions ...: answered on the screen each item links to). Each item says which with `kind` and `can_answer`, and carries a `key` that is unique on the page
     * (ids of different kinds can be the same number).
     *
     * The workflows' questions come first in the page's 200 places: they are the ones answered here, so a pile of old leave steps must never push one off the page.
     * The older engines fill what is left. If they cannot be read (a table that is missing on one host, a database error), the page still shows the questions it can and
     * SAYS so with `older_unavailable`, because a list that is quietly missing rows looks exactly like a list with nothing to do.
     *
     * @return array{items: list<array<string, mixed>>, total: int, zone: string, now: string, older_unavailable: bool}
     */
    public function for(Caller $by): array
    {
        $zone = (new RunPresenter(ProviderRegistry::shared()))->zone($by->tenantId);
        $rows = DB::table(ApprovalSteps::TABLE . ' as a')
            ->join(Tables::STEP . ' as s', 's.id', '=', 'a.subject_id')
            ->join(Tables::RUN . ' as r', 'r.id', '=', 's.run_id')
            ->join(Tables::AUTOMATION . ' as w', 'w.id', '=', 'r.automation_id')
            ->join(Tables::VERSION . ' as v', 'v.id', '=', 'r.version_id')
            ->where('a.subject_type', ApprovalSteps::SUBJECT_TYPE)
            ->where('a.flow_key', ApprovalSteps::FLOW_KEY)
            ->where('a.status', 'pending')
            ->where('a.sub_institute_id', $by->tenantId)
            ->where('r.sub_institute_id', $by->tenantId)
            ->where('r.status', Status::RUN_WAITING)
            ->orderBy('a.pending_since')->orderBy('a.id')
            ->limit(500)
            ->get(['a.*', 's.step_key as the_step_key', 'r.id as the_run_id', 'r.context as the_context', 'r.subject_user_id as the_subject', 'w.id as the_automation_id',
                'w.name as the_automation_name', 'w.owner_user_id as the_owner', 'v.definition as the_definition']);

        $items = [];
        foreach ($rows as $row) {
            if (! $this->engine()->roleMayDecide((array) $row, $by->role, $by->userId)) {
                continue;
            }
            $items[] = $this->present($row, $zone);
            if (count($items) >= self::LIMIT) {
                break;
            }
        }

        [$older, $olderUnavailable] = $this->older($by, self::LIMIT - count($items));
        $items = array_merge($items, $older);
        // Oldest-waiting first, like each source on its own; one with no known time goes last; a tie is settled by the key, so the order never changes between two reads.
        usort($items, fn (array $a, array $b) => [$a['asked_at']['utc'] ?? '9999', $a['key']] <=> [$b['asked_at']['utc'] ?? '9999', $b['key']]);

        return ['items' => $items, 'total' => count($items), 'zone' => $zone, 'now' => gmdate('Y-m-d\TH:i:s\Z'), 'older_unavailable' => $olderUnavailable];
    }

    /**
     * What waits in the older engines, at most `$room` of it (the longest-waiting first), and whether it could be read at all.
     *
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function older(Caller $by, int $room): array
    {
        if ($room <= 0) {
            return [[], false];
        }

        try {
            return [array_slice((new DomainApprovals($this->engine))->for($by), 0, $room), false];
        } catch (Throwable $e) {
            // A read-only add-on must not take down the questions that CAN be answered; the failure is logged and the page is told.
            Log::warning('automation.inbox_older_unavailable', ['tenant' => $by->tenantId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return [[], true];
        }
    }

    /**
     * Approve or reject one question.
     *
     * @return array{id: int, decision: string, run_id: int, message: string}
     *
     * @throws AutomationNotFound  not found, or not put to this person
     * @throws AutomationInvalid   a decision that is neither approve nor reject, or a rejection without the reason that was asked for
     * @throws AutomationConflict  somebody else decided first, or the run is no longer waiting
     */
    public function decide(Caller $by, int $id, string $decision, ?string $comment): array
    {
        $row = DB::table(ApprovalSteps::TABLE)->where('id', $id)->where('sub_institute_id', $by->tenantId)
            ->where('flow_key', ApprovalSteps::FLOW_KEY)->where('subject_type', ApprovalSteps::SUBJECT_TYPE)->first();
        $step = $row === null ? null : DB::table(Tables::STEP)->where('id', $row->subject_id)->first();
        $run = $step === null ? null : DB::table(Tables::RUN)->where('id', $step->run_id)->where('sub_institute_id', $by->tenantId)->first();

        // Not found, and not put to this person, look the same on purpose.
        if ($row === null || $run === null || ! $this->engine()->roleMayDecide((array) $row, $by->role, $by->userId)) {
            throw new AutomationNotFound('That request was not found.');
        }
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw new AutomationInvalid(['decision' => 'Choose approve or reject.']);
        }
        $comment = $comment === null ? null : mb_substr(trim($comment), 0, 255);
        if ($decision === 'rejected' && ! empty($row->require_comment) && ($comment === null || $comment === '')) {
            throw new AutomationInvalid(['comment' => 'Say why, so the person who started this knows.']);
        }
        if ($row->status !== 'pending' || $run->status !== Status::RUN_WAITING) {
            throw new AutomationConflict('This request is no longer waiting for a decision.');
        }

        $result = $this->engine()->recordDecision(ApprovalSteps::SUBJECT_TYPE, (int) $row->subject_id, (array) $row, $decision, ['user_id' => $by->userId], $comment);
        if (! empty($result['conflict'])) {
            throw new AutomationConflict('Somebody has already decided this.');
        }

        // The decision wakes the run now: it carries on (or stops) within the minute, it does not wait for its next look.
        $now = Utc::str(Utc::now());
        DB::table(Tables::RUN)->where('id', $run->id)->where('status', Status::RUN_WAITING)->update(['wake_at' => $now, 'updated_at' => $now]);

        Audit::record('automation.approval_decided', $by->tenantId, (int) $run->automation_id, $by->userId,
            ['run_id' => (int) $run->id, 'step' => (string) $step->step_key, 'decision' => $decision], 'automation:approval:decided:' . $row->id, 'automation_run', (int) $run->id);

        return ['id' => (int) $row->id, 'decision' => $decision, 'run_id' => (int) $run->id, 'message' => $decision === 'approved' ? 'Approved. The workflow carries on.' : 'Rejected. The workflow stops there.'];
    }

    // ─── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function present(object $row, string $zone): array
    {
        $step = [];
        foreach ((array) (json_decode((string) $row->the_definition, true)['steps'] ?? []) as $candidate) {
            if (($candidate['key'] ?? null) === $row->the_step_key) {
                $step = (array) ($candidate['params'] ?? []);
            }
        }
        $facts = $this->facts($row);
        $since = Utc::parse((string) $row->pending_since);

        return [
            'key' => 'wf:' . (int) $row->id,
            'kind' => 'workflow',
            'id' => (int) $row->id,
            'title' => $this->say((string) ($step['title'] ?? $row->step_name), $facts),
            'body' => $this->say((string) ($step['body'] ?? ''), $facts),
            'workflow' => ['id' => (int) $row->the_automation_id, 'name' => (string) $row->the_automation_name],
            'run_id' => (int) $row->the_run_id,
            'asked_at' => $since === null ? null : ['utc' => $since->format('Y-m-d\TH:i:s\Z'), 'label' => $this->label($since, $zone)],
            'reminded' => $row->reminded_at !== null,
            'escalated' => $row->escalated_at !== null,
            'require_comment' => ! empty($row->require_comment),
            'about' => $facts['subject_name'] !== '' ? $facts['subject_name'] : null,
            // Answered HERE: the two buttons are drawn, and the answer goes to decide().
            'can_answer' => true,
            'open_url' => null,
        ];
    }

    /** What a `{{word}}` in the title or the details may name: the facts the trigger supplied, and the two names. @return array<string, mixed> */
    private function facts(object $row): array
    {
        $stored = json_decode((string) $row->the_context, true);
        $facts = is_array($stored['facts'] ?? null) ? $stored['facts'] : [];
        $names = DB::table('tbluser')->whereIn('id', array_filter([(int) $row->the_owner, (int) ($row->the_subject ?? 0)]))->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name))]);

        return $facts + ['owner_name' => $names[(int) $row->the_owner] ?? '', 'subject_name' => $names[(int) ($row->the_subject ?? 0)] ?? ''];
    }

    /** @param  array<string, mixed>  $facts */
    private function say(string $text, array $facts): string
    {
        try {
            return Template::render($text, $facts);
        } catch (Throwable) {
            return $text;
        }
    }

    private function label(\Carbon\CarbonImmutable $at, string $zone): string
    {
        try {
            $local = $at->setTimezone($zone);
        } catch (Throwable) {
            $local = $at;
        }

        return $local->format('D j M Y, g:i A') . ' (' . $zone . ')';
    }
}
