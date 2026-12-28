<?php

namespace App\Services\TaskManagement;

use App\Domain\Crm\Support\TicketStatusLedger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The one writer of a task that stands for work held in another module (a support
 * ticket, a CRM follow-up, a CRM record somebody was assigned). See
 * Docs/task-integration/CONTRACT.md.
 *
 *  - One `task` row per source record, joined by `task_links`; the unique key on
 *    (tenant, source_type, source_id) is what makes a retry, a double click or a race
 *    harmless: the second caller finds the first caller's task.
 *  - The `task` row is inserted directly, like TaskPublisher does. It is NOT created through
 *    LegacyTaskController, which notifies the assignee and fires the n8n webhook: nothing here
 *    sends anything.
 *  - Status moves across the link through the OTHER side's own writer (TaskStatusWriter for
 *    a task, TicketStatusLedger for a ticket), never by writing the column, so history rows,
 *    events and service-contract hours stay right. A change is only written when the mapped
 *    value differs, which is what stops the two sides from ping-ponging.
 */
class LinkedTaskService
{
    public const TICKET = 'ticket';

    public const EVENT = 'calendar_event';

    /** A step of a running process (Docs/platform-services/process-builder/CONTRACT.md section 4). Handled here by hand, NOT by an entry in config/task_link_sources.php: the CRM mirror sweeps that whole registry. */
    public const PROCESS_STEP = 'process_step';

    /**
     * An onboarding task of Talent Management > Onboarding that has an owner (finish run of 24 Dec 2026, decision D1). Handled here by hand, like PROCESS_STEP: NOT an entry in
     * config/task_link_sources.php (the CRM mirror sweeps that whole registry). `source_id` is `talent_onboarding_tasks.id`; the onboarding task also keeps the task's id in its own
     * `task_id` column, which is what the status hook below reads (it works with the linked-task switch off). The writer is App\Services\Talent\OnboardingTaskLinker.
     */
    public const ONBOARDING_TASK = 'onboarding_task';

    /** Set while this service itself is moving a task's status, so the status hook does not echo it back. */
    private static bool $applyingFromSource = false;

    /** @var array<string,bool> */
    private static array $tableKnown = [];

    /** @var array<int,object>|null the calendar events of the page being described (id => its linked record), set only while describeMany() runs */
    private static ?array $eventLinks = null;

    /** @var array<int,object>|null the process steps of the page being described (run step id => its run and process), set only while describeMany() runs */
    private static ?array $processLinks = null;

    public static function enabled(): bool
    {
        if (! (bool) config('task_links.enabled', false)) {
            return false;
        }

        $key = DB::getDefaultConnection();

        return self::$tableKnown[$key] ??= Schema::hasTable('task_links');
    }

    public static function forgetTableCache(): void
    {
        self::$tableKnown = [];
    }

    // ── Ongoing responsibilities (CONTRACT C9) ───────────────────────────────────

    /** 'ongoing' for a responsibility (the organization owner), 'action' for everything else. Read from the registry key `nature`; the key `kind` already means record/ticket/event there. */
    public static function nature(?string $type): string
    {
        return $type !== null && (string) config("task_link_sources.{$type}.nature", 'action') === 'ongoing' ? 'ongoing' : 'action';
    }

    /** @return list<string> the source types whose task is an ongoing responsibility */
    public static function ongoingTypes(): array
    {
        $types = [];
        foreach ((array) config('task_link_sources', []) as $type => $entry) {
            if (is_array($entry) && ($entry['nature'] ?? 'action') === 'ongoing') {
                $types[] = (string) $type;
            }
        }

        return $types;
    }

    /** Days between the day a record is assigned and the due date its task gets when the record has no real date (CONTRACT D12, owner's decision of 9 Dec 2026). */
    public static function graceDays(?string $type): int
    {
        $own = $type === null ? null : config("task_link_sources.{$type}.grace_days");

        return max(0, (int) ($own ?? config('task_links.grace_days', 3)));
    }

    public function isOngoing(int $tenantId, int $taskId): bool
    {
        $link = $this->linkForTask($tenantId, $taskId);

        return $link !== null && self::nature((string) $link->source_type) === 'ongoing';
    }

