<?php

namespace App\Http\Controllers\HRMS;

use App\Domain\EmployeeRecord\Access;
use App\Domain\EmployeeRecord\Options;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Services\Account\ProfileVisibility;
use App\Services\Attendance\RosterProvenance;
use App\Services\Attendance\RosterWriter;
use App\Services\Attendance\ShiftSchema;
use App\Services\Attendance\WorkingDays;
use App\Services\Events\EventRecorder;
use App\Services\HRMS\EmployeeFactory;
use App\Services\HRMS\EmployeeNumbering;
use App\Services\Org\DepartmentCenterRules;
use App\Services\Org\EmployeeCenterRules;
use App\Services\People\DesignationGrades;
use App\Services\People\EmployeeGrade;
use App\Domain\MasterSetup\TenantClock;
use App\Services\Talent\ExitAccessService;
use App\Support\CurrentEmployee;
use App\Support\LastAdministrator;
use App\Support\OrgLocations;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The Employee Directory's own API.
 *
 * WHY THIS EXISTS RATHER THAN A PATCH TO tbluserController.
 *
 * That controller serves the legacy Blade screens and reads its tenant from
 * the session. A token caller has no session, so `store()` would have written
 * `sub_institute_id = NULL` - a row invisible to every tenant-scoped query in
 * the application. It also mass-assigns every request key through the query
 * builder (bypassing $fillable entirely), and returns the whole tenant user
 * table as its create response. Giving it a `type=API` branch would mean one
 * method serving two identity models and two response contracts, which is
 * exactly how `edit()` came to return plain_password to a browser.
 *
 * So the Blade path keeps its controller, and the directory gets this one:
 * tenant and actor from the token, an explicit column list in, an explicit
 * column list out. Mirrors DepartmentManagementController, its sibling under
 * /api/departments-management.
 */
class EmployeeDirectoryController extends Controller
{
    use ResolvesApiIdentity;
    use ResolvesEmployeeJobRole;

    public function __construct(
        private EventRecorder $events,
        private EmployeeFactory $employees,
    ) {
    }

    /**
     * Columns safe to return for somebody else.
     *
     * An allow-list, so a column added to tbluser later has to be named here
     * before it can reach a browser. tbluser carries password, plain_password,
     * pan_no, aadhar_no, account_no, ifsc_code and fcm_token; none of them
     * appear below and none ever should.
     */
    private const LIST_COLUMNS = [
        'u.id', 'u.first_name', 'u.middle_name', 'u.last_name',
        'u.email', 'u.mobile', 'u.image', 'u.employee_no', 'u.employee_id',
        'u.department_id', 'u.allocated_standards', 'u.jobtitle_id',
        'u.user_profile_id', 'u.status', 'u.joined_date', 'u.city', 'u.state',
        /*
         * `reporting_manager_id` joins `supervisor_opt` here rather than
         * replacing it: the picker now WRITES the former, but the latter is
         * still on 71 live rows and the directory should not stop returning a
         * column it has always returned.
         *
         * Without this the edit form could not show who somebody currently
         * reports to - it would render an empty picker over a set value and
         * blank it on the next save.
         */
        'u.supervisor_opt', 'u.reporting_manager_id',
        // The Shift Master shift this person is on (hrms_shifts.id).
        'u.shift_id',
    ];

    /**
     * full_name is not a column on either database - it is an Eloquent
     * accessor appended by tbluserModel, so a query-builder select cannot
     * produce it. The frontend reads it, so it is built in SQL here.
     *
     * CONCAT_WS with NULLIF rather than the accessor's plain concatenation,
     * which yields a double space whenever middle_name is empty.
     */
    private const FULL_NAME_EXPR = "TRIM(CONCAT_WS(' ', NULLIF(u.first_name, ''), NULLIF(u.middle_name, ''), NULLIF(u.last_name, '')))";

    private const FULL_NAME_SQL = self::FULL_NAME_EXPR . ' as full_name';

    /**
     * The most rows index() will return in one uncapped response (F-145).
     *
     * 2000 clears every organisation on the platform today - the largest has
     * 1001 - so no existing caller sees a behaviour change. It exists so the
     * response size is bounded by the CODE rather than by the customer's
     * headcount.
     */
    private const MAX_ROWS = 2000;

    /** Fields a caller may set on create or update. Nothing else is written. */
    private const WRITABLE = [
        'name_suffix', 'first_name', 'middle_name', 'last_name',
        'email', 'mobile', 'gender', 'birthdate',
        'employee_no', 'joined_date', 'qualification',
        // Years of experience (QF13): the profile card reads it, and until now only the old Blade forms could write it.
        'total_experience',
        'department_id', 'allocated_standards', 'user_profile_id', 'subject_ids',
        /*
         * `reporting_manager_id` REPLACES `supervisor_opt` HERE.
         *
         * The Reporting Manager picker in both the add sheet and the edit tab
         * has always sent a real user id - and it landed in `supervisor_opt`,
         * a VARCHAR(191) whose actual data is the string "Subordinate" on 61
         * rows here and 71 on live. It is a relationship TYPE column that the
         * API had been treating as a person.
         *
         * Meanwhile everything that asks "who is this person's manager" reads
         * `reporting_manager_id`: the leave Team scope, approval routing, and
         * the reporting_coverage readiness gate. Before this picker wrote it,
         * only the Reporting Line screen did (it still does, with an
         * `employee_reporting_line.changed` event); that is why it was set on
         * 0 of 299 people on live and why that gate read 0%. This save now
         * records the same event when the manager changes.
         *
         * `supervisor_opt` is left in the database untouched - it is somebody's
         * legacy data - but it is no longer written from here, and no longer
         * validated as a user id it never held.
         */
        'reporting_manager_id', 'reporting_method',
        'shift_id',
        'address', 'address_2', 'city', 'state', 'pincode',
        // The country of the address (two-letter code). Written only once the host has the column (see writableFields()).
        'country_code',
        'bank_name', 'branch_name',
    ];

    /** Keys of an update that are read by their own code rather than copied by writableFrom(): never reported as ignored. */
    private const HANDLED_ELSEWHERE = ['allocated_standards', 'status', 'schedule', 'location_id', 'grade'];

    /** `?grade=_none` on the list: the people who hold no step of the ladder. Never a code: the server never makes one that starts with an underscore. */
    private const NO_GRADE = '_none';

    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * The employee's job role id.
     *
     * jobtitle_id is set on 23 of 98 employees; allocated_standards on 95. A
     * join on jobtitle_id alone leaves three quarters of the directory showing
     * "-" for their role, which is what the old screen did. This is the SQL
     * form of candidateJobRoleIds() from ResolvesEmployeeJobRole.
     */
    private const ROLE_ID_SQL = "COALESCE(NULLIF(u.jobtitle_id, 0), NULLIF(SUBSTRING_INDEX(u.allocated_standards, ',', 1), '') + 0)";

    /** GET /api/employees-management */
    public function index(Request $request, ProfileVisibility $visibility)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        /*
         * The VIEWER's department, for the "my department" visibility setting.
         *
         * Read once here rather than per row: the redaction compares it against
         * every returned person, and on a 2000-row page that would otherwise be
         * 2000 lookups of the same value.
         */
        $viewerDepartmentId = (int) (DB::table('tbluser')
            ->where('id', $identity['user_id'])
            ->value('department_id') ?? 0);

        $query = DB::table('tbluser as u')
            ->leftJoin('tbluserprofilemaster as p', 'u.user_profile_id', '=', 'p.id')
            ->leftJoin('hrms_departments as d', function ($join) use ($tenantId) {
                $join->on('u.department_id', '=', 'd.id')
                    ->where('d.sub_institute_id', '=', $tenantId)
                    ->whereNull('d.deleted_at');
            })
            ->leftJoin('s_user_jobrole as j', function ($join) use ($tenantId) {
                $join->on(DB::raw(self::ROLE_ID_SQL), '=', DB::raw('j.id'))
                    ->where('j.sub_institute_id', '=', $tenantId)
                    ->whereNull('j.deleted_at');
            })
            ->leftJoin('hrms_shifts as sh', function ($join) use ($tenantId) {
                $join->on('u.shift_id', '=', 'sh.id')
                    ->where('sh.sub_institute_id', '=', $tenantId);
            })
            ->where('u.sub_institute_id', $tenantId)
            ->whereNull('u.deleted_at')
            // A group admin's delegate (App\Services\Group\GroupDelegates) is a technical identity, not an employee: never listed, whatever `status` says.
            ->when(\App\Services\Group\GroupDelegates::markerColumnExists(), fn ($w) => $w->whereNull('u.group_home_user_id'))
            ->when(OrgLocations::ready(), fn ($w) => $w->leftJoin('org_locations as loc', fn ($j) => $j->on('loc.id', '=', 'u.location_id')->where('loc.sub_institute_id', '=', $tenantId)))
            ->select(array_merge(self::LIST_COLUMNS, $this->centerColumns(), [
                DB::raw(self::FULL_NAME_SQL),
                DB::raw('sh.name as shift_name'),
                DB::raw('p.name as profile_name'),
                DB::raw('d.department as department_name'),
                DB::raw('j.jobrole as jobrole'),
                DB::raw('j.id as jobrole_id'),
            ]));

        if ($q = trim((string) $request->input('q'))) {
            $like = '%' . $q . '%';
            $query->where(function ($w) use ($like) {
                /*
                 * THE EXPRESSION, NOT THE ALIAS.
                 *
                 * `u.full_name` was searched here as though it were a column.
                 * It is not - the docblock above says so - it is a SELECT alias,
                 * and MySQL evaluates WHERE before the select list, so it never
                 * resolves: every search in the Employee Directory failed with
                 * "Unknown column 'u.full_name' in 'where clause'".
                 *
                 * Repeating the expression is what makes a search for
                 * "milan baldaniya" work at all: first_name and last_name each
                 * hold half of it, so neither LIKE can match the pair on its own.
                 */
                $w->where('u.first_name', 'like', $like)
                    ->orWhere('u.last_name', 'like', $like)
                    ->orWhereRaw(self::FULL_NAME_EXPR . ' like ?', [$like])
                    ->orWhere('u.email', 'like', $like)
                    ->orWhere('u.employee_no', 'like', $like);
            });
        }

        if ($request->filled('department_id')) {
            $query->where('u.department_id', (int) $request->input('department_id'));
        }

        // ?location_id=<center id>, or ?location_id=none for the people who have no center yet.
        if (OrgLocations::ready() && $request->filled('location_id')) {
            strtolower((string) $request->input('location_id')) === 'none'
                ? $query->whereNull('u.location_id')
                : $query->where('u.location_id', (int) $request->input('location_id'));
        }

        if ($request->filled('jobrole_id')) {
            $query->where(DB::raw(self::ROLE_ID_SQL), (int) $request->input('jobrole_id'));
        }

        // Absent means "all"; 0 and 1 are both meaningful, so filled() rather
        // than a truthiness test - `status=0` must not be read as unset.
        if ($request->filled('status') || $request->input('status') === '0') {
            $query->where('u.status', (int) $request->input('status'));
        }

