<?php

namespace App\Services\TaskManagement\CrmMirror;

use App\Services\Crm\DealOutcomes;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskOptionSetService;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Every CRM record that is given to a person gives that person a task (Docs/task-integration/CONTRACT.md C3; owner decision, 8 Dec 2026).
 *
 * WHAT IT DOES, per record type in config/task_link_sources.php, for one organisation:
 *   - a record that is assigned, not deleted and OPEN, with no task yet     -> LinkedTaskService::ensure()   (created)
 *   - a record that already has a task                                      -> the assignee follows the record, and the fields the record owns (title, description,
 *     priority, and the due date where the record has a real one) are rewritten (updated / unchanged)
 *   - a CLOSED record with no task                                          -> nothing (skipped: "record is closed")
 *   - a record that is GONE (deleted, hard-deleted, an event cancelled) while its action task is still open -> the task is completed and marked "ended by the record"
 * It never writes the CRM record. Tickets and calendar events are the only records whose status travels the other way too, and that is LinkedTaskService's job, not this class's.
 *
 * ONGOING RESPONSIBILITIES (CONTRACT C9). A registry entry with `nature => ongoing` (the organization owner) is not an action: it has no date, a person cannot complete it, it moves
 * to the new owner, it ends only when nobody owns the record, and an owner appearing again reopens the SAME task. runOngoingType() does that; every other type goes through runType().
 *
 * DRY RUN (`$apply = false`) reads exactly what an apply would read and writes nothing: the counts are what an apply would report. tests/Feature/CrmAssignmentMirrorTest pins that
 * the two agree.
 *
 * ── HOW THE TASK'S STATUS FOLLOWS THE RECORD, AND WHY IT NEVER FIGHTS A PERSON ─────────────────────────────────────────────────────────────────────────────────
 * For the usual record (mode `close`) the status only follows when the RECORD closes: the task is completed. A person who finishes their task while the lead is still open
 * is never overruled, so a completed task is not reopened just because the record is still open. A task is reopened only when the record reopens, and to know that the
 * mirror keeps ONE MARK ON THE LINK ROW: `task_links.source_completed_at`, "this task is finished because its record closed". It is set when the mirror completes a task because
 * the record closed (or finds it already completed when the record closes), and cleared when the mirror reopens the task or finds a person has reopened it. A reopen happens only
 * when the mark is set: a task a person finished while the record is open has no mark and stays finished.
 * (The mark was `task.updated_by = 0` at first. The real `task` table refuses it: updated_by, created_by and deleted_by are foreign keys to tbluser, so 0 fails with 23000/1452.
 * Every actor this class hands to a writer is a real, ACTIVE user of the organisation: the record's creator when that is one, else its assignee. A disabled creator would make
 * the task vanish from the legacy readers that inner-join active users.)
 * Pushes that a person could undo (completing, or parking a task whose record is closed or on hold) only happen when the record changed at or after the task did, so the mirror
 * never re-applies something a person has just reversed.
 * For tickets and calendar events (mode `follow`) the two sides share one status, kept equal both ways by LinkedTaskService, so the record's status is simply followed.
 * A status the organisation does not have is never attempted: the row is skipped with the reason, in a dry run and in an apply alike.
 * A record that nobody holds any more (its owner was cleared) while its ACTION task is still open leaves the task exactly as it is (a task is never silently taken from a person);
 * those tasks are counted ("record no longer assigned, task left as is") so somebody can see them. A person who DELETED an action task keeps their decision: it is not made again.
 */
final class CrmAssignmentMirror
{
    public const SKIP_CLOSED = 'record is closed';

    public const SKIP_NOT_A_USER = 'assignee is not a user of this organisation';

    public const SKIP_DISABLED = 'assignee is disabled or removed';

    public const SKIP_TASK_GONE = 'its task was deleted';

    public const SKIP_UNASSIGNED = 'record no longer assigned, task left as is';

    public const SKIP_NO_ACTOR = 'nobody active to record the change';

    public const SKIP_ARCHIVED = 'organization is archived, so nobody looks after it';

    public const SKIP_NO_YEAR = 'no academic year for this organisation';

    public const NOTE_NO_MARK = 'task_links.source_completed_at does not exist yet (migration 2027_01_10_094100): a record that reopens will not reopen its finished task until it does';

    public const NOTE_NO_YEAR = 'the organisation has no academic year, so no task can be given a school year; nothing was written';

    public const NOTE_OFF = 'Linked tasks are switched off (TASK_LINKS_ENABLED); nothing was done.';

    /** The counters every record type reports, and the run result sums. */
    public const COUNTERS = ['ended_record_gone', 'event_window', 'ongoing_created', 'ongoing_moved', 'ongoing_ended', 'ongoing_reopened', 'ongoing_repointed'];

    /** Event status -> the task status it stands for (CONTRACT C2, brief for Track C). A Cancelled event has nothing left to do: see sourceBucket(). */
    private const EVENT_STATUS = ['Planned' => 'PENDING', 'Held' => 'COMPLETED', 'Cancelled' => 'ON HOLD'];

    public function __construct(private readonly LinkedTaskService $links, private readonly TaskOptionSetService $optionSets)
    {
    }

    /** The reason a row is skipped when the organisation has no such task status. */
    public static function skipNoStatus(string $status): string
    {
        return "organisation has no '{$status}' task status";
    }

    /** The reason an event is not given its task yet: it is further away than the registry's window. */
    public static function skipLater(int $days): string
    {
        return "starts more than {$days} days from now: its task is made when it comes into that window";
    }