    /**
     * The sentence to show when somebody tries to do to an ongoing responsibility what only an action may take: complete it, give it a date,
     * ask for more time, put it in a project, delete it. Null = no objection (not ongoing, or the switch is off). Every writer asks this BEFORE
     * its first write, so a refusal never arrives after a partial save.
     *
     * @param  'complete'|'date'|'extension'|'project'|'delete'|'dependency'|'recurrence'  $what
     */
    public function ongoingRefusal(int $tenantId, int $taskId, string $what): ?string
    {
        // A step of a running process may have its own reasons to refuse (a decision needs its outcome chosen in the process; a step is not deleted or repeated by hand).
        $process = $this->processRefusal($tenantId, $taskId, $what);
        if ($process !== null) {
            return $process;
        }

        if (! $this->isOngoing($tenantId, $taskId)) {
            return null;
        }

        return match ($what) {
            'complete' => 'This is an ongoing responsibility. It ends when the organization has a different owner, or none.',
            'date' => 'This is an ongoing responsibility, so it has no due date.',
            'extension' => 'This is an ongoing responsibility with no due date, so there is nothing to extend.',
            'project' => 'This is an ongoing responsibility. It belongs to the customer, not to a project.',
            'delete' => 'This is an ongoing responsibility. Change the organization\'s owner instead.',
            'dependency' => 'This is an ongoing responsibility. It cannot wait for other work or hold it up.',
            'recurrence' => 'This is an ongoing responsibility. It continues by itself, so it does not repeat.',
            default => 'This is an ongoing responsibility.',
        };
    }

    /**
     * A task that stands for a ticket or a CRM record cannot be made to repeat: every copy would be an ordinary task with the record's text in it, that nobody keeps in step
     * (the copies are not linked, stay with the previous holder when the record moves, and are counted as extra work). The follow-up repeats on the record (a calendar event
     * series), where each occurrence is its own task. An ongoing responsibility never repeats at all.
     */
    public function recurrenceRefusal(int $tenantId, int $taskId): ?string
    {
        $ongoing = $this->ongoingRefusal($tenantId, $taskId, 'recurrence');
        if ($ongoing !== null) {
            return $ongoing;
        }

        $link = $this->linkForTask($tenantId, $taskId);
        if (! $link) {
            return null;
        }

        $label = strtolower($this->describeLink($tenantId, (string) $link->source_type, (int) $link->source_id)['label']);
        $article = preg_match('/^[aeiou]/i', $label) ? 'an' : 'a';

        return "This task comes from {$article} {$label}. Repeat the follow-up on the record instead, so every repeat is a task of its own.";
    }

    /**
     * SQL that is true for a task that is NOT an ongoing responsibility, for the readers that count "work": a count of active, due, overdue or
     * completed tasks must not include something that can never be finished. '1 = 1' while linked tasks are off, so a host without the table is untouched.
     */
    public static function notOngoingSql(string $taskAlias = 't'): string
    {
        $types = self::ongoingTypes();
        if ($types === [] || ! self::enabled()) {
            return '1 = 1';
        }

        $in = implode(', ', array_map(fn (string $t) => "'" . str_replace("'", '', $t) . "'", $types));

        return "NOT EXISTS (SELECT 1 FROM task_links tlo WHERE tlo.task_id = {$taskAlias}.id AND tlo.sub_institute_id = {$taskAlias}.sub_institute_id AND tlo.source_type IN ({$in}))";
    }

    /** Query-builder form of notOngoingSql(). @param  \Illuminate\Database\Query\Builder  $query */
    public static function whereNotOngoing($query, string $taskAlias = 't'): void
    {
        $sql = self::notOngoingSql($taskAlias);
        if ($sql !== '1 = 1') {
            $query->whereRaw($sql);
        }
    }

    /**
     * SQL that is true when a task may be shown to this viewer in a tenant-wide reader (the Dashboard list, the plain task list, search, the report engine).
     *
     * An UNLINKED task keeps today's behaviour (true). A task that stands for a CRM record or a ticket carries that record's text in its description, and a person
     * who has no right to the CRM menu must not learn it by reading the task: so a linked task is shown only to the rule `MyTasksController::show` already uses
     * (the assignee, the person who gave it, the assignee's direct manager, anyone when it is on a project) or to a TASK_PRIVILEGED viewer. A task whose
     * `visibility` is PRIVATE is shown only to the assignee and to a privileged viewer. '1 = 1' while linked tasks are off.
     */
    public static function visibleToSql(string $taskAlias, int $viewerId, bool $privileged): string
    {
        if ($privileged || ! self::enabled()) {
            return '1 = 1';
        }

        $a = $taskAlias;
        $v = $viewerId;

        return "(NOT EXISTS (SELECT 1 FROM task_links tlv WHERE tlv.task_id = {$a}.id AND tlv.sub_institute_id = {$a}.sub_institute_id)"
            . " OR ({$a}.task_allocated_to = {$v})"
            . " OR (UPPER(COALESCE({$a}.visibility, '')) <> 'PRIVATE' AND ("
            . "{$a}.task_allocated = {$v}"
            . " OR {$a}.task_allocated_to IN (SELECT vu.id FROM tbluser vu WHERE vu.employee_id = {$v} AND vu.sub_institute_id = {$a}.sub_institute_id AND vu.status = 1 AND vu.deleted_at IS NULL)"
            . " OR EXISTS (SELECT 1 FROM task_management_project_tasks vpt WHERE vpt.task_id = {$a}.id)"
            . ')))';
    }