        /*
         * THE GRADE (S1, 30 Dec 2026). `?grade=<code of a step of the organisation's ladder>` keeps the people who hold that grade; `?grade=_none` keeps the people who hold no step of it. A person's grade
         * is what the readers of Probation and notice see (`EmployeeGrade::holders`, the first live row of the person turned into a step), so a list filtered by a grade is exactly the people that grade's
         * rules reach. HR and administrators only, as for the grade on the record: for anybody else the filter is refused rather than quietly ignored, so no colleague can find out who holds a grade by
         * asking. `_none` cannot be a code (the server never makes a code that starts with an underscore). A code that is not on the ladder today is a plain 422, not an empty list.
         */
        $mayGrades = $this->mayHandleGrades((int) $identity['user_id']);
        $gradeAsked = trim((string) $request->input('grade', ''));
        if ($gradeAsked !== '') {
            if (! $mayGrades) {
                return response()->json(['status' => 0, 'message' => 'Only HR and administrators can filter by grade.'], 403);
            }
            if ($gradeAsked !== self::NO_GRADE && ! app(DesignationGrades::class)->hasCode((int) $tenantId, $gradeAsked)) {
                return response()->json(['status' => 0, 'message' => 'That grade is not on your list.', 'errors' => ['grade' => ['That grade is not on your list.']]], 422);
            }
            $holders = app(EmployeeGrade::class)->holders((int) $tenantId);
            if ($gradeAsked === self::NO_GRADE) {
                if ($holders !== []) {
                    $query->whereNotIn('u.id', array_keys($holders));
                }
            } else {
                $query->whereIn('u.id', array_keys(array_filter($holders, static fn (string $code): bool => $code === $gradeAsked)) ?: [0]);
            }
        }

        /*
         * FORMER EMPLOYEES (S2 / E, 30 Dec 2026). A person whose last working day has passed (`terminated_date`, written when the first door of their exit closes) is not in the list
         * by default: `former=show` lists everybody, `former=only` lists only those who have left. Every row says `is_former` and `last_working_day`, so the screen can label them. A
         * zero date means "never left" (CurrentEmployee reads it as empty). A host without the column lists everybody, as before.
         */
        $leaving = ShiftSchema::hasColumn('tbluser', 'terminated_date');
        $today = TenantClock::today($tenantId);
        if ($leaving) {
            $query->addSelect('u.terminated_date');
            $former = strtolower((string) $request->input('former', 'hide'));
            if ($former === 'only') {
                $query->where('u.terminated_date', '>=', '1000-01-01')->where('u.terminated_date', '<', $today);
            } elseif ($former !== 'show') {
                CurrentEmployee::employedOn($query, $today, 'u');
            }
        }

        // Custom-field filters, `?cf[<field id>]=<value>`: only a field this person may filter by, its value bound, and a refusal that says so rather than an ignored filter (App\Services\Fields\ListFilter).
        if ($request->has(\App\Services\Fields\ListFilter::PARAM)) {
            try {
                app(\App\Services\Fields\ListFilter::class)->apply($query, 'tbluser', $identity['user'], $request, 'u.id');
            } catch (\App\Services\Fields\FieldRefusal $refusal) {
                return response()->json(['status' => 0, 'message' => $refusal->getMessage(), 'errors' => $refusal->errors], $refusal->status);
            }
        }

        if ($request->has(\App\Services\Fields\ListFilter::SORT_PARAM)) {
            try {
                app(\App\Services\Fields\ListFilter::class)->applySort($query, 'tbluser', $identity['user'], $request, 'u.id');
            } catch (\App\Services\Fields\FieldRefusal $refusal) {
                return response()->json(['status' => 0, 'message' => $refusal->getMessage(), 'errors' => $refusal->errors], $refusal->status);
            }
        }

        /*
         * F-145. This returned EVERY employee in the organisation - no
         * pagination, no LIMIT, no cap. At the largest organisation on the
         * platform (1001 employees) that measured 28.9 ms and a large payload:
         * not a failure, but a cost set by the customer's headcount rather than
         * by anything in the code. The first organisation to arrive with 10,000
         * staff would have found out in production.
         *
         * Paginated, but OPT-IN and backward compatible, because the frontend
         * reads `data` as a plain array and changing that shape unasked would
         * break the screen:
         *
         *   - `per_page` given -> that page is returned, meta carries the rest.
         *   - absent           -> previous behaviour, EXCEPT that the result is
         *                         capped at MAX_ROWS and meta.truncated says so.
         *
         * A silent cap would be worse than none, so the cap always announces
         * itself: `truncated` is a fact the caller can act on, not a number
         * quietly missing from a list.
         */
        $total = (clone $query)->count();

        $perPage = $request->filled('per_page') ? (int) $request->input('per_page') : null;
        $page    = max(1, (int) $request->input('page', 1));

        if ($perPage !== null && $perPage > 0) {
            $perPage = min($perPage, self::MAX_ROWS);
            $query->forPage($page, $perPage);
        } else {
            $query->limit(self::MAX_ROWS + 1);   // +1 so truncation is detectable
        }

        $rows = $query->orderBy('u.first_name')->orderBy('u.last_name')->get();

        $truncated = false;

        if ($perPage === null && $rows->count() > self::MAX_ROWS) {
            $rows      = $rows->take(self::MAX_ROWS)->values();
            $truncated = true;
        }

        /*
         * ═══════════════════════════════════════════════════════════════════
         * A COLLEAGUE DOES NOT AUTOMATICALLY GET YOUR MOBILE NUMBER
         * ═══════════════════════════════════════════════════════════════════
         *
         * `LIST_COLUMNS` carries `u.mobile`, `u.city` and `u.state`, so before
         * this every employee who could open the directory could read the
         * personal mobile number of everybody in the organisation. That was not a
         * decision anybody made; it was the absence of one.
         *
         * Applied AFTER truncation on purpose - redacting rows that are about to
         * be discarded would be up to 2000 pointless comparisons on a large
         * tenant. `redact()` resolves the whole page's visibility in ONE query;
         * see the note in `ProfileVisibility`.
         *
         * HR and administrators are unaffected: they maintain these records, and
         * the edit form has to round-trip what it loaded or saving blanks the
         * field.
         */
        $rows = collect($visibility->redact(
            $rows->all(),
            (object) [
                'id' => (int) $identity['user_id'],
                'department_id' => $viewerDepartmentId,
            ],
            RoleKey::forUserId((int) $identity['user_id'])
        ));

        /*
         * ═══════════════════════════════════════════════════════════════════
         * THE PHOTO, WHICH THIS SCREEN HAS NEVER ACTUALLY SHOWN
         * ═══════════════════════════════════════════════════════════════════
         *
         * `u.image` has been in LIST_COLUMNS all along, and the directory has
         * rendered an `<img>` all along - fed the BARE FILENAME. A value like
         * `41_a8Kd.jpg` resolves against the Next.js origin, 404s, and shows a
         * broken-image box. Not "initials instead of a photo": a broken image,
         * for all 24 live accounts that have one.
         *
         * The filename is what belongs in the database; the URL is this layer's
         * job, exactly as `AccountController` does it for `/account/me`. Doing it
         * here rather than in the browser also means no screen has to know which
         * bucket or folder avatars live in.
         *
         * Mapped in the same pass as redaction rather than a second one - on a
         * 2000-row page that is one traversal instead of two.
         */
        // THE WEEKLY OFF OF EACH PERSON (S2, the owner's yes, 30 Dec 2026: the directory is connected to the employee's own week): the same service payroll, the Attendance grid and the
        // department attendance report read, one batch for the page
        $weeklyOff = $this->weeklyOffOf($rows->all(), (int) $tenantId, $today);

        $rows = $rows->map(function ($row) use ($leaving, $today, $weeklyOff) {
            $row->image_url = $this->avatarUrl($row->image ?? null);
            $row->weekly_off = $weeklyOff[(int) $row->id]['days'] ?? null;
            $row->weekly_off_is_default = $weeklyOff[(int) $row->id]['default'] ?? false;

            if ($leaving) {
                $left = CurrentEmployee::leavingDate($row->terminated_date ?? null);
                $row->is_former = $left !== null && $left < $today;
                $row->last_working_day = $left;
                unset($row->terminated_date);
            }

            return $row;
        });

        /*
         * THE GRADE ON EACH ROW, for HR and administrators, and only when the organisation has a ladder (S1, 30 Dec 2026): `grade_code` (a step of the ladder, or null) and `grade` (its words, "G2").
         * One read for the whole page, by the reader every module uses. A person whose record holds words that name no step shows no grade here (the Edit drawer says what the words are).
         */
        $steps = $mayGrades ? app(DesignationGrades::class)->steps((int) $tenantId) : [];
        if ($mayGrades) {
            if ($steps !== []) {
                $words = array_column($steps, 'grade', 'code');
                $codes = app(EmployeeGrade::class)->codesOf((int) $tenantId, $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all());
                $rows = $rows->map(static function ($row) use ($codes, $words) {
                    $code = $codes[(int) $row->id] ?? null;
                    $row->grade_code = $code;
                    $row->grade = $code !== null ? ($words[$code] ?? null) : null;

                    return $row;
                });
            }
        }

