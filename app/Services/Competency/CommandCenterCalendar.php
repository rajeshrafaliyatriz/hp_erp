<?php

namespace App\Services\Competency;

use App\Domain\Intelligence\Detectors\Hr\LearningAssignmentsDetector;
use App\Support\Competency\PlanApproval;
use App\Support\Competency\PlanOverdue;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * THE CAPABILITY INTELLIGENCE DASHBOARD'S CALENDAR: what falls due on which day, as counts.
 *
 * GET /api/competency/command-center/calendar?from=Y-m-d&to=Y-m-d answers with `events`: one row per (date, kind), `{date, kind, count, label, overdue}`, sorted by date then kind.
 * It replaces nothing: the dashboard's own `assessment_calendar` (one cycle and one count) is still sent while the old screen reads it.
 *
 * THE SIX KINDS, AND WHERE EACH COMES FROM
 *   assessment_due     s_competency_assessments.due_date          status open / in_progress                       people-owned, role + person scope
 *   credential_expiry  s_competency_certifications.expiry_date    status valid / expiring (the DATE is trusted over the status, as CertificationCompliance does: a
 *                                                                  credential still marked valid whose date has passed is shown, as overdue)         people-owned, role + person scope
 *   plan_due           s_competency_development_plans.due_date    the overdue rule's own "open" (PlanOverdue::OPEN_STATUSES, no completed_at, not rejected at approval)
 *                                                                                                                                                      people-owned, role + person scope
 *   learning_due       lms_assignments.due_date                   source 'competency', approved, not completed (LearningAssignmentsDetector::applyNotCompleted: the one
 *                                                                  "not completed" rule of the module)                                                 people-owned, person scope + role through the person
 *   cycle_start / cycle_end   s_competency_assessment_cycles      the institute's own cycles: institute-wide, no role or person columns, never overdue, closed cycles left out
 *
 * SCOPE IS THE DASHBOARD'S, NOT A COPY OF IT. The role filters, the Center and "my direct reports" are resolved by CommandCenterService::resolveScope() (the very call dashboard() makes) and the
 * rows start from CommandCenterService::baseCount() (tenant, soft-delete, person sub-select, role names), so a number here is made of the same rows as the tile it sits next to. The one table the
 * role names cannot narrow is lms_assignments (it has no `jobrole` column): there the role filter goes through the person, by the role they hold (tbluser.jobtitle_id, else the first number in
 * allocated_standards - the order ResolvesEmployeeJobRole reads them in).
 *
 * PRIVACY (a hard rule, pinned by a test): the answer holds counts, kinds, dates and the name of an institute-defined cycle - and nothing else. Never a person's name or id, never the title of an
 * assessment, plan or credential (titles are typed by people and can name one). Those columns are never selected.
 *
 * SAFETY: every source table is optional on some servers. Each source is asked on its own, behind an information_schema existence check (never Schema::hasTable / hasColumn: they throw on the
 * live MariaDB 10.1) and a try/catch(Throwable) that logs a warning and omits ONLY that source's kind(s). One simple grouped SELECT per source, merged in PHP: no CTE, window function or JSON
 * function (live is MariaDB 10.1). Dates are `Y-m-d` strings compared as strings; a '0000-00-00' is never in range and is skipped again here.
 */
final class CommandCenterCalendar
{
    /** Exactly these six strings, in the order the answer sorts them within a day. */
    public const KINDS = ['assessment_due', 'credential_expiry', 'cycle_end', 'cycle_start', 'learning_due', 'plan_due'];

    /** The widest range one call may ask for, in days from `from` to `to`. */
    public const MAX_DAYS = 120;

    /** A cycle's name is institute-defined, but it is still typed text: cut it before it is put in a sentence. */
    private const NAME_MAX = 80;

    public function __construct(private readonly CommandCenterService $dashboard)
    {
    }

    /**
     * @param  array<string,mixed>  $filters  the dashboard's filters, exactly as CommandCenterController::index builds them (five role filters, location_id, scope)
     * @return array{from:string, to:string, events:list<array{date:string, kind:string, count:int, label:string, overdue:bool}>}
     */
    public function events(int $subInstituteId, ?int $userId, array $filters, string $from, string $to): array
    {
        $scope = $this->dashboard->resolveScope($subInstituteId, $userId, $filters);
        $today = Carbon::today()->toDateString();

        $sources = [
            'assessment_due'    => fn () => $this->assessmentsDue($subInstituteId, $scope, $from, $to, $today),
            'credential_expiry' => fn () => $this->credentialsExpiring($subInstituteId, $scope, $from, $to, $today),
            'cycle_start'       => fn () => $this->cycleDays($subInstituteId, 'cycle_start', 'start_date', $from, $to),
            'cycle_end'         => fn () => $this->cycleDays($subInstituteId, 'cycle_end', 'end_date', $from, $to),
            'plan_due'          => fn () => $this->plansDue($subInstituteId, $scope, $from, $to, $today),
            'learning_due'      => fn () => $this->learningDue($subInstituteId, $scope, $from, $to, $today),
        ];

        $events = [];
        foreach ($sources as $kind => $source) {
            try {
                foreach ($source() as $event) {
                    $events[] = $event;
                }
            } catch (Throwable $e) {
                // Only this kind is left out; the other five still answer. The message is logged, never sent.
                Log::warning('Command Center calendar: the "' . $kind . '" source failed and is left out: ' . $e->getMessage(), ['sub_institute_id' => $subInstituteId]);
            }
        }

        usort($events, fn (array $a, array $b) => [$a['date'], $a['kind']] <=> [$b['date'], $b['kind']]);

        return ['from' => $from, 'to' => $to, 'events' => $events];
    }