    /** Query-builder form of visibleToSql(). @param  \Illuminate\Database\Query\Builder  $query */
    public static function whereVisibleTo($query, string $taskAlias, int $viewerId, bool $privileged): void
    {
        $sql = self::visibleToSql($taskAlias, $viewerId, $privileged);
        if ($sql !== '1 = 1') {
            $query->whereRaw($sql);
        }
    }

    // ── Status vocabulary ────────────────────────────────────────────────────────

    /** 'open' | 'hold' | 'done' - the three things a task status can mean to a source record. */
    public static function bucket(?string $taskStatus): string
    {
        return match (strtoupper(trim((string) $taskStatus))) {
            'COMPLETED' => 'done',
            'ON HOLD' => 'hold',
            default => 'open',
        };
    }

    /** The task status a ticket status stands for. Free text: anything not recognised is open work. */
    public static function ticketToTaskStatus(?string $ticketStatus): string
    {
        return match (strtolower(trim((string) $ticketStatus))) {
            'closed' => 'COMPLETED',
            'wait for response' => 'ON HOLD',
            default => 'PENDING',
        };
    }

    public static function taskToTicketStatus(?string $taskStatus): string
    {
        return match (self::bucket($taskStatus)) {
            'done' => 'Closed',
            'hold' => 'Wait For Response',
            default => 'Open',
        };
    }

    /** Ticket priorities are Normal / High / Urgent; a task's are the tenant's own (system: High, Medium, Low). */
    public static function ticketToTaskPriority(?string $ticketPriority): string
    {
        return match (strtolower(trim((string) $ticketPriority))) {
            'urgent', 'high' => 'High',
            'low' => 'Low',
            default => 'Medium',
        };
    }

