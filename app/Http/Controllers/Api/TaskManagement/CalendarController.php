<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\CalendarEventWriter;
use App\Services\TaskManagement\CalendarFeedService;
use App\Services\TaskManagement\CalendarIcsService;
use App\Services\TaskManagement\CalendarRecurrenceService;
use App\Services\TaskManagement\LinkedTaskService;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The Task Calendar: a merged read-model over tasks/events/milestones/
 * checkpoints (CalendarFeedService), plus the write path for the one new
 * entity this module introduces — a genuine "Event" (meeting/call), kept
 * deliberately separate from `task`. See CalendarEventWriter's docblock for
 * why.
 *
 * Permission shape mirrors WorkspaceController exactly, for consistency
 * across the module: creating/viewing is open to any authenticated tenant
 * member (route ungated); editing your own event needs no privileged
 * ability either, checked here the same way WorkspaceController::canEditTask
 * does; DELETING is privileged-only (`task.delete`) even for your own event —
 * that already-established house rule (no employee route anywhere deletes a
 * task outright, only WorkspaceController/LegacyTaskController's privileged
 * routes do) is kept rather than carved out an exception for events.
 */
class CalendarController extends Controller
{
    use ResolvesTaskContext;

    public function __construct(
        private readonly CalendarEventWriter $writer,
        private readonly CalendarFeedService $feed,
        private readonly CalendarRecurrenceService $recurrence,
        private readonly CalendarIcsService $ics,
    ) {
    }

    public function index(Request $request)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'from' => 'required|date',
            'to' => 'required|date|after_or_equal:from',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $entries = $this->feed->range(
            (string) $request->input('from'),
            (string) $request->input('to'),
            $context['user_id'],
            $context['sub_institute_id'],
            $context['syear']
        );

        // The organization owner's ongoing responsibilities have no date, so they are never in `entries` (a day cell) and are not in the .ics export (which reads the feed alone):
        // they come beside it, for the list next to the grid (CONTRACT C10.2).
        $ongoing = $this->feed->ongoing($context['user_id'], $context['sub_institute_id'], $context['syear']);