    // ------------------------------------------------------------------ the people-owned sources

    /** @return list<array<string,mixed>> */
    private function assessmentsDue(int $sid, array $scope, string $from, string $to, string $today): array
    {
        if (! $this->dashboard->tableExists('s_competency_assessments')) {
            return [];
        }

        $query = $this->dashboard->baseCount('s_competency_assessments', $sid, $scope['roles'], $scope['user_scope'])
            ->whereIn('status', ['open', 'in_progress']);

        return $this->countedEvents('assessment_due', $this->dayCounts($query, 'due_date', $from, $to), $today,
            fn (int $n) => self::countLabel($n, '1 assessment due', ' assessments due'));
    }

    /** @return list<array<string,mixed>> */
    private function credentialsExpiring(int $sid, array $scope, string $from, string $to, string $today): array
    {
        if (! $this->dashboard->tableExists('s_competency_certifications')) {
            return [];
        }

        // 'valid' and 'expiring' only: a credential the nightly job has already marked expired (or an administrator revoked) is not "about to expire". One still marked valid whose date has passed
        // IS listed - the date is trusted over the stored word (CertificationCompliance::state) - and read as overdue.
        $query = $this->dashboard->baseCount('s_competency_certifications', $sid, $scope['roles'], $scope['user_scope'])
            ->whereIn('status', ['valid', 'expiring']);

        return $this->countedEvents('credential_expiry', $this->dayCounts($query, 'expiry_date', $from, $to), $today,
            fn (int $n) => self::countLabel($n, '1 credential expires', ' credentials expire'));
    }

    /** @return list<array<string,mixed>> */
    private function plansDue(int $sid, array $scope, string $from, string $to, string $today): array
    {
        if (! $this->dashboard->tableExists(PlanOverdue::TABLE)) {
            return [];
        }

        // "Open" is the overdue rule's own (PlanOverdue::isOpen / isOverdue): status active or overdue, nothing completed, not rejected at approval. Not a second rule: the same constants. The two
        // optional columns are only asked about where they exist; without them the rule can only over-count, never invent a plan.
        $query = $this->dashboard->baseCount(PlanOverdue::TABLE, $sid, $scope['roles'], $scope['user_scope'])
            ->whereIn('status', PlanOverdue::OPEN_STATUSES);

        if ($this->hasColumns(PlanOverdue::TABLE, ['completed_at'])) {
            $query->where(function ($q) {
                $q->whereNull('completed_at')->orWhere('completed_at', '');
            });
        }
        if ($this->hasColumns(PlanOverdue::TABLE, ['approval_status'])) {
            $query->where(function ($q) {
                $q->whereNull('approval_status')->orWhere('approval_status', '<>', PlanApproval::REJECTED);
            });
        }

        return $this->countedEvents('plan_due', $this->dayCounts($query, 'due_date', $from, $to), $today,
            fn (int $n) => self::countLabel($n, '1 plan due', ' plans due'));
    }

    /** @return list<array<string,mixed>> */
    private function learningDue(int $sid, array $scope, string $from, string $to, string $today): array
    {
        if (! $this->dashboard->tableExists('lms_assignments')) {
            return [];
        }

        // The tenant is matched exactly: `sub_institute_id` is nullable on this table and a NULL belongs to nobody's calendar.
        $query = DB::table('lms_assignments as a')
            ->where('a.sub_institute_id', $sid)
            ->whereNull('a.deleted_at')
            ->where('a.source', 'competency');

        if ($scope['user_scope'] !== null) {
            $query->whereIn('a.user_id', $scope['user_scope']);
        }

        // lms_assignments has no `jobrole` column, so a role filter reaches it through the person: the role they hold, in the order ResolvesEmployeeJobRole reads it (jobtitle_id, else the first
        // number in allocated_standards). A filter that matched no role matches nobody, exactly as it does for the other tables.
        if ($scope['role_ids'] !== null) {
            $ids = array_values(array_map('intval', $scope['role_ids']));
            $query->whereIn('a.user_id', function ($sub) use ($sid, $ids) {
                $sub->select('u.id')->from('tbluser as u')->where('u.sub_institute_id', $sid);
                if ($ids === []) {
                    $sub->whereRaw('1 = 0');
                } else {
                    $sub->whereRaw(
                        'COALESCE(NULLIF(u.jobtitle_id, 0), CAST(u.allocated_standards AS UNSIGNED)) IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
                        $ids
                    );
                }
            });
        }

        // A self-request still waiting for approval, or a rejected one, is not an obligation (the same filter ScanLearningAssignmentsDue and LearningAssignmentsDetector apply).
        if ($this->hasColumns('lms_assignments', ['approval_status'])) {
            $query->where('a.approval_status', 'approved');
        }

        // "Not completed" is the module's one rule: neither the assignment's own status nor a completed enrolment of the same person and course says it is done.
        $hasEnrol = $this->dashboard->tableExists('lms_course_enroll')
            && $this->hasColumns('lms_course_enroll', ['user_id', 'course_id', 'status', 'sub_institute_id', 'deleted_at']);
        LearningAssignmentsDetector::applyNotCompleted($query, $sid, $hasEnrol);

        return $this->countedEvents('learning_due', $this->dayCounts($query, 'a.due_date', $from, $to), $today,
            fn (int $n) => self::countLabel($n, '1 learning assignment due', ' learning assignments due'));
    }

