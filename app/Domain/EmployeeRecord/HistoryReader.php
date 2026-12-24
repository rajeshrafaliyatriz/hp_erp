<?php

namespace App\Domain\EmployeeRecord;

use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Support\SubjectAuthority;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * THE HISTORY TAB (CONTRACT 4.6): one newest-first list of what changed on a person's record, from the three places the platform already keeps it.
 *
 *   the audit store   `g2g_event` and `g2g_audit_change`: profile saves, the role, the reporting line, the account status, the schedule, and the Employee record's own events
 *   transfers         `s_mobility_transfers` (status Completed): moves between departments and centers, with the reason
 *   designations      `org_designation`, and the promotions that write it
 *
 * NOTHING IS BACK-FILLED AND NOTHING IS INVENTED. A change made before the audit store recorded it is simply absent, and `recorded_since` says, group by group, from when this organisation's
 * history is recorded, so the screen can say so. A before-value nobody stored is `null`, never a guess. Names, never ids, in every value and every title. The value of a personal field
 * (address, PIN, bank, date of birth, e-mail, mobile) is never in the answer: the item says the field changed, `hidden: true`.
 *
 * ONE CHANGE IS ONE ITEM, WHICHEVER PLACE RECORDED IT. A department move made through the Employee Directory writes a transfer AND a profile save AND the department's own entry within one
 * transaction; the history shows the transfer (it has the reason). The same rule, within two minutes of each other, drops the second record of a reporting-manager change, an account-status
 * change, a schedule change and a promotion. Only what is close in time AND about the same thing is dropped; the rest of a profile save stays.
 *
 * PAGING. 30 items a page, newest first. `next_cursor` is an opaque marker of the last item of the page (null on the last page). Because an item can be merged with a neighbour up to two minutes
 * away, the audit store is read in a window of the newest 1000 entries at or before the cursor (plus two minutes); the transfers and designations of one person are few and always read whole.
 */
final class HistoryReader
{
    public const PAGE_SIZE = 30;

    /** Audit entries read for one request. */
    public const WINDOW = 1000;

    /** "Within two minutes" (CONTRACT 4.6). */
    public const NEAR_SECONDS = 120;

    /** `recorded_since` is the same for everybody in the organisation, so it is asked of the database once in ten minutes. */
    public const SINCE_MINUTES = 10;

    /** Transfers read for one person (the Employee Directory's own list stops at the same number). */
    private const TRANSFER_LIMIT = 200;

    /** When two items happened at the same moment: the audit entry first, then the transfer, then the designation (a fixed order, so a marker always lands on the same item). */
    private const RANK = ['audit' => 3, 'transfer' => 2, 'designation' => 1];

    /** The two fields a transfer record takes over from a profile save. */
    private const MOVE_FIELDS = ['department_id', 'location_id'];

    private const SCHEDULE_TYPES = ['attendance.schedule_assigned', 'attendance.shift_assigned', 'attendance.schedule_drift_resolved'];

