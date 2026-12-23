<?php

namespace App\Domain\Automation\Registry\Providers;

use App\Domain\Automation\Approval\ApprovalSteps;
use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\ActionRefused;
use App\Domain\Automation\Registry\ActionResult;
use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\ParamDef;
use App\Domain\Automation\Registry\RetryableActionException;
use App\Domain\Automation\Support\Audit;
use App\Domain\Automation\Support\InternalPath;
use App\Domain\Automation\Support\Utc;
use App\Domain\Crm\Leads\LeadActivity;
use App\Services\TaskManagement\TaskSla;
use App\Services\Tasks\TaskPublisher;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The steps every workflow can use, whatever module it belongs to: tell someone, give someone a task, wait.
 *
 *   notify        an in-app notice (the bell). NEVER mail, SMS or any message outside the product: an in-app notice is the product telling you something in your own
 *                 workspace, and it is the only kind of "tell" a workflow may do.
 *   create_task   a real task in Task Management, through the same TaskPublisher the Add Process screen uses, so it appears in the person's own list.
 *   wait          a durable delay. The engine itself handles it (it must put the whole run to sleep); this entry only lets the builder offer it.
 *
 * Both real actions are idempotent for the step's key, which is what makes a retry, a re-queued run or a crashed worker harmless: the notice is written under ONE
 * recorded event per step and `g2g_notification` refuses a second row for (event, person, channel); the task carries a per-person key that TaskPublisher records.
 */
final class CoreProvider implements AutomationModuleProvider
{
    public function module(): string
    {
        return 'platform';
    }

    public function triggers(): array
    {
        return [];
    }

    public function actions(): array
    {
        return [
            new ActionDef('notify', 'Tell someone', 'platform', 'targets', [
                new ParamDef('to', 'Who to tell', 'target', true),
                new ParamDef('title', 'Title', 'string', true, [], null, 160),
                new ParamDef('body', 'Message', 'text', false, [], null, 1000),
                new ParamDef('link', 'Open this screen (optional)', 'path', false, [], null, 255, null, 'An address inside the product, such as /module/lms. Leave empty for none.'),
            ], fn (ActionContext $c, array $p) => $this->notify($c, $p), 'Sends an in-app notice. It never sends e-mail or SMS.'),

            new ActionDef('create_task', 'Give someone a task', 'platform', 'targets', [
                new ParamDef('to', 'Who gets the task', 'target', true),
                // 191 is the width of `task`.`task_title` (create_task_table migration); TaskPublisher would let 255 through and a strict database would then refuse the row.
                new ParamDef('title', 'Task', 'string', true, [], null, 191),
                new ParamDef('description', 'Details', 'text', false, [], null, 2000),
                new ParamDef('due_in_days', 'Due in (days)', 'number', false, [], 0, 365, 7),
                // The four levels as KEYS (the catalogue is the same for every organisation, so it cannot hold an organisation's own words): "Urgent" is stored as "Urgent" whatever the
                // organisation calls it on screen. At run time `createTask` also reads the organisation's own word for a level and the name of one of its own priorities.
                new ParamDef('priority', 'Priority', 'enum', false, ['Low', 'Medium', 'High', 'Urgent'], null, null, 'Medium'),
            ], fn (ActionContext $c, array $p) => $this->createTask($c, $p), 'Creates a task in Task Management for each person.'),

            // Handled by the run executor like `wait` (the whole run must sleep until a person answers), so the runner is never called. The decision itself is made
            // in the inbox (Approval\ApprovalInbox) by someone the question was put to; see Approval\ApprovalSteps for how the question is stored and re-read.
            new ActionDef('approval', 'Ask someone to approve', 'platform', 'targets', [
                new ParamDef('to', 'Who decides', 'target', true, ApprovalSteps::DECIDER_WORDS, null, null, null, 'One named person, someone\'s manager or department head, or a role (then anyone who holds the role may decide).'),
                new ParamDef('title', 'What they are asked', 'string', true, [], null, 160),
                new ParamDef('body', 'Details', 'text', false, [], null, 1000),
                new ParamDef('remind_after_hours', 'Remind them after (hours)', 'number', false, [], 0, 720, 0, 'Leave 0 for no reminder. A reminder is one in-app notice.'),
                new ParamDef('require_comment', 'A reason is needed to reject', 'bool', false, [], null, null, false),
            ], function () {
                throw new LogicException('`approval` is handled by the run executor and is never called as an action.');
            }, 'Asks a person (or anyone holding a role) to approve or reject. The workflow waits for the answer, with no time limit, and carries on when they approve; a rejection stops it there.'),

            new ActionDef('wait', 'Wait', 'platform', 'targets', [
                new ParamDef('amount', 'For how long', 'number', true, [], 1, 43200),
                new ParamDef('unit', 'Unit', 'enum', false, ['minutes', 'hours', 'days'], null, null, 'hours'),
            ], function () {
                throw new LogicException('`wait` is handled by the run executor and is never called as an action.');
            }, 'Pauses the workflow, then carries on. It can wait up to 30 days.'),
        ];
    }