    // ------------------------------------------------------------------ the institute's own cycles

    /**
     * Cycle starts or ends in the range. A cycle belongs to the institute (no role, no person), so only the tenant narrows it; a closed cycle is not announced. The label is the cycle's own
     * name ("Q4 review starts"); several on one day collapse to a count, so the row never becomes a list of names. Never overdue.
     *
     * @return list<array<string,mixed>>
     */
    private function cycleDays(int $sid, string $kind, string $column, string $from, string $to): array
    {
        if (! $this->dashboard->tableExists('s_competency_assessment_cycles')) {
            return [];
        }

        $rows = DB::table('s_competency_assessment_cycles')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '<>', 'closed');
            })
            ->whereNotNull($column)
            ->where($column, '>=', $from)
            ->where($column, '<=', $to)
            ->orderBy($column)
            ->orderBy('id')
            ->get(['id', 'name', $column]);

        $verb = $kind === 'cycle_start' ? ['starts', 'start'] : ['ends', 'end'];
        $byDay = [];
        foreach ($rows as $row) {
            $day = self::day($row->{$column});
            if ($day === null || $day < $from || $day > $to) {
                continue;
            }
            $byDay[$day][] = trim((string) $row->name);
        }

        $events = [];
        foreach ($byDay as $day => $names) {
            $count = count($names);
            $name = $names[0] !== '' ? mb_substr($names[0], 0, self::NAME_MAX) : 'Assessment cycle';
            $events[] = [
                'date'    => (string) $day,
                'kind'    => $kind,
                'count'   => $count,
                'label'   => $count === 1 ? $name . ' ' . $verb[0] : $count . ' assessment cycles ' . $verb[1],
                'overdue' => false,
            ];
        }

        return $events;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * ONE grouped SELECT: how many rows fall on each day of the range. `$column` is a literal from this class, never input.
     *
     * @return array<string,int> Y-m-d => rows
     */
    private function dayCounts(Builder $query, string $column, string $from, string $to): array
    {
        $rows = $query
            ->whereNotNull($column)
            ->where($column, '>=', $from)
            ->where($column, '<=', $to)
            ->selectRaw($column . ' as d, COUNT(*) as n')
            ->groupBy($column)
            ->get();

        $days = [];
        foreach ($rows as $row) {
            $day = self::day($row->d);
            if ($day === null || $day < $from || $day > $to) {
                continue;
            }
            $days[$day] = ($days[$day] ?? 0) + (int) $row->n;
        }

        return $days;
    }

    /**
     * @param  array<string,int>  $days
     * @param  string  $today  a day before it is overdue (every kind but the cycles, which do not come through here)
     * @param  callable(int):string  $label
     * @return list<array<string,mixed>>
     */
    private function countedEvents(string $kind, array $days, string $today, callable $label): array
    {
        $events = [];
        foreach ($days as $day => $count) {
            $events[] = [
                'date'    => (string) $day,
                'kind'    => $kind,
                'count'   => $count,
                'label'   => $label($count),
                'overdue' => (string) $day < $today,
            ];
        }

        return $events;
    }

    /** "1 plan due" / "2 plans due": the singular is written out, the plural is the number and the rest. */
    private static function countLabel(int $count, string $one, string $manySuffix): string
    {
        return $count === 1 ? $one : $count . $manySuffix;
    }

    /** `Y-m-d` from a stored date or timestamp; NULL for anything else, including the zero date a MySQL DATE column can hold. */
    private static function day(mixed $value): ?string
    {
        $value = trim((string) $value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return substr($value, 0, 10);
    }

    /** Do ALL of these columns exist? information_schema directly, as CommandCenterService::tableExists does (Schema::hasColumn() throws on the live MariaDB 10.1). */
    private function hasColumns(string $table, array $columns): bool
    {
        $marks = implode(', ', array_fill(0, count($columns), '?'));
        $row = DB::select(
            'SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN (' . $marks . ')',
            [$table, ...array_values($columns)]
        );

        return (int) ($row[0]->n ?? 0) === count($columns);
    }
}