        return $this->ok('Calendar entries retrieved successfully.', ['entries' => $entries, 'ongoing' => $ongoing]);
    }

    public function storeEvent(Request $request)
    {
        $this->maybeDefaultCrmSyear($request);

        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), $this->eventRules());
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        if ($request->filled('linked_type')
            && !$this->linkedTargetExists($context, (string) $request->input('linked_type'), (int) $request->input('linked_id'))) {
            return $this->fail('The linked record was not found.', 422);
        }

        // Any tenant member may set their own calendar's owner; setting
        // someone else's requires the same elevated tier WorkspaceController
        // leans on everywhere else in this module.
        $ownerId = $request->filled('owner_id') ? $request->integer('owner_id') : $context['user_id'];
        if ($ownerId !== $context['user_id'] && !SubjectAuthority::userSatisfies($context['user_id'], SubjectAuthority::TASK_PRIVILEGED)) {
            return $this->fail('You can only create events on your own calendar.', 403);
        }

        $result = $this->writer->create(
            $this->eventAttributes($request) + ['owner_id' => $ownerId],
            $context['sub_institute_id'],
            $context['syear'],
            $context['user_id']
        );

        if (!$result['ok']) {
            return $this->fail($result['reason'], 422);
        }

        return $this->ok('Event created successfully.', ['id' => (string) $result['id']], 201);
    }

    public function show(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }

        return $this->ok('Event retrieved successfully.', $this->resource($event));
    }

    public function update(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }

        if (!$this->canEdit($context, $event)) {
            return $this->fail('You can only edit events you own.', 403);
        }

        $validator = Validator::make($request->all(), $this->eventRules(true));
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        if ($request->filled('linked_type')
            && !$this->linkedTargetExists($context, (string) $request->input('linked_type'), (int) $request->input('linked_id'))) {
            return $this->fail('The linked record was not found.', 422);
        }

        $result = $this->writer->update(
            $id,
            $this->eventAttributes($request, true),
            $context['sub_institute_id'],
            $context['syear'],
            $context['user_id']
        );

        if (!$result['ok']) {
            return $this->fail($result['reason'], 422);
        }

        $fresh = $this->findTenantEvent($context, $id);

        return $this->ok('Event updated successfully.', $this->resource($fresh));
    }

    public function reschedule(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }

        if (!$this->canEdit($context, $event)) {
            return $this->fail('You can only reschedule events you own.', 403);
        }

        $validator = Validator::make($request->all(), [
            'start_at' => 'required|date',
            'end_at' => 'required|date|after_or_equal:start_at',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $result = $this->writer->reschedule(
            $id,
            (string) $request->input('start_at'),
            (string) $request->input('end_at'),
            $context['sub_institute_id'],
            $context['syear'],
            $context['user_id']
        );

        if (!$result['ok']) {
            return $this->fail($result['reason'], 422);
        }

        return $this->ok('Event rescheduled successfully.');
    }

    /**
     * DELETE is privileged-only, even for your own event — see class
     * docblock. `scope` defaults to 'all' (today's whole-event behaviour);
     * pass 'this'/'this_and_future' when the event is part of a recurring
     * series and the caller resolved a scope choice from the user.
     */
    public function destroy(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $scope = $request->input('scope', 'all');
        if (!in_array($scope, ['this', 'this_and_future', 'all'], true)) {
            return $this->fail('scope must be this, this_and_future, or all.', 422);
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }

        $result = $this->recurrence->deleteScoped(
            'EVENT', $id, $scope, $context['sub_institute_id'], $context['syear'], $context['user_id']
        );

        return $result['ok']
            ? $this->ok('Event deleted successfully.', ['deleted_count' => count($result['deleted_ids'])])
            : $this->fail($result['reason'], 404);
    }

    public function recurrenceShow(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $anchorId = $this->seriesAnchorEventId($id);
        $row = DB::table('task_management_calendar_recurrences')
            ->where('entry_type', 'EVENT')->where('entry_id', $anchorId)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->first();

        return $this->ok('Recurrence retrieved successfully.', [
            'recurrence' => $row ? $this->recurrenceResource($row, $id) : null,
        ]);
    }

    public function recurrenceUpsert(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }
        if (!$this->canEdit($context, $event)) {
            return $this->fail('You can only set recurrence on events you own.', 403);
        }

        $validator = Validator::make($request->all(), [
            'frequency' => 'required|in:daily,weekly,monthly',
            'interval' => 'nullable|integer|min:1|max:52',
            'until' => 'nullable|date',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $result = $this->recurrence->materialize(
            'EVENT', $id,
            [
                'frequency' => $request->input('frequency'),
                'interval' => (int) $request->input('interval', 1),
                'until' => $request->input('until'),
            ],
            $context['sub_institute_id'], $context['syear'], $context['user_id']
        );

        if (!$result['ok']) {
            return $this->fail($result['reason'], 422);
        }

        $row = DB::table('task_management_calendar_recurrences')->where('id', $result['recurrence_id'])->first();

        return $this->ok('Recurrence saved.', [
            'recurrence' => $this->recurrenceResource($row, $id),
            'created_count' => count($result['created_entry_ids']),
        ]);
    }

    public function recurrenceDestroy(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }
        if (!$this->canEdit($context, $event)) {
            return $this->fail('You can only remove recurrence from events you own.', 403);
        }

        $result = $this->recurrence->deleteScoped(
            'EVENT', $id, 'all', $context['sub_institute_id'], $context['syear'], $context['user_id']
        );

        return $result['ok']
            ? $this->ok('Recurrence removed.', ['deleted_count' => count($result['deleted_ids'])])
            : $this->fail('No recurrence on this event.', 404);
    }

    /** Single-event .ics — the email-invite attachment shape. */
    public function exportEventIcs(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $ics = $this->ics->exportEvent($id, $context['sub_institute_id'], $context['syear']);
        if ($ics === null) {
            return $this->fail('Event not found.', 404);
        }

        return $this->icsDownload($ics, "event-{$id}.ics");
    }

    /**
     * A date range — tasks and events both, respecting the SAME visibility
     * rules as the on-screen feed (CalendarFeedService), so an export can
     * never leak more than the calendar already shows this viewer.
     */
    public function exportRangeIcs(Request $request)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $entries = $this->feed->range(
            (string) $request->input('from'), (string) $request->input('to'),
            $context['user_id'], $context['sub_institute_id'], $context['syear']
        );

        return $this->icsDownload($this->ics->exportEntries($entries), 'calendar-export.ics');
    }

    public function importIcs(Request $request)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), ['file' => 'required|file|max:5120']);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $contents = file_get_contents($request->file('file')->getRealPath());
        $result = $this->ics->import($contents, $context['sub_institute_id'], $context['syear'], $context['user_id'], $context['user_id']);

        return $this->ok(
            "Imported {$result['imported']} event(s), skipped {$result['skipped']}.",
            $result
        );
    }

    /**
     * One record's own slice of the calendar (CRM Activities/Calendar gap) —
     * every Event linked to this Lead/Contact/Organization/Opportunity/
     * Ticket, listed without pulling a whole date-range feed the way
     * `index()` does. Tenant-scoped only (`sub_institute_id`), deliberately
     * NOT also scoped by `syear` the way `findTenantEvent()` is: CRM records
     * have no academic-year concept, and a record's activity history is not
     * expected to reset every year the way a task-management syear-scoped
     * view does elsewhere in this module.
     */
    public function linkedEvents(Request $request, string $linkedType, int $linkedId)
    {
        // Same syear carve-out as storeEvent()'s maybeDefaultCrmSyear(), but
        // keyed off the ROUTE's own {linkedType} segment rather than a
        // `linked_type` request field - this endpoint has no such field, the
        // type is the URL path itself. CRM callers (crm-schedule-tab.tsx)
        // never send syear, since none of the 5 CRM entities have one.
        if (trim((string) $request->input('syear')) === ''
            && in_array(strtoupper($linkedType), ['LEAD', 'CONTACT', 'ORGANIZATION', 'OPPORTUNITY', 'TICKET'], true)) {
            $request->merge(['syear' => (string) now()->year]);
        }

        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        // `include=people` (S18): a company's schedule can also list the events linked to the live people of that company, each tagged with personId / personName.
        // The people are read in ONE query, tenant scoped (an id of another tenant's company finds none), so the number of queries does not depend on how many people there are.
        $people = strtoupper($linkedType) === 'ORGANIZATION' && \App\Domain\Crm\Contacts\CompanyPeople::wanted($request)
            ? \App\Domain\Crm\Contacts\CompanyPeople::of((int) $context['sub_institute_id'], $linkedId)
            : null;

        $query = DB::table('task_management_calendar_events')
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->orderBy('start_at');

        if ($people === null) {
            $query->where('linked_type', strtoupper($linkedType))->where('linked_id', $linkedId);
        } else {
            $query->where(function ($q) use ($linkedType, $linkedId, $people) {
                $q->where(fn ($own) => $own->where('linked_type', strtoupper($linkedType))->where('linked_id', $linkedId));
                if ($people !== []) {
                    $q->orWhere(fn ($person) => $person->where('linked_type', 'CONTACT')->whereIn('linked_id', array_keys($people)));
                }
            });
        }

        // A PRIVATE event belongs to its owner and to a privileged viewer: this tab must not list it to anybody else (the calendar feed already does not).
        $rows = $this->withoutOthersPrivate($query->get(), (int) $context['user_id']);
        // The task each event already has in its owner's My Tasks (the assignment mirror makes one for a CRM-linked event): ONE read for the whole list, whatever its length.
        $tasks = $this->tasksOfEvents((int) $context['sub_institute_id'], $rows->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $this->ok('Linked events retrieved successfully.', [
            'entries' => $rows->map(fn ($row) => $this->resource($row) + ['task_id' => $tasks[(int) $row->id] ?? null]
                + ($people === null ? [] : \App\Domain\Crm\Contacts\CompanyPeople::tag($people, strtoupper((string) $row->linked_type) === 'CONTACT' ? 'CONTACT' : null, $row->linked_id)))->all(),
        ]);
    }

    /**
     * Without the PRIVATE events of other people: a private event is invisible to everyone but its owner and a TASK_PRIVILEGED viewer, whatever else was shared
     * (CalendarVisibilityService::canViewEntry). The viewer's role is read only when the list HAS such an event, so the usual list costs no query for it.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function withoutOthersPrivate(Collection $rows, int $viewerId): Collection
    {
        $hidden = fn (object $row): bool => strtoupper((string) $row->visibility) === 'PRIVATE' && (int) $row->owner_id !== $viewerId;

        if (! $rows->contains($hidden) || SubjectAuthority::userSatisfies($viewerId, SubjectAuthority::TASK_PRIVILEGED)) {
            return $rows;
        }

        return $rows->reject($hidden)->values();
    }

    /**
     * Event id => the id of its live task, for the events that have one (a `task_links` row of this organisation whose task is not deleted), in ONE query. Empty while linked tasks are off.
     *
     * @param  list<int>  $eventIds
     * @return array<int, string>
     */
    private function tasksOfEvents(int $tenantId, array $eventIds): array
    {
        if ($eventIds === [] || ! LinkedTaskService::enabled()) {
            return [];
        }

        return DB::table('task_links as l')
            ->join('task as t', fn ($join) => $join->on('t.id', '=', 'l.task_id')->on('t.sub_institute_id', '=', 'l.sub_institute_id'))
            ->where('l.sub_institute_id', $tenantId)->where('l.source_type', LinkedTaskService::EVENT)->whereIn('l.source_id', $eventIds)
            ->whereNull('t.deleted_at')
            ->pluck('l.task_id', 'l.source_id')
            ->map(fn ($taskId) => (string) $taskId)
            ->all();
    }

    public function listAttendees(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }

        $attendees = $this->ics->attendees($id)->map(fn ($row) => [
            'id' => (string) $row->id,
            'name' => $row->user_name ?: $row->external_email,
            'status' => $row->status,
        ]);

        return $this->ok('Attendees retrieved successfully.', ['attendees' => $attendees]);
    }

    public function inviteAttendee(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }
        if (!$this->canEdit($context, $event)) {
            return $this->fail('You can only invite attendees to events you own.', 403);
        }

        $validator = Validator::make($request->all(), [
            'user_id' => 'nullable|integer',
            'external_email' => 'nullable|email',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $result = $this->ics->invite(
            $id, $request->input('user_id') ? (int) $request->input('user_id') : null,
            $request->input('external_email'), $context['sub_institute_id'], $context['syear']
        );

        return $result['ok']
            ? $this->ok('Attendee invited.', ['attendee_id' => (string) $result['attendee_id']], 201)
            : $this->fail($result['reason'], 422);
    }

    public function removeAttendee(Request $request, int $id, int $attendeeId)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $event = $this->findTenantEvent($context, $id);
        if (!$event) {
            return $this->fail('Event not found.', 404);
        }
        if (!$this->canEdit($context, $event)) {
            return $this->fail('You can only remove attendees from events you own.', 403);
        }

        $removed = $this->ics->removeAttendee($attendeeId, $id, $context['sub_institute_id']);

        return $removed
            ? $this->ok('Attendee removed.')
            : $this->fail('Attendee not found.', 404);
    }

    /** PUBLIC — no auth, matching CRM's own accept-only short-link. The token is the only credential. */
    public function acceptInvite(string $token)
    {
        $result = $this->ics->accept($token);

        return $result['ok'] ? $this->ok('Invitation accepted.') : $this->fail($result['reason'], 404);
    }

    private function icsDownload(string $ics, string $filename)
    {
        return response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /** The series anchor's entry id, or $id itself when it isn't part of a series. */
    private function seriesAnchorEventId(int $id): int
    {
        $recurrenceId = DB::table('task_management_calendar_occurrences')
            ->where('entry_type', 'EVENT')->where('entry_id', $id)->value('recurrence_id');
        if (!$recurrenceId) {
            return $id;
        }

        return (int) DB::table('task_management_calendar_recurrences')->where('id', $recurrenceId)->value('entry_id');
    }

    private function recurrenceResource(object $row, int $requestedId): array
    {
        return [
            'event_id' => (string) $requestedId,
            'frequency' => (string) $row->frequency,
            'interval' => (int) $row->interval_count,
            'until' => $row->until,
        ];
    }

    private function eventRules(bool $isUpdate = false): array
    {
        $required = $isUpdate ? 'sometimes|required' : 'required';

        return [
            'title' => "{$required}|string|max:191",
            'description' => 'nullable|string|max:10000',
            'location' => 'nullable|string|max:191',
            'start_at' => "{$required}|date",
            'end_at' => "{$required}|date|after_or_equal:start_at",
            'all_day' => 'nullable|boolean',
            'owner_id' => 'nullable|integer',
            'visibility' => 'nullable|in:PUBLIC,PRIVATE',
            // LEAD/CONTACT/ORGANIZATION/OPPORTUNITY/TICKET (CRM Activities/
            // Calendar gap) added alongside the 4 task-management types this
            // whitelist already accepted — same pointer concept, 5 more
            // tables it may legally point at.
            'linked_type' => 'nullable|in:PROJECT,WORKSTREAM,TASK,BACKLOG_ITEM,LEAD,CONTACT,ORGANIZATION,OPPORTUNITY,TICKET|required_with:linked_id',
            'linked_id' => 'nullable|integer|min:1|required_with:linked_type',
        ];
    }

    /**
     * CRM has never tracked a `syear` — the concept this whole module's
     * `taskContext()` otherwise requires on every single request. Rather
     * than teach every CRM caller to invent or track one, a CRM-linked
     * create defaults it here, server-side, to the current calendar year —
     * but ONLY when the caller is actually pointing at one of the 5 new CRM
     * link types AND genuinely sent no syear of its own. The 4 pre-existing
     * link types (PROJECT/WORKSTREAM/TASK/BACKLOG_ITEM) are untouched: they
     * still require a real client-supplied syear exactly as before, because
     * this never fires unless linked_type is one of the CRM five.
     *
     * Must run BEFORE taskContext() — that trait method reads `syear`
     * straight off the request and fails the whole call with a 422 the
     * instant it's blank, before eventRules() or linkedTargetExists() ever
     * get a chance to look at linked_type.
     */
    private function maybeDefaultCrmSyear(Request $request): void
    {
        $linkedType = (string) $request->input('linked_type');
        $syear = trim((string) $request->input('syear'));

        if ($syear === '' && in_array($linkedType, ['LEAD', 'CONTACT', 'ORGANIZATION', 'OPPORTUNITY', 'TICKET'], true)) {
            $request->merge(['syear' => (string) now()->year]);
        }
    }

    private function eventAttributes(Request $request, bool $isUpdate = false): array
    {
        $attributes = array_filter([
            'title' => $request->input('title'),
            'description' => $request->input('description'),
            'location' => $request->input('location'),
            'start_at' => $request->input('start_at'),
            'end_at' => $request->input('end_at'),
            'all_day' => $request->boolean('all_day'),
            'visibility' => $request->input('visibility'),
            'linked_type' => $request->input('linked_type'),
            'linked_id' => $request->input('linked_id'),
        ], fn ($value) => $value !== null);

        if (!$isUpdate) {
            // Required fields must be present even if array_filter would have
            // dropped a falsy-but-valid one (all_day=false is valid and real).
            $attributes['all_day'] = $request->boolean('all_day');
        }

        return $attributes;
    }

    /**
     * The linked row must actually exist, in THIS tenant, or the pointer is
     * a lie nobody can click through. Mirrors DependencyController's own
     * validTasks()/validProject() idiom (plain tenant-scoped exists() checks)
     * rather than a declarative Rule::exists.
     *
     * Deliberately does NOT reject an archived PROJECT - a retrospective
     * meeting about an already-archived project is a legitimate thing to
     * link, unlike a brand-new dependency, which DependencyController's own
     * stricter rule is right to refuse.
     */
    private function linkedTargetExists(array $context, string $type, int $id): bool
    {
        return match ($type) {
            'PROJECT' => DB::table('task_management_projects')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->where('syear', $context['syear'])
                ->exists(),
            'WORKSTREAM' => DB::table('task_management_workstreams as w')
                ->join('task_management_projects as p', 'p.id', '=', 'w.project_id')
                ->where('w.id', $id)
                ->where('p.sub_institute_id', $context['sub_institute_id'])
                ->where('p.syear', $context['syear'])
                ->exists(),
            'TASK' => DB::table('task')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->where('SYEAR', $context['syear'])
                ->whereNull('deleted_at')
                ->exists(),
            'BACKLOG_ITEM' => DB::table('task_management_backlog_items')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->where('syear', $context['syear'])
                ->exists(),
            // CRM Activities/Calendar gap — tenant-scoped only via
            // sub_institute_id, same as linkedEvents() and the rest of this
            // phase: CRM tables carry no syear column to check against.
            'LEAD' => DB::table('crm_leads')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->whereNull('deleted_at')
                ->exists(),
            'CONTACT' => DB::table('crm_contacts')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->whereNull('deleted_at')
                ->exists(),
            'ORGANIZATION' => DB::table('crm_organizations')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->whereNull('deleted_at')
                ->exists(),
            'OPPORTUNITY' => DB::table('crm_opportunities')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->whereNull('deleted_at')
                ->exists(),
            'TICKET' => DB::table('crm_tickets')
                ->where('id', $id)
                ->where('sub_institute_id', $context['sub_institute_id'])
                ->whereNull('deleted_at')
                ->exists(),
            default => false,
        };
    }

    private function findTenantEvent(array $context, int $id): ?object
    {
        return DB::table('task_management_calendar_events')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->where('syear', $context['syear'])
            ->whereNull('deleted_at')
            ->first();
    }

    /** Mirrors WorkspaceController::canEditTask: owner, or an elevated role. */
    private function canEdit(array $context, object $event): bool
    {
        return (int) $event->owner_id === $context['user_id']
            || SubjectAuthority::userSatisfies($context['user_id'], SubjectAuthority::TASK_PRIVILEGED);
    }

    private function resource(object $event): array
    {
        return [
            'id' => (string) $event->id,
            'title' => (string) $event->title,
            'description' => (string) ($event->description ?? ''),
            'location' => $event->location,
            'start_at' => (string) $event->start_at,
            'end_at' => (string) $event->end_at,
            'all_day' => (bool) $event->all_day,
            'status' => (string) $event->status,
            'visibility' => (string) $event->visibility,
            'owner_id' => (string) $event->owner_id,
            'linked_type' => $event->linked_type,
            'linked_id' => $event->linked_id ? (string) $event->linked_id : null,
            'recurrence_id' => $event->recurrence_id ? (string) $event->recurrence_id : null,
        ];
    }
}