        return response()->json([
            'status'  => 1,
            'message' => 'Success',
            'data'    => $rows,
            'meta'    => [
                // `total` still means what it always did: how many employees
                // match, NOT how many were returned. Changing that silently
                // would make every existing caller's count wrong.
                'total'             => $total,
                'returned'          => $rows->count(),
                'per_page'          => $perPage,
                'page'              => $perPage !== null ? $page : 1,
                'max_rows'          => self::MAX_ROWS,
                'truncated'         => $truncated,
                'truncated_reason'  => $truncated
                    ? 'This organisation has ' . $total . ' employees; the first ' . self::MAX_ROWS
                        . ' are shown. Use per_page and page, or filter with q, department_id, '
                        . 'jobrole_id or status.'
                    : null,
                // True when this answer can be filtered by `grade` and its rows carry `grade_code` and `grade`: the caller is HR or an administrator and the organisation has a ladder. The screen
                // draws its Grade filter and column only on this word, so a screen newer than this server never shows a filter that does nothing.
                'grade_filter'      => $steps !== [],
                'empty_is_expected' => $rows->isEmpty() && !$request->hasAny(['q', 'department_id', 'jobrole_id', 'status', 'former', 'grade']),
                'empty_reason'      => $rows->isEmpty()
                    ? ($request->hasAny(['q', 'department_id', 'jobrole_id', 'status', 'former', 'grade'])
                        ? 'No employees match these filters.'
                        : 'No employees have been added to this organisation yet.')
                    : null,
            ],
        ]);
    }

    /**
     * The weekly off of each person, from the one working-days service: the weekdays their own week marks as off, in week order ("Sat", "Sun"), read over the next seven days so every
     * weekday is seen once. `default` is true when the person has no schedule of their own and Sunday is counted for them, the way payroll has always counted it. A page the service
     * refuses gives nothing and the row simply has no weekly off.
     *
     * @param  list<object>  $rows
     * @return array<int, array{days: list<string>, default: bool}>
     */
    private function weeklyOffOf(array $rows, int $tenantId, string $today): array
    {
        $ids = array_values(array_filter(array_map(fn ($row) => (int) ($row->id ?? 0), $rows)));
        if ($ids === []) {
            return [];
        }

        try {
            $calendars = WorkingDays::forUsers($tenantId, $ids, $today, gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') + 6 * 86400));
        } catch (\InvalidArgumentException $e) {
            return [];
        }

        $out = [];
        foreach ($calendars as $id => $calendar) {
            $days = [];
            foreach ($calendar->weekOffFlagDates() as $date) {
                $days[(int) gmdate('N', strtotime($date . ' 00:00:00 UTC'))] = gmdate('D', strtotime($date . ' 00:00:00 UTC'));
            }
            ksort($days);
            $sources = $calendar->sources();
            $out[(int) $id] = ['days' => array_values($days), 'default' => $sources !== [] && array_keys($sources) === [WorkingDays::SOURCE_ORG_DEFAULT]];
        }

        return $out;
    }

    /**
     * GET /api/employees-management/reference-data
     *
     * Everything the Add wizard and the drawer's pickers need, in one call.
     * The old screen hardcoded these - Engineering/Product, "Alex Mercer
     * (CTO)", and three of the seven levels of responsibility.
     */
    public function referenceData(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $departments = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->orderBy('department')
            ->get(array_merge(['id', 'department as name', 'parent_id'], OrgLocations::ready() ? ['location_id'] : []));

        // Centers (plan): the active centers of this institute, and whether a NEW employee must pick one (R8).
        $locations = OrgLocations::ready()
            ? DB::table('org_locations')
                ->where('sub_institute_id', $tenantId)
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'code'])
            : collect();

        $jobRoles = DB::table('s_user_jobrole')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->orderBy('jobrole')
            ->get(['id', 'jobrole as name', 'department_id', 'jobrole_category as category']);

        // A deleted role (Role and Permissions can now delete a custom one, as a soft delete) is not offered: picking it only ends in "That role does not belong to this organisation".
        $userProfiles = DB::table('tbluserprofilemaster')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name']);

        // All seven levels. s_level_responsibility holds 112 rows - one per
        // attribute - so this collapses to the distinct levels a person can be
        // assigned, keeping the lowest id per level as the value to store.
        $levels = DB::table('s_level_responsibility')
            ->select(DB::raw('MIN(id) as id'), 'level', DB::raw('MIN(guiding_phrase) as guiding_phrase'))
            ->groupBy('level')
            ->orderBy('level')
            ->get();

        $managers = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('status', 1)
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'employee_no']);

        // Active shifts only: this feeds the picker, and a retired shift should
        // not be assignable. Anyone already on one still reads it from shift_name.
        $shifts = DB::table('hrms_shifts')
            ->where('sub_institute_id', $tenantId)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->orderBy('start_time')
            ->orderBy('name')
            ->get(['id', 'name', DB::raw("TIME_FORMAT(start_time, '%H:%i') as start_time"), DB::raw("TIME_FORMAT(end_time, '%H:%i') as end_time")]);

        // Shift / Attendance / Schedule merge (additive): each shift also carries its colour, category and weekly pattern, and the departments' default shifts
        // are listed so the Add Employee form can preselect one when a department is chosen.
        [$shifts, $departmentDefaults] = $this->withShiftPatterns($tenantId, $shifts);

        // The organisation's grade ladder (Master Setup > Designations and grades), for the Grade select: HR and administrators only, and empty when the organisation has not saved one.
        $grades = $this->mayHandleGrades((int) $identity['user_id']) ? app(DesignationGrades::class)->steps((int) $tenantId) : [];

        return response()->json([
            'status'  => 1,
            'message' => 'Success',
            'data'    => [
                'shifts'                   => $shifts,
                'departments'              => $departments,
                'locations'                => $locations,
                'centers_required'         => $locations->isNotEmpty(),
                'job_roles'                => $jobRoles,
                'user_profiles'            => $userProfiles,
                'levels_of_responsibility' => $levels,
                'grades'                   => $grades,
                'managers'                 => $managers,
                'next_employee_no'         => $this->nextEmployeeNo($tenantId),
                'default_schedule'         => $this->defaultSchedule($tenantId),
                'department_default_shifts' => (object) $departmentDefaults,
            ],
        ]);
    }

    /** GET /api/employees-management/{id} */
    public function show(Request $request, $id, ProfileVisibility $visibility)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $row = $this->findForTenant((int) $id, $identity['sub_institute_id']);

        if (!$row) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        // What the person chose to keep private stays private from colleagues (the list does the same), and the bank text is read only by the person, HR and the people who manage them:
        // the same people who may read the Employee record (Access::READ). Blanked, not removed, so the shape does not change.
        $row = $visibility->redact(
            [$row],
            (object) ['id' => (int) $identity['user_id'], 'department_id' => (int) (DB::table('tbluser')->where('id', $identity['user_id'])->value('department_id') ?? 0)],
            RoleKey::forUserId((int) $identity['user_id'])
        )[0];

        if (!Access::for($identity, (int) $id, Access::READ)->allowed) {
            $row->bank_name = null;
            $row->branch_name = null;
        }

        $data = $this->withScheduleSummary($row, (int) $identity['sub_institute_id']);
        if ($this->mayHandleGrades((int) $identity['user_id'])) {
            $this->withGrade($data, (int) $identity['sub_institute_id']);
        }

        return response()->json(['status' => 1, 'message' => 'Success', 'data' => $data]);
    }

    /** POST /api/employees-management */
    public function store(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actorId  = $identity['user_id'];

        $validator = Validator::make($request->all(), $this->rules(null), $this->messages());

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        if ($error = $this->checkReferences($request, $tenantId)) {
            return $error;
        }

        /*
         * RP-021 (Roles and Permissions review, 14 Dec 2026). THE ROLE OF A NEW PERSON IS A HAND-OUT OF A ROLE.
         *
         * update() has refused a role at or above the caller's own since the day it was written; store() only checked that the profile existed in this organisation. The route is
         * `profile:admin,hr`, so HR could create a person whose role was Administrator (and, with that person's e-mail address set to one they read, sign in as them). The same
         * rule as every other hand-out now applies at creation: an administrator may give any role of the organisation, HR only a role below their own.
         */
        if ($request->filled('user_profile_id')
            && ($reason = \App\Support\RolePolicy::refusalToAssign($identity['user'], (int) $request->input('user_profile_id')))) {
            return response()->json(['status' => 0, 'message' => $reason], 403);
        }

        // Centers (plan R7, R8): filled in from a centered department, refused when it clashes, required once the institute has centers.
        [$locationId, $writeLocation, $centerError] = EmployeeCenterRules::resolve(
            $tenantId,
            true,
            $request->has('location_id'),
            $request->input('location_id'),
            $request->filled('department_id'),
            $request->filled('department_id') ? (int) $request->input('department_id') : null,
            null
        );
        if ($centerError) {
            return response()->json(['status' => 0, 'message' => $centerError, 'errors' => ['location_id' => [$centerError]]], 422);
        }

        // The credential, user_name, tenancy, dual role write, department arrival
        // row and employee.hired event all live in EmployeeFactory, so that this
        // form and TalentOfferController::accept() create an employee the same way.
        // Shift / Attendance / Schedule merge: once the merge migrations are on this host the week and the shift go through RosterWriter (below), never through the payload.
        $viaWriter = ShiftSchema::ready();
        $payload = $viaWriter
            ? array_diff_key($this->writableFrom($request), ['shift_id' => true])
            : array_merge($this->writableFrom($request), $this->scheduleColumns($request->input('schedule')));
        if ($writeLocation) {
            $payload['location_id'] = $locationId;
        }

        try {
            $newId = $this->employees->create($tenantId, $actorId, $payload, [
                'department_id'  => $request->input('department_id'),
                'location_id'    => $writeLocation ? $locationId : null,
                'effective_date' => $request->input('joined_date'),
                'remarks'        => 'Employee created in Employee Directory',
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // tbluser_email_unique is global, not per tenant. The validator
            // already checks it, but a concurrent create can still collide.
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'That email address is already in use.',
                ], 422);
            }
            throw $e;
        }

        // A schedule given at creation is HR's, not the employee's. See
        // stampRosterProvenance().
        $scheduleSaved = true;
        if ($viaWriter) {
            $scheduleSaved = $this->writeRoster($request, $tenantId, (int) $newId, $actorId, null, $request->filled('department_id') ? (int) $request->input('department_id') : null);
        } elseif ($request->has('schedule')) {
            $this->stampRosterProvenance($payload, $tenantId, (int) $newId, $actorId);
        }

        // A grade given at creation (checked above): one more write, and an audit entry. Like the schedule, it never takes the person back: they exist either way.
        $gradeSaved = true;
        if ($request->filled('grade')) {
            try {
                app(EmployeeGrade::class)->apply((int) $tenantId, (int) $actorId, (int) $newId, (string) $request->input('grade'));
            } catch (\Throwable $caught) {
                $gradeSaved = false;
                \Illuminate\Support\Facades\Log::warning('Employee created, grade not saved', ['employee_id' => (int) $newId, 'kind' => class_basename($caught)]);
            }
        }

        $invite = $this->employees->issueInvite($request->input('email'), $tenantId);

        /*
         * ── THREE OUTCOMES, NOT A BOOLEAN ───────────────────────────────────
         *
         * This used to answer "Employee created and invited." whenever a token
         * row inserted - which was always, because nothing was ever sent. The
         * new employee was told an email was coming and given a password made
         * of `random_bytes(12)` that nobody knows.
         *
         * `link` is returned when mail is not available for this organisation,
         * which is eleven of the twelve on live. The caller shows it and the
         * administrator hands it over. That is what makes the feature work
         * TODAY rather than after somebody configures SMTP.
         */
        return response()->json([
            'status'  => 1,
            'message' => match ($invite['delivered']) {
                'email' => 'Employee created, and a set-password link was emailed to them.',
                'link'  => 'Employee created. Email is not set up for your organisation, so copy the link below and send it to them.',
                default => 'Employee created, but no set-password link could be made. They will not be able to sign in until you resend the invite.',
            },
            'data'    => [
                'id'            => $newId,
                'email'         => $request->input('email'),
                'invite'        => $invite['delivered'],
                'invite_link'   => $invite['link'],
                'invite_expires_hours' => $invite['expires_hours'],
                'invite_error'  => $invite['error'],
                // Kept for anything still reading the old key - and it is true
                // only when something really was sent.
                'invite_sent'   => $invite['sent'],
                // false only when the week or shift could not be saved (the person exists either way): set it from Schedules.
                'schedule_saved' => $scheduleSaved,
                // false only when a grade was sent and could not be saved (the person exists either way): set it from the Edit screen.
                'grade_saved' => $gradeSaved,
            ],
        ], 201);
    }

    /** PUT /api/employees-management/{id} */
    public function update(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actorId  = $identity['user_id'];

        $existing = $this->findForTenant((int) $id, $tenantId);
        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        $validator = Validator::make($request->all(), $this->rules((int) $id), $this->messages());

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        // The employee id goes in so the self/cycle rules have somebody to
        // reason about. On create there is no id yet - a person who does not
        // exist cannot be their own manager, and cannot be in a loop.
        if ($error = $this->checkReferences($request, $tenantId, (int) $id)) {
            return $error;
        }

        // Centers (plan R7): the center after this save, and whether it is a change. A save that touches neither center nor department leaves it alone.
        $existingLoc = OrgLocations::ready() && isset($existing->location_id) && $existing->location_id !== null ? (int) $existing->location_id : null;
        [$locationId, $writeLocation, $centerError] = EmployeeCenterRules::resolve(
            $tenantId,
            false,
            $request->has('location_id'),
            $request->input('location_id'),
            $request->has('department_id'),
            $request->has('department_id')
                ? ($request->input('department_id') ? (int) $request->input('department_id') : null)
                : ($existing->department_id ? (int) $existing->department_id : null),
            $existingLoc
        );
        if ($centerError) {
            return response()->json(['status' => 0, 'message' => $centerError, 'errors' => ['location_id' => [$centerError]]], 422);
        }

        /*
         * ═══════════════════════════════════════════════════════════════════
         * A ROLE CHANGE IS NOT AN ORDINARY FIELD EDIT
         * ═══════════════════════════════════════════════════════════════════
         *
         * `user_profile_id` is in WRITABLE, and until now it was applied with
         * nothing but an exists-and-same-tenant check. The route is guarded
         * `profile:admin,hr`, which `RoleKey::ALIASES` expands to administrator,
         * hr_manager AND hr_executive - so any of those three could set their
         * OWN profile to the tenant's administrator profile and self-promote,
         * or promote a colleague past themselves.
         *
         * `RequireProfile` cannot catch this: it compares the caller's role to
         * the route's list and never looks at what is being written.
         *
         * Two rules, mirroring invite():
         *   - Nobody changes their own role here. That is not an edit, it is a
         *     promotion, and it needs somebody else.
         *   - Nobody grants a role at or above their own.
         */
        if ($request->has('user_profile_id')
            && (int) $request->input('user_profile_id') !== (int) $existing->user_profile_id) {
            if ((int) $id === (int) $actorId) {
                return response()->json([
                    'status' => 0,
                    'message' => 'You cannot change your own role. Ask another administrator.',
                ], 403);
            }

            $callerRank = self::rankOf(\App\Support\RoleKey::forUserId((int) $actorId));
            $grantRank = self::rankOf(\App\Support\RoleKey::forProfileId((int) $request->input('user_profile_id')));

            // RP-022: "at or above your own" also stopped an ADMINISTRATOR from making a second administrator, so an organisation could not add one from this screen - while the
            // LMS screen has always let an administrator hand out any role of the organisation, administrator included (LMS-235). The rank rule is for everybody below that.
            if ($grantRank >= $callerRank && ! \App\Support\RolePolicy::isAdministratorUser($identity['user'])) {
                return response()->json([
                    'status' => 0,
                    'message' => 'You cannot give somebody a role at or above your own.',
                ], 403);
            }
        }

        $payload = $this->writableFrom($request);
        $payload['updated_by'] = $actorId;
        $payload['updated_at'] = now();
        if ($writeLocation) {
            $payload['location_id'] = $locationId;
        }

        if ($request->has('allocated_standards')) {
            $roleId = $request->input('allocated_standards');
            $payload['allocated_standards'] = $roleId ? (string) $roleId : null;
            $payload['jobtitle_id']         = $roleId ? (int) $roleId : null;
        }

        // Only when asked. The legacy path forced status = 1 on every save, so
        // saving any field on a suspended employee reactivated them.
        if ($request->has('status')) {
            $payload['status'] = (int) $request->input('status') === 0 ? 0 : 1;
        }

        // Once the merge migrations are on this host the week and the shift go through RosterWriter after the row is saved (inside the transaction below); a PUT
        // with neither `schedule` nor `shift_id` touches no roster column at all.
        $viaWriter = ShiftSchema::ready();
        if ($viaWriter) {
            unset($payload['shift_id']);
        } elseif ($request->has('schedule')) {
            $payload = array_merge($payload, $this->scheduleColumns($request->input('schedule')));
        }

        $movedDepartment = $request->has('department_id')
            && (int) $request->input('department_id') !== (int) $existing->department_id;

        $movedLocation = $writeLocation && $locationId !== $existingLoc;

        DB::transaction(function () use ($id, $tenantId, $actorId, $payload, $movedDepartment, $movedLocation, $existing, $existingLoc, $locationId, $request, $viaWriter) {
            // AUDIT LOG: the row as it is BEFORE this save (an exact read, never a guess), then what changed, in words, inside this same transaction.
            $auditBefore = \App\Domain\Audit\Adopt\EmployeeChanges::snapshot((int) $id, (int) $tenantId);

            DB::table('tbluser')
                ->where('id', $id)
                ->where('sub_institute_id', $tenantId)
                ->update($payload);

            \App\Domain\Audit\Adopt\EmployeeChanges::record((int) $tenantId, (int) $actorId, (int) $id, $auditBefore, $payload);

            // The grade (S1, 30 Dec 2026): sent only when it is to change, an empty one clears it. The person's own grade row, its own audit entry, the same transaction.
            if ($request->has('grade')) {
                app(EmployeeGrade::class)->apply((int) $tenantId, (int) $actorId, (int) $id, $request->input('grade') === null ? null : (string) $request->input('grade'));
            }

            // The reporting line changed: tell the graph the way the Reporting Line screen does (same event, same payload).
            if (array_key_exists('reporting_manager_id', $payload) && (int) $payload['reporting_manager_id'] !== (int) $existing->reporting_manager_id) {
                $this->events->record('employee_reporting_line.changed', $tenantId, 'employee', (int) $id, $actorId, ['manager_id' => $payload['reporting_manager_id'] !== null ? (int) $payload['reporting_manager_id'] : null]);
            }

            /*
             * Re-stamp the roster as HR's, inside the same transaction.
             *
             * Without this an HR edit here leaves a stale `employee_request`
             * stamp behind, and the next "Apply to department" skips an
             * employee whose hours HR itself just set - reporting them as
             * somebody who chose their own. See stampRosterProvenance().
             */
            if ($viaWriter) {
                if (($change = $this->rosterChange($request, $existing)) !== null) {
                    app(RosterWriter::class)->apply((int) $tenantId, [(int) $id], $change, RosterProvenance::HR_DIRECTORY, (int) $actorId);
                }
            } else {
                $this->stampRosterProvenance($payload, (int) $tenantId, (int) $id, $actorId);
            }

            // A movement is a change of department, or a change of center FROM one center to another. Giving somebody their first center is not a move.
            if ($movedDepartment || ($movedLocation && $existingLoc !== null)) {
                $fromDept = $existing->department_id ?: null;
                $toDept   = $request->has('department_id') ? ($request->input('department_id') ?: null) : $fromDept;

                DB::table('s_mobility_transfers')->insert(array_merge([
                    'sub_institute_id'   => $tenantId,
                    'user_id'            => (int) $id,
                    'from_department_id' => $fromDept,
                    'from_department'    => EmployeeCenterRules::departmentName($tenantId, $fromDept ? (int) $fromDept : null),
                    'to_department_id'   => $toDept,
                    'to_department'      => EmployeeCenterRules::departmentName($tenantId, $toDept ? (int) $toDept : null),
                    'effective_date'     => now()->toDateString(),
                    'status'             => 'Completed',
                    'remarks'            => $movedDepartment && $movedLocation ? 'Department and center changed from Employee Directory'
                        : ($movedLocation ? 'Center changed from Employee Directory' : 'Department changed from Employee Directory'),
                    'created_by'         => $actorId,
                    'created_at'         => now(),
                    'updated_at'         => now(),
                ], OrgLocations::ready() ? [
                    'from_location_id'   => $existingLoc,
                    'from_location'      => DepartmentCenterRules::centerName($tenantId, $existingLoc),
                    'to_location_id'     => $locationId,
                    'to_location'        => DepartmentCenterRules::centerName($tenantId, $locationId),
                ] : []));

                $this->events->record(
                    'employee.role_assigned',
                    $tenantId,
                    'employee',
                    (int) $id,
                    $actorId,
                    [
                        'from_department_id' => $existing->department_id,
                        'to_department_id'   => $toDept,
                        'from_location_id'   => $existingLoc,
                        'to_location_id'     => $locationId,
                        'jobrole_id'         => $request->input('allocated_standards'),
                    ]
                );
            }
        });

        // Keys that were sent and are not written (not on the list, or a column this host does not have yet): the answer is still 200, and says which, so a screen can tell "saved" from "dropped".
        $saved = $this->withScheduleSummary($this->findForTenant((int) $id, $tenantId), (int) $tenantId);
        $this->withGrade($saved, (int) $tenantId);
        $saved->ignored = $this->ignoredKeys($request);

        return response()->json([
            'status'  => 1,
            'message' => 'Employee updated.',
            'data'    => $saved,
        ]);
    }

    /**
     * POST /api/employees-management/{id}/transfer
     *   { "to_location_id": 6, "to_department_id": 2261, "effective_date": "2026-12-02", "reason": "Opening the Pal counter" }
     *
     * Moves ONE person inside THIS institute (plan decision D3, rule R10): to another center, another department, or both. Another institute is out of scope -
     * that changes the tenant, the rights and the records, and is a later phase.
     *
     *   - at least one of to_location_id / to_department_id; a reason is required (it becomes the history remark); the effective date is today or in the past
     *     (the move is immediate, never scheduled);
     *   - the department decides the center when it has one (R7): a department of another center than the one asked for is refused, and "only the center"
     *     while the current department belongs to the old center asks for a department of the new center instead of silently leaving them split;
     *   - when the department changes the job role stays only if it belongs to the new department, otherwise it is cleared (a stale role reads as fact);
     *   - one transaction: tbluser, one s_mobility_transfers row, the employee.role_assigned event. Giving somebody their FIRST center (none -> a center, same
     *     department) is an assignment, not a movement, and writes no history row.
     */
    public function transfer(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actorId  = $identity['user_id'];

        if (!OrgLocations::ready()) {
            return response()->json(['status' => 0, 'message' => 'Centers are not set up on this database yet.'], 503);
        }

        $employee = $this->findForTenant((int) $id, $tenantId);
        if (!$employee) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'to_location_id'   => 'nullable|integer|min:1',
            'to_department_id' => 'nullable|integer|min:1',
            'effective_date'   => 'nullable|date|before_or_equal:today',
            'reason'           => 'required|string|max:1000',
        ], [
            'effective_date.before_or_equal' => 'The effective date cannot be in the future.',
            'reason.required'                => 'Say why they are being moved.',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $fail = fn (string $message, string $field) => response()->json(['status' => 0, 'message' => $message, 'errors' => [$field => [$message]]], 422);

        $toLocationInput = $request->filled('to_location_id') ? (int) $request->input('to_location_id') : null;
        $toDeptInput     = $request->filled('to_department_id') ? (int) $request->input('to_department_id') : null;

        if ($toLocationInput === null && $toDeptInput === null) {
            return $fail('Choose a center or a department to move them to.', 'to_location_id');
        }

        $fromDept = $employee->department_id ? (int) $employee->department_id : null;
        $fromLoc  = $employee->location_id !== null ? (int) $employee->location_id : null;
        $toDept   = $toDeptInput ?? $fromDept;

        if ($toDeptInput !== null && $toDeptInput !== $fromDept) {
            $dept = DB::table('hrms_departments')
                ->where('id', $toDeptInput)
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->first(['id', 'status']);

            if (!$dept || (int) $dept->status !== 1) {
                return $fail('Department not found, or it is inactive.', 'to_department_id');
            }
        }

        // R7: a department with a center decides the center.
        $deptCenter = $toDept ? DepartmentCenterRules::centerOf($tenantId, $toDept) : null;

        if ($deptCenter !== null) {
            if ($toLocationInput !== null && $toLocationInput !== $deptCenter) {
                $centerName = DepartmentCenterRules::centerName($tenantId, $deptCenter) ?? 'another center';

                return $fail(
                    $toDeptInput === null
                        ? 'Their department (' . (EmployeeCenterRules::departmentName($tenantId, $toDept) ?? 'current') . ') belongs to center ' . $centerName
                            . '. Choose a department of ' . (DepartmentCenterRules::centerName($tenantId, $toLocationInput) ?? 'the new center') . ' to move them to.'
                        : 'This department belongs to center ' . $centerName . '. Choose that center, or a department of the center you picked.',
                    $toDeptInput === null ? 'to_department_id' : 'to_location_id'
                );
            }

            $toLoc = $deptCenter;
        } else {
            $toLoc = $toLocationInput ?? $fromLoc;
        }

        if ($toLoc !== null && $toLoc !== $fromLoc && ($error = DepartmentCenterRules::centerUsable($tenantId, $toLoc))) {
            return $fail($error, 'to_location_id');
        }

        $deptChanged = $toDept !== $fromDept;
        $locChanged  = $toLoc !== $fromLoc;

        if (!$deptChanged && !$locChanged) {
            return $fail('They are already there. Choose a different center or department.', 'to_location_id');
        }

        $changes = ['location_id' => $toLoc, 'updated_by' => $actorId, 'updated_at' => now()];

        if ($deptChanged) {
            $roleId = $this->resolveJobRoleId($employee);
            $keep   = $roleId !== null && $toDept !== null
                && (int) DB::table('s_user_jobrole')->where('id', $roleId)->where('sub_institute_id', $tenantId)->value('department_id') === $toDept;

            // Both columns, so the two readers of an employee's role cannot disagree (the same pair applyEmployeeAssignment writes).
            $changes += [
                'department_id'       => $toDept,
                'jobtitle_id'         => $keep ? $roleId : 0,
                'allocated_standards' => $keep ? (string) $roleId : null,
            ];
        }

        $writeHistory = $deptChanged || ($locChanged && $fromLoc !== null);
        $historyId    = null;

        DB::transaction(function () use ($id, $tenantId, $actorId, $changes, $writeHistory, &$historyId, $request, $fromDept, $toDept, $fromLoc, $toLoc) {
            // AUDIT LOG: the department and the center (and the job role it clears) are described the way an ordinary save describes them.
            $auditBefore = \App\Domain\Audit\Adopt\EmployeeChanges::snapshot((int) $id, (int) $tenantId);

            DB::table('tbluser')->where('id', (int) $id)->where('sub_institute_id', $tenantId)->update($changes);

            \App\Domain\Audit\Adopt\EmployeeChanges::record((int) $tenantId, (int) $actorId, (int) $id, $auditBefore, $changes);

            if (!$writeHistory) {
                return;
            }

            $historyId = (int) DB::table('s_mobility_transfers')->insertGetId([
                'sub_institute_id'   => $tenantId,
                'user_id'            => (int) $id,
                'from_department_id' => $fromDept,
                'from_department'    => EmployeeCenterRules::departmentName($tenantId, $fromDept),
                'to_department_id'   => $toDept,
                'to_department'      => EmployeeCenterRules::departmentName($tenantId, $toDept),
                'from_location_id'   => $fromLoc,
                'from_location'      => DepartmentCenterRules::centerName($tenantId, $fromLoc),
                'to_location_id'     => $toLoc,
                'to_location'        => DepartmentCenterRules::centerName($tenantId, $toLoc),
                'effective_date'     => $request->input('effective_date') ?: now()->toDateString(),
                'status'             => 'Completed',
                'remarks'            => trim((string) $request->input('reason')),
                'created_by'         => $actorId,
                'created_at'         => now(),
                'updated_at'         => now(),
            ]);

            $this->events->record('employee.role_assigned', $tenantId, 'employee', (int) $id, $actorId, [
                'from_department_id' => $fromDept,
                'to_department_id'   => $toDept,
                'from_location_id'   => $fromLoc,
                'to_location_id'     => $toLoc,
            ]);
        });

        return response()->json([
            'status'  => 1,
            'message' => $writeHistory ? 'Employee transferred.' : 'Center assigned.',
            'data'    => ['id' => (int) $id, 'location_id' => $toLoc, 'department_id' => $toDept, 'history_id' => $historyId],
        ]);
    }

    /**
     * GET /api/employees-management/{id}/transfers - one person's movement history, newest first (at most 200 rows).
     *
     * Reads s_mobility_transfers, which the Talent mobility screen also writes: rows from before names were stored fall back to the department's current name,
     * and rows from before centers existed answer null centers.
     */
    public function transfers(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        if (!$this->findForTenant((int) $id, $tenantId)) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        $withCenters = OrgLocations::ready();

        $rows = DB::table('s_mobility_transfers as t')
            ->leftJoin('hrms_departments as fd', fn ($j) => $j->on('fd.id', '=', 't.from_department_id')->where('fd.sub_institute_id', '=', $tenantId))
            ->leftJoin('hrms_departments as td', fn ($j) => $j->on('td.id', '=', 't.to_department_id')->where('td.sub_institute_id', '=', $tenantId))
            ->leftJoin('tbluser as cb', fn ($j) => $j->on('cb.id', '=', 't.created_by')->where('cb.sub_institute_id', '=', $tenantId))
            ->where('t.sub_institute_id', $tenantId)
            ->where('t.user_id', (int) $id)
            ->whereNull('t.deleted_at')
            ->orderByDesc('t.effective_date')
            ->orderByDesc('t.id')
            ->limit(200)
            ->get(array_merge([
                't.id', 't.effective_date', 't.status', 't.remarks', 't.created_at',
                't.from_department_id', 't.to_department_id',
                DB::raw('COALESCE(t.from_department, fd.department) as from_department'),
                DB::raw('COALESCE(t.to_department, td.department) as to_department'),
                DB::raw("TRIM(CONCAT_WS(' ', cb.first_name, cb.last_name)) as created_by_name"),
            ], $withCenters ? ['t.from_location_id', 't.to_location_id', 't.from_location', 't.to_location'] : []));

        return response()->json(['status' => 1, 'data' => $rows]);
    }

    /**
     * POST /api/employees-management/bulk-center
     *   { "user_ids": [12, 13], "location_id": 6 }      (location_id null = take the center away)
     *
     * Gives many people a center at once (at most 200). A person is SKIPPED, with the reason, when their department belongs to another center (the department
     * decides, R7: use Transfer), when they are already there, or when they are not an employee of this institute. Nobody is rejected as a whole.
     * First assignment from "no center" writes no history row; a change from one center to another (or to none) does.
     */
    public function bulkCenter(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];
        $actorId  = $identity['user_id'];

        if (!OrgLocations::ready()) {
            return response()->json(['status' => 0, 'message' => 'Centers are not set up on this database yet.'], 503);
        }

        $validator = Validator::make($request->all(), [
            'user_ids'      => 'required|array|min:1|max:200',
            'user_ids.*'    => 'integer|min:1',
            'location_id'   => 'present|nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $target = DepartmentCenterRules::normalise($request->input('location_id'));

        if ($target !== null && ($error = DepartmentCenterRules::centerUsable($tenantId, $target))) {
            return response()->json(['status' => 0, 'message' => $error, 'errors' => ['location_id' => [$error]]], 422);
        }

        $ids = array_values(array_unique(array_map('intval', (array) $request->input('user_ids'))));

        $people = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereIn('id', $ids)
            ->whereNull('deleted_at')
            ->when(\App\Services\Group\GroupDelegates::markerColumnExists(), fn ($w) => $w->whereNull('group_home_user_id'))
            ->get(['id', 'department_id', 'location_id'])
            ->keyBy('id');

        $deptCenters = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->whereIn('id', $people->pluck('department_id')->filter()->unique()->all())
            ->pluck('location_id', 'id');

        $updates = [];
        $skipped = [];

        foreach ($ids as $userId) {
            $person = $people->get($userId);

            if (!$person) {
                $skipped[] = ['id' => $userId, 'reason' => 'Employee not found.'];
                continue;
            }

            $deptCenter = $person->department_id && ($deptCenters[$person->department_id] ?? null) !== null
                ? (int) $deptCenters[$person->department_id]
                : null;
            $current = $person->location_id !== null ? (int) $person->location_id : null;

            if ($deptCenter !== null && $deptCenter !== $target) {
                $skipped[] = ['id' => $userId, 'reason' => 'Their department belongs to center ' . (DepartmentCenterRules::centerName($tenantId, $deptCenter) ?? 'another center')
                    . '. Use Transfer to move them.'];
                continue;
            }

            if ($current === $target) {
                $skipped[] = ['id' => $userId, 'reason' => 'Already there.'];
                continue;
            }

            $updates[] = ['id' => $userId, 'from' => $current, 'department_id' => $person->department_id ? (int) $person->department_id : null];
        }

        if ($updates !== []) {
            DB::transaction(function () use ($updates, $tenantId, $actorId, $target) {
                $toName = DepartmentCenterRules::centerName($tenantId, $target);

                foreach ($updates as $u) {
                    DB::table('tbluser')
                        ->where('id', $u['id'])
                        ->where('sub_institute_id', $tenantId)
                        ->update(['location_id' => $target, 'updated_by' => $actorId, 'updated_at' => now()]);

                    if ($u['from'] === null) {
                        continue;
                    }

                    $deptName = EmployeeCenterRules::departmentName($tenantId, $u['department_id']);

                    DB::table('s_mobility_transfers')->insert([
                        'sub_institute_id'   => $tenantId,
                        'user_id'            => $u['id'],
                        'from_department_id' => $u['department_id'],
                        'from_department'    => $deptName,
                        'to_department_id'   => $u['department_id'],
                        'to_department'      => $deptName,
                        'from_location_id'   => $u['from'],
                        'from_location'      => DepartmentCenterRules::centerName($tenantId, $u['from']),
                        'to_location_id'     => $target,
                        'to_location'        => $toName,
                        'effective_date'     => now()->toDateString(),
                        'status'             => 'Completed',
                        'remarks'            => 'Center changed (bulk) from Employee Directory',
                        'created_by'         => $actorId,
                        'created_at'         => now(),
                        'updated_at'         => now(),
                    ]);

                    $this->events->record('employee.role_assigned', $tenantId, 'employee', $u['id'], $actorId, [
                        'from_department_id' => $u['department_id'],
                        'to_department_id'   => $u['department_id'],
                        'from_location_id'   => $u['from'],
                        'to_location_id'     => $target,
                    ]);
                }
            });
        }

        return response()->json([
            'status'  => 1,
            'message' => count($updates) === 1 ? '1 person updated.' : count($updates) . ' people updated.',
            'data'    => ['updated' => count($updates), 'skipped' => $skipped],
        ]);
    }

    /**
     * PUT /api/employees-management/{id}/task-card-color
     *
     * Lets an administrator set how a DIFFERENT employee's tasks/events are
     * coloured on the Task Calendar. `task_card_color` is normally
     * self-service only (`PUT /account/preferences`, `AccountController`),
     * which resolves whose row to write exclusively from the caller's own
     * bearer token - by design, so that endpoint can be called from any
     * role with no further guard. This is the admin-on-behalf-of path
     * instead, mirroring update()'s own shape: `profile:admin` (route-level,
     * narrower than update()'s `profile:admin,hr` - this one was asked for
     * admins specifically) says who may call it, findForTenant() says which
     * employee they may act on (same tenant as the caller, never trusted
     * from the request body).
     */
    public function updateTaskCardColor(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $existing = $this->findForTenant((int) $id, $tenantId);
        if (!$existing) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            // Same pattern AccountController::updatePreferences validates
            // task_card_color against - empty string clears back to the
            // automatic by-index palette.
            'color' => ['required', 'regex:/^$|^#[0-9A-Fa-f]{6}$/'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        app(\App\Services\Account\UserPreferences::class)->save(
            (int) $id,
            $tenantId,
            ['task_card_color' => $request->input('color')]
        );

        return response()->json(['status' => 1, 'message' => 'Task card color updated.']);
    }

    /**
     * PATCH /api/employees-management/{id}/status
     *
     * Backs "Suspend Access". Deliberately not destroy(): the legacy
     * destroy()/deactiveUser() pair both set deleted_at, which removes the
     * employee from the directory rather than suspending them.
     */
    public function setStatus(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:0,1',
            'reason' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        if (!$this->findForTenant((int) $id, $tenantId)) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        if ((int) $id === $identity['user_id'] && (int) $request->input('status') === 0) {
            return response()->json([
                'status'  => 0,
                'message' => 'You cannot suspend your own account.',
            ], 422);
        }

        // Nobody could undo it: the last administrator of an organisation cannot be suspended (S2 / E, 30 Dec 2026; the same rule the two doors of an exit obey).
        if ((int) $request->input('status') === 0) {
            $target = DB::table('tbluser')->where('id', $id)->where('sub_institute_id', $tenantId)->first(['id', 'first_name', 'last_name', 'user_profile_id']);
            if ($target !== null && LastAdministrator::wouldBeLast((int) $tenantId, $target, TenantClock::today((int) $tenantId))) {
                return response()->json([
                    'status'  => 0,
                    'message' => trim(trim((string) $target->first_name) . ' ' . trim((string) $target->last_name)) . ' is the last administrator of this organisation. Make somebody else an administrator first.',
                ], 422);
            }
        }

        DB::table('tbluser')
            ->where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->update([
                'status'     => (int) $request->input('status'),
                'updated_by' => $identity['user_id'],
                'updated_at' => now(),
            ]);

        /*
         * ═══════════════════════════════════════════════════════════════════
         * SUSPENDING ACCESS NOW ACTUALLY SUSPENDS ACCESS
         * ═══════════════════════════════════════════════════════════════════
         *
         * This wrote `status = 0`, answered "Access suspended.", and left every
         * one of that person's Sanctum tokens alive. Nothing else closed the
         * gap: `sanctum.expiration` is null so tokens never lapse on their own,
         * and neither `RequireApiToken` nor `ResolvesApiIdentity` consults
         * `status`. So somebody who was suspended kept working - in a tab they
         * already had open, or from any device holding a token, indefinitely.
         *
         * On live there are 5,338 live tokens across 53 people, one account
         * holding 2,140, so "they will be logged out eventually" was never true.
         *
         * The same three lines PasswordController::setPassword already uses.
         */
        if ((int) $request->input('status') === 0) {
            $ended = DB::table('personal_access_tokens')
                ->where('tokenable_type', \App\Models\auth\tbluserModel::class)
                ->where('tokenable_id', $id)
                ->delete();

            // A suspended group admin's delegate tokens (their entries into other institutes) end with their own.
            \App\Services\Group\GroupDelegates::revokeWithAccount((int) $id);

            return response()->json([
                'status'  => 1,
                'message' => $ended > 0
                    ? 'Access suspended, and they have been signed out of ' . $ended . ' device(s).'
                    : 'Access suspended.',
            ]);
        }

        // A person who left carries a leaving date; switched back on, it no longer applies, or the access gate would keep refusing somebody HR just restored (S2 / E, 30 Dec 2026).
        try {
            $cleared = app(ExitAccessService::class)->reactivated((int) $tenantId, (int) $id, (int) $identity['user_id']);
        } catch (\Throwable $caught) {
            report($caught);   // the person is switched back on either way; a failure here only means the old leaving date stays for HR to clear
            $cleared = null;
        }

        return response()->json([
            'status'  => 1,
            'message' => $cleared !== null
                ? 'Access restored. Their leaving date (' . CurrentEmployee::say($cleared) . ') was cleared.'
                : 'Access restored.',
        ]);
    }

    /** POST /api/employees-management/{id}/invite */
    public function invite(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $employee = $this->findForTenant((int) $id, $identity['sub_institute_id']);

        if (!$employee) {
            return response()->json(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        /*
         * ═══════════════════════════════════════════════════════════════════
         * AN INVITE IS NOT A PASSWORD RESET FOR SOMEBODY ELSE'S ACCOUNT
         * ═══════════════════════════════════════════════════════════════════
         *
         * This checked only that the target was in the caller's tenant. That is
         * a privilege escalation, because of what an invite now IS: when the
         * organisation has no SMTP - ten of eleven do not - `InviteService`
         * returns the live set-password link TO THE CALLER, and the People &
         * access screen renders it in a copyable field.
         *
         * So `POST /employees-management/<administrator id>/invite` handed any
         * hr_executive a working link to the administrator's account. Opening it
         * sets that account's password, nulls its OTP and deletes every one of
         * its sessions. The route's `profile:admin,hr` guard cannot catch this:
         * RequireProfile compares the CALLER's role to the route's list and
         * never looks at the target at all.
         *
         * Two rules, both necessary:
         *
         *   1. ONLY SOMEBODY WHO HAS NEVER SIGNED IN. An account already in use
         *      is re-credentialed through `POST /api/auth/forgot-password`,
         *      which mails the owner and never returns the link to anybody.
         *   2. NEVER UPWARDS. An hr_executive may not invite an administrator.
         */
        if ($employee->last_login !== null && $employee->last_login !== '') {
            return response()->json([
                'status' => 0,
                'message' => 'That person has already signed in. Ask them to use "Forgot password?" '
                    . 'on the sign-in screen - it sends a link to them, not to you.',
            ], 422);
        }

        if (!$this->mayCredential((int) $identity['user_id'], (int) $employee->id)) {
            return response()->json([
                'status' => 0,
                'message' => 'You cannot send a sign-in link for an account with more access than your own.',
            ], 403);
        }

        $invite = $this->employees->issueInvite($employee->email, $identity['sub_institute_id']);

        /*
         * A LINK IS NOT A FAILURE.
         *
         * This used to answer 502 for anything that was not an email - so on the
         * eleven organisations with no SMTP configured, resending an invite
         * would have looked like a server fault even once the link worked.
         *
         * Only 'failed' is an error now: no address, no configured application
         * URL, or the token could not be written.
         */
        $ok = $invite['delivered'] !== 'failed';

        return response()->json([
            'status'  => $ok ? 1 : 0,
            'message' => match ($invite['delivered']) {
                'email' => 'A set-password link was emailed to ' . $employee->email
                    . '. The same link is below if it does not arrive.',
                'link'  => 'Email is not set up for your organisation, so copy this link and send it to them.',
                default => 'The invite could not be created: ' . $invite['error'],
            },
            'data' => [
                'invite'  => $invite['delivered'],
                'link'    => $invite['link'],
                'expires_hours' => $invite['expires_hours'],
                'error'   => $invite['error'],
            ],
        ], $ok ? 200 : 422);
    }

    /**
     * GET /api/employees-management/pending-access
     *
     * ═══════════════════════════════════════════════════════════════════════
     * WHO CANNOT GET IN, AND WHY
     * ═══════════════════════════════════════════════════════════════════════
     *
     * Until the invite was made real, EVERY account created through this screen
     * was unreachable: `EmployeeFactory::create()` sets a random password nobody
     * will ever know, and `issueInvite()` wrote a token and returned
     * `['sent' => true]` WITHOUT SENDING ANYTHING. The frontend then told the
     * administrator "An invite was sent to {email}".
     *
     * So there is a population of people, on every tenant, holding an account
     * they have never been able to open — and nothing in this product would tell
     * anybody who they are. This answers that, from facts already stored:
     *
     *   `tbluser.last_login IS NULL`     they have never once signed in
     *   `password_reset_tokens`          an invite exists, and when it was made
     *
     * ── ONLY THIS TENANT, AND THE JOIN IS THE REASON THIS IS CAREFUL ────────
     *
     * `password_reset_tokens` is keyed on EMAIL and has no tenant column, so the
     * join is on an address. That is safe only because `tbluser.email` is unique
     * globally — one address cannot belong to two organisations — and the
     * employee side of the join is filtered to the caller's tenant first.
     */
    public function pendingAccess(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);

        if (!is_array($identity)) {
            return $identity;
        }

        $tenantId = (int) $identity['sub_institute_id'];
        $expiresAfter = now()->subHours(\App\Services\Auth\InviteService::TOKEN_HOURS);

        $rows = DB::table('tbluser as u')
            ->leftJoin('password_reset_tokens as t', 't.email', '=', 'u.email')
            ->where('u.sub_institute_id', $tenantId)
            ->whereNull('u.deleted_at')
            ->whereNull('u.last_login')
            ->where('u.status', 1)
            ->orderByDesc('u.created_at')
            ->limit(200)
            ->get([
                'u.id',
                'u.email',
                'u.employee_no',
                'u.created_at',
                't.created_at as invited_at',
                DB::raw(self::FULL_NAME_SQL),
            ]);

        $people = $rows->map(function ($row) use ($expiresAfter) {
            $invitedAt = $row->invited_at ? \Illuminate\Support\Carbon::parse($row->invited_at) : null;

            return [
                'id' => (int) $row->id,
                'name' => $row->full_name,
                'email' => $row->email,
                'employee_no' => $row->employee_no,
                'created_at' => $row->created_at,
                'invited_at' => $row->invited_at,
                /*
                 * Three states, because they need three different actions:
                 * never invited (send one), invited and still valid (wait or
                 * resend), invited and expired (resend - the link they hold is
                 * already dead, which nothing has ever told them).
                 */
                'state' => $invitedAt === null
                    ? 'never_invited'
                    : ($invitedAt->greaterThanOrEqualTo($expiresAfter) ? 'invited' : 'expired'),
            ];
        });

        /*
         * ═══════════════════════════════════════════════════════════════════
         * THE COUNTS ARE COUNTED SEPARATELY, NOT FROM THE TRUNCATED LIST
         * ═══════════════════════════════════════════════════════════════════
         *
         * They used to be derived from `$people`, which is capped at 200 rows.
         * On any organisation with more than 200 stranded accounts, the screen
         * would report "200 people cannot sign in" as an absolute figure, and
         * the number would stop moving no matter how many invites were sent -
         * an administrator working the list would have no way to tell whether
         * they were making progress.
         *
         * `$listed` versus `$total` also lets the screen say the list is capped
         * instead of implying it is complete.
         */
        $total = (int) DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereNull('last_login')
            ->where('status', 1)
            ->count();

        return response()->json([
            'status' => 1,
            'data' => [
                'people' => $people->values(),
                'listed' => $people->count(),
                'truncated' => $total > $people->count(),
                'counts' => [
                    'total' => $total,
                    'never_invited' => $people->where('state', 'never_invited')->count(),
                    'invited' => $people->where('state', 'invited')->count(),
                    'expired' => $people->where('state', 'expired')->count(),
                ],
                'expires_hours' => \App\Services\Auth\InviteService::TOKEN_HOURS,
            ],
        ]);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Privilege ordering, for deciding who may act ON whom.
     *
     * `RoleKey::ALL` is already documented as being in privilege order, so the
     * INDEX in it is the rank. Anything unrecognised ranks lowest, which is the
     * safe direction: an unknown role is treated as least privileged, so it can
     * neither be acted on from below nor act on anybody above it.
     *
     * This is not a general permission system. It answers one narrow question -
     * "may this caller mint a credential for that account?" - and it exists
     * because `RequireProfile` cannot: that middleware compares the CALLER's
     * role to a route's list and never looks at the target.
     */
    private static function rankOf(?string $roleKey): int
    {
        $index = array_search($roleKey, \App\Support\RoleKey::ALL, true);

        return $index === false ? -1 : (int) $index;
    }

    /**
     * May the caller mint a sign-in credential for this account?
     *
     * Only downwards, and never for themselves. Acting on your own account
     * through the directory is not credentialing - it is Settings, where the
     * current password is required.
     */
    private function mayCredential(int $callerId, int $targetId): bool
    {
        if ($callerId === $targetId) {
            return false;
        }

        $caller = self::rankOf(\App\Support\RoleKey::forUserId($callerId));
        $target = self::rankOf(\App\Support\RoleKey::forUserId($targetId));

        return $caller > $target;
    }

    /**
     * A servable URL for a stored avatar filename, or null.
     *
     * Deliberately identical to `AccountController::avatarUrl` - same disk, same
     * folder, same try/catch. The catch is not defensive padding: an unconfigured
     * or unreachable object store would otherwise throw here and 500 the entire
     * Employee Directory over a cosmetic field. A missing photo is a placeholder;
     * a missing directory is an outage.
     */
    private function avatarUrl(?string $filename): ?string
    {
        $filename = trim((string) $filename);

        if ($filename === '') {
            return null;
        }

        try {
            return \Illuminate\Support\Facades\Storage::disk('digitalocean')
                ->url('public/hp_user/' . $filename);
        } catch (\Throwable) {
            return null;
        }
    }

    /** The center columns of the employee SELECT (the matching leftJoin is added next to the delegate filter). Empty until the migrations have run. */
    private function centerColumns(): array
    {
        return OrgLocations::ready() ? ['u.location_id', DB::raw('loc.name as location_name')] : [];
    }

    private function findForTenant(int $id, int $tenantId)
    {
        // Aliased to `u` so FULL_NAME_SQL, which is written against that alias,
        // works here as well as in index().
        $row = DB::table('tbluser as u')
            ->leftJoin('hrms_shifts as sh', function ($join) use ($tenantId) {
                $join->on('u.shift_id', '=', 'sh.id')
                    ->where('sh.sub_institute_id', '=', $tenantId);
            })
            ->where('u.id', $id)
            ->where('u.sub_institute_id', $tenantId)
            ->whereNull('u.deleted_at')
            // Nobody - including this branch's own administrator - can open, edit, suspend, RESTORE or invite a group delegate: "Restore access" would turn it
            // into a counted employee, and invite() could hand out a credential for it. Every action on one person resolves the target here.
            ->when(\App\Services\Group\GroupDelegates::markerColumnExists(), fn ($w) => $w->whereNull('u.group_home_user_id'))
            ->when(OrgLocations::ready(), fn ($w) => $w->leftJoin('org_locations as loc', fn ($j) => $j->on('loc.id', '=', 'u.location_id')->where('loc.sub_institute_id', '=', $tenantId)))
            ->first(array_merge(
                self::LIST_COLUMNS,
                $this->centerColumns(),
                [
                    DB::raw(self::FULL_NAME_SQL),
                    DB::raw('sh.name as shift_name'),
                    DB::raw("TIME_FORMAT(sh.start_time, '%H:%i') as shift_start"),
                    DB::raw("TIME_FORMAT(sh.end_time, '%H:%i') as shift_end"),
                ],
                array_map(fn ($c) => 'u.' . $c, [
                    'name_suffix', 'gender', 'birthdate', 'subject_ids',
                    'address', 'address_2', 'pincode', 'reporting_method',
                    'bank_name', 'branch_name', 'qualification',
                    // Only once this host has the column.
                    ...(RecordSchema::hasCountryCode() ? ['country_code'] : []),
                    // Returned so the edit form can show it, and so a save answers with what was stored (QF13).
                    'total_experience',
                    /*
                     * `last_login` is needed by invite(), which refuses to mint
                     * a sign-in link for an account somebody is already using.
                     * Absent from the select it would read as null and the guard
                     * would pass for everybody - a check that silently never
                     * fires is worse than no check, because it reads as one.
                     */
                    'last_login',
                    ...self::DAYS,
                    ...array_map(fn ($d) => $d . '_in_date', self::DAYS),
                    ...array_map(fn ($d) => $d . '_out_date', self::DAYS),
                ])
            ));

        /*
         * The same `image_url` the list carries, attached HERE rather than at the
         * call sites - six methods use this, two of them return it straight to the
         * browser. Adding it per caller is five chances to forget one, and the
         * symptom of forgetting is a drawer whose avatar disagrees with the row
         * that opened it.
         */
        if ($row) {
            $row->image_url = $this->avatarUrl($row->image ?? null);
        }

        return $row;
    }

    /** Plain-words messages for the rules whose default wording would not tell somebody what to type. */
    private function messages(): array
    {
        return [
            'total_experience.regex' => 'Experience is a number of years, like 5 or 2.5.',
        ];
    }

    /**
     * Validation rules. $ignoreId is the employee being updated, so their own
     * email does not collide with itself.
     */
    private function rules(?int $ignoreId): array
    {
        $required = $ignoreId === null ? 'required' : 'sometimes|required';
        $emailUnique = 'unique:tbluser,email' . ($ignoreId ? ',' . $ignoreId : '');

        return [
            'first_name'  => $required . '|string|max:100',
            'last_name'   => $required . '|string|max:100',
            // Global, not per tenant: tbluser_email_unique has no tenant in it,
            // so a per-tenant rule would pass and then throw a 1062 on insert.
            'email'       => $required . '|email:filter|max:191|' . $emailUnique,
            'name_suffix' => 'nullable|string|max:20',
            'middle_name' => 'nullable|string|max:100',
            'mobile'      => 'nullable|string|max:20',
            'gender'      => 'nullable|in:M,F,O',
            'birthdate'   => 'nullable|date|before:today',
            'employee_no' => 'nullable|string|max:50',
            'joined_date' => 'nullable|date',
            'qualification' => 'nullable|string|max:191',
            // tbluser.total_experience is varchar(10) and all 106 stored values (dev and live) are plain numbers of years, so that is the shape accepted: "5", "12" or "2.5" (QF13).
            'total_experience' => ['nullable', 'regex:/^\d{1,2}(\.\d)?$/'],

            'user_profile_id'     => $required . '|integer|min:1',
            'department_id'       => 'nullable|integer|min:1',
            'allocated_standards' => 'nullable|integer|min:1',
            // A row of the levels table (the lowest one of the level, as PUT .../level stores it).
            'subject_ids'         => 'nullable|integer|min:1' . (RecordSchema::hasLevels() ? '|exists:s_level_responsibility,id' : ''),
            'reporting_manager_id' => 'nullable|integer|min:1',
            'reporting_method'    => 'nullable|string|max:100',
            'shift_id'            => 'nullable|integer|min:1',
            // Center (plan R7/R8). Not in WRITABLE on purpose: only EmployeeCenterRules decides what is stored.
            'location_id'         => 'nullable|integer|min:1',
            // The grade (S1, 30 Dec 2026): the CODE of a step of the organisation's ladder, never words. Not in WRITABLE: it is written by EmployeeGrade, into org_designation, and checked in checkReferences().
            'grade'               => 'nullable|string|max:' . DesignationGrades::MAX_CODE,

            'address'     => 'nullable|string|max:191',
            'address_2'   => 'nullable|string|max:191',
            'city'        => 'nullable|string|max:100',
            'state'       => 'nullable|string|max:100',
            'pincode'     => 'nullable|string|max:20',
            // A two-letter code from the list of countries (the same list the Employee record offers).
            'country_code' => ['nullable', 'string', 'size:2', fn ($attribute, $value, $fail) => Options::isCountryCode(strtoupper((string) $value)) ? null : $fail('Choose a country from the list.')],
            'bank_name'   => 'nullable|string|max:191',
            'branch_name' => 'nullable|string|max:191',

            'status'      => 'nullable|in:0,1',

            'schedule'              => 'nullable|array|max:7',
            'schedule.*.day'        => 'required_with:schedule|in:' . implode(',', self::DAYS),
            'schedule.*.working'    => 'required_with:schedule|boolean',
            'schedule.*.in_time'    => 'nullable|date_format:H:i',
            'schedule.*.out_time'   => 'nullable|date_format:H:i',
        ];
    }

    /**
     * Every id the caller supplied must belong to the caller's own tenant, and
     * a job role must belong to the department it is being paired with - the
     * same rule DepartmentManagementController enforces, so the two screens
     * cannot disagree about who holds what.
     */
    private function checkReferences(Request $request, int $tenantId, ?int $employeeId = null)
    {
        $checks = [
            'user_profile_id' => ['tbluserprofilemaster', 'User profile'],
            'department_id'   => ['hrms_departments', 'Department'],
            'reporting_manager_id' => ['tbluser', 'Reporting manager'],
            'shift_id'        => ['hrms_shifts', 'Shift'],
        ];

        foreach ($checks as $field => [$table, $label]) {
            if (!$request->filled($field)) {
                continue;
            }

            $exists = DB::table($table)
                ->where('id', (int) $request->input($field))
                ->where('sub_institute_id', $tenantId)
                // hrms_shifts is soft-deleted; the other tables here are not, and
                // none of them has a deleted_at column this would otherwise miss.
                ->when($table === 'hrms_shifts', fn ($q) => $q->whereNull('deleted_at'))
                ->exists();

            if (!$exists) {
                return response()->json([
                    'status'  => 0,
                    'message' => "{$label} does not belong to this organisation.",
                ], 422);
            }
        }

        /*
         * ── AN EMPLOYEE NUMBER IS A NAME, SO IT HAS TO BE ONE PERSON'S ──────
         *
         * Nothing has ever checked this - not a database index, not a
         * validation rule, not a line of code - which is why `EMP001` sits on
         * eleven live rows across five organisations, three of them in tenant 1.
         *
         * Only a CHANGED value is checked. Validating unconditionally would
         * freeze those eleven records: saving any other field on one of them
         * would be refused because a sibling still holds the same number. This
         * stops new duplicates while leaving the existing ones editable, which
         * is what lets somebody actually fix them.
         */
        if ($request->filled('employee_no')) {
            $employeeNo = trim((string) $request->input('employee_no'));

            $current = $employeeId !== null
                ? trim((string) DB::table('tbluser')->where('id', $employeeId)->value('employee_no'))
                : '';

            if ($employeeNo !== $current && $this->employeeNoTaken($tenantId, $employeeNo, $employeeId)) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'Employee number ' . $employeeNo . ' already belongs to somebody else in this organisation.',
                ], 422);
            }
        }

        /*
         * ── A REPORTING LINE IS A TREE, NOT A LIST ──────────────────────────
         *
         * Belonging to the same tenant is necessary and nowhere near
         * sufficient. Two shapes have to be refused or the hierarchy stops
         * being one:
         *
         *   SELF     "reports to themselves" is not a sentence about anybody,
         *            and it makes every upward walk of the chain infinite.
         *   CYCLE    A -> B -> A. Each assignment looks perfectly reasonable on
         *            its own; only the pair is wrong. DepartmentManagement
         *            already prevents exactly this for departments, and a
         *            reporting line that allows it will hang the first feature
         *            that walks it - leave approval routing being the obvious
         *            one.
         *
         * The walk is bounded independently of the cycle check, because the
         * data may ALREADY contain a loop from before this rule existed and a
         * validator that hangs on bad data is worse than the bad data.
         */
        if ($request->filled('reporting_manager_id') && $employeeId !== null) {
            $managerId = (int) $request->input('reporting_manager_id');

            if ($managerId === $employeeId) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'Somebody cannot report to themselves.',
                ], 422);
            }

            $seen = [$employeeId => true];
            $cursor = $managerId;

            for ($hops = 0; $hops < 64 && $cursor > 0; $hops++) {
                if (isset($seen[$cursor])) {
                    return response()->json([
                        'status'  => 0,
                        'message' => 'That would create a loop in the reporting line - this person already appears above the chosen manager.',
                    ], 422);
                }

                $seen[$cursor] = true;

                $cursor = (int) DB::table('tbluser')
                    ->where('id', $cursor)
                    ->where('sub_institute_id', $tenantId)
                    ->value('reporting_manager_id');
            }
        }

        /*
         * ── A GRADE IS A STEP OF THE ORGANISATION'S OWN LADDER ──────────────
         *
         * The code must be on the list Master Setup > Designations and grades holds TODAY: a client cannot invent one, and an organisation with no list has no grade to give. Clearing a
         * grade (an empty value) is always allowed. The grade says what Probation and notice may read; it is not a pay band and it moves no money.
         */
        if ($request->filled('grade')) {
            if (!EmployeeGrade::ready()) {
                return response()->json(['status' => 0, 'message' => 'Grades are not available on this server yet.', 'errors' => ['grade' => ['Grades are not available on this server yet.']]], 422);
            }
            $ladder = app(DesignationGrades::class);
            if ($ladder->steps($tenantId) === []) {
                $none = 'Your organisation has no grade list yet. Ask HR to set it up in Master Setup > Designations and grades.';

                return response()->json(['status' => 0, 'message' => $none, 'errors' => ['grade' => [$none]]], 422);
            }
            if (!$ladder->hasCode($tenantId, trim((string) $request->input('grade')))) {
                return response()->json(['status' => 0, 'message' => 'That grade is not on your list.', 'errors' => ['grade' => ['That grade is not on your list.']]], 422);
            }
        }

        if ($request->filled('allocated_standards')) {
            $role = DB::table('s_user_jobrole')
                ->where('id', (int) $request->input('allocated_standards'))
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->first(['id', 'department_id']);

            if (!$role) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'Job role does not belong to this organisation.',
                ], 422);
            }

            if ($request->filled('department_id')
                && (int) $role->department_id !== (int) $request->input('department_id')) {
                return response()->json([
                    'status'  => 0,
                    'message' => 'That job role belongs to a different department. Choose a role from the selected department, or change the department.',
                ], 422);
            }
        }

        return null;
    }

    /** Whether the caller is HR or an administrator: the people who see and give grades. */
    private function mayHandleGrades(int $callerId): bool
    {
        return RoleKey::satisfies(RoleKey::forUserId($callerId), ['admin', 'hr']);
    }

    /** The person's grade as the screens read it: `grade_code` (a step of the ladder, or null) and `grade_text` (what is on the record when it names no step). */
    private function withGrade(object $row, int $tenantId): object
    {
        $grade = app(EmployeeGrade::class)->current($tenantId, (int) $row->id);
        $row->grade_code = $grade['code'];
        $row->grade_text = $grade['text'];

        return $row;
    }

    /** WRITABLE, less the columns this host does not have yet (`country_code` before its migration). */
    private function writableFields(): array
    {
        return RecordSchema::hasCountryCode() ? self::WRITABLE : array_values(array_diff(self::WRITABLE, ['country_code']));
    }

    /** @return list<string> the keys of the request that no part of the save reads (sent, and not written). */
    private function ignoredKeys(Request $request): array
    {
        return array_values(array_diff(array_keys($request->all()), $this->writableFields(), self::HANDLED_ELSEWHERE));
    }

    /** Only the fields in WRITABLE, and only those the caller actually sent. */
    private function writableFrom(Request $request): array
    {
        $payload = [];

        foreach ($this->writableFields() as $field) {
            if (!$request->has($field)) {
                continue;
            }

            $value = $request->input($field);
            $payload[$field] = ($value === '' ? null : $value);
        }

        if (isset($payload['country_code'])) {
            $payload['country_code'] = strtoupper((string) $payload['country_code']);
        }

        if (isset($payload['birthdate']) && $payload['birthdate']) {
            $payload['birthdate'] = date('Y-m-d', strtotime($payload['birthdate']));
        }

        // allocated_standards is written by the caller as a role id but stored
        // as a string; store() and update() set it alongside jobtitle_id.
        unset($payload['allocated_standards']);

        return $payload;
    }

    /**
     * Turn the wizard's per-day schedule into the flat tbluser columns.
     *
     * The schema is per day - monday..sunday plus <day>_in_date/_out_date -
     * and that is not incidental: Saturday's out-time differs from Monday's
     * for 202 of the 216 employees who have one, because half-day Saturdays
     * are the norm here. A single shift applied to every day would erase that.
     *
     * monday_in_date is also the late-arrival threshold in
     * AttendanceDashboardApiController and AttendanceApiController, so a wrong
     * value here produces wrong lateness reports.
     */
    /**
     * Stamp where a roster written through this screen came from.
     *
     * ── THIS IS THE WRITER THAT GETS FORGOTTEN ──────────────────────────────
     *
     * Three code paths write the 21 `tbluser` roster columns: the department
     * template apply, an approved employee request, and this screen. The first
     * two stamp `hrms_employee_roster_provenance` because they were written
     * with it in mind. This one was here first.
     *
     * If it does not stamp, an HR edit made here leaves a stale
     * `employee_request` row behind - and "Apply to department" then SKIPS an
     * employee whose hours HR itself last set, reporting them as somebody who
     * chose their own. That single omission is the difference between a feature
     * that protects people's choices and one that quietly refuses to work, and
     * it would look correct from every screen.
     *
     * Only the weekdays actually present in the payload are stamped: a request
     * carrying a partial schedule must not claim authorship of days it did not
     * touch.
     *
     * Never fatal. A missing provenance row degrades to "we do not know where
     * this came from", which is the honest default and what every roster
     * predating this feature already reads as - whereas failing the employee
     * save over it would break a working screen for an audit nicety.
     */
    private function stampRosterProvenance(array $payload, int $tenantId, int $userId, ?int $actorId): void
    {
        $weekdays = array_values(array_intersect(
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
            array_keys($payload),
        ));

        if ($weekdays === []) {
            return;
        }

        try {
            app(\App\Services\Attendance\RosterProvenance::class)->record(
                $tenantId,
                $userId,
                $weekdays,
                \App\Services\Attendance\RosterProvenance::HR_DIRECTORY,
                null,
                $actorId,
            );
        } catch (\Throwable $caught) {
            \Illuminate\Support\Facades\Log::warning(
                'Could not stamp roster provenance from Employee Directory',
                ['user_id' => $userId, 'error' => $caught->getMessage()],
            );
        }
    }

    private function scheduleColumns($schedule): array
    {
        if (!is_array($schedule)) {
            return [];
        }

        $columns = [];

        foreach ($schedule as $entry) {
            $day = $entry['day'] ?? null;

            if (!in_array($day, self::DAYS, true)) {
                continue;
            }

            $working = filter_var($entry['working'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $columns[$day] = $working ? 1 : 0;
            $columns[$day . '_in_date']  = $working && !empty($entry['in_time'])
                ? date('H:i:s', strtotime($entry['in_time']))
                : null;
            $columns[$day . '_out_date'] = $working && !empty($entry['out_time'])
                ? date('H:i:s', strtotime($entry['out_time']))
                : null;
        }

        return $columns;
    }

    /**
     * The change to hand RosterWriter for this request, or null when it asks for none.
     *
     *   `schedule` posted             a custom week for exactly the weekdays it names (partial schedules write only those)
     *   `shift_id` posted             that shift's week (or, blank, no shift: the hours stay)
     *   both                          the hours posted, labelled with that shift only if they ARE that shift's week
     *   `shift_id` posted unchanged and no `schedule`          nothing
     *   neither                       nothing - an ordinary edit never touches the roster
     */
    private function rosterChange(Request $request, ?object $existing): ?array
    {
        $hasSchedule = $request->has('schedule') && is_array($request->input('schedule'));
        $hasShift = $request->has('shift_id');

        $week = [];
        $days = [];
        if ($hasSchedule) {
            foreach ($request->input('schedule') as $entry) {
                $day = $entry['day'] ?? null;
                if (!in_array($day, self::DAYS, true)) {
                    continue;
                }
                $days[] = $day;
                $week[] = [
                    'weekday'    => $day,
                    'is_working' => filter_var($entry['working'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'in_time'    => $entry['in_time'] ?? null,
                    'out_time'   => $entry['out_time'] ?? null,
                ];
            }
        }

        $hasWeek = $days !== [];
        if (!$hasWeek && !$hasShift) {
            return null;
        }

        $change = ['note' => 'Employee Directory'];
        if ($hasShift) {
            $shiftId = $request->filled('shift_id') ? (int) $request->input('shift_id') : null;
            $current = $existing !== null && isset($existing->shift_id) && $existing->shift_id !== null ? (int) $existing->shift_id : null;
            if (!$hasWeek && $existing !== null && $shiftId === $current) {
                return null;
            }
            $change['shift_id'] = $shiftId;
        }
        if ($hasWeek) {
            $change['week'] = $week;
            $change['weekdays'] = $days;
        }

        return $change;
    }

    /**
     * Put a person's week and shift through the one writer. For a NEW person with neither a schedule nor a shift given, the department's default shift (if
     * there is one) is used. Returns false (and logs) when it could not be saved: the person already exists, so this never fails the request.
     */
    private function writeRoster(Request $request, int $tenantId, int $employeeId, int $actorId, ?object $existing, ?int $departmentId): bool
    {
        try {
            $writer = app(RosterWriter::class);
            $change = $this->rosterChange($request, $existing);

            if ($change !== null) {
                $writer->apply($tenantId, [$employeeId], $change, RosterProvenance::HR_DIRECTORY, $actorId);
            } elseif ($existing === null) {
                $writer->forHire($tenantId, $employeeId, null, null, $departmentId, $actorId);
            }

            return true;
        } catch (\Throwable $caught) {
            \Illuminate\Support\Facades\Log::warning('Could not save the week of a person added in the Employee Directory', ['user_id' => $employeeId, 'error' => $caught->getMessage()]);

            return false;
        }
    }

    /** The row with `schedule_summary` (RosterWriter::current) added; the 21 roster columns stay as they were. */
    private function withScheduleSummary($row, int $tenantId)
    {
        if ($row && ShiftSchema::ready()) {
            $row->schedule_summary = app(RosterWriter::class)->current($tenantId, (int) $row->id);
        }

        return $row;
    }

    /**
     * The active shifts of the picker with colour, category and weekly pattern added (their id, name and times unchanged), and the departments'
     * default shifts as department id => shift id (only shifts that are active and not deleted).
     *
     * @return array{0: \Illuminate\Support\Collection, 1: array<int,int>}
     */
    private function withShiftPatterns(int $tenantId, $shifts): array
    {
        if (!ShiftSchema::hasTable('hrms_shift_days') || $shifts->isEmpty()) {
            return [$shifts, []];
        }

        $patterns = app(RosterWriter::class)->shiftsByIds($tenantId, $shifts->pluck('id')->map(fn ($i) => (int) $i)->all(), true);
        $shifts = $shifts->map(function ($row) use ($patterns) {
            $pattern = $patterns[(int) $row->id] ?? null;
            $row->color = $pattern['color'] ?? null;
            $row->category = $pattern['category'] ?? null;
            $row->days = $pattern['week'] ?? [];

            return $row;
        });

        $defaults = [];
        if (ShiftSchema::hasTable('hrms_department_shift_defaults')) {
            foreach (DB::table('hrms_department_shift_defaults')->where('sub_institute_id', $tenantId)->get(['department_id', 'shift_id']) as $default) {
                if (isset($patterns[(int) $default->shift_id])) {
                    $defaults[(int) $default->department_id] = (int) $default->shift_id;
                }
            }
        }

        return [$shifts, $defaults];
    }

    /**
     * The organisation's usual working week, so the Add form opens on
     * something true rather than a hardcoded Mon-Fri 09:00-18:00.
     */
    private function defaultSchedule(int $tenantId): array
    {
        $modal = [];

        foreach (self::DAYS as $day) {
            $row = DB::table('tbluser')
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->where($day, 1)
                ->whereNotNull($day . '_in_date')
                ->select($day . '_in_date as in_time', $day . '_out_date as out_time', DB::raw('COUNT(*) as total'))
                ->groupBy($day . '_in_date', $day . '_out_date')
                ->orderByDesc('total')
                ->first();

            $modal[] = [
                'day'      => $day,
                'working'  => (bool) $row,
                'in_time'  => $row?->in_time ? substr($row->in_time, 0, 5) : null,
                'out_time' => $row?->out_time ? substr($row->out_time, 0, 5) : null,
            ];
        }

        return $modal;
    }

    /**
     * The number the form suggests for a new employee. The rule lives in EmployeeNumbering (QF11) - the same code EmployeeFactory::create() uses to assign one when the box is
     * left empty - so the suggestion and the automatic number cannot differ. (The F-162 history of the rule is written there.)
     */
    private function nextEmployeeNo(int $tenantId): string
    {
        return EmployeeNumbering::forTenant($tenantId);
    }

    /**
     * Is this employee number already taken inside this organisation?
     *
     * ── WHY THIS IS NOT A UNIQUE INDEX ──────────────────────────────────────
     *
     * Because the data would not survive one. Live carries `EMP001` on eleven
     * rows across five tenants, with a three-way collision in tenant 1, and
     * 282 of 299 people have no number at all. A unique constraint would fail
     * to apply, and inventing numbers for 282 people is a business decision
     * rather than a migration.
     *
     * ── AND WHY IT ONLY CHECKS A CHANGED VALUE ──────────────────────────────
     *
     * Validating unconditionally would make those eleven existing rows
     * uneditable: saving any other field on one of them would be refused
     * because a sibling still holds the same number. So the rule stops NEW
     * duplicates without freezing the records that already have one - which is
     * what lets an administrator fix them at their own pace.
     */
    private function employeeNoTaken(int $tenantId, ?string $employeeNo, ?int $ignoreId = null): bool
    {
        $employeeNo = trim((string) $employeeNo);

        if ($employeeNo === '') {
            return false;
        }

        return DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->where('employee_no', $employeeNo)
            ->whereNull('deleted_at')
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }


}
