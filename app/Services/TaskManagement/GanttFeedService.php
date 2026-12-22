<?php

namespace App\Services\TaskManagement;

use App\Support\RoleKey;
use App\Support\TaskManagement\ApiTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * THE GANTT FEED (Docs/support-projects/CONTRACT.md D7, section 5): ONE read for any scope, for the reusable Gantt component. A project, a main project with its Support Projects,
 * several projects, a person or a department are all the same question asked with different filters, answered by the same few queries (at most 8 in the ordinary case, whatever the
 * number of rows: a test counts them for 40 and for 400 tasks and requires the same number).
 *
 * WHAT IT DRAWS. Rows, flat and already in display order (a depth-first walk of the tree, so the front end never sorts): a PROJECT row, under it its WORKSTREAMS (which may nest), each
 * followed by its TASKS, then the tasks of no workstream, the project's linked TICKETS, its MILESTONES; a Support Project is nested under its main project when both are in scope. Each row has
 * `key` ("task:7"), `id`, `order` (the kind: project | workstream | task | ticket | milestone: the contract's own word), `kind` (the same, plainly named), `position` (0, 1, 2 ... in this
 * list) and `parent` (the key of the row it hangs under, or null). Then the dependencies between the tasks drawn (each with its derived `state`, never stored), and the `unscheduled` tray.
 *
 * WHAT IT NEVER DOES (each of these is a test):
 *   - show a task the viewer may not see: a deleted one, an ongoing responsibility (it has no date and never ends), a PRIVATE one that is not the viewer's, one that stands for a CRM record or
 *     a ticket and is not the viewer's to see (LinkedTaskService::visibleToSql);
 *   - show a Support Project the viewer may not see (ProjectVisibility), nor anything in it;
 *   - show a ticket's number or title to a person without the VIEW right on Support -> Tickets (the row says a ticket is there and what state it is in);
 *   - invent a project for a dependency whose two tasks share none, count one that points at a deleted task, or throw on either: those edges are skipped (the real data has both, SP-17);
 *   - turn a due-only task into a bar: it comes back with `start: null` and the front end draws a deadline marker (CONTRACT D8); a task with no due date goes to `unscheduled`;
 *   - write anything.
 *
 * A TASK IN TWO PROJECTS (legacy, the real tenant 6 has one) is ONE row, under the lowest project id in scope, with every project it is filed in listed in `project_ids` and the other
 * ones named in `also_in`. A TICKET'S TASK is not a task row: it is drawn on the ticket's row (`task`), when the ticket has a live task the viewer may see.
 *
 * THE UNIFIED TIMELINE (Docs/project-management-merge/CONTRACT.md 3.4). Project Management draws ONE Gantt for every project, so the feed reads more, when it is ASKED to (a call that asks for
 * none of it is answered exactly as it was before, row for row, key for key; that is a test). The additions, all optional:
 *   - `all_visible`: the scope is every project that is not archived and that the viewer may see (a third way to satisfy "a project, a person or a department");
 *   - `workstream_ids`: only these workstreams and the ones under them; the workstreams above them stay (they hold the tree together), the others are hidden;
 *   - `types` (the LENSES, OR-combined): `project` (a task filed in a project in scope), `personal` (filed in none; the assignee is its giver or its creator), `assigned` (the giver is not
 *     the assignee), `ticket` (the task stands for a ticket, or a ticket row), `event` (a calendar event row, or the task that stands for one), `milestone`. A task row carries `types`, every
 *     lens it has; filtering SELECTS and never duplicates: one task id is one row, however many lenses it has;
 *   - `include` gains `unfiled` (tasks that are filed in NO project, under one `group` row per person (the assignee): `group:person:<id>`. WITHOUT `assignee_id[]` ONLY THE VIEWER'S OWN:
 *     assigned to her, given by her or made by her, for every viewer, the privileged tier included (the portfolio asks for this on its first screen; everybody's tasks would blow the cap
 *     of 3000 in a large organisation). WITH `assignee_id[]`, those people's tasks, limited to the people whose calendar the viewer may see (CalendarVisibilityService::visibleOwnerIdsFor:
 *     a privileged viewer: anybody). Never PRIVATE (the Gantt's rule: only its assignee), never an ongoing responsibility, and `LinkedTaskService::whereVisibleTo`) and
 *     `events` (the calendar events linked to a project in scope, directly or through a workstream, a task or a ticket; read by the Calendar's visibility rule; row `event`, dates only,
 *     locked `{reason: 'event'}`, never movable; an event whose own task is drawn is not drawn twice);
 *   - the WINDOW: with `all_visible` or `unfiled` and no `from`/`to`, 30 days back to 120 days ahead (undated tasks pass), and `meta.range` says so; the cap of 3000 tasks counts both kinds;
 *   - every filter (status, person, department, workstream, dates, lens) is applied to tickets, events and milestones as well WHERE IT HAS A MEANING for that kind of row: a ticket has a
 *     person and a status (its task's, else its own) but no workstream; an event has an owner, a status and dates, and a workstream only when it is linked to one; a milestone has a
 *     status, dates and perhaps a workstream, but no person. A row that cannot match an active filter is not drawn. Groups, workstreams and (when no project was named) projects that end
 *     up with nothing under them are not drawn;
 *   - `meta` gains `scope` (`projects` | `all_visible`) and `capped` (false: over the cap the answer is the 422 "narrow it" sentence, never a cut list).
 * The status filter folds the three spellings of "in progress" exactly as WorkspaceController::index() does (the list behind the Analytics chart).
 *
 * Reads at most 12 queries whatever the number of rows (the existing budget is 8 for a project, 10 with linked tasks); the unified timeline adds the unfiled tasks, the events and, for a viewer
 * who is not privileged, the people whose calendar they may see.
 */
final class GanttFeedService
{
    /** More rows than this cannot be drawn usefully: the answer says so and asks for a narrower scope. */
    public const MAX_TASKS = 3000;

    /** What can be asked for with `include`. */
    public const INCLUDES = ['tickets', 'milestones', 'dependencies', 'unfiled', 'events'];

    /** What a call that does not say gets: the three it always had. */
    public const DEFAULT_INCLUDE = ['tickets', 'milestones', 'dependencies'];

    /** The lenses of `types`. */
    public const TYPES = ['project', 'personal', 'assigned', 'ticket', 'event', 'milestone'];

    /**
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @param  array{project_ids?:list<int>, include_children?:bool, include_archived?:bool, assignee_ids?:list<int>, statuses?:list<string>, department_id?:?int, from?:?string, to?:?string, include?:list<string>}  $filters
     * @return array{ok:bool, status:int, message:string, data?:array<string,mixed>}
     */
    public function build(array $context, array $filters): array
    {
        $tenant = (int) $context['sub_institute_id'];
        $syear = (string) $context['syear'];
        $viewerId = (int) $context['user_id'];
        $today = Carbon::today()->toDateString();

        $filters += [
            'project_ids' => [], 'include_children' => false, 'include_archived' => false, 'assignee_ids' => [], 'statuses' => [], 'department_id' => null, 'from' => null, 'to' => null,
            'include' => self::DEFAULT_INCLUDE, 'all_visible' => false, 'workstream_ids' => [], 'types' => [],
        ];
        $include = array_values(array_intersect(self::INCLUDES, $filters['include']));

        // ── the unified timeline (CONTRACT 3.4): is any of it asked for? A call that asks for none of it takes the paths below that are exactly the ones it always took. ──────────────────
        $wantUnfiled = in_array('unfiled', $include, true);
        $wantEvents = in_array('events', $include, true);
        $extended = (bool) $filters['all_visible'] || $filters['workstream_ids'] !== [] || $filters['types'] !== [] || $wantUnfiled || $wantEvents;
        $allVisible = (bool) $filters['all_visible'] && $filters['project_ids'] === [];
        if (((bool) $filters['all_visible'] || $wantUnfiled) && $filters['from'] === null && $filters['to'] === null) {
            $filters['from'] = Carbon::today()->subDays(30)->toDateString();
            $filters['to'] = Carbon::today()->addDays(120)->toDateString();
        }

        // ── the viewer: one query for the person and the profile (role) ────────────────────────────────────────────────────────────────────
        // The same query reads the two menu rows whose VIEW right this feed can need, so asking for the rights later is one query, not three.
        $viewerRow = DB::table('tbluser as u')->leftJoin('tbluserprofilemaster as pr', 'pr.id', '=', 'u.user_profile_id')
            ->where('u.id', $viewerId)->first([
                'u.user_profile_id', 'pr.role_key', 'pr.name',
                DB::raw('(SELECT m.id FROM tblmenumaster_g2g m WHERE m.access_link = ' . DB::getPdo()->quote(SupportProjects::MENU_LINK) . ' AND m.deleted_at IS NULL ORDER BY m.id LIMIT 1) as projects_menu_id'),
                DB::raw('(SELECT m.id FROM tblmenumaster_g2g m WHERE m.access_link = ' . DB::getPdo()->quote(SupportProjects::TICKETS_LINK) . ' AND m.deleted_at IS NULL ORDER BY m.id LIMIT 1) as tickets_menu_id'),
            ]);
        $profileId = $viewerRow && $viewerRow->user_profile_id ? (int) $viewerRow->user_profile_id : null;
        $roleKey = $viewerRow ? RoleKey::fromProfile((object) ['role_key' => $viewerRow->role_key, 'name' => $viewerRow->name]) : null;
        $visibility = ProjectVisibility::withProfile($viewerId, $tenant, $profileId, $roleKey);
        $privileged = $visibility->isPrivileged();
        $linksOn = LinkedTaskService::enabled();
        // The two view rights this feed can need (Support Projects, to see every project; Tickets, to read a ticket's text), asked together, once, and only if one of them is needed.
        $rights = null;
        $projectsMenuId = $viewerRow && $viewerRow->projects_menu_id ? (int) $viewerRow->projects_menu_id : null;
        $ticketsMenuId = $viewerRow && $viewerRow->tickets_menu_id ? (int) $viewerRow->tickets_menu_id : null;
        $viewRights = function () use (&$rights, $profileId, $tenant, $projectsMenuId, $ticketsMenuId): array {
            return $rights ??= SupportProjectTickets::viewRights($profileId, $tenant, $projectsMenuId, $ticketsMenuId, true);
        };
        $visibility->viewRightFrom(fn () => $viewRights()['projects']);
        // Whose calendar entries the viewer may see (CalendarVisibilityService): null = everybody's (a privileged viewer: asked of nobody), else the viewer, the people who report to them and the
        // calendars shared with them. Asked once, and only by the parts of the unified timeline that read what the Calendar reads (the unfiled tasks and the events).
        $ownersKnown = false;
        $visibleOwners = null;
        $owners = function () use (&$ownersKnown, &$visibleOwners, $privileged, $viewerId, $tenant): ?array {
            if (! $ownersKnown) {
                $visibleOwners = app(CalendarVisibilityService::class)->visibleOwnerIdsFor($viewerId, $tenant, $privileged);
                $ownersKnown = true;
            }

            return $visibleOwners;
        };

        // ── the projects in scope ─────────────────────────────────────────────────────────────────────────────────────────────────────────
        $scope = $this->projects($context, $visibility, $filters);
        if (! $scope['ok']) {
            return $scope;
        }
        /** @var array<int,object> $projects */
        $projects = $scope['projects'];
        $projectIds = array_keys($projects);

        $meta = [
            'today' => $today,
            'week_start' => 1,
            'weekend_days' => [6, 7],
            'range' => ['from' => $filters['from'], 'to' => $filters['to']],
            'viewer' => ['id' => (string) $viewerId, 'privileged' => $privileged],
            'task_links_enabled' => $linksOn,
        ];
        if ($extended) {
            $meta += ['scope' => $allVisible ? 'all_visible' : 'projects', 'capped' => false];
        }

        // The unified timeline can have something to draw (the viewer's unfiled tasks) when no project is in scope.
        if ($projectIds === [] && ! $wantUnfiled) {
            return $this->ok($meta, [], [], []);
        }

        // ── a workstream filter needs the workstreams BEFORE the tasks (it narrows them by the workstream and the ones under it) ───────────────────────────────────────────────────
        $workstreams = null;
        $workstreamScope = null;
        if ($filters['workstream_ids'] !== []) {
            $workstreams = $projectIds === [] ? collect() : $this->workstreamsOf($projectIds);
            $workstreamScope = $this->workstreamSubtrees($workstreams, $filters['workstream_ids']);
        }

        // ── tasks (one query: the link, the task, the person, the department, what the viewer may do with it) ───────────────────────────────
        $taskRows = [];   // one entry per task, with the projects it is filed in
        if ($projectIds !== []) {
            $taskResult = $this->tasks($context, $visibility, $filters, $projectIds, $privileged, $linksOn, $extended, $workstreamScope);
            if (! $taskResult['ok']) {
                return $taskResult;
            }
            $taskRows = $taskResult['tasks'];
        }

        // A person or a department was asked for, not a project: the projects that have nothing of theirs to show are not part of the answer (and are not asked about again below).
        // (The unified timeline decides what a project holds further down, once it has read the tickets, the milestones and the events too.)
        if ($filters['project_ids'] === [] && ! $extended) {
            $holding = [];
            foreach ($taskRows as $entry) {
                foreach ($entry['projects'] as $id) {
                    $holding[$id] = true;
                }
            }
            $projects = array_intersect_key($projects, $holding);
            $projectIds = array_keys($projects);
            if ($projectIds === []) {
                return $this->ok($meta, [], [], []);
            }
        }

        // The lenses of every filed task, and the ones the viewer asked for.
        if ($extended) {
            foreach ($taskRows as $id => &$entry) {
                $entry['types'] = $this->lenses($entry['row'], true);
            }
            unset($entry);
            if ($filters['types'] !== []) {
                $taskRows = array_filter($taskRows, fn ($entry) => array_intersect($entry['types'], $filters['types']) !== []);
            }
        }

        // ── workstreams ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────
        $workstreams = $workstreams === null
            ? ($projectIds === [] ? collect() : $this->workstreamsOf($projectIds))
            : $workstreams->whereIn('project_id', $projectIds);

        // ── what hangs beside the tasks ──────────────────────────────────────────────────────────────────────────────────────────────────
        $milestones = in_array('milestones', $include, true) && $projectIds !== [] ? $this->milestones($context, $projectIds, $filters) : [];
        $tickets = in_array('tickets', $include, true) && $projectIds !== [] ? $this->tickets($context, $projectIds, $visibility, $privileged, $linksOn) : [];
        $mayReadTickets = $tickets !== [] ? $viewRights()['tickets'] : true;

        // ── the rest of the unified timeline: the tickets and milestones that pass the filters, the unfiled tasks, the events ─────────────────────────────────────────────────────────
        $unfiled = [];
        $events = [];
        if ($extended) {
            $tickets = $this->keepTickets($tickets, $filters, $workstreamScope);
            $milestones = $this->keepMilestones($milestones, $filters, $workstreamScope);

            if ($wantUnfiled) {
                $outcome = $this->unfiledTasks($context, $filters, $owners, $privileged, $linksOn);
                if (! $outcome['ok']) {
                    return $outcome;
                }
                // A ticket's own task is drawn on the ticket's row when the ticket is a row of this answer: one task id is one row.
                $embedded = [];
                foreach ($tickets as $list) {
                    foreach ($list as $ticket) {
                        if (isset($ticket->task_id) && $ticket->task_id !== null) {
                            $embedded[(int) $ticket->task_id] = true;
                        }
                    }
                }
                $unfiled = array_diff_key($outcome['tasks'], $embedded);
                if ($filters['types'] !== []) {
                    $unfiled = array_filter($unfiled, fn ($entry) => array_intersect($entry['types'], $filters['types']) !== []);
                }
                if (count($taskRows) + count($unfiled) > self::MAX_TASKS) {
                    return ['ok' => false, 'status' => 422, 'message' => 'There are more than ' . self::MAX_TASKS . ' tasks in this view. Narrow it by project, person or dates.'];
                }
            }

            if ($wantEvents && $projectIds !== [] && (in_array('event', $filters['types'], true) || $filters['types'] === [])) {
                $events = $this->events($context, $filters, $projectIds, $owners(), $linksOn, $workstreamScope, array_keys($taskRows + $unfiled));
            }

            // A project that was not named is drawn only when something of it is: a task, a ticket, a milestone or an event that passed (and the main project above such a project).
            if ($filters['project_ids'] === []) {
                $holding = [];
                foreach ($taskRows as $entry) {
                    $holding[(int) $entry['home']] = true;
                }
                foreach ([$tickets, $milestones, $events] as $beside) {
                    foreach ($beside as $projectId => $list) {
                        if ($list !== []) {
                            $holding[(int) $projectId] = true;
                        }
                    }
                }
                foreach (array_keys($holding) as $projectId) {
                    $parent = (int) ($projects[$projectId]->parent_project_id ?? 0);
                    if ($parent > 0 && isset($projects[$parent])) {
                        $holding[$parent] = true;
                    }
                }
                $projects = array_intersect_key($projects, $holding);
                $projectIds = array_keys($projects);
            }
        }

        $sources = $linksOn && ($taskRows !== [] || $unfiled !== []) ? app(LinkedTaskService::class)->describeMany($tenant, array_merge(array_keys($taskRows), array_keys($unfiled))) : [];
        $alsoIn = array_filter($taskRows, fn ($t) => (int) $t['row']->links_total > 1) !== [] ? $this->alsoIn($taskRows, $tenant, $syear, $visibility) : [];

        // ── the rows, in display order ───────────────────────────────────────────────────────────────────────────────────────────────────
        $rows = [];
        $unscheduled = [];
        $drawnTasks = [];

        $tasksOf = [];   // project id => workstream id|0 => [task entries]
        foreach ($taskRows as $entry) {
            $tasksOf[$entry['home']][(int) ($entry['workstream_id'] ?? 0)][] = $entry;
        }

        // What hangs on a workstream itself (a milestone, an event), so a workstream that holds only that is not taken for an empty one.
        $directOn = [];
        $eventsOf = [];   // project id => ['project' => [events], workstream id => [events]]
        if ($extended) {
            foreach ($milestones as $list) {
                foreach ($list as $milestone) {
                    if ($milestone->workstream_id) {
                        $directOn[(int) $milestone->workstream_id] = true;
                    }
                }
            }
            foreach ($events as $projectId => $list) {
                foreach ($list as $event) {
                    $onWorkstream = $event->workstream_id && $workstreams->has((int) $event->workstream_id) ? (int) $event->workstream_id : 0;
                    $eventsOf[(int) $projectId][$onWorkstream][] = $event;
                    if ($onWorkstream > 0) {
                        $directOn[$onWorkstream] = true;
                    }
                }
            }
        }

        $roots = array_filter($projects, fn ($p) => ! ($p->parent_project_id && isset($projects[(int) $p->parent_project_id])));
        uasort($roots, fn ($a, $b) => strcasecmp((string) $a->name, (string) $b->name) ?: ((int) $a->id <=> (int) $b->id));

        $filtering = $filters['assignee_ids'] !== [] || $filters['statuses'] !== [] || $filters['department_id'] !== null || $filters['from'] !== null || $filters['to'] !== null
            || $filters['workstream_ids'] !== [] || $filters['types'] !== [];

        $emit = function (object $project, ?string $parentKey) use (&$emit, &$rows, &$unscheduled, &$drawnTasks, $projects, $workstreams, $tasksOf, $sources, $alsoIn, $milestones, $tickets, $mayReadTickets, $today, $viewerId, $privileged, $filtering, $extended, $directOn, $eventsOf) {
            $key = 'project:' . $project->id;
            $own = $this->flatten($tasksOf[(int) $project->id] ?? []);
            $rows[] = $this->projectRow($project, $parentKey, $own, $projects, $today, $viewerId, $privileged);

            // Workstreams of this project, nested by parent_id, each followed by its tasks.
            $mine = $workstreams->where('project_id', (int) $project->id);
            $byParent = $mine->groupBy(fn ($w) => $w->parent_id && $mine->has((int) $w->parent_id) ? (int) $w->parent_id : 0);

            $walk = function (int $parentId, string $parentKey) use (&$walk, &$rows, &$unscheduled, &$drawnTasks, $byParent, $tasksOf, $project, $sources, $alsoIn, $today, $viewerId, $privileged, $filtering, $extended, $directOn, $eventsOf) {
                foreach ($byParent->get($parentId, collect()) as $ws) {
                    $wsTasks = $tasksOf[(int) $project->id][(int) $ws->id] ?? [];
                    $subtree = $this->workstreamHasContent($ws, $byParent, $tasksOf[(int) $project->id] ?? [], $directOn);
                    if ($filtering && ! $subtree) {
                        continue;   // a filter hides the workstreams that have nothing left to show
                    }
                    $wsKey = 'workstream:' . $ws->id;
                    $rows[] = $this->workstreamRow($ws, $parentKey, $this->flattenSubtree($ws, $byParent, $tasksOf[(int) $project->id] ?? []));
                    foreach ($wsTasks as $entry) {
                        $this->emitTask($entry, $wsKey, $rows, $unscheduled, $drawnTasks, $sources, $alsoIn, $today, $viewerId, $privileged);
                    }
                    foreach ($eventsOf[(int) $project->id][(int) $ws->id] ?? [] as $event) {
                        $rows[] = $this->eventRow($event, $wsKey, $today);
                    }
                    $walk((int) $ws->id, $wsKey);
                }
            };
            $walk(0, $key);

            // Tasks of no workstream (or of a workstream that is not drawn).
            $placed = $mine->keys()->map(fn ($id) => (int) $id)->all();
            foreach ($tasksOf[(int) $project->id] ?? [] as $workstreamId => $entries) {
                if ($workstreamId !== 0 && in_array($workstreamId, $placed, true)) {
                    continue;
                }
                foreach ($entries as $entry) {
                    $this->emitTask($entry, $key, $rows, $unscheduled, $drawnTasks, $sources, $alsoIn, $today, $viewerId, $privileged);
                }
            }

            foreach ($tickets[(int) $project->id] ?? [] as $ticket) {
                $rows[] = $this->ticketRow($ticket, $key, $mayReadTickets, $today, $viewerId, $privileged) + ($extended ? ['types' => ['ticket']] : []);
            }
            foreach ($milestones[(int) $project->id] ?? [] as $milestone) {
                $rows[] = $this->milestoneRow($milestone, $key, $workstreams, $today, $privileged) + ($extended ? ['types' => ['milestone']] : []);
            }
            // The events linked to the project itself (the ones linked to a workstream are under it, above).
            foreach ($eventsOf[(int) $project->id][0] ?? [] as $event) {
                $rows[] = $this->eventRow($event, $key, $today);
            }

            // The Support Projects that hang under this one, as a group beside its own work.
            $children = array_filter($projects, fn ($p) => (int) ($p->parent_project_id ?? 0) === (int) $project->id);
            uasort($children, fn ($a, $b) => strcasecmp((string) $a->name, (string) $b->name) ?: ((int) $a->id <=> (int) $b->id));
            foreach ($children as $child) {
                $emit($child, $key);
            }
        };

        foreach ($roots as $project) {
            $emit($project, null);
        }

        // The tasks that are filed in no project, one group of rows per person.
        if ($unfiled !== []) {
            $byPerson = [];
            foreach ($unfiled as $entry) {
                $byPerson[(int) $entry['row']->task_allocated_to][] = $entry;
            }
            uasort($byPerson, fn ($a, $b) => strcasecmp((string) $a[0]['row']->assignee_name, (string) $b[0]['row']->assignee_name) ?: ((int) $a[0]['row']->task_allocated_to <=> (int) $b[0]['row']->task_allocated_to));
            foreach ($byPerson as $personId => $entries) {
                $rows[] = $this->groupRow((int) $personId, $entries, $today);
                foreach ($entries as $entry) {
                    $this->emitTask($entry, 'group:person:' . $personId, $rows, $unscheduled, $drawnTasks, $sources, $alsoIn, $today, $viewerId, $privileged);
                }
            }
        }

        foreach ($rows as $position => &$row) {
            $row['position'] = $position;
        }
        unset($row);

        $dependencies = in_array('dependencies', $include, true) ? $this->dependencies($context, $drawnTasks) : [];

        $meta['range'] = $this->range($filters, $rows);

        return $this->ok($meta, $rows, $dependencies, $unscheduled);
    }

    // ── scope ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The projects drawn: those asked for (and, with include_children, the Support Projects under them), all of them visible to the viewer. An id that is not there, is of another
     * organisation or school year, or is hidden from the viewer makes the whole request "not found" (404): a hidden project and a missing one answer alike.
     *
     * @return array{ok:bool, status:int, message:string, projects?:array<int,object>}
     */
    private function projects(array $context, ProjectVisibility $visibility, array $filters): array
    {
        $ready = SupportProjects::ready();
        $query = DB::table('task_management_projects as p')
            ->leftJoin('crm_organizations as o', 'o.id', '=', 'p.crm_organization_id')
            ->where('p.sub_institute_id', $context['sub_institute_id'])->where('p.syear', $context['syear']);
        $visibility->whereVisible($query, 'p');

        $asked = array_values(array_unique(array_map('intval', $filters['project_ids'])));
        if ($asked !== []) {
            $query->where(function ($q) use ($asked, $filters, $ready) {
                $q->whereIn('p.id', $asked);
                if ($filters['include_children'] && $ready) {
                    $q->orWhere(function ($c) use ($asked, $filters) {
                        $c->whereIn('p.parent_project_id', $asked)->where('p.project_kind', SupportProjects::KIND_SUPPORT);
                        if (! $filters['include_archived']) {
                            $c->whereNull('p.archived_at');
                        }
                    });
                }
            });
        } else {
            // A person or a department: every project of the organisation that is still running; the tasks decide which of them have anything to show.
            $query->whereNull('p.archived_at');
        }

        $rows = $query->orderBy('p.name')->orderBy('p.id')->get(array_merge(
            ['p.id', 'p.code', 'p.name', 'p.status', 'p.start_date', 'p.due_date', 'p.created_by', 'p.manager_id', 'p.sponsor_id', 'p.archived_at', 'p.crm_organization_id', 'o.name as customer_name'],
            $ready ? ['p.project_kind', 'p.parent_project_id'] : []
        ));

        $projects = [];
        foreach ($rows as $row) {
            $projects[(int) $row->id] = $row;
        }

        foreach ($asked as $id) {
            if (! isset($projects[$id])) {
                return ['ok' => false, 'status' => 404, 'message' => 'Project not found.'];
            }
        }

        return ['ok' => true, 'status' => 200, 'message' => '', 'projects' => $projects];
    }

    // ── tasks ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One query: every task filed in a project in scope that this viewer may see, with its links, its person, its department, its subtask counts and whether the viewer runs a project that
     * holds it. A task filed in several projects of the scope comes back once, under the lowest project id.
     *
     * @param  list<int>  $projectIds
     * @param  list<int>|null  $workstreamScope  the workstreams (and the ones under them) a workstream filter keeps; null = no such filter
     * @return array{ok:bool, status:int, message:string, tasks?:array<int,array<string,mixed>>}
     */
    private function tasks(array $context, ProjectVisibility $visibility, array $filters, array $projectIds, bool $privileged, bool $linksOn, bool $extended = false, ?array $workstreamScope = null): array
    {
        $viewer = (int) $context['user_id'];

        $query = DB::table('task_management_project_tasks as pt')
            ->join('task as t', 't.id', '=', 'pt.task_id')
            ->leftJoin('tbluser as u', function ($join) {
                $join->on('u.id', '=', 't.task_allocated_to')->on('u.sub_institute_id', '=', 't.sub_institute_id');
            })
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'u.department_id')
            ->whereIn('pt.project_id', $projectIds)
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.SYEAR', $context['syear'])
            ->whereNull('t.deleted_at')
            // A responsibility has no date and never ends: it is not on a timeline.
            ->whereRaw(LinkedTaskService::notOngoingSql('t'))
            // A PRIVATE task is its assignee's alone (the Calendar's rule), whoever else may read the project.
            ->where(fn ($q) => $q->whereNull('t.visibility')->orWhere('t.visibility', '<>', 'PRIVATE')->orWhere('t.task_allocated_to', $viewer));
        LinkedTaskService::whereVisibleTo($query, 't', $viewer, $privileged);

        if ($filters['assignee_ids'] !== []) {
            $query->whereIn('t.task_allocated_to', array_map('intval', $filters['assignee_ids']));
        }
        $this->applyTaskFilters($query, $filters);
        if ($workstreamScope !== null) {
            $query->whereIn('pt.workstream_id', $workstreamScope);
        }

        $select = [
            't.id', 't.task_title', 't.status', 't.task_date', 't.planned_start_date', 't.time_start', 't.time_end', 't.task_allocated', 't.task_allocated_to', 't.created_by',
            't.visibility', 'pt.project_id', 'pt.workstream_id', 'u.department_id', 'd.department as department_name',
            DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.middle_name, u.last_name)) as assignee_name"),
            DB::raw('(SELECT COUNT(*) FROM task_management_project_tasks pc WHERE pc.task_id = t.id) as links_total'),
            DB::raw('(SELECT COUNT(*) FROM task_management_subtasks sb WHERE sb.task_id = t.id) as subtasks_total'),
            DB::raw('(SELECT COUNT(*) FROM task_management_subtasks sb WHERE sb.task_id = t.id AND sb.is_done = 1) as subtasks_done'),
            DB::raw("(SELECT COUNT(*) FROM task_management_project_tasks px JOIN task_management_projects pxp ON pxp.id = px.project_id WHERE px.task_id = t.id AND pxp.sub_institute_id = t.sub_institute_id AND pxp.syear = t.SYEAR AND pxp.archived_at IS NULL AND UPPER(COALESCE(pxp.status, '')) <> 'ARCHIVED' AND (pxp.created_by = {$viewer} OR pxp.manager_id = {$viewer} OR pxp.sponsor_id = {$viewer})) as runs_project"),
        ];
        if ($extended && $linksOn) {
            // What the task stands for (a ticket, a calendar event ...), for its lenses: read with the task, not in a query of its own.
            $select[] = DB::raw('(SELECT tlx.source_type FROM task_links tlx WHERE tlx.task_id = t.id AND tlx.sub_institute_id = t.sub_institute_id LIMIT 1) as link_source');
        }

        $rows = $query->orderBy('pt.project_id')->orderBy('pt.workstream_id')->orderByRaw('COALESCE(t.planned_start_date, t.task_date)')->orderBy('t.id')
            ->limit(self::MAX_TASKS * 2 + 1)
            ->get($select);

        $tasks = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $tasks[$id] ??= ['row' => $row, 'projects' => [], 'home' => (int) $row->project_id, 'workstream_id' => $row->workstream_id ? (int) $row->workstream_id : null];
            $tasks[$id]['projects'][] = (int) $row->project_id;
            // The row sits under the LOWEST project id of the scope (the "MIN(project_id)" every reader of a two-project task already uses).
            if ((int) $row->project_id < $tasks[$id]['home']) {
                $tasks[$id]['home'] = (int) $row->project_id;
                $tasks[$id]['workstream_id'] = $row->workstream_id ? (int) $row->workstream_id : null;
            }
        }

        if (count($tasks) > self::MAX_TASKS) {
            return ['ok' => false, 'status' => 422, 'message' => 'There are more than ' . self::MAX_TASKS . ' tasks in this view. Narrow it by project, person or dates.'];
        }

        foreach ($tasks as $id => &$entry) {
            $entry['projects'] = array_values(array_unique($entry['projects']));
            sort($entry['projects']);
        }
        unset($entry);

        return ['ok' => true, 'status' => 200, 'message' => '', 'tasks' => $tasks];
    }

    /**
     * The filters that read the task itself, the same for a task filed in a project and for one filed in none (the person is applied by each, where its column is).
     *
     * @param  \Illuminate\Database\Query\Builder  $query  `task` as `t`, its assignee as `u`
     */
    private function applyTaskFilters($query, array $filters): void
    {
        if ($filters['statuses'] !== []) {
            $query->whereIn(DB::raw("UPPER(COALESCE(t.status, 'PENDING'))"), $this->foldStatuses($filters['statuses']));
        }
        if ($filters['department_id'] !== null) {
            // The ASSIGNEE's department, the meaning every other task reader gives the word.
            $query->where('u.department_id', (int) $filters['department_id']);
        }
        if ($filters['from'] !== null) {
            $query->where(fn ($q) => $q->whereNull('t.task_date')->orWhere('t.task_date', '>=', $filters['from']));
        }
        if ($filters['to'] !== null) {
            $query->where(fn ($q) => $q->whereNull('t.task_date')->orWhereRaw('COALESCE(t.planned_start_date, t.task_date) <= ?', [$filters['to']]));
        }
    }

    /**
     * The statuses a filter asks for, upper-cased, with the three spellings of "in progress" folded into one exactly as WorkspaceController::index() does it (the Analytics chart folds them, so
     * the list behind it must too): asking for IN-PROGRESS asks for 'IN-PROGRESS', 'IN PROGRESS' and 'IN-PROGRES'.
     *
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private function foldStatuses(array $statuses): array
    {
        $wanted = array_values(array_unique(array_map(fn ($s) => strtoupper(trim((string) $s)), $statuses)));
        if (in_array('IN-PROGRESS', $wanted, true)) {
            $wanted = array_values(array_unique(array_merge($wanted, ['IN PROGRESS', 'IN-PROGRES'])));
        }

        return $wanted;
    }

    // ── the unified timeline (CONTRACT 3.4) ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Every workstream of these projects, keyed by id.
     *
     * @param  list<int>  $projectIds
     * @return \Illuminate\Support\Collection<int,object>
     */
    private function workstreamsOf(array $projectIds)
    {
        return DB::table('task_management_workstreams')->whereIn('project_id', $projectIds)->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'project_id', 'parent_id', 'name', 'code', 'kind', 'status', 'owner_id', 'start_date', 'due_date', 'sort_order'])->keyBy('id');
    }

    /**
     * The workstreams a workstream filter keeps: the ones named and every one under them. (The ones above them are kept by the rule that a workstream with something in its subtree is drawn.)
     *
     * @param  \Illuminate\Support\Collection<int,object>  $workstreams
     * @param  list<int>  $named
     * @return list<int>
     */
    private function workstreamSubtrees($workstreams, array $named): array
    {
        $keep = [];
        $queue = array_values(array_filter($named, fn ($id) => $workstreams->has((int) $id)));
        while ($queue !== []) {
            $id = (int) array_shift($queue);
            if (isset($keep[$id])) {
                continue;
            }
            $keep[$id] = true;
            foreach ($workstreams->where('parent_id', $id) as $child) {
                $queue[] = (int) $child->id;
            }
        }

        return array_keys($keep);
    }

    /**
     * Every lens a task has (CONTRACT 3.4): `project` when it is filed in a project in scope; `personal` when it is filed in none and its assignee is its giver or its creator; `assigned` when
     * its giver is somebody else; `ticket` / `event` when it stands for one (the same lenses name the ticket and event rows).
     *
     * @return list<string>
     */
    private function lenses(object $r, bool $filed): array
    {
        $assignee = (int) $r->task_allocated_to;
        $giver = $r->task_allocated !== null ? (int) $r->task_allocated : null;
        $lenses = [];
        if ($filed) {
            $lenses[] = 'project';
        } elseif ($assignee > 0 && (($giver !== null && $giver === $assignee) || (int) $r->created_by === $assignee)) {
            $lenses[] = 'personal';
        }
        if ($giver !== null && $assignee > 0 && $giver !== $assignee) {
            $lenses[] = 'assigned';
        }
        $source = $r->link_source ?? null;
        if ($source === LinkedTaskService::TICKET) {
            $lenses[] = 'ticket';
        }
        if ($source === LinkedTaskService::EVENT) {
            $lenses[] = 'event';
        }

        return $lenses;
    }

    /**
     * Does a row that is not a filed task pass the filters the viewer set? Every active filter has to be satisfiable by the row: a status (in the vocabulary of tasks), a person, a department,
     * a workstream, a window of dates. A row with no value for an active filter (a milestone has no person, a ticket no workstream) does not pass it.
     *
     * @param  array{status:string, person:?int, department:?int, workstream:?int, start:?string, due:?string}  $facts
     * @param  list<int>|null  $workstreamScope
     */
    private function passes(array $filters, ?array $workstreamScope, array $facts): bool
    {
        if ($filters['statuses'] !== [] && ! in_array(strtoupper(trim($facts['status'])), $this->foldStatuses($filters['statuses']), true)) {
            return false;
        }
        if ($filters['assignee_ids'] !== [] && ($facts['person'] === null || ! in_array($facts['person'], array_map('intval', $filters['assignee_ids']), true))) {
            return false;
        }
        if ($filters['department_id'] !== null && ($facts['department'] === null || (int) $facts['department'] !== (int) $filters['department_id'])) {
            return false;
        }
        if ($workstreamScope !== null && ($facts['workstream'] === null || ! in_array($facts['workstream'], $workstreamScope, true))) {
            return false;
        }
        $due = $facts['due'];
        $start = $facts['start'] ?? $due;
        if ($filters['from'] !== null && $due !== null && $due < $filters['from']) {
            return false;
        }
        if ($filters['to'] !== null && $start !== null && $start > $filters['to']) {
            return false;
        }

        return true;
    }

    /**
     * The tickets (project id => rows) that pass the filters and the lens: a ticket's person and status are its task's when it has one the viewer may see, its own otherwise (a ticket
     * status is read as the task status it stands for).
     *
     * @param  array<int,list<object>>  $tickets
     * @param  list<int>|null  $workstreamScope
     * @return array<int,list<object>>
     */
    private function keepTickets(array $tickets, array $filters, ?array $workstreamScope): array
    {
        if ($tickets === [] || ($filters['types'] !== [] && ! in_array('ticket', $filters['types'], true))) {
            return [];
        }

        $out = [];
        foreach ($tickets as $projectId => $list) {
            foreach ($list as $t) {
                $hasTask = isset($t->task_id) && $t->task_id !== null;
                $passes = $this->passes($filters, $workstreamScope, [
                    'status' => $hasTask ? ($t->task_status ?: 'PENDING') : LinkedTaskService::ticketToTaskStatus($t->status),
                    'person' => $hasTask && $t->task_allocated_to ? (int) $t->task_allocated_to : ($t->assigned_to ? (int) $t->assigned_to : null),
                    'department' => $hasTask && $t->task_allocated_to ? ($t->task_department_id ? (int) $t->task_department_id : null) : ($t->owner_department_id ? (int) $t->owner_department_id : null),
                    'workstream' => null,
                    'start' => $hasTask ? $t->planned_start_date : null,
                    'due' => $hasTask ? $t->task_date : null,
                ]);
                if ($passes) {
                    $out[(int) $projectId][] = $t;
                }
            }
        }

        return $out;
    }

    /**
     * The milestones (project id => rows) that pass the filters and the lens. A milestone has a status, a date and perhaps a workstream, and no person.
     *
     * @param  array<int,list<object>>  $milestones
     * @param  list<int>|null  $workstreamScope
     * @return array<int,list<object>>
     */
    private function keepMilestones(array $milestones, array $filters, ?array $workstreamScope): array
    {
        if ($filters['types'] !== [] && ! in_array('milestone', $filters['types'], true)) {
            return [];
        }

        $out = [];
        foreach ($milestones as $projectId => $list) {
            foreach ($list as $m) {
                if ($this->passes($filters, $workstreamScope, [
                    'status' => strtoupper(trim((string) $m->status)) === 'COMPLETED' ? 'COMPLETED' : 'PENDING',
                    'person' => null, 'department' => null,
                    'workstream' => $m->workstream_id ? (int) $m->workstream_id : null,
                    'start' => $m->target_date, 'due' => $m->target_date,
                ])) {
                    $out[(int) $projectId][] = $m;
                }
            }
        }

        return $out;
    }

    /**
     * The tasks that are filed in NO project and that this viewer may see, with what a row needs. WITHOUT a person asked for (`assignee_id[]`) only the viewer's OWN: the ones assigned to her,
     * given by her or made by her, for every viewer, the privileged tier included (a portfolio screen asks for this on its first load, and "everybody's" would blow the cap of 3000 in
     * a large organisation). WITH people asked for, those people's tasks, limited to the people whose calendar the viewer may see (`$visibleOwners()`: null = anybody, for a privileged
     * viewer). In both cases not PRIVATE (the Gantt's rule: only its assignee), not an ongoing responsibility, and by the rule every task reader uses for a task that stands for a record
     * (`whereVisibleTo`). One query.
     *
     * @param  callable():(list<int>|null)  $visibleOwners  asked only when people are named
     * @return array{ok:bool, status:int, message:string, tasks?:array<int,array<string,mixed>>}
     */
    private function unfiledTasks(array $context, array $filters, callable $visibleOwners, bool $privileged, bool $linksOn): array
    {
        $viewer = (int) $context['user_id'];

        $query = DB::table('task as t')
            ->leftJoin('tbluser as u', function ($join) {
                $join->on('u.id', '=', 't.task_allocated_to')->on('u.sub_institute_id', '=', 't.sub_institute_id');
            })
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'u.department_id')
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.SYEAR', $context['syear'])
            ->whereNull('t.deleted_at')
            // A row is somebody's: a task nobody holds is not on a person's line.
            ->whereNotNull('t.task_allocated_to')
            ->whereRaw(LinkedTaskService::notOngoingSql('t'))
            // Filed in no project at all.
            ->whereNotExists(fn ($exists) => $exists->select(DB::raw(1))->from('task_management_project_tasks as px')->whereColumn('px.task_id', 't.id'))
            ->where(fn ($q) => $q->whereNull('t.visibility')->orWhere('t.visibility', '<>', 'PRIVATE')->orWhere('t.task_allocated_to', $viewer));
        if ($filters['assignee_ids'] === []) {
            $query->where(fn ($q) => $q->where('t.task_allocated_to', $viewer)->orWhere('t.task_allocated', $viewer)->orWhere('t.created_by', $viewer));
        } else {
            $owners = $visibleOwners();
            if ($owners !== null) {
                $query->whereIn('t.task_allocated_to', $owners);
            }
            $query->whereIn('t.task_allocated_to', array_map('intval', $filters['assignee_ids']));
        }
        LinkedTaskService::whereVisibleTo($query, 't', $viewer, $privileged);
        $this->applyTaskFilters($query, $filters);

        $select = [
            't.id', 't.task_title', 't.status', 't.task_date', 't.planned_start_date', 't.time_start', 't.time_end', 't.task_allocated', 't.task_allocated_to', 't.created_by',
            't.visibility', 'u.department_id', 'd.department as department_name',
            DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.middle_name, u.last_name)) as assignee_name"),
            DB::raw('0 as links_total'),
            DB::raw('(SELECT COUNT(*) FROM task_management_subtasks sb WHERE sb.task_id = t.id) as subtasks_total'),
            DB::raw('(SELECT COUNT(*) FROM task_management_subtasks sb WHERE sb.task_id = t.id AND sb.is_done = 1) as subtasks_done'),
            DB::raw('0 as runs_project'),
        ];
        if ($linksOn) {
            $select[] = DB::raw('(SELECT tlx.source_type FROM task_links tlx WHERE tlx.task_id = t.id AND tlx.sub_institute_id = t.sub_institute_id LIMIT 1) as link_source');
        }

        $rows = $query->orderByRaw('COALESCE(t.planned_start_date, t.task_date)')->orderBy('t.id')->limit(self::MAX_TASKS + 1)->get($select);
        if ($rows->count() > self::MAX_TASKS) {
            return ['ok' => false, 'status' => 422, 'message' => 'There are more than ' . self::MAX_TASKS . ' tasks in this view. Narrow it by project, person or dates.'];
        }

        $tasks = [];
        foreach ($rows as $row) {
            $tasks[(int) $row->id] = ['row' => $row, 'projects' => [], 'home' => 0, 'workstream_id' => null, 'types' => $this->lenses($row, false)];
        }

        return ['ok' => true, 'status' => 200, 'message' => '', 'tasks' => $tasks];
    }

    /**
     * The calendar events linked to a project in scope, read by the Calendar's rules (CalendarFeedService::events): not deleted, of this organisation and school year, inside the window,
     * and (for a viewer who is not privileged) owned by a person whose calendar the viewer may see, and not PRIVATE unless the viewer owns it. A link to a workstream, a task or a ticket is
     * followed to the project it is filed in (a task or ticket to a project OF THE SCOPE). An event whose own task (`task_links` source calendar_event) is drawn in this answer is left out:
     * it is drawn once, as the task. One query. Grouped by project id.
     *
     * @param  list<int>  $projectIds
     * @param  list<int>|null  $visibleOwners
     * @param  list<int>|null  $workstreamScope
     * @param  list<int>  $drawnTaskIds
     * @return array<int,list<object>>
     */
    private function events(array $context, array $filters, array $projectIds, ?array $visibleOwners, bool $linksOn, ?array $workstreamScope, array $drawnTaskIds): array
    {
        $viewer = (int) $context['user_id'];
        $in = implode(', ', array_map('intval', $projectIds));
        $resolved = "CASE e.linked_type WHEN 'PROJECT' THEN e.linked_id"
            . " WHEN 'WORKSTREAM' THEN (SELECT ew.project_id FROM task_management_workstreams ew WHERE ew.id = e.linked_id)"
            . " WHEN 'TASK' THEN (SELECT MIN(ept.project_id) FROM task_management_project_tasks ept WHERE ept.task_id = e.linked_id AND ept.project_id IN ({$in}))"
            . (SupportProjects::ticketsReady()
                ? " WHEN 'TICKET' THEN (SELECT MIN(etk.project_id) FROM task_management_project_tickets etk WHERE etk.ticket_id = e.linked_id AND etk.sub_institute_id = e.sub_institute_id AND etk.project_id IN ({$in}))"
                : '')
            . ' END';

        $query = DB::table('task_management_calendar_events as e')
            ->leftJoin('tbluser as o', 'o.id', '=', 'e.owner_id')
            ->where('e.sub_institute_id', $context['sub_institute_id'])
            ->where('e.syear', $context['syear'])
            ->whereNull('e.deleted_at')
            ->whereIn('e.linked_type', ['PROJECT', 'WORKSTREAM', 'TASK', 'TICKET'])
            ->whereRaw("({$resolved}) IN ({$in})");
        if ($filters['from'] !== null) {
            $query->where('e.end_at', '>=', $filters['from'] . ' 00:00:00');
        }
        if ($filters['to'] !== null) {
            $query->where('e.start_at', '<=', $filters['to'] . ' 23:59:59');
        }
        if ($visibleOwners !== null) {
            $query->whereIn('e.owner_id', $visibleOwners);
            $query->where(fn ($q) => $q->whereNull('e.visibility')->orWhere('e.visibility', '<>', 'PRIVATE')->orWhere('e.owner_id', $viewer));
        }

        $select = [
            'e.id', 'e.title', 'e.start_at', 'e.end_at', 'e.all_day', 'e.status', 'e.owner_id', 'e.linked_type', 'e.linked_id',
            DB::raw("({$resolved}) as project_id"),
            DB::raw("CASE WHEN e.linked_type = 'WORKSTREAM' THEN e.linked_id END as workstream_id"),
            'o.department_id as owner_department_id',
            DB::raw("TRIM(CONCAT_WS(' ', o.first_name, o.middle_name, o.last_name)) as owner_name"),
        ];
        if ($linksOn) {
            $query->leftJoin('task_links as etl', function ($join) {
                $join->on('etl.source_id', '=', 'e.id')->on('etl.sub_institute_id', '=', 'e.sub_institute_id')->where('etl.source_type', '=', LinkedTaskService::EVENT);
            });
            $select[] = 'etl.task_id as linked_task_id';
        }

        $drawn = array_flip($drawnTaskIds);
        $out = [];
        foreach ($query->orderBy('e.start_at')->orderBy('e.id')->get($select) as $row) {
            if (isset($row->linked_task_id) && $row->linked_task_id !== null && isset($drawn[(int) $row->linked_task_id])) {
                continue;   // its task is on the timeline: drawn once, as the task
            }
            $start = substr((string) $row->start_at, 0, 10);
            $due = $row->end_at ? substr((string) $row->end_at, 0, 10) : $start;
            if ($this->passes($filters, $workstreamScope, [
                'status' => in_array(strtoupper(trim((string) $row->status)), ['COMPLETED', 'DONE'], true) ? 'COMPLETED' : 'PENDING',
                'person' => $row->owner_id ? (int) $row->owner_id : null,
                'department' => $row->owner_department_id ? (int) $row->owner_department_id : null,
                'workstream' => $row->workstream_id ? (int) $row->workstream_id : null,
                'start' => $start, 'due' => $due,
            ])) {
                $out[(int) $row->project_id][] = $row;
            }
        }

        return $out;
    }

    /**
     * An event is drawn for what it is: a day or a span on the line of its project (or workstream), never a thing to drag. Its dates are dates; `has_time` says whether it has an hour.
     *
     * @return array<string,mixed>
     */
    private function eventRow(object $e, string $parentKey, string $today): array
    {
        $start = substr((string) $e->start_at, 0, 10);
        $due = $e->end_at ? substr((string) $e->end_at, 0, 10) : $start;
        if ($due < $start) {
            $due = $start;
        }
        $done = in_array(strtoupper(trim((string) $e->status)), ['COMPLETED', 'DONE'], true);

        return [
            'key' => 'event:' . $e->id, 'id' => (string) $e->id, 'order' => 'event', 'kind' => 'event', 'parent' => $parentKey,
            'title' => (string) $e->title, 'status' => $e->status,
            'assignee' => $e->owner_id ? ['id' => (string) $e->owner_id, 'name' => $e->owner_name ?: null] : null,
            'start' => $start, 'due' => $due, 'has_time' => ! (bool) $e->all_day,
            'progress' => $done ? 100 : 0, 'overdue' => $due < $today && ! $done,
            'lock' => ['reason' => 'event'],
            'can' => ['move' => false, 'edit' => false, 'link' => false],
            'types' => ['event'],
        ];
    }

    /**
     * The line a person's unfiled tasks hang under: the person's name, the span of the tasks, how many are done and how many are late.
     *
     * @param  list<array<string,mixed>>  $entries
     * @return array<string,mixed>
     */
    private function groupRow(int $personId, array $entries, string $today): array
    {
        [$done, $total] = $this->tally($entries);
        $starts = array_filter(array_map(fn ($e) => $e['row']->planned_start_date ?? $e['row']->task_date, $entries));
        $dues = array_filter(array_map(fn ($e) => $e['row']->task_date, $entries));
        $name = (string) $entries[0]['row']->assignee_name;

        return [
            'key' => 'group:person:' . $personId, 'id' => (string) $personId, 'order' => 'group', 'kind' => 'group', 'parent' => null,
            'title' => $name, 'name' => $name,
            'start' => $starts !== [] ? min($starts) : null, 'due' => $dues !== [] ? max($dues) : null, 'has_time' => false,
            'progress' => $total > 0 ? (int) round($done * 100 / $total) : 0,
            'progress_basis' => ['done' => $done, 'total' => $total, 'source' => 'tasks'],
            'counts' => ['tasks' => $total, 'overdue' => count(array_filter($entries, fn ($e) => $this->isOverdue($e['row'], $today)))],
            'can' => ['move' => false, 'edit' => false, 'link' => false],
            'lock' => null,
        ];
    }

    /**
     * Does this workstream, or one under it, hold anything to draw: a task, or something that hangs on a workstream itself (a milestone, an event)?
     *
     * @param  \Illuminate\Support\Collection<int,\Illuminate\Support\Collection<int,object>>  $byParent
     * @param  array<int,list<array<string,mixed>>>  $tasksOfProject
     * @param  array<int,bool>  $directOn  workstream id => something hangs on it
     */
    private function workstreamHasContent(object $ws, $byParent, array $tasksOfProject, array $directOn): bool
    {
        return isset($directOn[(int) $ws->id]) || $this->workstreamHasTasks($ws, $byParent, $tasksOfProject)
            || $byParent->get((int) $ws->id, collect())->contains(fn ($child) => $this->workstreamHasContent($child, $byParent, $tasksOfProject, $directOn));
    }

    /**
     * For the (rare) task filed in several projects: the projects it is filed in that this viewer may see, for the "also in ..." chip. One query, asked only when there is such a task.
     *
     * @param  array<int,array<string,mixed>>  $tasks
     * @return array<int,list<array{id:string,name:string}>> task id => projects (the home included: the row drops it)
     */
    private function alsoIn(array $tasks, int $tenant, string $syear, ProjectVisibility $visibility): array
    {
        $ids = array_keys(array_filter($tasks, fn ($t) => (int) $t['row']->links_total > 1));
        $query = DB::table('task_management_project_tasks as pt')->join('task_management_projects as p', 'p.id', '=', 'pt.project_id')
            ->whereIn('pt.task_id', $ids)->where('p.sub_institute_id', $tenant)->where('p.syear', $syear);
        $visibility->whereVisible($query, 'p');

        $out = [];
        foreach ($query->orderBy('p.id')->get(['pt.task_id', 'p.id', 'p.name']) as $row) {
            $out[(int) $row->task_id][] = ['id' => (string) $row->id, 'name' => (string) $row->name];
        }

        return $out;
    }

    // ── what hangs beside the tasks ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<int>  $projectIds
     * @return array<int,list<object>> project id => milestones
     */
    private function milestones(array $context, array $projectIds, array $filters): array
    {
        $query = DB::table('task_management_milestones as m')
            ->where('m.sub_institute_id', $context['sub_institute_id'])->where('m.syear', $context['syear'])
            ->whereIn('m.project_id', $projectIds);
        if ($filters['from'] !== null) {
            $query->where('m.target_date', '>=', $filters['from']);
        }
        if ($filters['to'] !== null) {
            $query->where('m.target_date', '<=', $filters['to']);
        }

        $out = [];
        foreach ($query->orderBy('m.target_date')->orderBy('m.id')->get(['m.id', 'm.project_id', 'm.workstream_id', 'm.name', 'm.target_date', 'm.status']) as $row) {
            $out[(int) $row->project_id][] = $row;
        }

        return $out;
    }

    /**
     * The tickets linked to the projects, each with the task it has, if that task is alive and this viewer may see it (one query, the task joined on).
     *
     * @param  list<int>  $projectIds
     * @return array<int,list<object>> project id => tickets
     */
    private function tickets(array $context, array $projectIds, ProjectVisibility $visibility, bool $privileged, bool $linksOn): array
    {
        if (! SupportProjects::ticketsReady()) {
            return [];
        }

        $viewer = (int) $context['user_id'];
        $query = DB::table('task_management_project_tickets as l')
            ->join('crm_tickets as k', function ($join) {
                $join->on('k.id', '=', 'l.ticket_id')->on('k.sub_institute_id', '=', 'l.sub_institute_id');
            })
            ->leftJoin('crm_organizations as o', 'o.id', '=', 'k.organization_id')
            ->leftJoin('tbluser as owner', 'owner.id', '=', 'k.assigned_to')
            ->where('l.sub_institute_id', $context['sub_institute_id'])
            ->whereIn('l.project_id', $projectIds)
            ->whereNull('k.deleted_at');

        $select = ['l.project_id', 'k.id', 'k.ticket_no', 'k.title', 'k.status', 'k.priority', 'k.organization_id', 'o.name as organization_name', 'k.assigned_to',
            DB::raw("TRIM(CONCAT_WS(' ', owner.first_name, owner.middle_name, owner.last_name)) as owner_name"), 'owner.department_id as owner_department_id'];

        if ($linksOn) {
            // The ticket's own task, when it has one that is alive and that this viewer may see (the visibility rule is the one every task reader uses, written into the join).
            $query->leftJoin('task_links as tl', function ($join) {
                $join->on('tl.source_id', '=', 'k.id')->on('tl.sub_institute_id', '=', 'k.sub_institute_id')->where('tl.source_type', '=', LinkedTaskService::TICKET);
            })->leftJoin('task as t', function ($join) use ($viewer, $privileged) {
                $join->on('t.id', '=', 'tl.task_id')->whereNull('t.deleted_at')->whereRaw(LinkedTaskService::visibleToSql('t', $viewer, $privileged));
            })->leftJoin('tbluser as tu', 'tu.id', '=', 't.task_allocated_to');
            $select = array_merge($select, [
                't.id as task_id', 't.task_title', 't.status as task_status', 't.task_date', 't.planned_start_date', 't.time_start', 't.task_allocated', 't.task_allocated_to', 't.created_by as task_created_by',
                DB::raw("TRIM(CONCAT_WS(' ', tu.first_name, tu.middle_name, tu.last_name)) as task_assignee_name"), 'tu.department_id as task_department_id',
            ]);
        }

        $out = [];
        foreach ($query->orderBy('l.id')->get($select) as $row) {
            $out[(int) $row->project_id][] = $row;
        }

        return $out;
    }

    /**
     * The dependencies between the tasks that are drawn, with the state each is in NOW. An edge is kept only when its two tasks are both drawn AND share a project of this scope: the
     * real data has edges that point at a deleted task and edges between two tasks that no longer share a project (tenant 3), and neither is counted, invented a project for, or allowed to throw.
     *
     * @param  array<int,array<string,mixed>>  $drawn  task id => ['row' => task row, 'projects' => [...]]
     * @return list<array<string,mixed>>
     */
    private function dependencies(array $context, array $drawn): array
    {
        if (count($drawn) < 2) {
            return [];
        }

        $ids = array_keys($drawn);
        $edges = DB::table('task_management_dependencies as d')
            ->where('d.sub_institute_id', $context['sub_institute_id'])->where('d.syear', $context['syear'])
            ->whereIn('d.predecessor_task_id', $ids)->whereIn('d.successor_task_id', $ids)
            ->orderBy('d.id')
            ->get(['d.id', 'd.predecessor_task_id', 'd.successor_task_id', 'd.dependency_type', 'd.lag_days', 'd.project_id']);

        $out = [];
        foreach ($edges as $edge) {
            $p = (int) $edge->predecessor_task_id;
            $s = (int) $edge->successor_task_id;
            if ($p === $s || ! isset($drawn[$p], $drawn[$s])) {
                continue;
            }

            $shared = array_values(array_intersect($drawn[$p]['projects'], $drawn[$s]['projects']));
            if ($shared === []) {
                continue;   // no project in common: never invent one
            }
            $project = in_array((int) $edge->project_id, $shared, true) ? (int) $edge->project_id : $shared[0];

            $pr = $drawn[$p]['row'];
            $sr = $drawn[$s]['row'];
            $schedule = DependencyScheduleRules::schedule($edge->dependency_type, (int) $edge->lag_days, $pr->planned_start_date, $pr->task_date, $sr->planned_start_date, $sr->task_date);

            $out[] = [
                'id' => (string) $edge->id,
                'type' => $schedule['type'],
                'lag_days' => (int) $edge->lag_days,
                'predecessor' => (string) $p,
                'successor' => (string) $s,
                'predecessor_key' => 'task:' . $p,
                'successor_key' => 'task:' . $s,
                'project_id' => (string) $project,
                'state' => DependencyScheduleRules::state($edge->dependency_type, (int) $edge->lag_days, $pr->planned_start_date, $pr->task_date, $sr->planned_start_date, $sr->task_date),
                'implied_date' => $schedule['implied_date'],
                'blocking' => ! $this->isDone($pr->status) && ! $this->isDone($sr->status),
            ];
        }

        return $out;
    }

    // ── rows ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<array<string,mixed>>  $own  the task entries filed under this project
     * @param  array<int,object>  $projects
     * @return array<string,mixed>
     */
    private function projectRow(object $project, ?string $parentKey, array $own, array $projects, string $today, int $viewerId, bool $privileged): array
    {
        [$done, $total] = $this->tally($own);
        $overdue = count(array_filter($own, fn ($e) => $this->isOverdue($e['row'], $today)));

        return [
            'key' => 'project:' . $project->id, 'id' => (string) $project->id, 'order' => 'project', 'kind' => 'project', 'parent' => $parentKey,
            'title' => $project->name, 'name' => $project->name, 'code' => $project->code, 'status' => $project->status,
            'project_kind' => SupportProjects::kindOf($project),
            'customer' => ($project->crm_organization_id ?? null) ? ['id' => (string) $project->crm_organization_id, 'name' => $project->customer_name] : null,
            'start' => $project->start_date, 'due' => $project->due_date, 'has_time' => false,
            'progress' => $total > 0 ? (int) round($done * 100 / $total) : 0,
            'progress_basis' => ['done' => $done, 'total' => $total, 'source' => 'tasks'],
            'counts' => ['tasks' => $total, 'overdue' => $overdue],
            'overdue' => $project->due_date !== null && $project->due_date < $today && ! in_array(strtoupper((string) $project->status), ['COMPLETED', 'ARCHIVED'], true),
            'archived' => $project->archived_at !== null,
            'can' => ['move' => false, 'edit' => $this->runs($project, $viewerId), 'link' => false],
            'lock' => null,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $subtreeTasks  every task entry under this workstream and its children
     * @return array<string,mixed>
     */
    private function workstreamRow(object $ws, string $parentKey, array $subtreeTasks): array
    {
        [$done, $total] = $this->tally($subtreeTasks);
        $starts = array_filter(array_map(fn ($e) => $e['row']->planned_start_date ?? $e['row']->task_date, $subtreeTasks));
        $dues = array_filter(array_map(fn ($e) => $e['row']->task_date, $subtreeTasks));

        return [
            'key' => 'workstream:' . $ws->id, 'id' => (string) $ws->id, 'order' => 'workstream', 'kind' => 'workstream', 'parent' => $parentKey,
            'title' => $ws->name, 'name' => $ws->name, 'code' => $ws->code, 'status' => $ws->status, 'workstream_kind' => $ws->kind,
            'start' => $ws->start_date ?? ($starts !== [] ? min($starts) : null),
            'due' => $ws->due_date ?? ($dues !== [] ? max($dues) : null),
            'summary' => ['start' => $starts !== [] ? min($starts) : null, 'due' => $dues !== [] ? max($dues) : null],
            'has_time' => false,
            'progress' => $total > 0 ? (int) round($done * 100 / $total) : 0,
            'progress_basis' => ['done' => $done, 'total' => $total, 'source' => 'tasks'],
            'counts' => ['tasks' => $total],
            'can' => ['move' => false, 'edit' => false, 'link' => false],
            'lock' => null,
        ];
    }

    /**
     * Emit one task row (and, when it has no due date, its place in the Unscheduled tray). The row is recorded as drawn, so its dependencies can be looked up.
     *
     * @param  array<string,mixed>  $entry
     */
    private function emitTask(array $entry, string $parentKey, array &$rows, array &$unscheduled, array &$drawnTasks, array $sources, array $alsoIn, string $today, int $viewerId, bool $privileged): void
    {
        $row = $this->taskRow($entry, $parentKey, $sources[(int) $entry['row']->id] ?? null, $alsoIn[(int) $entry['row']->id] ?? [], $today, $viewerId, $privileged);
        $rows[] = $row;
        $drawnTasks[(int) $entry['row']->id] = ['row' => $entry['row'], 'projects' => $entry['projects']];
        if ($row['due'] === null) {
            $unscheduled[] = $row;
        }
    }

    /**
     * @param  array<string,mixed>  $entry
     * @param  array<string,mixed>|null  $source
     * @param  list<array{id:string,name:string}>  $alsoIn
     * @return array<string,mixed>
     */
    private function taskRow(array $entry, string $parentKey, ?array $source, array $alsoIn, string $today, int $viewerId, bool $privileged): array
    {
        $r = $entry['row'];
        $done = $this->isDone($r->status);
        $authority = $this->taskAuthority($r, $viewerId, $privileged);
        // Where the date is not the task's to change: a calendar event owns the day of the task that stands for it.
        $locked = $source !== null && ($source['type'] ?? null) === LinkedTaskService::EVENT;
        $lock = $locked ? ['reason' => 'The date of this task comes from a calendar event. Change it there, and the task follows.']
            : ($done ? ['reason' => 'This task is completed. Reopen it first.'] : null);

        $subTotal = (int) $r->subtasks_total;
        $progress = $subTotal > 0 ? (int) round(((int) $r->subtasks_done) * 100 / $subTotal) : ($done ? 100 : 0);
        // Every project this viewer may see that holds the task (the ones in this scope and, when the task has other homes, those too), and the others by name for the chip.
        $others = array_values(array_filter($alsoIn, fn ($p) => (int) $p['id'] !== (int) $entry['home']));
        $allProjects = array_values(array_unique(array_merge(array_map('strval', $entry['projects']), array_column($alsoIn, 'id'))));
        sort($allProjects, SORT_NUMERIC);

        return [
            'key' => 'task:' . $r->id, 'id' => (string) $r->id, 'order' => 'task', 'kind' => 'task', 'parent' => $parentKey,
            'title' => $r->task_title, 'status' => $r->status ?: 'PENDING',
            'assignee' => $r->task_allocated_to ? [
                'id' => (string) $r->task_allocated_to, 'name' => $r->assignee_name ?: null,
                'department' => $r->department_name ?: null, 'department_id' => $r->department_id ? (string) $r->department_id : null,
            ] : null,
            'start' => $r->planned_start_date, 'due' => $r->task_date,
            'has_time' => $r->time_start !== null && $r->time_start !== '',
            'inverted' => $r->planned_start_date !== null && $r->task_date !== null && $r->planned_start_date > $r->task_date,
            'progress' => $progress,
            'overdue' => $this->isOverdue($r, $today),
            'source' => $source !== null ? ['kind' => $source['kind'] ?? 'action', 'type' => $source['type'] ?? null, 'label' => $source['label'] ?? null, 'url' => $source['url'] ?? null] : null,
            'lock' => $lock,
            'can' => ['move' => $authority && $lock === null, 'edit' => $authority, 'link' => $privileged],
            'version' => ['planned_start_date' => $r->planned_start_date, 'due_date' => $r->task_date],
            'workstream_id' => $entry['workstream_id'] ? (string) $entry['workstream_id'] : null,
            // A task filed in no project (the unified timeline's `unfiled`) has no home.
            'project_id' => $entry['home'] ? (string) $entry['home'] : null,
        ] + (count($allProjects) > 1 ? ['project_ids' => $allProjects, 'also_in' => $others] : [])
          + (isset($entry['types']) ? ['types' => $entry['types']] : []);
    }

    /**
     * A ticket is a ROW. If it has a task that is alive and that this viewer may see, the task's bar is drawn on the ticket's row (`task`), and the row takes its dates.
     *
     * @return array<string,mixed>
     */
    private function ticketRow(object $t, string $parentKey, bool $mayReadText, string $today, int $viewerId, bool $privileged): array
    {
        $hasTask = isset($t->task_id) && $t->task_id !== null;
        $task = null;
        if ($hasTask) {
            $done = $this->isDone($t->task_status);
            $authority = (int) $t->task_allocated_to === $viewerId || (int) $t->task_allocated === $viewerId || (int) $t->task_created_by === $viewerId || $privileged;
            $task = [
                'id' => (string) $t->task_id, 'title' => $mayReadText ? $t->task_title : null, 'status' => $t->task_status ?: 'PENDING',
                'assignee' => $t->task_allocated_to ? ['id' => (string) $t->task_allocated_to, 'name' => $t->task_assignee_name ?: null] : null,
                'start' => $t->planned_start_date, 'due' => $t->task_date, 'has_time' => $t->time_start !== null && $t->time_start !== '',
                'progress' => $done ? 100 : 0, 'overdue' => $t->task_date !== null && $t->task_date < $today && ! $done,
                'can' => ['move' => $authority && ! $done, 'edit' => $authority, 'link' => false],
                'version' => ['planned_start_date' => $t->planned_start_date, 'due_date' => $t->task_date],
            ];
        }

        return [
            'key' => 'ticket:' . $t->id, 'id' => (string) $t->id, 'order' => 'ticket', 'kind' => 'ticket', 'parent' => $parentKey,
            'title' => $mayReadText ? $t->title : null, 'ticket_no' => $mayReadText ? $t->ticket_no : null, 'redacted' => ! $mayReadText,
            'status' => $t->status, 'priority' => $t->priority,
            'organization' => $mayReadText && $t->organization_id ? ['id' => (string) $t->organization_id, 'name' => $t->organization_name] : null,
            'assignee' => $t->assigned_to ? ['id' => (string) $t->assigned_to, 'name' => $t->owner_name ?: null] : null,
            'has_task' => $hasTask, 'task' => $task,
            'start' => $task['start'] ?? null, 'due' => $task['due'] ?? null, 'has_time' => $task['has_time'] ?? false,
            'progress' => $task['progress'] ?? (strtoupper((string) $t->status) === 'CLOSED' ? 100 : 0),
            'overdue' => $task['overdue'] ?? false,
            'can' => ['move' => $task['can']['move'] ?? false, 'edit' => false, 'link' => false],
            'lock' => null,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int,object>  $workstreams
     * @return array<string,mixed>
     */
    private function milestoneRow(object $m, string $projectKey, $workstreams, string $today, bool $privileged): array
    {
        $parent = $m->workstream_id && $workstreams->has((int) $m->workstream_id) ? 'workstream:' . $m->workstream_id : $projectKey;

        return [
            'key' => 'milestone:' . $m->id, 'id' => (string) $m->id, 'order' => 'milestone', 'kind' => 'milestone', 'parent' => $parent,
            'title' => $m->name, 'name' => $m->name, 'status' => $m->status,
            'start' => $m->target_date, 'due' => $m->target_date, 'has_time' => false,
            'progress' => strtoupper((string) $m->status) === 'COMPLETED' ? 100 : 0,
            'overdue' => $m->target_date < $today && strtoupper((string) $m->status) !== 'COMPLETED',
            // The route that moves a milestone asks for a privileged role (and, for a Support Project, the project's own authority inside): until that gate is widened, only a privileged viewer can.
            'can' => ['move' => $privileged, 'edit' => $privileged, 'link' => false],
            'lock' => null,
            'version' => ['target_date' => $m->target_date],
        ];
    }

    // ── small things ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function ok(array $meta, array $rows, array $dependencies, array $unscheduled): array
    {
        return [
            'ok' => true, 'status' => 200, 'message' => 'Gantt retrieved successfully.',
            'data' => ['meta' => $meta, 'rows' => $rows, 'dependencies' => $dependencies, 'unscheduled' => $unscheduled],
        ];
    }

    /** May the viewer move or edit THIS task? The rule of TaskEditAccess, computed from what the one query already read. */
    private function taskAuthority(object $r, int $viewerId, bool $privileged): bool
    {
        return $privileged
            || (int) $r->task_allocated_to === $viewerId
            || (int) $r->task_allocated === $viewerId
            || (int) $r->created_by === $viewerId
            || (int) $r->runs_project > 0;
    }

    private function runs(object $project, int $viewerId): bool
    {
        return $viewerId > 0 && in_array($viewerId, [(int) $project->created_by, (int) $project->manager_id, (int) $project->sponsor_id], true);
    }

    private function isDone(?string $status): bool
    {
        return strtoupper(trim((string) $status)) === 'COMPLETED';
    }

    private function isOverdue(object $row, string $today): bool
    {
        return $row->task_date !== null && $row->task_date < $today && ! $this->isDone($row->status);
    }

    /**
     * @param  list<array<string,mixed>>  $entries
     * @return array{0:int,1:int} done, total
     */
    private function tally(array $entries): array
    {
        $total = count($entries);
        $done = count(array_filter($entries, fn ($e) => $this->isDone($e['row']->status)));

        return [$done, $total];
    }

    /**
     * @param  array<int,list<array<string,mixed>>>  $byWorkstream
     * @return list<array<string,mixed>>
     */
    private function flatten(array $byWorkstream): array
    {
        return array_merge(...array_values($byWorkstream ?: [[]]));
    }

    /**
     * @param  \Illuminate\Support\Collection<int,\Illuminate\Support\Collection<int,object>>  $byParent
     * @param  array<int,list<array<string,mixed>>>  $tasksOfProject
     */
    private function workstreamHasTasks(object $ws, $byParent, array $tasksOfProject): bool
    {
        return $this->flattenSubtree($ws, $byParent, $tasksOfProject) !== [];
    }

    /**
     * @param  \Illuminate\Support\Collection<int,\Illuminate\Support\Collection<int,object>>  $byParent
     * @param  array<int,list<array<string,mixed>>>  $tasksOfProject
     * @return list<array<string,mixed>>
     */
    private function flattenSubtree(object $ws, $byParent, array $tasksOfProject): array
    {
        $out = $tasksOfProject[(int) $ws->id] ?? [];
        foreach ($byParent->get((int) $ws->id, collect()) as $child) {
            $out = array_merge($out, $this->flattenSubtree($child, $byParent, $tasksOfProject));
        }

        return $out;
    }

    /**
     * The window the rows occupy: what was asked for, else the extent of every dated row (null when nothing is dated).
     *
     * @param  list<array<string,mixed>>  $rows
     * @return array{from:?string,to:?string}
     */
    private function range(array $filters, array $rows): array
    {
        $dates = [];
        foreach ($rows as $row) {
            foreach (['start', 'due'] as $field) {
                if (! empty($row[$field])) {
                    $dates[] = (string) $row[$field];
                }
            }
        }

        return [
            'from' => $filters['from'] ?? ($dates !== [] ? min($dates) : null),
            'to' => $filters['to'] ?? ($dates !== [] ? max($dates) : null),
        ];
    }
}