    /** @return array<string, array<string,mixed>> */
    public static function registry(): array
    {
        return (array) config('task_link_sources', []);
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::registry());
    }

    /** @return array<string,int> every counter at zero */
    public static function emptyCounters(): array
    {
        return array_fill_keys(self::COUNTERS, 0);
    }

    /**
     * Organisations that have work for a run: an assigned record in the window, an event coming into its window, an open task whose record is gone, a customer
     * responsibility to keep (it can end without any record being edited), or an old `org_account` link to fold in.
     *
     * @param  list<string>|null  $types
     * @return list<int>
     */
    public function tenantsWithWork(?DateTimeInterface $since, ?array $types = null): array
    {
        $found = [];
        $take = function ($values) use (&$found) {
            foreach ($values as $value) {
                if ((int) $value > 0) {
                    $found[(int) $value] = true;
                }
            }
        };

        foreach ($this->selected($types) as $type => $cfg) {
            $table = $cfg['table'];
            $tenantColumn = $cfg['tenant'] ?? 'sub_institute_id';
            $take($this->selection($type, $cfg, null, $since, null)->distinct()->pluck("{$table}.{$tenantColumn}"));
            if (! empty($cfg['create_window']) && $since !== null) {
                $take($this->windowSelection($type, $cfg, null)->distinct()->pluck("{$table}.{$tenantColumn}"));
            }
            $take($this->goneQuery($type, $cfg, null)->distinct()->pluck('l.sub_institute_id'));
            $kept = array_merge(LinkedTaskService::nature($type) === 'ongoing' ? [$type] : [], array_keys((array) ($cfg['replaces'] ?? [])));
            if ($kept !== []) {
                $take(DB::table('task_links')->whereIn('source_type', $kept)->distinct()->pluck('sub_institute_id'));
            }
        }
        $ids = array_keys($found);
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<string>|null  $types  null = every registered type
     * @return array<string,mixed> enabled, applied, tenant, syear, since, types (per type: created, updated, unchanged, skipped, examined, truncated + COUNTERS), load, notes, the COUNTERS summed,
     *                              and skipped_no_academic_year (assigned records a tenant with no academic year got nothing for)
     */
    public function run(int $tenantId, ?string $syear, ?DateTimeInterface $since, ?array $types, bool $apply, int $limit): array
    {
        $selected = $this->selected($types);

        $result = [
            'enabled' => LinkedTaskService::enabled(), 'applied' => $apply, 'tenant' => $tenantId, 'syear' => $syear,
            'since' => $since?->format('Y-m-d H:i:s'), 'types' => [], 'load' => [], 'notes' => [],
        ] + self::emptyCounters() + ['skipped_no_academic_year' => 0];
        if (! $result['enabled']) {
            $result['notes'][] = self::NOTE_OFF;

            return $result;
        }

        $syear = ($syear !== null && trim($syear) !== '') ? trim($syear) : TenantSyear::for($tenantId);
        $result['syear'] = $syear;
        if ($syear === null) {
            // Keep skipping (a wrong year would hide the task), but say how much was left undone, so that it is a number somebody can act on and not a silent nothing.
            $result['notes'][] = self::NOTE_NO_YEAR;
            foreach ($selected as $type => $cfg) {
                $result['skipped_no_academic_year'] += (int) $this->selection($type, $cfg, $tenantId, $since, null)->count();
            }

            return $result;
        }

        $markable = self::markColumnExists();
        if (! $markable) {
            $result['notes'][] = self::NOTE_NO_MARK;
        }

        $load = [];
        foreach ($selected as $type => $cfg) {
            $result['types'][$type] = LinkedTaskService::nature($type) === 'ongoing'
                ? $this->runOngoingType($type, $cfg, $tenantId, $syear, $since, $apply, max(1, $limit), $load, $markable)
                : $this->runType($type, $cfg, $tenantId, $syear, $since, $apply, max(1, $limit), $load, $markable);
        }
        foreach (self::COUNTERS as $counter) {
            $result[$counter] = array_sum(array_column($result['types'], $counter));
        }
        arsort($load);
        $result['load'] = $load;

        return $result;
    }

    // ── one record type (an action) ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string,mixed>  $cfg
     * @param  array<int,int>  $load  assignee id => tasks created (or that would be), added to
     * @return array<string,mixed> created, updated, unchanged, skipped (reason => n), examined, truncated, and the COUNTERS
     */
    private function runType(string $type, array $cfg, int $tenant, string $syear, ?DateTimeInterface $since, bool $apply, int $limit, array &$load, bool $markable): array
    {
        $out = $this->emptyOut();

        $idCol = $cfg['id'] ?? 'id';
        $assigneeCol = $cfg['assignee'];
        $creatorCol = $cfg['created_by'] ?? null;
        $updatedCol = $cfg['updated_at'] ?? 'updated_at';
        $mode = $cfg['mode'] ?? 'close';
        $kind = $cfg['kind'] ?? 'record';

        // An open task whose record is gone (deleted, hard-deleted) has nothing left to do: it is completed, marked as ended by the record.
        $this->endGoneRecords($type, $cfg, $tenant, $apply, $limit, $markable, $out);
        // A record that lost its owner leaves the task where it is, and somebody can see how many.
        $left = $this->unassignedLeftBehind($type, $cfg, $tenant, $since);
        if ($left > 0) {
            $out['skipped'][self::SKIP_UNASSIGNED] = $left;
        }

        [$rows, $out['truncated'], $windowIds] = $this->loadRows($type, $cfg, $tenant, null, $since, $limit);
        $out['examined'] = $rows->count();
        if ($rows->isEmpty()) {
            return $out;
        }

        $ids = $rows->pluck($idCol)->map(fn ($v) => (int) $v)->all();
        $links = $this->linkRows($tenant, $type, $ids, $markable);
        $tasks = $this->tasks($tenant, array_values(array_map(fn ($l) => (int) $l->task_id, $links)));
        $people = $this->users($tenant, array_merge(
            $rows->pluck($assigneeCol)->map(fn ($v) => (int) $v)->all(),
            $creatorCol ? $rows->pluck($creatorCol)->filter()->map(fn ($v) => (int) $v)->all() : [],
        ));
        $this->attachLookups($rows, (array) ($cfg['lookups'] ?? []), $tenant);

        foreach ($rows as $row) {
            $id = (int) $row->{$idCol};
            $assignee = (int) $row->{$assigneeCol};
            $creator = $creatorCol ? (int) ($row->{$creatorCol} ?? 0) : 0;
            // The person every write is attributed to (task.created_by / updated_by are foreign keys to tbluser, and the legacy readers inner-join ACTIVE users): the record's
            // creator when they are an active person of this organisation, else the assignee when they are, else nobody, and then nothing is written for the row.
            $actor = $this->actorFor($creator, $assignee, $people);
            $state = $this->assigneeProblem($people[$assignee] ?? null);
            $open = (int) $row->mirror_open === 1;
            $link = $links[$id] ?? null;

            // ── no task yet ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
            if ($link === null) {
                if (! $open) {
                    $this->skip($out, self::SKIP_CLOSED);
                } elseif ($state !== null || $actor === null) {
                    $this->skip($out, $state ?? self::SKIP_NOT_A_USER);
                } elseif ($this->beyondWindow($cfg, $row)) {
                    $this->skip($out, self::skipLater((int) $cfg['create_window']['days']));
                } else {
                    $fields = $this->fieldsFor($type, $cfg, $row);
                    $created = true;
                    if ($apply) {
                        $created = $this->links->ensure($tenant, $syear, $type, $id, $assignee, $actor, $fields)['created'];
                    }
                    if ($created) {
                        $out['created']++;
                        $load[$assignee] = ($load[$assignee] ?? 0) + 1;
                        if (isset($windowIds[$id])) {
                            $out['event_window']++;
                        }
                    } else {
                        $out['unchanged']++;
                    }
                }

                continue;
            }

            // ── it has a task ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
            $taskId = (int) $link->task_id;
            $task = $tasks[$taskId] ?? null;
            if ($task === null || $task->deleted_at !== null) {
                $this->skip($out, self::SKIP_TASK_GONE);

                continue;
            }

            // A cancelled event has nothing left to do: its task is completed, as a record that closes completes its task (and a person who resumes it afterwards wins).
            $cancelled = $kind === 'event' && $this->isCancelled($row);
            $rowMode = $cancelled ? 'close' : $mode;
            $bucket = $this->sourceBucket($cfg, $row, $open);
            $marked = $markable && ! empty($link->source_completed_at);
            $move = $actor === null ? null : $this->statusMove($rowMode, $bucket, $task, $row->{$updatedCol} ?? null, $actor, $marked);

            // A person who cannot receive work can still have a finished record's task completed or marked, but is never handed a reopened one.
            if ($state !== null && ($move === null || ! ($move['to'] === 'COMPLETED' || ($move['to'] === null && $move['mark'] === 'set')))) {
                $this->skip($out, $state);

                continue;
            }

            // A task status the organisation does not have is never attempted, and the row says so.
            if ($move !== null && $move['to'] !== null && $this->optionSets->resolveStatus($tenant, $move['to']) === null) {
                $this->skip($out, self::skipNoStatus($move['to']));

                continue;
            }

            $changed = false;
            if ($move !== null) {
                $changed = $this->applyMove($move, $type, $id, $taskId, $task, $tenant, $apply, $markable);
                if ($changed && $cancelled && $move['to'] === 'COMPLETED') {
                    $out['ended_record_gone']++;
                }
            }
            if ($bucket !== 'done' && $state === null && $actor !== null) {
                $fields = $this->fieldsFor($type, $cfg, $row);
                unset($fields['status']);
                $stillDone = LinkedTaskService::bucket($task->status) === 'done' && ! ($move !== null && $move['to'] !== null && $move['to'] !== 'COMPLETED');
                $names = $apply
                    ? $this->links->syncFromSource($tenant, $taskId, $assignee, $actor, $fields)
                    : $this->predictFieldChanges($task, $assignee, $fields, $stillDone);
                $changed = $changed || $names !== [];
            }
            $changed ? $out['updated']++ : $out['unchanged']++;
        }

        return $out;
    }

    // ── one record type (an ongoing responsibility) ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The organization owner: ONE task per CRM organization, whoever owns it by either screen (CONTRACT C9, Track C2).
     *
     *   holder = the Organization 360 owner (`owner` alias) when set, else the CRM organization's assignee. Nobody, or an archived 360 account, ends the responsibility.
     *   no task yet + a holder                -> created (no date), or the old task revived when somebody deleted it
     *   a live task + a holder                -> reopened when it was ended (the SAME task), moved to the holder, renamed, and re-stamped with the current school year
     *   a live open task + no holder          -> completed through the service and marked on the link: the task keeps its last holder
     *   its organization deleted or gone      -> endGoneRecords() (counted as ongoing_ended)
     * Old `org_account` links are re-pointed first (repointLegacyLinks), so a customer never has two responsibilities.
     *
     * @param  array<string,mixed>  $cfg
     * @param  array<int,int>  $load
     * @return array<string,mixed>
     */
    private function runOngoingType(string $type, array $cfg, int $tenant, string $syear, ?DateTimeInterface $since, bool $apply, int $limit, array &$load, bool $markable): array
    {
        $out = $this->emptyOut();

        $idCol = $cfg['id'] ?? 'id';
        $assigneeCol = $cfg['assignee'];
        $creatorCol = $cfg['created_by'] ?? null;

        $virtual = $this->repointLegacyLinks($type, $cfg, $tenant, $apply, $markable, $out);
        $this->endGoneRecords($type, $cfg, $tenant, $apply, $limit, $markable, $out);

        [$rows, $out['truncated']] = $this->loadRows($type, $cfg, $tenant, $syear, $since, $limit);
        $out['examined'] = $rows->count();
        if ($rows->isEmpty()) {
            return $out;
        }

        $ids = $rows->pluck($idCol)->map(fn ($v) => (int) $v)->all();
        $links = $this->linkRows($tenant, $type, $ids, $markable);
        foreach ($ids as $id) {
            // A dry run has not re-pointed the old link yet: read it as if it had, so the dry run says what the apply will.
            if (! isset($links[$id]) && isset($virtual[$id])) {
                $links[$id] = $virtual[$id];
            }
        }
        $tasks = $this->tasks($tenant, array_values(array_map(fn ($l) => (int) $l->task_id, $links)));
        $refs = array_merge(
            $rows->pluck($assigneeCol)->map(fn ($v) => (int) $v)->all(),
            ! empty($cfg['owner']) ? $rows->pluck($cfg['owner'])->map(fn ($v) => (int) $v)->all() : [],
            $creatorCol ? $rows->pluck($creatorCol)->filter()->map(fn ($v) => (int) $v)->all() : [],
        );
        foreach ($tasks as $task) {
            array_push($refs, (int) $task->task_allocated_to, (int) $task->task_allocated, (int) $task->created_by);
        }
        $people = $this->users($tenant, $refs);
        $this->attachLookups($rows, (array) ($cfg['lookups'] ?? []), $tenant);

        foreach ($rows as $row) {
            $id = (int) $row->{$idCol};
            $assigned = max(0, (int) ($row->{$assigneeCol} ?? 0));
            $owner = ! empty($cfg['owner']) ? (int) ($row->{$cfg['owner']} ?? 0) : 0;
            $holder = $owner > 0 ? $owner : $assigned;
            $over = ! empty($cfg['ends_when']) && (int) ($row->{$cfg['ends_when']} ?? 0) === 1;
            $active = $holder > 0 && ! $over;
            $creator = $creatorCol ? (int) ($row->{$creatorCol} ?? 0) : 0;
            $state = $holder > 0 ? $this->assigneeProblem($people[$holder] ?? null) : null;
            $actor = $holder > 0 ? $this->actorFor($creator, $holder, $people) : null;
            $link = $links[$id] ?? null;
            $task = $link !== null ? ($tasks[(int) $link->task_id] ?? null) : null;
            $live = $task !== null && $task->deleted_at === null;
            // A responsibility never has a date of its own, and it is stamped with the school year in force today so that it does not vanish at the rollover.
            $fields = $this->fieldsFor($type, $cfg, $row) + ['restamp_syear' => $syear];

            // ── no live task: make one (or bring the deleted one back) ──────────────────────────────────────────────────────────────────────────────────
            if (! $live) {
                if (! $active) {
                    $over ? $this->skip($out, self::SKIP_ARCHIVED) : $out['unchanged']++;
                } elseif ($state !== null || $actor === null) {
                    $this->skip($out, $state ?? self::SKIP_NOT_A_USER);
                } else {
                    $made = true;
                    if ($apply) {
                        // `revive`: a person who deleted a responsibility has not decided anything (an action task stays deleted, this one does not).
                        $made = $this->links->ensure($tenant, $syear, $type, $id, $holder, $actor, $fields + ['revive' => true])['created'];
                    }
                    if (! $made) {
                        $out['unchanged']++;
                    } elseif ($link !== null) {
                        $out['ongoing_reopened']++;
                        $out['updated']++;
                    } else {
                        $out['ongoing_created']++;
                        $out['created']++;
                        $load[$holder] = ($load[$holder] ?? 0) + 1;
                    }
                }

                continue;
            }

            $taskId = (int) $task->id;
            $finished = LinkedTaskService::bucket($task->status) === 'done';
            $marked = $markable && ! empty($link->source_completed_at);

            // ── nobody looks after it any more: the mirror ends it, and the task keeps its last holder ───────────────────────────────────────────────────
            if (! $active) {
                if ($finished) {
                    $out['unchanged']++;

                    continue;
                }
                $endActor = $this->firstActive([$creator, (int) $task->task_allocated_to, (int) $task->task_allocated, (int) $task->created_by], $people);
                if ($endActor === null) {
                    $this->skip($out, self::SKIP_NO_ACTOR);
                } elseif ($this->optionSets->resolveStatus($tenant, 'COMPLETED') === null) {
                    $this->skip($out, self::skipNoStatus('COMPLETED'));
                } elseif ($this->applyMove(['to' => 'COMPLETED', 'actor' => $endActor, 'mark' => 'set'], $type, $id, $taskId, $task, $tenant, $apply, $markable)) {
                    $out['ongoing_ended']++;
                    $out['updated']++;
                } else {
                    $out['unchanged']++;
                }

                continue;
            }

            // ── somebody looks after it ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────
            if ($state !== null || $actor === null) {
                $this->skip($out, $state ?? self::SKIP_NOT_A_USER);

                continue;
            }

            $changed = false;
            $reopened = false;
            if ($finished) {
                // An ongoing task a person completed by some route that bypasses the writer's refusal is put back too: it stays active while there is an owner.
                if ($this->optionSets->resolveStatus($tenant, 'PENDING') === null) {
                    $this->skip($out, self::skipNoStatus('PENDING'));

                    continue;
                }
                $reopened = $this->applyMove(['to' => 'PENDING', 'actor' => $actor, 'mark' => $marked ? 'clear' : null], $type, $id, $taskId, $task, $tenant, $apply, $markable);
                if ($reopened) {
                    $out['ongoing_reopened']++;
                    $changed = true;
                }
            }

            unset($fields['status']);
            $names = $apply
                ? $this->links->syncFromSource($tenant, $taskId, $holder, $actor, $fields)
                : $this->predictFieldChanges($task, $holder, $fields, $finished && ! $reopened);
            if (in_array('assignee', $names, true)) {
                $out['ongoing_moved']++;
            }
            // A date left on it from before it was a responsibility (the first version gave it the assignment day) is taken off.
            if ($task->task_date !== null || ($task->planned_start_date ?? null) !== null) {
                if ($apply) {
                    DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->update(['task_date' => null, 'planned_start_date' => null]);
                }
                $names[] = 'date';
            }
            $changed = $changed || $names !== [];
            $changed ? $out['updated']++ : $out['unchanged']++;
        }

        return $out;
    }

    /**
     * The first version of the registry made a SECOND task for the same customer from the Organization 360 account (`org_account`). Each old link is folded into the organization's:
     *   the CRM organization it stands for has no responsibility yet -> the link is re-pointed, so the SAME task carries on (the next pass renames it and clears its date)
     *   the CRM organization already has one, or there is no CRM organization (not a customer yet) -> the old task is a duplicate / has nothing to look after: completed
     * Idempotent: a re-pointed link is no longer an old one. A dry run writes nothing and returns the links as they would be, for runOngoingType() to read.
     *
     * @param  array<string,mixed>  $cfg
     * @param  array<string,mixed>  $out
     * @return array<int, object> the re-pointed links of a dry run: organization id => {task_id, source_completed_at}
     */
    private function repointLegacyLinks(string $type, array $cfg, int $tenant, bool $apply, bool $markable, array &$out): array
    {
        $virtual = [];
        $replaces = (array) ($cfg['replaces'] ?? []);
        if ($replaces === []) {
            return $virtual;
        }

        $idCol = $cfg['id'] ?? 'id';
        $tenantCol = $cfg['tenant'] ?? 'sub_institute_id';
        $taken = array_flip(DB::table('task_links')->where('sub_institute_id', $tenant)->where('source_type', $type)->pluck('source_id')->map(fn ($v) => (int) $v)->all());

        foreach ($replaces as $legacy => $spec) {
            $columns = ['l.id as link_id', 'l.task_id', 'l.source_id', 't.status', 't.deleted_at', 't.created_by', 't.task_allocated', 't.task_allocated_to', "o.{$idCol} as org_id"];
            $columns[] = DB::raw(! empty($cfg['deleted']) ? "o.{$cfg['deleted']} as org_deleted" : 'NULL as org_deleted');
            if ($markable) {
                $columns[] = 'l.source_completed_at';
            }
            $legacyLinks = DB::table('task_links as l')
                ->join('task as t', function ($j) {
                    $j->on('t.id', '=', 'l.task_id')->on('t.sub_institute_id', '=', 'l.sub_institute_id');
                })
                ->leftJoin("{$spec['table']} as a", function ($j) {
                    $j->on('a.id', '=', 'l.source_id')->on('a.sub_institute_id', '=', 'l.sub_institute_id');
                })
                ->leftJoin("{$cfg['table']} as o", function ($j) use ($idCol, $tenantCol, $spec) {
                    $j->on("o.{$idCol}", '=', "a.{$spec['column']}")->on("o.{$tenantCol}", '=', 'l.sub_institute_id');
                })
                ->where('l.sub_institute_id', $tenant)->where('l.source_type', $legacy)
                ->orderBy('l.id')->get($columns);

            if ($legacyLinks->isEmpty()) {
                continue;
            }
            $people = $this->users($tenant, $legacyLinks->flatMap(fn ($l) => [(int) $l->created_by, (int) $l->task_allocated, (int) $l->task_allocated_to])->all());

            foreach ($legacyLinks as $old) {
                $target = ($old->org_id !== null && $old->org_deleted === null) ? (int) $old->org_id : 0;
                if ($target > 0 && ! isset($taken[$target])) {
                    if ($apply) {
                        DB::table('task_links')->where('id', $old->link_id)->update(['source_type' => $type, 'source_id' => $target, 'updated_at' => now()]);
                    }
                    $taken[$target] = true;
                    $virtual[$target] = (object) ['task_id' => $old->task_id, 'source_completed_at' => $old->source_completed_at ?? null];
                    $out['ongoing_repointed']++;

                    continue;
                }

                $open = $old->deleted_at === null && strtoupper(trim((string) $old->status)) !== 'COMPLETED';
                $actor = $open ? $this->firstActive([(int) $old->created_by, (int) $old->task_allocated_to, (int) $old->task_allocated], $people) : null;
                if ($actor !== null && $this->optionSets->resolveStatus($tenant, 'COMPLETED') !== null
                    && $this->applyMove(['to' => 'COMPLETED', 'actor' => $actor, 'mark' => 'set'], $legacy, (int) $old->source_id, (int) $old->task_id, $old, $tenant, $apply, $markable)) {
                    $out['ongoing_ended']++;
                }
            }
        }

        return $virtual;
    }

    /**
     * Open tasks whose record is gone: soft-deleted, or deleted for good (the anti-join: no row at all). "The record is gone, nothing left to do": the task is completed through
     * the service and the link marked, so it stops counting as work. A task a PERSON finished or deleted is not touched. Not windowed: a record deleted without touching its
     * updated_at must not be missed, and every row handled here leaves the set (the task is completed), so it cannot pile up.
     *
     * @param  array<string,mixed>  $cfg
     * @param  array<string,mixed>  $out
     */
    private function endGoneRecords(string $type, array $cfg, int $tenant, bool $apply, int $limit, bool $markable, array &$out): void
    {
        $gone = $this->goneQuery($type, $cfg, $tenant)->orderBy('l.id')->limit($limit)
            ->get(['l.source_id', 't.id as task_id', 't.status', 't.created_by', 't.task_allocated', 't.task_allocated_to']);
        if ($gone->isEmpty()) {
            return;
        }

        $people = $this->users($tenant, $gone->flatMap(fn ($t) => [(int) $t->created_by, (int) $t->task_allocated, (int) $t->task_allocated_to])->all());
        $counter = LinkedTaskService::nature($type) === 'ongoing' ? 'ongoing_ended' : 'ended_record_gone';

        foreach ($gone as $task) {
            $actor = $this->firstActive([(int) $task->task_allocated_to, (int) $task->created_by, (int) $task->task_allocated], $people);
            if ($actor === null) {
                $this->skip($out, self::SKIP_NO_ACTOR);
            } elseif ($this->optionSets->resolveStatus($tenant, 'COMPLETED') === null) {
                $this->skip($out, self::skipNoStatus('COMPLETED'));
            } elseif ($this->applyMove(['to' => 'COMPLETED', 'actor' => $actor, 'mark' => 'set'], $type, (int) $task->source_id, (int) $task->task_id, $task, $tenant, $apply, $markable)) {
                $out[$counter]++;
            }
        }
    }

    /**
     * Links of this type whose task is still open and whose record is deleted (soft) or no longer exists (anti-join).
     *
     * @param  array<string,mixed>  $cfg
     */
    private function goneQuery(string $type, array $cfg, ?int $tenant): Builder
    {
        $table = $cfg['table'];
        $idCol = $cfg['id'] ?? 'id';
        $tenantCol = $cfg['tenant'] ?? 'sub_institute_id';

        $query = DB::table('task_links as l')
            ->join('task as t', function ($j) {
                $j->on('t.id', '=', 'l.task_id')->on('t.sub_institute_id', '=', 'l.sub_institute_id');
            })
            ->leftJoin("{$table} as s", function ($j) use ($idCol, $tenantCol) {
                $j->on("s.{$idCol}", '=', 'l.source_id')->on("s.{$tenantCol}", '=', 'l.sub_institute_id');
            })
            ->where('l.source_type', $type)
            ->whereNull('t.deleted_at')
            ->whereRaw("(t.status IS NULL OR UPPER(t.status) <> 'COMPLETED')")
            ->where(function ($w) use ($cfg, $idCol) {
                $w->whereNull("s.{$idCol}");
                if (! empty($cfg['deleted'])) {
                    $w->orWhereNotNull("s.{$cfg['deleted']}");
                }
            });
        if ($tenant !== null) {
            $query->where('l.sub_institute_id', $tenant);
        }

        return $query;
    }

    /**
     * How many tasks that are not finished belong to a record that nobody holds any more (its assignee was cleared). Those tasks are left exactly as they are; the count is what
     * the owner sees. A deleted record is not counted here: its task is ended (endGoneRecords).
     *
     * @param  array<string,mixed>  $cfg
     */
    private function unassignedLeftBehind(string $type, array $cfg, int $tenant, ?DateTimeInterface $since): int
    {
        $table = $cfg['table'];
        $query = DB::table('task_links as l')
            ->join('task as t', 't.id', '=', 'l.task_id')
            ->join("{$table} as s", 's.' . ($cfg['id'] ?? 'id'), '=', 'l.source_id')
            ->where('l.sub_institute_id', $tenant)->where('l.source_type', $type)
            ->where('t.sub_institute_id', $tenant)->whereNull('t.deleted_at')
            ->whereRaw("(t.status IS NULL OR UPPER(t.status) <> 'COMPLETED')")
            ->where('s.' . ($cfg['tenant'] ?? 'sub_institute_id'), $tenant)
            ->where(fn ($q) => $q->whereNull('s.' . $cfg['assignee'])->orWhere('s.' . $cfg['assignee'], 0));
        if ($since !== null) {
            $query->where('s.' . ($cfg['updated_at'] ?? 'updated_at'), '>=', $since->format('Y-m-d H:i:s'));
        }
        if (! empty($cfg['deleted'])) {
            $query->whereNull('s.' . $cfg['deleted']);
        }

        return (int) $query->count();
    }

    // ── status ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** 'open' | 'hold' | 'done': what the RECORD says the work is. */
    private function sourceBucket(array $cfg, object $row, bool $open): string
    {
        $kind = $cfg['kind'] ?? 'record';
        if ($kind === 'ticket') {
            return LinkedTaskService::bucket(LinkedTaskService::ticketToTaskStatus($row->status ?? null));
        }
        if ($kind === 'event') {
            // A cancelled meeting has nothing left to do (it is not "on hold": nobody will pick it up again).
            if ($this->isCancelled($row)) {
                return 'done';
            }

            return LinkedTaskService::bucket(self::EVENT_STATUS[(string) ($row->status ?? 'Planned')] ?? 'PENDING');
        }

        return $open ? 'open' : 'done';
    }

    private function isCancelled(object $row): bool
    {
        return strtolower(trim((string) ($row->status ?? ''))) === 'cancelled';
    }

    /**
     * What this record asks of its task, or null. `to` is a task status to move to (null = no status change); `mark` is what to do to the link's source_completed_at ('set',
     * 'clear' or null). See the class note for the rules. `$actor` is always a real, active user of the organisation.
     *
     * @return array{to: ?string, actor: int, mark: ?string}|null
     */
    private function statusMove(string $mode, string $source, object $task, ?string $sourceUpdated, int $actor, bool $marked): ?array
    {
        $bucket = LinkedTaskService::bucket($task->status);

        if ($mode === 'follow') {
            return match ($source) {
                'done' => $bucket !== 'done' ? ['to' => 'COMPLETED', 'actor' => $actor, 'mark' => null] : null,
                // A mark left by a cancelled event that is planned again goes with the reopen.
                'open' => $bucket === 'done'
                    ? ['to' => 'PENDING', 'actor' => $actor, 'mark' => $marked ? 'clear' : null]
                    : ($marked ? ['to' => null, 'actor' => $actor, 'mark' => 'clear'] : null),
                default => ($bucket === 'open' && $this->sourceWins($sourceUpdated, $task->updated_at)) ? ['to' => 'ON HOLD', 'actor' => $actor, 'mark' => null] : null,
            };
        }

        if ($source === 'done') {
            if ($bucket !== 'done') {
                if ($this->sourceWins($sourceUpdated, $task->updated_at)) {
                    return ['to' => 'COMPLETED', 'actor' => $actor, 'mark' => 'set'];
                }

                // A person reopened the task after the record closed: they win, and the stale mark goes.
                return $marked ? ['to' => null, 'actor' => $actor, 'mark' => 'clear'] : null;
            }

            // Already finished by the person: remember that the record is closed too, so that it can reopen the task if the record ever reopens.
            return $marked ? null : ['to' => null, 'actor' => $actor, 'mark' => 'set'];
        }

        if ($marked) {
            // The record is open again. Finished because it closed -> reopen; somebody already reopened it -> just drop the mark.
            return $bucket === 'done'
                ? ['to' => 'PENDING', 'actor' => $actor, 'mark' => 'clear']
                : ['to' => null, 'actor' => $actor, 'mark' => 'clear'];
        }

        return null;
    }

    /** True when the record changed at or after the task did (or when nothing says otherwise). Whole seconds: that is what both columns keep. */
    private function sourceWins(?string $sourceUpdated, ?string $taskUpdated): bool
    {
        if ($sourceUpdated === null || $taskUpdated === null) {
            return true;
        }

        return substr($sourceUpdated, 0, 19) >= substr((string) $taskUpdated, 0, 19);
    }

    /** @param array{to: ?string, actor: int, mark: ?string} $move */
    private function applyMove(array $move, string $type, int $sourceId, int $taskId, object $task, int $tenant, bool $apply, bool $markable): bool
    {
        $moved = false;
        if ($move['to'] !== null) {
            if (! $apply) {
                $moved = true;
            } else {
                $this->links->moveTaskStatus($taskId, $move['to'], $tenant, $move['actor']);
                // Read back: a move that did not happen (the task vanished, the writer refused) is not reported as a change and leaves the mark alone.
                $after = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->value('status');
                $moved = strtoupper(trim((string) $after)) !== strtoupper(trim((string) $task->status));
            }
            if (! $moved) {
                return false;
            }
        }

        $marked = false;
        if ($move['mark'] !== null && $markable) {
            if ($apply) {
                DB::table('task_links')->where('sub_institute_id', $tenant)->where('source_type', $type)->where('source_id', $sourceId)
                    ->update(['source_completed_at' => $move['mark'] === 'set' ? now() : null]);
            }
            $marked = true;
        }

        return $moved || $marked;
    }

    // ── fields ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What the record gives its task. `owns_due_date` is true only when the record has a real date (the task otherwise gets the assignment day and the person owns it).
     *
     * @param  array<string,mixed>  $cfg
     * @return array<string,mixed>
     */
    private function fieldsFor(string $type, array $cfg, object $row): array
    {
        $kind = $cfg['kind'] ?? 'record';
        if ($kind === 'ticket') {
            // A ticket's own description IS the work (A4: the person who picks it up must have it), so it travels with the task: the same text LinkedTaskService::ticketFields()
            // writes when the ticket is picked up, so the claim and the sweep never disagree. Who may read it is the linked-task visibility rule (CONTRACT C10.4, D13).
            return LinkedTaskService::ticketFields($row) + ['owns_due_date' => false];
        }

        $values = (array) $row;
        $title = MirrorTemplate::title((string) ($cfg['title'] ?? ''), $values);
        if ($title === '') {
            $title = ((string) ($cfg['label'] ?? $type)) . ' #' . $row->{$cfg['id'] ?? 'id'};
        }
        $fields = [
            'title' => $title,
            'description' => MirrorTemplate::description((string) ($cfg['description'] ?? ''), $values),
            'status' => 'PENDING',
            'owns_due_date' => false,
        ];
        // A PRIVATE record is a PRIVATE task, and one that stops being private is public again (null is written on purpose: the key is present on every pass).
        if (! empty($cfg['visibility'])) {
            $fields['visibility'] = strtoupper(trim((string) ($row->{$cfg['visibility']} ?? ''))) === 'PRIVATE' ? 'PRIVATE' : null;
        }

        if ($kind === 'event') {
            $fields['status'] = self::EVENT_STATUS[(string) ($row->status ?? 'Planned')] ?? 'PENDING';
            $start = (string) ($row->start_at ?? '');
            $end = (string) ($row->end_at ?? '');
            if ($this->isDate(substr($start, 0, 10))) {
                $fields['due_date'] = substr($start, 0, 10);
                $fields['owns_due_date'] = true;
            }
            if (! (int) ($row->all_day ?? 0) && strlen($start) >= 16) {
                $fields['time_start'] = substr($start, 11, 8);
                $fields['time_end'] = strlen($end) >= 16 ? substr($end, 11, 8) : null;
            }

            return $fields;
        }

        foreach ((array) ($cfg['due'] ?? []) as $column) {
            $value = substr(trim((string) ($row->{$column} ?? '')), 0, 10);
            if ($this->isDate($value)) {
                $fields['due_date'] = $value;
                $fields['owns_due_date'] = true;
                break;
            }
        }

        if (! empty($cfg['priority']['column'])) {
            $mapped = $cfg['priority']['map'][(string) ($row->{$cfg['priority']['column']} ?? '')] ?? null;
            if ($mapped !== null) {
                $fields['priority'] = $mapped;
            }
        }

        return $fields;
    }

    /**
     * What syncFromSource() would change, read-only: the same comparisons it makes, so a dry run reports what an apply does.
     *
     * @param  array<string,mixed>  $fields
     * @return list<string>
     */
    private function predictFieldChanges(object $task, int $assignee, array $fields, bool $completed): array
    {
        $changed = [];
        if ($assignee > 0 && (int) $task->task_allocated_to !== $assignee && ! $completed) {
            $changed[] = 'assignee';
        }
        $title = mb_substr((string) $fields['title'], 0, 255);
        if ($title !== $task->task_title) {
            $changed[] = 'title';
        }
        if (array_key_exists('description', $fields)) {
            $description = $fields['description'] === '' ? null : mb_substr((string) $fields['description'], 0, 65535);
            if ($description !== $task->task_description) {
                $changed[] = 'description';
            }
        }
        if (isset($fields['priority']) && (string) $fields['priority'] !== (string) $task->task_type) {
            $changed[] = 'priority';
        }
        if (! empty($fields['owns_due_date']) && isset($fields['due_date']) && (string) $fields['due_date'] !== (string) $task->task_date) {
            $changed[] = 'due_date';
        }
        if (! empty($fields['owns_due_date']) && (array_key_exists('time_start', $fields) || array_key_exists('time_end', $fields))) {
            $clock = fn (?string $t) => $t === null || $t === '' ? null : substr($t, 0, 5);
            if ($clock($fields['time_start'] ?? null) !== $clock($task->time_start ?? null) || $clock($fields['time_end'] ?? null) !== $clock($task->time_end ?? null)) {
                $changed[] = 'time';
            }
        }
        if (! empty($fields['restamp_syear']) && (string) $fields['restamp_syear'] !== (string) ($task->SYEAR ?? '')) {
            $changed[] = 'syear';
        }
        if (array_key_exists('visibility', $fields) && (string) ($fields['visibility'] ?? '') !== (string) ($task->visibility ?? '')) {
            $changed[] = 'visibility';
        }

        return $changed;
    }

    private function isDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && $value !== '0000-00-00';
    }

    // ── reading ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The rows of one record type that a run examines, with the columns the templates and the open rule need.
     *
     * Most types: assigned records changed in the window. An ongoing type: also the ones whose 360 account changed, whose task needs the new school year or was deleted, and the ones
     * nobody holds any more but whose task is still open (so that it can end). A type with a `create_window` (calendar events): also, when the run has a window, the unlinked
     * open records whose date has come into it, which no edit announced (`$windowIds`).
     *
     * @param  array<string,mixed>  $cfg
     * @return array{0: Collection<int, object>, 1: bool, 2: array<int,bool>} rows, truncated, ids that only the date window brought in
     */
    private function loadRows(string $type, array $cfg, int $tenant, ?string $syear, ?DateTimeInterface $since, int $limit): array
    {
        $table = $cfg['table'];
        $idCol = $cfg['id'] ?? 'id';

        $rows = $this->withColumns($this->selection($type, $cfg, $tenant, $since, $syear), $cfg, $type, $tenant)->orderBy("{$table}.{$idCol}")->limit($limit + 1)->get();
        $truncated = false;
        if ($rows->count() > $limit) {
            $truncated = true;
            $rows = $rows->take($limit)->values();
        }

        $windowIds = [];
        if ($since !== null && ! empty($cfg['create_window'])) {
            $seen = array_flip($rows->pluck($idCol)->map(fn ($v) => (int) $v)->all());
            $more = $this->withColumns($this->windowSelection($type, $cfg, $tenant), $cfg, $type, $tenant)->orderBy("{$table}.{$idCol}")->limit($limit + 1)->get();
            if ($more->count() > $limit) {
                $truncated = true;
                $more = $more->take($limit)->values();
            }
            foreach ($more as $row) {
                $id = (int) $row->{$idCol};
                if (! isset($seen[$id])) {
                    $rows->push($row);
                    $windowIds[$id] = true;
                }
            }
        }

        return [$rows, $truncated, $windowIds];
    }

    /**
     * The conditions that choose the rows of one type (no select list: it serves counting and organisation discovery as well). `$tenant` null = every organisation.
     *
     * @param  array<string,mixed>  $cfg
     */
    private function selection(string $type, array $cfg, ?int $tenant, ?DateTimeInterface $since, ?string $syear): Builder
    {
        $table = $cfg['table'];
        $tenantCol = $cfg['tenant'] ?? 'sub_institute_id';
        $query = DB::table($table);
        if ($tenant !== null) {
            $query->where("{$table}.{$tenantCol}", $tenant);
        }

        if (LinkedTaskService::nature($type) !== 'ongoing') {
            $query->where("{$table}.{$cfg['assignee']}", '>', 0);
            $this->restrict($query, $cfg, $since, $table . '.');

            return $query;
        }

        $idCol = $cfg['id'] ?? 'id';
        $owner = ! empty($cfg['owner']) ? ($cfg['extra'][$cfg['owner']] ?? null) : null;
        // A responsibility exists while somebody holds the record by either field, and it must be looked at while a task is still open for a record nobody holds (so that it can end).
        $query->where(function ($w) use ($table, $cfg, $owner, $type, $idCol, $tenantCol) {
            $w->where("{$table}.{$cfg['assignee']}", '>', 0);
            if ($owner !== null) {
                $w->orWhereRaw("COALESCE(({$owner}), 0) > 0");
            }
            $w->orWhereExists(function ($s) use ($table, $type, $idCol, $tenantCol) {
                $s->selectRaw('1')->from('task_links as ol')
                    ->join('task as ot', function ($j) {
                        $j->on('ot.id', '=', 'ol.task_id')->on('ot.sub_institute_id', '=', 'ol.sub_institute_id');
                    })
                    ->whereColumn('ol.sub_institute_id', "{$table}.{$tenantCol}")->where('ol.source_type', $type)->whereColumn('ol.source_id', "{$table}.{$idCol}")
                    ->whereNull('ot.deleted_at')->whereRaw("(ot.status IS NULL OR UPPER(ot.status) <> 'COMPLETED')");
            });
        });
        $this->restrict($query, $cfg, null, $table . '.');

        if ($since !== null) {
            $query->where(function ($w) use ($table, $cfg, $since, $syear, $type, $idCol, $tenantCol) {
                $w->where("{$table}." . ($cfg['updated_at'] ?? 'updated_at'), '>=', $since->format('Y-m-d H:i:s'));
                // Another table's row is part of the answer (the 360 account): its change is this record's change.
                if (! empty($cfg['changed_via'])) {
                    $via = $cfg['changed_via'];
                    $w->orWhereExists(function ($s) use ($via, $table, $idCol, $tenantCol, $since) {
                        $s->selectRaw('1')->from("{$via['table']} as cv")
                            ->whereColumn("cv.{$via['key']}", "{$table}.{$idCol}")->whereColumn('cv.sub_institute_id', "{$table}.{$tenantCol}")
                            ->where("cv.{$via['updated_at']}", '>=', $since->format('Y-m-d H:i:s'));
                    });
                }
                // Its task was deleted, or carries last year's school year: neither is announced by an edit of the record.
                if ($syear !== null) {
                    $w->orWhereExists(function ($s) use ($table, $type, $idCol, $tenantCol, $syear) {
                        $s->selectRaw('1')->from('task_links as nl')
                            ->leftJoin('task as nt', function ($j) {
                                $j->on('nt.id', '=', 'nl.task_id')->on('nt.sub_institute_id', '=', 'nl.sub_institute_id');
                            })
                            ->whereColumn('nl.sub_institute_id', "{$table}.{$tenantCol}")->where('nl.source_type', $type)->whereColumn('nl.source_id', "{$table}.{$idCol}")
                            ->where(function ($x) use ($syear) {
                                $x->whereNull('nt.id')->orWhereNotNull('nt.deleted_at')
                                    ->orWhere(fn ($y) => $y->whereRaw("COALESCE(nt.SYEAR, '') <> ?", [$syear])->whereRaw("(nt.status IS NULL OR UPPER(nt.status) <> 'COMPLETED')"));
                            });
                    });
                }
            });
        }

        return $query;
    }

    /**
     * Unlinked, open, assigned records whose date is inside the registry's window (today .. today + N days): found WITHOUT the record having been edited, so a far-away
     * occurrence of a recurring follow-up gets its task when its day approaches.
     *
     * @param  array<string,mixed>  $cfg
     */
    private function windowSelection(string $type, array $cfg, ?int $tenant): Builder
    {
        $table = $cfg['table'];
        $idCol = $cfg['id'] ?? 'id';
        $tenantCol = $cfg['tenant'] ?? 'sub_institute_id';
        $column = $cfg['create_window']['column'];
        $days = (int) $cfg['create_window']['days'];

        $query = DB::table($table)
            ->where("{$table}.{$cfg['assignee']}", '>', 0)
            ->whereRaw('(' . app(DealOutcomes::class)->taskLinkOpenSql($type, $cfg, $tenant) . ')')
            ->where("{$table}.{$column}", '>=', now()->toDateString() . ' 00:00:00')
            ->where("{$table}.{$column}", '<', now()->addDays($days + 1)->toDateString() . ' 00:00:00')
            ->whereNotExists(function ($s) use ($type, $table, $idCol, $tenantCol) {
                $s->selectRaw('1')->from('task_links as wl')->where('wl.source_type', $type)
                    ->whereColumn('wl.source_id', "{$table}.{$idCol}")->whereColumn('wl.sub_institute_id', "{$table}.{$tenantCol}");
            });
        if ($tenant !== null) {
            $query->where("{$table}.{$tenantCol}", $tenant);
        }
        $this->restrict($query, $cfg, null, $table . '.');

        return $query;
    }

    /**
     * The select list a row needs: every column, the registry's extra values and whether the record is open. The registry's "open" text is the rule, except that an opportunity is closed in the
     * organisation's own won or lost stage (Master Setup > Won and lost stages; `Closed Won` / `Closed Lost` until it chooses).
     *
     * @param  array<string,mixed>  $cfg
     */
    private function withColumns(Builder $query, array $cfg, ?string $type = null, ?int $tenant = null): Builder
    {
        $table = $cfg['table'];
        $query->select("{$table}.*");
        foreach ((array) ($cfg['extra'] ?? []) as $alias => $expression) {
            $query->selectRaw("({$expression}) AS {$alias}");
        }

        $open = $type === null ? (string) $cfg['open'] : app(DealOutcomes::class)->taskLinkOpenSql($type, $cfg, $tenant);

        return $query->selectRaw("CASE WHEN ({$open}) THEN 1 ELSE 0 END AS mirror_open");
    }

    /** True when a record has a date window and its date is further away than it. A date in the past is inside it ("already past and still open"). @param array<string,mixed> $cfg */
    private function beyondWindow(array $cfg, object $row): bool
    {
        if (empty($cfg['create_window'])) {
            return false;
        }
        $date = substr(trim((string) ($row->{$cfg['create_window']['column']} ?? '')), 0, 10);

        return $this->isDate($date) && $date > now()->addDays((int) $cfg['create_window']['days'])->toDateString();
    }

    /**
     * The soft-delete, scope and window conditions shared by the row query and the organisation finder.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     * @param  array<string,mixed>  $cfg
     */
    private function restrict($query, array $cfg, ?DateTimeInterface $since, string $prefix = ''): void
    {
        if (! empty($cfg['deleted'])) {
            $query->whereNull($prefix . $cfg['deleted']);
        }
        if (! empty($cfg['scope'])) {
            $query->whereRaw('(' . $cfg['scope'] . ')');
        }
        if ($since !== null) {
            $query->where($prefix . ($cfg['updated_at'] ?? 'updated_at'), '>=', $since->format('Y-m-d H:i:s'));
        }
    }

    /**
     * @param  list<string>|null  $types
     * @return array<string, array<string,mixed>>
     */
    private function selected(?array $types): array
    {
        $registry = self::registry();
        if ($types === null) {
            return $registry;
        }

        $out = [];
        foreach (array_values(array_unique($types)) as $type) {
            if (! isset($registry[$type])) {
                throw new InvalidArgumentException("Unknown record type '{$type}'. Known types: " . implode(', ', array_keys($registry)) . '.');
            }
            $out[$type] = $registry[$type];
        }

        return $out;
    }

    /**
     * The link rows of these records: source id => {task_id, source_completed_at}.
     *
     * @param  list<int>  $sourceIds
     * @return array<int, object>
     */
    private function linkRows(int $tenant, string $type, array $sourceIds, bool $markable): array
    {
        $columns = $markable ? ['source_id', 'task_id', 'source_completed_at'] : ['source_id', 'task_id'];
        $map = [];
        foreach (array_chunk($sourceIds, 500) as $chunk) {
            foreach (DB::table('task_links')->where('sub_institute_id', $tenant)->where('source_type', $type)->whereIn('source_id', $chunk)->get($columns) as $link) {
                $map[(int) $link->source_id] = $link;
            }
        }

        return $map;
    }

    /**
     * Has the migration that adds task_links.source_completed_at run on this host? Asked through information_schema on MySQL / MariaDB (a bound query that works on the live
     * 10.1 as well as on dev), and through Laravel's own check on the in-memory test database.
     */
    public static function markColumnExists(): bool
    {
        try {
            $connection = DB::connection();
            if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                return $connection->selectOne(
                    'SELECT 1 AS present FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1',
                    ['task_links', 'source_completed_at'],
                ) !== null;
            }

            return Schema::hasColumn('task_links', 'source_completed_at');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  list<int>  $taskIds
     * @return array<int, object>
     */
    private function tasks(int $tenant, array $taskIds): array
    {
        $map = [];
        foreach (array_chunk($taskIds, 500) as $chunk) {
            foreach (DB::table('task')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)
                ->get(['id', 'status', 'task_allocated_to', 'task_allocated', 'created_by', 'task_title', 'task_description', 'task_type', 'task_date', 'planned_start_date', 'time_start', 'time_end', 'SYEAR', 'visibility', 'updated_by', 'updated_at', 'deleted_at']) as $task) {
                $map[(int) $task->id] = $task;
            }
        }

        return $map;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, object>
     */
    private function users(int $tenant, array $userIds): array
    {
        $map = [];
        foreach (array_chunk(array_values(array_unique(array_filter($userIds))), 500) as $chunk) {
            foreach (DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get(['id', 'status', 'deleted_at']) as $user) {
                $map[(int) $user->id] = $user;
            }
        }

        return $map;
    }

    /** `tbluser.status` is 1 / 0 (never the word 'active'); a soft-deleted user is gone whatever the status says. */
    private function usable(?object $user): bool
    {
        return $user !== null && $user->deleted_at === null && (int) $user->status === 1;
    }

    /** null = a person who can be given work; otherwise the reason they cannot. */
    private function assigneeProblem(?object $user): ?string
    {
        if ($user === null) {
            return self::SKIP_NOT_A_USER;
        }

        return $this->usable($user) ? null : self::SKIP_DISABLED;
    }

    /** The person a write is attributed to: the record's creator when they are an active person of the organisation, else the assignee when they are, else nobody. @param array<int,object> $people */
    private function actorFor(int $creator, int $assignee, array $people): ?int
    {
        return $this->firstActive([$creator, $assignee], $people);
    }

    /**
     * @param  list<int>  $candidates
     * @param  array<int,object>  $people
     */
    private function firstActive(array $candidates, array $people): ?int
    {
        foreach ($candidates as $id) {
            if ($id > 0 && $this->usable($people[$id] ?? null)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Names the templates need from another table, read for the whole page at once and set on each row as a plain property.
     *
     * @param  Collection<int, object>  $rows
     * @param  array<string, array{0:string,1:string,2:string|list<string>}>  $lookups
     */
    private function attachLookups(Collection $rows, array $lookups, int $tenant): void
    {
        foreach ($lookups as $alias => [$table, $foreignKey, $columns]) {
            $columns = (array) $columns;
            $wanted = $rows->pluck($foreignKey)->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
            $names = [];
            foreach (array_chunk($wanted, 500) as $chunk) {
                foreach (DB::table($table)->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get(array_merge(['id'], $columns)) as $found) {
                    $names[(int) $found->id] = trim(implode(' ', array_filter(array_map(fn ($c) => trim((string) ($found->{$c} ?? '')), $columns), fn ($v) => $v !== '')));
                }
            }
            foreach ($rows as $row) {
                $row->{$alias} = $names[(int) ($row->{$foreignKey} ?? 0)] ?? null;
            }
        }
    }

    /** @return array<string,mixed> */
    private function emptyOut(): array
    {
        return ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => [], 'examined' => 0, 'truncated' => false] + self::emptyCounters();
    }

    /** @param array{skipped: array<string,int>} $out */
    private function skip(array &$out, string $reason): void
    {
        $out['skipped'][$reason] = ($out['skipped'][$reason] ?? 0) + 1;
    }
}