    /** @var array<int, array<int, ?string>> tenant => shift id => name, for the length of one request */
    private array $shifts = [];

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string, recorded_since: array<string, ?string>}
     *
     * @throws Refusal 422 for a group that is not one of the nine, or a marker that is not one this class issued
     */
    public function read(Grant $grant, ?string $cursor = null, ?string $group = null): array
    {
        $group = self::chosenGroup($group);
        $after = self::decodeCursor($cursor);
        $near = self::NEAR_SECONDS * 1000;

        $window = $this->auditWindow($grant, $group, $after !== null ? $after[0] + $near : null);

        $items = $this->absorb(array_merge(
            $this->auditItems($grant, $window['rows']),
            $this->transferItems($grant),
            $this->designationItems($grant),
        ));

        $items = array_values(array_filter($items, fn (array $item) => $group === null || $item['group'] === $group));
        usort($items, fn (array $a, array $b) => self::key($b) <=> self::key($a));

        if ($after !== null) {
            $stop = [$after[0], $after[1], $after[2], -$after[3]];
            $items = array_values(array_filter($items, fn (array $item) => self::key($item) < $stop));
        }

        // A window that stopped at its size knows nothing older than its last entry, so an item within two minutes of that edge may be missing a neighbour it should have merged with:
        // such items wait for the next window. (If nothing is far enough from the edge, what there is is used, so the marker always moves on.)
        $floor = $window['horizon'] === null ? null : $window['horizon'] + $near;
        $settled = $floor === null ? $items : array_values(array_filter($items, fn (array $item) => $item['ms'] > $floor));
        $settled = $settled === [] ? $items : $settled;

        $page = array_slice($settled, 0, self::PAGE_SIZE);
        $next = null;

        if (count($settled) > self::PAGE_SIZE || $floor !== null) {
            $next = $page !== [] ? self::encodeCursor(end($page)) : self::encodeCursor(['ms' => $floor, 'rank' => 4, 'number' => 0, 'part' => 0]);
            $next = $next === $cursor ? null : $next;
        }

        return [
            'items' => array_map(fn (array $item) => self::shape($item), $page),
            'next_cursor' => $next,
            'recorded_since' => $this->recordedSince($grant->tenantId),
        ];
    }

    // ---- the audit store --------------------------------------------------------------------------------------------------------------------------------------------------------

    /** The facts and the changes of the audit store are written by one migration: without it there is no audit history to read, and the answer says so through `recorded_since`. */
    private function auditReady(): bool
    {
        return AuditSchema::hasFacts() && AuditSchema::hasChangeTable();
    }

    /**
     * The newest audit entries about the person: of the person's record (`entity` is the person) or about the person (`subject_user_id`), the types the history lists, that succeeded.
     *
     * @return array{rows: list<object>, horizon: ?int} `horizon` is the time (ms) of the oldest entry read when the window was full (there may be older ones), else null
     */
    private function auditWindow(Grant $grant, ?string $group, ?int $upperMs): array
    {
        if (! $this->auditReady()) {
            return ['rows' => [], 'horizon' => null];
        }

        $personTypes = (array) config('audit.person_entities', []);

        $rows = DB::table('g2g_event as e')
            ->where('e.sub_institute_id', $grant->tenantId)
            ->whereIn('e.type', HistoryGroups::auditTypesFor($group))
            ->where(fn ($q) => $q->where('e.outcome', 'success')->orWhereNull('e.outcome'))
            ->where(fn ($q) => $q->where('e.subject_user_id', $grant->personId)
                ->orWhere(fn ($record) => $record->whereIn('e.entity_type', $personTypes)->where('e.entity_id', $grant->personId)))
            ->when($upperMs !== null, fn ($q) => $q->where('e.occurred_at', '<=', gmdate('Y-m-d H:i:s', intdiv($upperMs, 1000)) . sprintf('.%03d', $upperMs % 1000)))
            ->orderByDesc('e.occurred_at')
            ->orderByDesc('e.id')
            ->limit(self::WINDOW)
            ->get(['e.id', 'e.type', 'e.actor_id', 'e.actor_label', 'e.occurred_at', 'e.payload'])
            ->all();

        $horizon = null;

        if (count($rows) >= self::WINDOW) {
            $oldest = self::moment((string) end($rows)->occurred_at, 'UTC');
            $horizon = $oldest[0] ?? null;
        }

        return ['rows' => $rows, 'horizon' => $horizon];
    }

    /**
     * @param list<object> $rows
     * @return list<array<string, mixed>>
     */
    private function auditItems(Grant $grant, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $changes = $this->changeRows($grant->tenantId, array_map(fn (object $row) => (int) $row->id, $rows));
        $names = $this->namesFor($grant, $rows);
        $items = [];

        foreach ($rows as $row) {
            $moment = self::moment((string) $row->occurred_at, 'UTC');

            if ($moment === null) {
                continue;
            }

            $type = (string) $row->type;
            $id = (int) $row->id;
            $payload = self::payloadOf($row);
            $with = is_array($payload['with'] ?? null) ? $payload['with'] : [];
            $base = [
                'source' => 'audit', 'type' => $type, 'number' => $id, 'part' => 0, 'ms' => $moment[0], 'occurred_at' => $moment[1],
                'id' => 'audit:' . $id, 'group' => HistoryGroups::TYPE_GROUP[$type] ?? 'profile', 'title' => HistoryGroups::TITLE[$type] ?? null,
                'changes' => [], 'note' => null, 'actor' => self::actorOf($row, $names), 'promotion' => false,
            ];
            $given = array_map(fn (object $change) => $this->changeOf($change, $grant->tenantId), $changes[$id] ?? []);

            if ($type === HistoryGroups::UPDATED) {
                $items = array_merge($items, $this->piecesOf($base, $given));

                continue;
            }

            $item = match ($type) {
                'employee_reporting_line.changed' => $this->reportingLineItem($base, $payload, $names),
                'employee.role_assigned' => $this->promotionItem($base, $payload, $grant->tenantId),
                'employee.emergency_contact_added', 'employee.emergency_contact_removed', 'employee.emergency_contact_changed' => $this->emergencyItem($base, $with, $given),
                'employee.responsibility_added', 'employee.responsibility_removed', 'employee.responsibility_changed' => $this->responsibilityItem($base, $with, $given),
                default => array_merge($base, ['changes' => $given]),
            };

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * A profile save is one audit entry for every field it changed; the history lists it once per GROUP of those fields (an address and a name changed in one save are two items, in two
     * groups). The id says which piece of the entry it is when there is more than one.
     *
     * @param array<string, mixed> $base
     * @param list<array<string, mixed>> $given
     * @return list<array<string, mixed>>
     */
    private function piecesOf(array $base, array $given): array
    {
        $byGroup = [];

        foreach ($given as $change) {
            $byGroup[HistoryGroups::groupOfField($change['key'])][] = $change;
        }

        $pieces = [];

        foreach (HistoryGroups::ALL as $index => $group) {
            if (isset($byGroup[$group])) {
                $pieces[] = array_merge($base, [
                    'id' => $base['id'] . (count($byGroup) > 1 ? ':' . $group : ''), 'group' => $group, 'part' => $index, 'title' => null, 'changes' => $byGroup[$group],
                ]);
            }
        }

        return $pieces;
    }

    /**
     * The manager is named NOW (the entry stores only the id and, being written for the graph, no change rows): a manager who has since left the organisation has no name, and then the item
     * says the manager changed and nothing more. The manager BEFORE is not stored by the entry, so it is not guessed: `from` is null.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $payload
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function reportingLineItem(array $base, array $payload, array $names): array
    {
        if (! array_key_exists('manager_id', $payload)) {
            return $base; // an entry that does not say who the manager became: "changed" is all that is known
        }

        $managerId = (int) ($payload['manager_id'] ?? 0);

        if ($managerId <= 0) {
            return array_merge($base, ['title' => 'Reporting manager removed']);
        }

        $name = $names[$managerId] ?? null;

        return array_merge($base, ['changes' => $name === null ? [] : [self::change('reporting_manager_id', 'Reporting manager', null, $name)]]);
    }

    /**
     * A completed promotion (the only `employee.role_assigned` the history lists: the others are a department or center move, which the transfer record already says).
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function promotionItem(array $base, array $payload, int $tenant): ?array
    {
        if (($payload['source'] ?? null) !== HistoryGroups::PROMOTION_SOURCE) {
            return null;
        }

        $changes = [];
        $from = self::text($payload['current_designation'] ?? null);
        $to = self::text($payload['proposed_designation'] ?? null);

        if ($to !== null && $to !== $from) {
            $changes[] = self::change('designation', 'Designation', $from, $to);
        }

        $grade = self::text($payload['proposed_grade'] ?? null);

        if ($grade !== null) {
            $changes[] = self::change('grade', 'Grade', null, $grade);
        }

        $jobrole = isset($payload['jobrole_id']) ? LabelRegistry::reference('jobrole', $payload['jobrole_id'], $tenant) : null;

        if ($jobrole !== null) {
            $changes[] = self::change('jobtitle_id', 'Job role', null, $jobrole);
        }

        return array_merge($base, ['changes' => $changes, 'promotion' => true]);
    }

    /**
     * An emergency contact is a third person's data: the item never names them. The relationship (a word from a fixed list) says which contact it is; the fields that changed are listed with
     * their values hidden (the audit store keeps no value for them).
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $with
     * @param list<array<string, mixed>> $given
     * @return array<string, mixed>
     */
    private function emergencyItem(array $base, array $with, array $given): array
    {
        $relationship = self::text($with['relationship'] ?? null);

        return array_merge($base, [
            'title' => $base['title'] . ($relationship !== null ? ' (' . $relationship . ')' : ''),
            'changes' => $given,
        ]);
    }

    /**
     * A responsibility is work, not personal data: its title and its level are in the item.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $with
     * @param list<array<string, mixed>> $given
     * @return array<string, mixed>
     */
    private function responsibilityItem(array $base, array $with, array $given): array
    {
        $title = self::text($with['title'] ?? null);
        $level = isset($with['level']) && is_scalar($with['level']) ? self::text('level ' . $with['level']) : null;
        $adding = $base['type'] !== 'employee.responsibility_changed';

        return array_merge($base, [
            'title' => $base['title'] . ($title !== null ? ': ' . $title : '') . ($adding && $level !== null ? ' (' . $level . ')' : ''),
            'changes' => $given,
        ]);
    }

    /**
     * The changed fields of audit entries, as the store wrote them.
     *
     * @param list<int> $eventIds
     * @return array<int, list<object>> event id => change rows in the order they were written
     */
    private function changeRows(int $tenant, array $eventIds): array
    {
        $byEvent = [];

        foreach (array_chunk($eventIds, 400) as $chunk) {
            $rows = DB::table('g2g_audit_change')
                ->where('sub_institute_id', $tenant)
                ->whereIn('event_id', $chunk)
                ->orderBy('event_id')
                ->orderBy('position')
                ->get(['event_id', 'field_key', 'field_label', 'classification', 'old_raw', 'new_raw', 'old_display', 'new_display']);

            foreach ($rows as $row) {
                $byEvent[(int) $row->event_id][] = $row;
            }
        }

        return $byEvent;
    }

    /**
     * One changed field as the screen shows it. A personal field, and any field the store kept no value for (`changed_only`, `never_store`, `masked`), has no values and `hidden: true`.
     *
     * @return array{key: string, label: string, from: ?string, to: ?string, hidden: bool}
     */
    private function changeOf(object $row, int $tenant): array
    {
        $key = (string) $row->field_key;
        $hidden = in_array($key, HistoryGroups::PERSONAL_FIELDS, true) || (string) ($row->classification ?? 'full') !== 'full';

        return self::change(
            $key,
            HistoryGroups::label((string) $row->field_label),
            $hidden ? null : $this->valueOf($row, $key, 'old', $tenant),
            $hidden ? null : $this->valueOf($row, $key, 'new', $tenant),
            $hidden
        );
    }

    /**
     * The words of one side of a change. The store wrote the NAME of a department, a center, a person, a role as it was then. Two fields are stored as numbers whose names the store did not
     * keep, so they are named here: the level of responsibility (the row of the level table) and the shift.
     */
    private function valueOf(object $row, string $key, string $side, int $tenant): ?string
    {
        $raw = self::text($row->{$side . '_raw'} ?? null);

        if ($key === 'subject_ids') {
            return $raw === null ? null : (Levels::fromStored($raw)['name'] ?? null);
        }

        if ($key === 'shift_id') {
            return $raw === null ? null : $this->shiftName($tenant, (int) $raw);
        }

        return self::text($row->{$side . '_display'} ?? null);
    }

    private function shiftName(int $tenant, int $id): ?string
    {
        if (! array_key_exists($id, $this->shifts[$tenant] ?? [])) {
            $this->shifts[$tenant][$id] = RecordSchema::hasTable('hrms_shifts')
                ? self::text(DB::table('hrms_shifts')->where('sub_institute_id', $tenant)->where('id', $id)->value('name'))
                : null;
        }

        return $this->shifts[$tenant][$id];
    }

    /**
     * The names this page needs that the audit entries do not carry: the actors of entries written before the store kept names, and the managers a reporting-line entry points at. Only
     * people of this organisation are ever named.
     *
     * @param list<object> $rows
     * @return array<int, string> person id => name
     */
    private function namesFor(Grant $grant, array $rows): array
    {
        $ids = [];

        foreach ($rows as $row) {
            if ($row->actor_id !== null && trim((string) ($row->actor_label ?? '')) === '') {
                $ids[] = (int) $row->actor_id;
            }

            if ((string) $row->type === 'employee_reporting_line.changed') {
                $ids[] = (int) (self::payloadOf($row)['manager_id'] ?? 0);
            }
        }

        return array_map(fn (array $card) => $card['name'], PersonCards::many($grant->tenantId, $ids));
    }

    /** @param array<int, string> $names @return array{id: int, name: string}|null */
    private static function actorOf(object $row, array $names): ?array
    {
        $id = $row->actor_id === null ? 0 : (int) $row->actor_id;
        $name = self::text($row->actor_label ?? null) ?? ($names[$id] ?? null);

        return $id > 0 && $name !== null ? ['id' => $id, 'name' => $name] : null;
    }

    /** @return array<string, mixed> */
    private static function payloadOf(object $row): array
    {
        $payload = json_decode((string) ($row->payload ?? ''), true);

        return is_array($payload) ? $payload : [];
    }

    // ---- transfers and designations -----------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The completed moves between departments and centers. A transfer that was only asked for, or cancelled, did not happen and is not history. The names are the ones stored with the move
     * (a rename later does not rewrite it); a row from before names were stored falls back to the current name of the department or center.
     *
     * @return list<array<string, mixed>>
     */
    private function transferItems(Grant $grant): array
    {
        if (! RecordSchema::hasTable('s_mobility_transfers')) {
            return [];
        }

        $tenant = $grant->tenantId;
        $centers = RecordSchema::hasColumn('s_mobility_transfers', 'to_location_id');

        $rows = DB::table('s_mobility_transfers as t')
            ->leftJoin('hrms_departments as fd', fn ($join) => $join->on('fd.id', '=', 't.from_department_id')->where('fd.sub_institute_id', '=', $tenant))
            ->leftJoin('hrms_departments as td', fn ($join) => $join->on('td.id', '=', 't.to_department_id')->where('td.sub_institute_id', '=', $tenant))
            ->where('t.sub_institute_id', $tenant)
            ->where('t.user_id', $grant->personId)
            ->where('t.status', 'Completed')
            ->whereNull('t.deleted_at')
            ->orderByDesc('t.id')
            ->limit(self::TRANSFER_LIMIT)
            ->get(array_merge([
                't.id', 't.remarks', 't.created_by', 't.from_department', 't.to_department',
                DB::raw('fd.department as from_department_now'), DB::raw('td.department as to_department_now'),
                DB::raw('COALESCE(t.updated_at, t.created_at) as moment'),
            ], $centers ? ['t.from_location_id', 't.to_location_id', 't.from_location', 't.to_location'] : []))
            ->all();

        if ($rows === []) {
            return [];
        }

        $centerNames = $centers ? LabelRegistry::referenceMany('center', array_filter(array_merge(
            array_map(fn (object $row) => (int) ($row->from_location_id ?? 0), $rows),
            array_map(fn (object $row) => (int) ($row->to_location_id ?? 0), $rows),
        )), $tenant) : [];
        $people = array_map(fn (array $card) => $card['name'], PersonCards::many($tenant, array_map(fn (object $row) => (int) $row->created_by, $rows)));
        $mayReadReason = SubjectAuthority::roleSatisfies($grant->roleKey, SubjectAuthority::HR_ELEVATED);
        $items = [];

        foreach ($rows as $row) {
            $moment = self::moment((string) $row->moment, (string) config('app.timezone', 'UTC'));

            if ($moment === null) {
                continue;
            }

            $department = [self::text($row->from_department) ?? self::text($row->from_department_now), self::text($row->to_department) ?? self::text($row->to_department_now)];
            $center = $centers ? [
                self::text($row->from_location) ?? ($centerNames[(int) $row->from_location_id] ?? null),
                self::text($row->to_location) ?? ($centerNames[(int) $row->to_location_id] ?? null),
            ] : [null, null];

            $changes = [];

            if ($department[0] !== $department[1]) {
                $changes[] = self::change('department_id', 'Department', $department[0], $department[1]);
            }

            if ($center[0] !== $center[1]) {
                $changes[] = self::change('location_id', 'Center', $center[0], $center[1]);
            }

            if ($changes === []) {
                continue;
            }

            $remarks = self::text($row->remarks);
            $createdBy = $row->created_by === null ? 0 : (int) $row->created_by;

            $items[] = [
                'source' => 'transfer', 'type' => 'transfer', 'number' => (int) $row->id, 'part' => 0, 'ms' => $moment[0], 'occurred_at' => $moment[1],
                'id' => 'transfer:' . (int) $row->id, 'group' => 'transfer',
                'title' => count($changes) > 1 ? 'Department and center changed' : $changes[0]['label'] . ' changed',
                'changes' => $changes,
                'note' => $mayReadReason && $remarks !== null && ! in_array($remarks, HistoryGroups::AUTOMATIC_REMARKS, true) ? $remarks : null,
                'actor' => $createdBy > 0 && isset($people[$createdBy]) ? ['id' => $createdBy, 'name' => $people[$createdBy]] : null,
                'promotion' => false,
            ];
        }

        return $items;
    }

    /**
     * The designation and grade the person holds, with the time the record was last written. The table keeps ONE row per person, updated in place, so an earlier designation is in the history
     * only through the promotion that changed it.
     *
     * @return list<array<string, mixed>>
     */
    private function designationItems(Grant $grant): array
    {
        if (! RecordSchema::hasTable('org_designation')) {
            return [];
        }

        $rows = DB::table('org_designation')
            ->where('sub_institute_id', $grant->tenantId)
            ->where('user_id', $grant->personId)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'designation', 'level', DB::raw('COALESCE(updated_at, created_at) as moment')]);

        $items = [];

        foreach ($rows as $row) {
            $moment = $row->moment === null ? null : self::moment((string) $row->moment, (string) config('app.timezone', 'UTC'));
            $changes = [];

            if (self::text($row->designation) !== null) {
                $changes[] = self::change('designation', 'Designation', null, self::text($row->designation));
            }

            if (self::text($row->level) !== null) {
                $changes[] = self::change('grade', 'Grade', null, self::text($row->level));
            }

            if ($moment === null || $changes === []) {
                continue;
            }

            $items[] = [
                'source' => 'designation', 'type' => 'designation', 'number' => (int) $row->id, 'part' => 0, 'ms' => $moment[0], 'occurred_at' => $moment[1],
                'id' => 'designation:' . (int) $row->id, 'group' => 'job', 'title' => 'Designation recorded', 'changes' => $changes, 'note' => null, 'actor' => null, 'promotion' => false,
            ];
        }

        return $items;
    }

    // ---- one change, one item -----------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The merge rules of CONTRACT 4.6, applied to items that are all about the same person. An item is dropped, or loses the changes another record already says, only when that other
     * record is within two minutes AND about the same thing.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function absorb(array $items): array
    {
        $times = fn (callable $test): array => array_column(array_filter($items, $test), 'ms');
        $hasChange = fn (array $item, string $key): bool => in_array($key, array_column($item['changes'], 'key'), true);

        $transfers = $times(fn (array $item) => $item['source'] === 'transfer');
        $managerSaves = $times(fn (array $item) => $item['type'] === HistoryGroups::UPDATED && $hasChange($item, 'reporting_manager_id'));
        $statusEntries = $times(fn (array $item) => $item['type'] === 'hrms.employee_status_changed');
        $scheduleEntries = $times(fn (array $item) => in_array($item['type'], self::SCHEDULE_TYPES, true));
        $promotions = $times(fn (array $item) => $item['promotion']);

        $kept = [];

        foreach ($items as $item) {
            $type = $item['type'];
            $ms = $item['ms'];

            if ($type === HistoryGroups::UPDATED) {
                if ($item['group'] === 'job' && self::near($ms, $transfers)) {
                    $item['changes'] = array_values(array_filter($item['changes'], fn (array $change) => ! in_array($change['key'], self::MOVE_FIELDS, true)));
                }

                if ($item['changes'] === []
                    || ($item['group'] === 'status' && self::near($ms, $statusEntries))
                    || ($item['group'] === 'schedule' && self::near($ms, $scheduleEntries))) {
                    continue;
                }
            } elseif (in_array($type, ['employee.department_assigned', 'employee.department_unassigned'], true) && self::near($ms, $transfers)) {
                continue;
            } elseif ($type === 'employee_reporting_line.changed' && self::near($ms, $managerSaves)) {
                continue;
            } elseif ($item['source'] === 'designation' && self::near($ms, $promotions)) {
                continue;
            }

            if ($item['title'] === null) {
                $item['title'] = count($item['changes']) === 1
                    ? $item['changes'][0]['label'] . ' changed'
                    : (HistoryGroups::GROUP_TITLE[$item['group']] ?? 'Profile updated');
            }

            $kept[] = $item;
        }

        return $kept;
    }

    /** @param list<int> $times */
    private static function near(int $ms, array $times): bool
    {
        foreach ($times as $time) {
            if (abs($ms - $time) <= self::NEAR_SECONDS * 1000) {
                return true;
            }
        }

        return false;
    }

    // ---- when each group starts ---------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * For each group, the earliest time an entry of that group exists in this organisation (ISO 8601), or null when there is none yet. The same for everybody in the organisation, so it is
     * remembered for ten minutes.
     *
     * @return array<string, ?string>
     */
    private function recordedSince(int $tenant): array
    {
        return Cache::remember('employee-record:history-since:' . $tenant, now()->addMinutes(self::SINCE_MINUTES), fn (): array => $this->firstTimes($tenant));
    }

    /** @return array<string, ?string> */
    private function firstTimes(int $tenant): array
    {
        $first = array_fill_keys(HistoryGroups::ALL, null);
        $earlier = function (string $group, ?string $value, string $zone) use (&$first): void {
            $moment = $value === null || $value === '' ? null : self::moment($value, $zone);

            if ($moment !== null && ($first[$group] === null || $moment[0] < $first[$group][0])) {
                $first[$group] = $moment;
            }
        };

        if ($this->auditReady()) {
            $succeeded = fn ($q) => $q->where('e.outcome', 'success')->orWhereNull('e.outcome');

            // Entries of their own type: the first of each. (`employee.role_assigned` counts although only a promotion's is listed: the answer then errs on the side of "recorded since earlier".)
            $own = DB::table('g2g_event as e')
                ->where('e.sub_institute_id', $tenant)
                ->whereIn('e.type', array_keys(HistoryGroups::TYPE_GROUP))
                ->where($succeeded)
                ->groupBy('e.type')
                ->selectRaw('e.type as type, MIN(e.occurred_at) as first_at')
                ->get();

            foreach ($own as $row) {
                $earlier(HistoryGroups::TYPE_GROUP[$row->type] ?? 'profile', $row->first_at, 'UTC');
            }

            // Fields of a profile save: the first time each field was recorded, so a field the audit started recording later (the address) starts later than the rest.
            $fields = DB::table('g2g_audit_change as c')
                ->join('g2g_event as e', 'e.id', '=', 'c.event_id')
                ->where('c.sub_institute_id', $tenant)
                ->where('e.sub_institute_id', $tenant)
                ->where('e.type', HistoryGroups::UPDATED)
                ->where($succeeded)
                ->groupBy('c.field_key')
                ->selectRaw('c.field_key as field_key, MIN(e.occurred_at) as first_at')
                ->get();

            foreach ($fields as $row) {
                $earlier(HistoryGroups::groupOfField((string) $row->field_key), $row->first_at, 'UTC');
            }
        }

        if (RecordSchema::hasTable('s_mobility_transfers')) {
            $earlier('transfer', DB::table('s_mobility_transfers')
                ->where('sub_institute_id', $tenant)->where('status', 'Completed')->whereNull('deleted_at')
                ->selectRaw('MIN(COALESCE(updated_at, created_at)) as first_at')->value('first_at'), (string) config('app.timezone', 'UTC'));
        }

        if (RecordSchema::hasTable('org_designation')) {
            $earlier('job', DB::table('org_designation')
                ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
                ->selectRaw('MIN(COALESCE(updated_at, created_at)) as first_at')->value('first_at'), (string) config('app.timezone', 'UTC'));
        }

        return array_map(fn (?array $moment) => $moment[1] ?? null, $first);
    }

    // ---- small helpers ------------------------------------------------------------------------------------------------------------------------------------------------------

    /** @return array{key: string, label: string, from: ?string, to: ?string, hidden: bool} */
    private static function change(string $key, string $label, ?string $from, ?string $to, bool $hidden = false): array
    {
        return ['key' => $key, 'label' => $label, 'from' => $from, 'to' => $to, 'hidden' => $hidden];
    }

    /** What the screen gets of an item: no internal keys. @param array<string, mixed> $item @return array<string, mixed> */
    private static function shape(array $item): array
    {
        return [
            'id' => $item['id'],
            'group' => $item['group'],
            'occurred_at' => $item['occurred_at'],
            'title' => $item['title'],
            'changes' => array_map(fn (array $change) => ['label' => $change['label'], 'from' => $change['from'], 'to' => $change['to'], 'hidden' => $change['hidden']], $item['changes']),
            'note' => $item['note'],
            'actor' => $item['actor'],
        ];
    }

    /** A value as text: trimmed, and null when there is nothing. */
    private static function text(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /** @return array{0: int, 1: string}|null the time in milliseconds since 1970 and as ISO 8601 with its offset (UTC), or null when the text is not a time */
    private static function moment(string $value, string $zone): ?array
    {
        try {
            $at = Carbon::parse($value, $zone)->utc();
        } catch (\Throwable) {
            return null;
        }

        return [$at->getTimestamp() * 1000 + (int) $at->format('v'), $at->toIso8601String()];
    }

    /** The order of the list, and what a marker names: newest first, then the fixed order of the sources, then the number of the record, then the piece of an entry. @return array{0: int, 1: int, 2: int, 3: int} */
    private static function key(array $item): array
    {
        return [$item['ms'], self::RANK[$item['source']], $item['number'], -$item['part']];
    }

    /** @param array{ms: int, rank?: int, number: int, part: int, source?: string} $item */
    private static function encodeCursor(array $item): string
    {
        $rank = $item['rank'] ?? self::RANK[$item['source']];

        return rtrim(strtr(base64_encode((string) json_encode([$item['ms'], $rank, $item['number'], $item['part']])), '+/', '-_'), '=');
    }

    /** @return array{0: int, 1: int, 2: int, 3: int}|null */
    private static function decodeCursor(?string $cursor): ?array
    {
        $cursor = $cursor === null ? '' : trim($cursor);

        if ($cursor === '') {
            return null;
        }

        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $parts = is_string($json) ? json_decode($json, true) : null;
        $valid = is_array($parts) && array_is_list($parts) && count($parts) === 4;

        foreach ($valid ? $parts : [] as $part) {
            $valid = $valid && is_int($part) && $part >= 0;
        }

        if (! $valid || $parts[1] > 4) {
            throw Refusal::invalid(['cursor' => ['The page marker is not valid.']]);
        }

        return $parts;
    }

    private static function chosenGroup(?string $group): ?string
    {
        $group = $group === null ? '' : trim($group);

        if ($group === '') {
            return null;
        }

        if (! in_array($group, HistoryGroups::ALL, true)) {
            throw Refusal::invalid(['group' => ['Choose one of the listed groups.']]);
        }

        return $group;
    }
}