    /**
     * What a ticket gives its task. The ticket owns title, description and priority; the task adds nothing of its own, so
     * the customer, product, severity and category travel in the description where the assignee will read them.
     *
     * @return array<string,mixed>
     */
    public static function ticketFields(object $ticket): array
    {
        $details = array_filter([
            'Ticket' => $ticket->ticket_no ?? null,
            'Organization' => $ticket->organization_name ?? null,
            'Contact' => ($ticket->contact_name ?? '') !== '' ? $ticket->contact_name : null,
            'Product' => $ticket->product_name ?? null,
            'Severity' => $ticket->severity ?? null,
            'Category' => $ticket->category ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $detailLines = implode("\n", array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($details), $details));
        $body = trim((string) ($ticket->description ?? ''));

        return [
            'title' => trim(($ticket->ticket_no ? "[{$ticket->ticket_no}] " : '') . (string) $ticket->title),
            'description' => trim($body . ($body !== '' && $detailLines !== '' ? "\n\n" : '') . $detailLines),
            'priority' => self::ticketToTaskPriority($ticket->priority ?? null),
            'status' => self::ticketToTaskStatus($ticket->status ?? null),
        ];
    }

    // ── Reading links ────────────────────────────────────────────────────────────

    public function find(int $tenantId, string $type, int $sourceId): ?object
    {
        if (! self::enabled()) {
            return null;
        }

        return DB::table('task_links')
            ->where('sub_institute_id', $tenantId)->where('source_type', $type)->where('source_id', $sourceId)
            ->first();
    }

    public function linkForTask(int $tenantId, int $taskId): ?object
    {
        if (! self::enabled()) {
            return null;
        }

        return DB::table('task_links')
            ->where('sub_institute_id', $tenantId)->where('task_id', $taskId)
            ->first();
    }

    /**
     * What a task screen shows to say "this came from there", and where it opens.
     *
     * @return array{type: string, id: int, label: string, url: ?string, kind: string}|null
     */
    public function describe(int $tenantId, int $taskId): ?array
    {
        $link = $this->linkForTask($tenantId, $taskId);
        if (! $link) {
            return null;
        }

        return $this->describeLink($tenantId, (string) $link->source_type, (int) $link->source_id);
    }

    /**
     * describe() for a page of tasks in one query. Tasks with no link are simply absent.
     *
     * @param  list<int>  $taskIds
     * @return array<int, array{type: string, id: int, label: string, url: ?string}>
     */
    public function describeMany(int $tenantId, array $taskIds): array
    {
        if ($taskIds === [] || ! self::enabled()) {
            return [];
        }

        $out = [];
        $links = DB::table('task_links')->where('sub_institute_id', $tenantId)->whereIn('task_id', $taskIds)->get(['task_id', 'source_type', 'source_id']);

        // A page of calendar-event tasks must not cost one query per row: read every event's own link in one query, and let describeTarget() use it.
        $eventIds = $links->where('source_type', self::EVENT)->pluck('source_id')->map(fn ($v) => (int) $v)->all();
        self::$eventLinks = $eventIds === [] ? null : DB::table('task_management_calendar_events')
            ->where('sub_institute_id', $tenantId)->whereIn('id', $eventIds)
            ->get(['id', 'linked_type', 'linked_id'])->keyBy('id')->all();

        // The same for a page of process-step tasks: one query for every step's run and process name.
        $stepIds = $links->where('source_type', self::PROCESS_STEP)->pluck('source_id')->map(fn ($v) => (int) $v)->all();
        self::$processLinks = $stepIds === [] ? null : $this->processStepRows($tenantId, $stepIds);

        try {
            foreach ($links as $link) {
                $out[(int) $link->task_id] = $this->describeLink($tenantId, (string) $link->source_type, (int) $link->source_id);
            }
        } finally {
            self::$eventLinks = null;
            self::$processLinks = null;
        }

        return $out;
    }

    /**
     * The live task that stands for one record, as that record's OWN screen shows it (a ticket's task card, chain effort W6): enough to say "this is task 12, Pending, due the 14th, with Asha"
     * and to open it. Null when there is none: linked tasks are off, the record has no task (a closed ticket has none by design), or its task was deleted.
     *
     * No description: it carries the record's own text, and the person reading it already holds the record. `canOpen` is the rule every reader of tasks uses (visibleToSql): the assignee, the
     * person who gave it, the assignee's manager, anyone when the task is on a project, a privileged viewer; a PRIVATE task only its assignee and a privileged viewer. A task the viewer may not
     * open is still reported (title, status, who), because the record shows it; only `canOpen` is false, and opening it would answer 404.
     *
     * @return array{id: int, title: string, status: string, priority: ?string, due: ?string, assignee: ?string, canOpen: bool}|null
     */
    public function taskForSource(int $tenantId, string $type, int $sourceId, int $viewerId, bool $privileged): ?array
    {
        if (! self::enabled()) {
            return null;
        }

        $row = DB::table('task_links as l')
            ->join('task as t', fn ($join) => $join->on('t.id', '=', 'l.task_id')->on('t.sub_institute_id', '=', 'l.sub_institute_id'))
            ->leftJoin('tbluser as assignee', fn ($join) => $join->on('assignee.id', '=', 't.task_allocated_to')->on('assignee.sub_institute_id', '=', 't.sub_institute_id'))
            ->where('l.sub_institute_id', $tenantId)->where('l.source_type', $type)->where('l.source_id', $sourceId)
            ->whereNull('t.deleted_at')
            ->first([
                't.id', 't.task_title', 't.status', 't.task_type', 't.task_date', 'assignee.first_name', 'assignee.last_name',
                DB::raw('CASE WHEN ' . self::visibleToSql('t', $viewerId, $privileged) . ' THEN 1 ELSE 0 END AS can_open'),
            ]);

        if (! $row) {
            return null;
        }

        $assignee = trim(((string) ($row->first_name ?? '')) . ' ' . ((string) ($row->last_name ?? '')));
        $priority = trim((string) ($row->task_type ?? ''));

        return [
            'id' => (int) $row->id,
            'title' => (string) $row->task_title,
            'status' => (string) ($row->status ?: 'PENDING'),
            'priority' => $priority !== '' ? $priority : null,
            'due' => $row->task_date ? substr((string) $row->task_date, 0, 10) : null,
            'assignee' => $assignee !== '' ? $assignee : null,
            'canOpen' => (int) $row->can_open === 1,
        ];
    }

    /**
     * A task that stands for a record in another module takes its assignee from that record (CONTRACT C2). Changing the assignee on the
     * TASK would leave the record naming one person and the task another, and the next change to the record would quietly undo it. So
     * the change is refused here, with the sentence to show, instead of being half-applied. Null = no objection (not linked, switch
     * off, or the assignee is not changing).
     */
    public function assigneeChangeRefusal(int $tenantId, int $taskId, int $newAssigneeId): ?string
    {
        $link = $this->linkForTask($tenantId, $taskId);
        if (! $link) {
            return null;
        }

        $current = (int) DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->value('task_allocated_to');
        if ($current === $newAssigneeId) {
            return null;
        }

        if ((string) $link->source_type === self::PROCESS_STEP) {
            return 'This task is a step of a process. Change who does it in the process, and the task follows.';
        }

        $from = strtolower($this->describeLink($tenantId, (string) $link->source_type, (int) $link->source_id)['label']);

        $article = preg_match('/^[aeiou]/i', $from) ? 'an' : 'a';

        return "This task comes from {$article} {$from}. Change who it is assigned to there, and the task follows.";
    }

    /**
     * The same idea for the fields the RECORD owns (title, description, priority where the record has one, the date where the record has a real one,
     * and a calendar event's time of day). An edit of one of them on the TASK is accepted, shown, and then quietly written back by the next sweep, so the
     * person loses their change without being told. Refuse it up front with the reason. Only a field whose value actually DIFFERS is refused: a form that
     * sends the whole task back unchanged passes.
     *
     * @param  array<string,mixed>  $columns  the task columns about to be written (task_title, task_description, task_type, task_date, time_start, time_end); absent = not being changed
     */
    public function sourceOwnedRefusal(int $tenantId, int $taskId, array $columns): ?string
    {
        $link = $this->linkForTask($tenantId, $taskId);
        if (! $link) {
            return null;
        }

        $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->first();
        if (! $task) {
            return null;
        }

        $type = (string) $link->source_type;
        $config = (array) config("task_link_sources.{$type}", []);
        // Line endings are not a change: a browser textarea hands back LF for text that was stored with CRLF.
        $text = fn ($v) => trim(str_replace("\r\n", "\n", (string) ($v ?? '')));
        $differs = [];

        if (array_key_exists('task_title', $columns) && $text($columns['task_title']) !== $text($task->task_title)) {
            $differs[] = 'title';
        }
        if (array_key_exists('task_description', $columns) && $text($columns['task_description']) !== $text($task->task_description)) {
            $differs[] = 'description';
        }
        if (($type === self::TICKET || ! empty($config['priority'])) && array_key_exists('task_type', $columns) && strcasecmp($text($columns['task_type']), $text($task->task_type)) !== 0) {
            $differs[] = 'priority';
        }
        if (array_key_exists('task_date', $columns) && substr($text($columns['task_date']), 0, 10) !== substr($text($task->task_date), 0, 10) && $this->sourceOwnsDate($type, (int) $link->source_id, $config)) {
            $differs[] = 'date';
        }
        if ($type === self::EVENT) {
            foreach (['time_start', 'time_end'] as $column) {
                if (array_key_exists($column, $columns) && substr($text($columns[$column]), 0, 5) !== substr($text($task->{$column}), 0, 5)) {
                    $differs[] = 'time';
                    break;
                }
            }
        }

        if ($differs === []) {
            return null;
        }

        $label = strtolower($this->describeLink($tenantId, $type, (int) $link->source_id)['label']);
        $article = preg_match('/^[aeiou]/i', $label) ? 'an' : 'a';
        $names = count($differs) > 1 ? implode(', ', array_slice($differs, 0, -1)) . ' and ' . end($differs) : $differs[0];

        $many = count($differs) > 1;

        return "The {$names} of this task " . ($many ? 'come' : 'comes') . " from {$article} {$label}. Change " . ($many ? 'them' : 'it') . ' there, and the task follows.';
    }

    /** A calendar event always owns the date; another record only when it holds a real one. */
    private function sourceOwnsDate(string $type, int $sourceId, array $config): bool
    {
        if ($type === self::EVENT) {
            return true;
        }
        if (empty($config['due']) || empty($config['table'])) {
            return false;
        }

        try {
            $row = DB::table((string) $config['table'])->where('id', $sourceId)->first((array) $config['due']);
        } catch (\Throwable) {
            return false;
        }

        foreach ((array) $row as $value) {
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * `kind` is 'ongoing' or 'action' and comes from the LINK's own type: a follow-up event on an organization displays the organization's
     * label and address (describeTarget) but is still an action, so the kind is never taken from the record that is displayed.
     *
     * @return array{type: string, id: int, label: string, url: ?string, kind: string}
     */
    public function describeLink(int $tenantId, string $type, int $sourceId): array
    {
        return $this->describeTarget($tenantId, $type, $sourceId) + ['kind' => self::nature($type)];
    }

    /** @return array{type: string, id: int, label: string, url: ?string} */
    private function describeTarget(int $tenantId, string $type, int $sourceId): array
    {
        // No query: a page of tasks is described in one go, and the onboarding centre is one screen for every journey.
        if ($type === self::ONBOARDING_TASK) {
            return ['type' => $type, 'id' => $sourceId, 'label' => 'Onboarding task', 'url' => '/module/talent-management/onboarding'];
        }

        if ($type === self::PROCESS_STEP) {
            $row = self::$processLinks !== null
                ? (self::$processLinks[$sourceId] ?? null)
                : ($this->processStepRows($tenantId, [$sourceId])[$sourceId] ?? null);

            return $row
                ? ['type' => $type, 'id' => $sourceId, 'label' => 'Process: ' . $row->run_name, 'url' => '/platform-services/add-process/runs/' . (int) $row->run_id]
                : ['type' => $type, 'id' => $sourceId, 'label' => 'Process step', 'url' => null];
        }

        if ($type === self::TICKET) {
            return ['type' => $type, 'id' => $sourceId, 'label' => 'Support ticket', 'url' => "/module/crm/support/tickets/{$sourceId}"];
        }

        if ($type === self::EVENT) {
            $event = self::$eventLinks !== null
                ? (self::$eventLinks[$sourceId] ?? null)
                : DB::table('task_management_calendar_events')
                    ->where('id', $sourceId)->where('sub_institute_id', $tenantId)
                    ->first(['linked_type', 'linked_id']);

            if ($event && $event->linked_type && $event->linked_id) {
                $record = $this->describeTarget($tenantId, strtolower((string) $event->linked_type), (int) $event->linked_id);
                $record['label'] = 'CRM follow-up on ' . strtolower($record['label']);

                return $record;
            }

            return ['type' => $type, 'id' => $sourceId, 'label' => 'Calendar event', 'url' => '/module/task-management/task-calendar'];
        }

        // An email opens on the record it is attached to (a lead's Emails tab), not on a page of its own.
        if ($type === 'email') {
            $link = DB::table('crm_email_links')->where('email_id', $sourceId)->where('sub_institute_id', $tenantId)->orderBy('id')->first(['linked_type', 'linked_id']);
            if ($link && $link->linked_type && $link->linked_id) {
                $record = $this->describeTarget($tenantId, strtolower((string) $link->linked_type), (int) $link->linked_id);

                return ['type' => $type, 'id' => $sourceId, 'label' => 'Email on ' . strtolower($record['label']), 'url' => $record['url']];
            }

            return ['type' => $type, 'id' => $sourceId, 'label' => 'Email', 'url' => null];
        }

        // Every other CRM record: the label and address template come from config/task_link_sources.php.
        $config = (array) config("task_link_sources.{$type}", []);
        $addressId = $sourceId;
        // Some records open on another record's page (an organisation account opens the CRM organisation it is linked to): `url_column` names the
        // column of the source row that holds that id. No value, no address: the task simply has no link.
        if (! empty($config['url_column']) && ! empty($config['table'])) {
            $addressId = DB::table((string) $config['table'])
                ->where('id', $sourceId)
                ->where((string) ($config['tenant'] ?? 'sub_institute_id'), $tenantId)
                ->value((string) $config['url_column']);
        }
        $url = isset($config['url']) && $addressId ? str_replace('{id}', (string) $addressId, (string) $config['url']) : null;

        return ['type' => $type, 'id' => $sourceId, 'label' => (string) ($config['label'] ?? ucfirst(str_replace('_', ' ', $type))), 'url' => $url];
    }

    // ── Writing ──────────────────────────────────────────────────────────────────

    /**
     * Create the task for a source record, or return the one that already exists.
     *
     * $fields: title (required), description, due_date (Y-m-d), priority, time_start, time_end, status (a canonical task status).
     * $syear is the request context's school year, never the calendar year (a wrong value makes the row invisible in My Tasks).
     *
     * @param  array<string,mixed>  $fields
     * @return array{task_id: int, created: bool}
     */
    public function ensure(int $tenantId, string $syear, string $type, int $sourceId, int $assigneeId, int $actorId, array $fields): array
    {
        $existing = $this->find($tenantId, $type, $sourceId);
        if ($existing) {
            // A person picking up a ticket whose old task was deleted must get a live task, not the dead one's id. Only a caller that asks (`revive`) replaces the link: the
            // mirror never does, because a person who deleted a task from a record has told us they do not want it back.
            $dead = ! empty($fields['revive'])
                && ! DB::table('task')->where('id', $existing->task_id)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->exists();
            if (! $dead) {
                return ['task_id' => (int) $existing->task_id, 'created' => false];
            }
            DB::table('task_links')->where('id', $existing->id)->delete();
        }

        try {
            return DB::transaction(function () use ($tenantId, $syear, $type, $sourceId, $assigneeId, $actorId, $fields) {
                $now = now();
                $status = strtoupper((string) ($fields['status'] ?? 'PENDING'));

                $row = [
                    'task_title' => mb_substr((string) $fields['title'], 0, 255),
                    'task_description' => isset($fields['description']) && $fields['description'] !== '' ? mb_substr((string) $fields['description'], 0, 65535) : null,
                    // An ongoing responsibility has NO date (CONTRACT C9): a made-up one would put it on the calendar and make it overdue tomorrow.
                    'task_date' => self::nature($type) === 'ongoing' ? null : ($fields['due_date'] ?? $now->copy()->addDays(self::graceDays($type))->toDateString()),
                    'time_start' => $fields['time_start'] ?? null,
                    'time_end' => $fields['time_end'] ?? null,
                    'task_type' => $fields['priority'] ?? 'Medium',
                    'status' => $status,
                    'status_label' => null,
                    'task_allocated' => $actorId,
                    'task_allocated_to' => $assigneeId,
                    'sub_institute_id' => $tenantId,
                    'SYEAR' => $syear,
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                // PRIVATE stays PRIVATE: a private follow-up must not become a public task. Only written when given, so a host's schema is touched only when it matters.
                if (! empty($fields['visibility'])) {
                    $row['visibility'] = (string) $fields['visibility'];
                }

                $taskId = (int) DB::table('task')->insertGetId($row);

                DB::table('task_links')->insert([
                    'sub_institute_id' => $tenantId,
                    'task_id' => $taskId,
                    'source_type' => $type,
                    'source_id' => $sourceId,
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return ['task_id' => $taskId, 'created' => true];
            });
        } catch (QueryException $e) {
            // Somebody else linked this record between our read and our insert: the unique key did its job.
            if ($this->isDuplicateKey($e) && ($winner = $this->find($tenantId, $type, $sourceId))) {
                return ['task_id' => (int) $winner->task_id, 'created' => false];
            }

            throw $e;
        }
    }

    /**
     * Bring an existing linked task in line with its source record: the assignee follows the record, and
     * the fields the SOURCE owns (title, description, priority, and the due date when it has a real one) are
     * rewritten. A completed task is never moved to another person. Returns the names of the fields that changed.
     *
     * @param  array<string,mixed>  $fields   same keys as ensure(), plus 'owns_due_date' (bool)
     * @return list<string>
     */
    public function syncFromSource(int $tenantId, int $taskId, int $assigneeId, int $actorId, array $fields): array
    {
        $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first();
        if (! $task) {
            return [];
        }

        $changed = [];
        $update = [];

        $completed = strtoupper((string) $task->status) === 'COMPLETED';

        if ($assigneeId > 0 && (int) $task->task_allocated_to !== $assigneeId && ! $completed) {
            $update['task_allocated_to'] = $assigneeId;
            $changed[] = 'assignee';
        }
        foreach (['title' => 'task_title', 'description' => 'task_description'] as $key => $column) {
            if (array_key_exists($key, $fields)) {
                $value = $key === 'title' ? mb_substr((string) $fields[$key], 0, 255) : ($fields[$key] === '' ? null : mb_substr((string) $fields[$key], 0, 65535));
                if ($value !== $task->{$column}) {
                    $update[$column] = $value;
                    $changed[] = $key;
                }
            }
        }
        if (isset($fields['priority']) && (string) $fields['priority'] !== (string) $task->task_type) {
            $update['task_type'] = $fields['priority'];
            $changed[] = 'priority';
        }
        if (! empty($fields['owns_due_date']) && isset($fields['due_date']) && (string) $fields['due_date'] !== (string) $task->task_date) {
            $update['task_date'] = $fields['due_date'];
            $changed[] = 'due_date';
        }
        // A source that owns the date (a calendar event) owns the time of day too: a rescheduled meeting must reach its task.
        if (! empty($fields['owns_due_date']) && (array_key_exists('time_start', $fields) || array_key_exists('time_end', $fields))) {
            $start = $fields['time_start'] ?? null;
            $end = $fields['time_end'] ?? null;
            if ($this->sameClock($start, $task->time_start) === false || $this->sameClock($end, $task->time_end) === false) {
                $update['time_start'] = $start;
                $update['time_end'] = $end;
                $changed[] = 'time';
            }
        }

        // The school year follows the person into the next year: a responsibility stamped once would drop out of My Tasks at rollover and never come back. Only when asked (`restamp_syear`).
        if (! empty($fields['restamp_syear']) && (string) $fields['restamp_syear'] !== (string) $task->SYEAR) {
            $update['SYEAR'] = (string) $fields['restamp_syear'];
            $changed[] = 'syear';
        }
        // A PRIVATE calendar event stays PRIVATE on its task (and becomes public again with it).
        if (array_key_exists('visibility', $fields) && (string) ($fields['visibility'] ?? '') !== (string) ($task->visibility ?? '')) {
            $update['visibility'] = $fields['visibility'] ?: null;
            $changed[] = 'visibility';
        }

        if ($update !== []) {
            // A finished task keeps its finish time: "completed this month" is keyed on updated_at, and a text change from the record is not a new completion.
            DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->update($completed ? $update : $update + ['updated_by' => $actorId, 'updated_at' => now()]);
        }

        if (isset($fields['status']) && self::bucket((string) $fields['status']) !== self::bucket((string) $task->status)) {
            $this->moveTaskStatus($taskId, (string) $fields['status'], $tenantId, $actorId);
            $changed[] = 'status';
        }

        return $changed;
    }

    /**
     * Move a task's status because its SOURCE changed. The status hook is told to stay quiet.
     *
     * `$byPerson` is for a source that is the place a PERSON did the work (the run view of a process): the echo guard is still set, but the change is written as
     * the person's own, so the task's approval chain and the competency evidence apply exactly as if they had pressed Done in My Tasks.
     */
    public function moveTaskStatus(int $taskId, string $status, int $tenantId, int $actorId, bool $byPerson = false): void
    {
        self::$applyingFromSource = true;
        try {
            // from_source (the default): the record decided this, not a person. No approval chain, no capability evidence, shown as approved (nobody did work to review).
            app(TaskStatusWriter::class)->moveTo($taskId, $status, $tenantId, $actorId, $byPerson
                ? ['remarks' => 'Completed in the process', 'from_source' => false]
                : ['remarks' => 'Updated from the linked record', 'from_source' => true]);
        } finally {
            self::$applyingFromSource = false;
        }
    }

    /**
     * Called by TaskStatusWriter after a real status change: carry it to the source record through that
     * record's own writer. Does nothing for an unlinked task, for a record type that has no matching status, when the
     * source already agrees, or when the change itself came from the source.
     */
    public function onTaskStatusChanged(int $tenantId, int $taskId, string $newStatus, int $actorId): void
    {
        if (self::$applyingFromSource) {
            return;
        }

        // A step of a running process finishing advances its run. Looked up by the run step's own `task_id`, NOT through task_links, so it works while the
        // linked-task switch is off. Fail open: whatever happens in there, the task's own status change has already been written and stays.
        $this->notifyProcessEngine($tenantId, $taskId, $newStatus, $actorId);

        // An onboarding task mirrored as this task finishes (or is reopened) with it. Looked up by the onboarding task's own `task_id`, NOT through task_links, for the same reason as above.
        $this->notifyOnboarding($tenantId, $taskId, $newStatus, $actorId);

        if (! self::enabled()) {
            return;
        }

        $link = $this->linkForTask($tenantId, $taskId);
        if (! $link) {
            return;
        }

        if ($link->source_type === self::TICKET) {
            $ticket = DB::table('crm_tickets')->where('id', $link->source_id)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['status']);
            if (! $ticket || self::bucket(self::ticketToTaskStatus($ticket->status)) === self::bucket($newStatus)) {
                return;
            }
            TicketStatusLedger::change($tenantId, (int) $link->source_id, self::taskToTicketStatus($newStatus), $actorId);

            return;
        }

        if ($link->source_type === self::EVENT) {
            $event = DB::table('task_management_calendar_events')->where('id', $link->source_id)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['status']);
            if (! $event || $event->status === 'Cancelled') {
                return;
            }
            $bucket = self::bucket($newStatus);
            // ON HOLD means nothing to a calendar event; only finished / not finished does.
            $target = $bucket === 'done' ? 'Held' : ($bucket === 'open' ? 'Planned' : null);
            if ($target !== null && $event->status !== $target) {
                DB::table('task_management_calendar_events')->where('id', $link->source_id)->update(['status' => $target, 'updated_by' => $actorId, 'updated_at' => now()]);
            }
        }
    }

    // ── Process steps (Docs/platform-services/process-builder/CONTRACT.md section 4) ─────────────────

    /**
     * The run and process name of these run steps, in one query: what a task screen shows ("Process: New joiner onboarding") and where it opens.
     *
     * @param  list<int>  $stepIds
     * @return array<int,object> run step id => {step_id, run_id, run_name}
     */
    private function processStepRows(int $tenantId, array $stepIds): array
    {
        if ($stepIds === []) {
            return [];
        }

        try {
            return DB::table('department_process_run_steps as rs')
                ->join('department_process_runs as r', 'r.id', '=', 'rs.run_id')
                ->where('rs.sub_institute_id', $tenantId)->whereIn('rs.id', $stepIds)
                ->get(['rs.id as step_id', 'r.id as run_id', 'r.name as run_name'])
                ->map(function ($row) {
                    $row->run_name = trim((string) $row->run_name) !== '' ? (string) $row->run_name : 'process';

                    return $row;
                })
                ->keyBy('step_id')->all();
        } catch (\Throwable) {
            return [];   // a host without the process tables simply has no process steps to describe
        }
    }

    /** The process engine's own reason to refuse a thing on a step's task (null = no objection). Fail open: a fault in there never blocks a status change or a delete. */
    private function processRefusal(int $tenantId, int $taskId, string $what): ?string
    {
        if (self::$applyingFromSource) {
            return null;   // the engine itself is moving this task
        }

        $engine = \App\Domain\Process\Engine\ProcessRunEngine::class;
        if (! class_exists($engine)) {
            return null;
        }

        try {
            return app($engine)->refusalFor($tenantId, $taskId, $what);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Tell the process engine a task changed status. Fail open (see onTaskStatusChanged). */
    private function notifyProcessEngine(int $tenantId, int $taskId, string $newStatus, int $actorId): void
    {
        $engine = \App\Domain\Process\Engine\ProcessRunEngine::class;
        if (! class_exists($engine)) {
            return;
        }

        try {
            app($engine)->onTaskStatusChanged($tenantId, $taskId, $newStatus, $actorId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Tell the onboarding linker a task changed status. Fail open (see onTaskStatusChanged): the task's own change is already written and stays. */
    private function notifyOnboarding(int $tenantId, int $taskId, string $newStatus, int $actorId): void
    {
        try {
            app(\App\Services\Talent\OnboardingTaskLinker::class)->onTaskStatusChanged($tenantId, $taskId, $newStatus, $actorId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** "10:00", "10:00:00" and null: the same time of day compares equal whatever the column or the source writes. */
    private function sameClock(?string $a, ?string $b): bool
    {
        $norm = fn (?string $t) => $t === null || $t === '' ? null : substr($t, 0, 5);

        return $norm($a) === $norm($b);
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        $message = $e->getMessage();

        return (string) $e->getCode() === '23000'
            || str_contains($message, 'Duplicate entry')
            || str_contains($message, 'UNIQUE constraint failed');
    }
}