    /** @param  array<string, mixed>  $p */
    private function notify(ActionContext $c, array $p): ActionResult
    {
        $people = $c->people((string) $p['to']);
        $title = trim((string) ($p['title'] ?? ''));
        $link = trim((string) ($p['link'] ?? ''));
        if ($link !== '' && ! InternalPath::valid($link)) {
            throw new ActionRefused(InternalPath::SENTENCE);
        }

        $key = 'automation:notice:' . $c->idempotencyKey;
        $eventId = Audit::record('automation.notice', $c->tenantId, $c->automationId, $c->runAsUserId, ['run_id' => $c->runId, 'step' => $c->stepKey, 'title' => $title], $key, 'automation_run', $c->runId)
            ?? ((int) DB::table('g2g_event')->where('sub_institute_id', $c->tenantId)->where('idempotency_key', $key)->value('id') ?: null);
        if ($eventId === null) {
            throw new RetryableActionException('The notice could not be recorded just now.');
        }

        foreach ($people as $userId) {
            DB::table('g2g_notification')->insertOrIgnore([
                'sub_institute_id' => $c->tenantId,
                'user_id' => $userId,
                'event_id' => $eventId,
                'event_type' => 'automation.notice',
                'channel' => 'inapp',
                'subject' => mb_substr($title, 0, 255),
                'body' => mb_substr((string) ($p['body'] ?? ''), 0, 2000),
                'action_url' => $link === '' ? null : $link,
                'recipient_reason' => 'workflow',
                'created_at' => Utc::str($c->now),
            ]);
        }

        return new ActionResult(count($people), 'Told ' . count($people) . ' ' . (count($people) === 1 ? 'person' : 'people') . ': "' . mb_substr($title, 0, 80) . '".');
    }

    /** @param  array<string, mixed>  $p */
    private function createTask(ActionContext $c, array $p): ActionResult
    {
        $people = $c->people((string) $p['to']);
        $due = $c->now->addDays(max(0, min(365, (int) ($p['due_in_days'] ?? 7))));
        $syear = LeadActivity::currentSyear($c->tenantId);
        $publisher = new TaskPublisher();
        // Every optional field is read with a fallback: a definition saved before a field existed, or by another road than the builder, must still run.
        // The priority is stored as its KEY: Urgent is Urgent (it used to become Medium here), and the organisation's own word for a level ("P1") or the name of one of its own priorities, which a
        // definition saved by another road may hold, is read the same way. A word that is none of them still runs, as Medium, and the step's result says so instead of doing it silently.
        $asked = trim((string) ($p['priority'] ?? 'Medium'));
        $priority = app(TaskSla::class)->keyForWord($c->tenantId, $asked);
        $unknown = $priority === null ? ' "' . mb_substr($asked, 0, 40) . '" is not a priority of this organisation, so Medium was used.' : '';
        $priority ??= 'Medium';

        foreach ($people as $userId) {
            $publisher->publish(
                title: (string) $p['title'],
                description: trim((string) ($p['description'] ?? '')) !== '' ? (string) $p['description'] : 'Created by a workflow.',
                dueDate: $due,
                assigneeId: $userId,
                allocatedBy: $c->runAsUserId,
                subInstituteId: $c->tenantId,
                syear: (int) $syear,
                idempotencyKey: sha1($c->idempotencyKey . ':' . $userId),
                priority: $priority,
            );
        }

        return new ActionResult(count($people), 'Created ' . count($people) . ' ' . (count($people) === 1 ? 'task' : 'tasks') . ', due ' . $due->format('j M Y') . '.' . $unknown);
    }
}
