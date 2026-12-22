<?php

namespace App\Http\Controllers\HRMS;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Group\GroupDelegates;
use App\Support\OrgLocations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * CENTERS API: /api/org-locations.
 *
 * A center is a place inside ONE institute (Adajan, Pal inside the Surat branch). It is NOT an institute: no login, no rights, no academic year. Departments
 * (`hrms_departments.location_id`) and employees (`tbluser.location_id`) point at it. See docs/organization-structure/PLAN.md.
 *
 * Tenant and actor come from the token, never from the request body (same as ShiftController). Reads need a valid token (the employee and department forms list
 * the centers); writes are gated on profile in routes/api.php.
 *
 * RULES (plan R1, R9):
 *   - a name is unique inside an institute, case-insensitively, ignoring deleted centers (409);
 *   - a center that departments or employees still point at cannot be deleted (409 with the counts): it can be set Inactive instead, which hides it from the
 *     pickers and leaves the existing links readable.
 *
 * Until the migrations have run on a database, reads answer an empty list and writes answer 503, never a 500 (OrgLocations::ready()).
 */
class OrgLocationController extends Controller
{
    use ResolvesApiIdentity;

    private const COLUMNS = [
        'id', 'name', 'code', 'address', 'city', 'state', 'pincode', 'phone', 'email',
        'head_user_id', 'status', 'sort_order', 'created_at', 'updated_at',
    ];

    /** GET /api/org-locations  (?status=1|0|all, ?q=text) */
    public function index(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        if (!OrgLocations::ready()) {
            return response()->json(['status' => 1, 'message' => 'Success', 'data' => []]);
        }

        $query = DB::table('org_locations as l')
            ->where('l.sub_institute_id', $tenantId)
            ->whereNull('l.deleted_at')
            ->orderBy('l.sort_order')
            ->orderBy('l.name');

        $status = (string) $request->input('status', 'all');
        if ($status === '0' || $status === '1') {
            $query->where('l.status', (int) $status);
        }

        if ($q = trim((string) $request->input('q'))) {
            $like = '%' . $q . '%';
            $query->where(fn ($w) => $w->where('l.name', 'like', $like)->orWhere('l.code', 'like', $like)->orWhere('l.city', 'like', $like));
        }

        $rows = $query->get(array_map(fn ($c) => 'l.' . $c, self::COLUMNS));

        return response()->json(['status' => 1, 'message' => 'Success', 'data' => $this->decorate($rows->all(), $tenantId)]);
    }

    /** GET /api/org-locations/{id} */
    public function show(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }

        $row = OrgLocations::ready() ? $this->find((int) $id, $identity['sub_institute_id']) : null;

        return $row
            ? response()->json(['status' => 1, 'message' => 'Success', 'data' => $row])
            : response()->json(['status' => 0, 'message' => 'Center not found'], 404);
    }

    /** POST /api/org-locations */
    public function store(Request $request)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        if ($notReady = $this->notReady()) {
            return $notReady;
        }

        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        if ($error = $this->checkNameFree($request, $tenantId, null) ?? $this->checkHead($request, $tenantId)) {
            return $error;
        }

        $id = DB::table('org_locations')->insertGetId(array_merge(
            $this->payload($request),
            [
                'sub_institute_id' => $tenantId,
                'created_by' => $identity['user_id'],
                'updated_by' => $identity['user_id'],
                'created_at' => now(),
                'updated_at' => now(),
            ]
        ));

        return response()->json(['status' => 1, 'message' => 'Center created.', 'data' => $this->find($id, $tenantId)], 201);
    }

    /** PUT /api/org-locations/{id} */
    public function update(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        if ($notReady = $this->notReady()) {
            return $notReady;
        }

        if (!$this->find((int) $id, $tenantId)) {
            return response()->json(['status' => 0, 'message' => 'Center not found'], 404);
        }

        $validator = Validator::make($request->all(), $this->rules());
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        if ($error = $this->checkNameFree($request, $tenantId, (int) $id) ?? $this->checkHead($request, $tenantId)) {
            return $error;
        }

        DB::table('org_locations')
            ->where('id', (int) $id)
            ->where('sub_institute_id', $tenantId)
            ->update(array_merge($this->payload($request), [
                'updated_by' => $identity['user_id'],
                'updated_at' => now(),
            ]));

        return response()->json(['status' => 1, 'message' => 'Center updated.', 'data' => $this->find((int) $id, $tenantId)]);
    }

    /** DELETE /api/org-locations/{id} */
    public function destroy(Request $request, $id)
    {
        $identity = $this->resolveApiIdentity($request);
        if (!is_array($identity)) {
            return $identity;
        }
        $tenantId = $identity['sub_institute_id'];

        if ($notReady = $this->notReady()) {
            return $notReady;
        }

        if (!$this->find((int) $id, $tenantId)) {
            return response()->json(['status' => 0, 'message' => 'Center not found'], 404);
        }

        $departments = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->where('location_id', (int) $id)
            ->count();

        // EVERY employee still pointing here counts, suspended ones too: deleting would silently blank their center.
        $employees = $this->people($tenantId)->where('location_id', (int) $id)->count();

        if ($departments > 0 || $employees > 0) {
            return response()->json([
                'status' => 0,
                'message' => 'This center still has ' . $this->plural($departments, 'department') . ' and ' . $this->plural($employees, 'employee')
                    . '. Move them first, or set the center to Inactive instead.',
                'departments_count' => $departments,
                'employees_count' => $employees,
            ], 409);
        }

        DB::table('org_locations')
            ->where('id', (int) $id)
            ->where('sub_institute_id', $tenantId)
            ->update(['deleted_at' => now(), 'deleted_by' => $identity['user_id'], 'updated_by' => $identity['user_id']]);

        return response()->json(['status' => 1, 'message' => 'Center deleted.']);
    }

    private function rules(): array
    {
        return [
            'name' => 'required|string|max:191',
            'code' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'pincode' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:191',
            'head_user_id' => 'nullable|integer|min:1',
            'status' => 'nullable|in:0,1',
            'sort_order' => 'nullable|integer|min:0|max:100000',
        ];
    }

    /** Only the center's own fields. */
    private function payload(Request $request): array
    {
        $text = fn (string $key) => $request->filled($key) ? trim((string) $request->input($key)) : null;

        return [
            'name' => trim((string) $request->input('name')),
            'code' => $text('code'),
            'address' => $text('address'),
            'city' => $text('city'),
            'state' => $text('state'),
            'pincode' => $text('pincode'),
            'phone' => $text('phone'),
            'email' => $text('email'),
            'head_user_id' => $request->filled('head_user_id') ? (int) $request->input('head_user_id') : null,
            'status' => (int) $request->input('status', 1),
            'sort_order' => (int) $request->input('sort_order', 0),
        ];
    }

    /** R1: one name per institute, case-insensitive, ignoring deleted centers. */
    private function checkNameFree(Request $request, int $tenantId, ?int $ignoreId)
    {
        $taken = DB::table('org_locations')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $request->input('name')))])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();

        return $taken
            ? response()->json(['status' => 0, 'message' => 'A center with this name already exists in this institute.'], 409)
            : null;
    }

    /** The manager must be a real person of THIS institute (never a group helper account, never someone from another tenant). */
    private function checkHead(Request $request, int $tenantId)
    {
        if (!$request->filled('head_user_id')) {
            return null;
        }

        $exists = $this->people($tenantId)->where('id', (int) $request->input('head_user_id'))->exists();

        return $exists
            ? null
            : response()->json([
                'status' => 0,
                'message' => 'The selected manager is not an employee of this institute.',
                'errors' => ['head_user_id' => ['The selected manager is not an employee of this institute.']],
            ], 422);
    }

    /** Not-deleted people of the tenant, group helper accounts (delegates) left out. */
    private function people(int $tenantId)
    {
        return DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->when(GroupDelegates::markerColumnExists(), fn ($q) => $q->whereNull('group_home_user_id'));
    }

    private function find(int $id, int $tenantId)
    {
        $row = DB::table('org_locations')
            ->where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first(self::COLUMNS);

        return $row ? $this->decorate([$row], $tenantId)[0] : null;
    }

    /**
     * Adds head_name, departments_count and employees_count with three grouped queries, not three per center.
     * employees_count is ACTIVE people (status 1), the same rule as the headcount tiles.
     *
     * @param  list<object>  $rows
     * @return list<object>
     */
    private function decorate(array $rows, int $tenantId): array
    {
        if ($rows === []) {
            return [];
        }

        $departments = DB::table('hrms_departments')
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->whereNotNull('location_id')
            ->groupBy('location_id')
            ->select('location_id', DB::raw('COUNT(*) as total'))
            ->pluck('total', 'location_id');

        $employees = $this->people($tenantId)
            ->where('status', 1)
            ->whereNull('terminated_date')
            ->whereNotNull('location_id')
            ->groupBy('location_id')
            ->select('location_id', DB::raw('COUNT(*) as total'))
            ->pluck('total', 'location_id');

        $heads = DB::table('tbluser')
            ->where('sub_institute_id', $tenantId)
            ->whereIn('id', array_values(array_filter(array_map(fn ($r) => $r->head_user_id, $rows))))
            ->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [$u->id => trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name))]);

        foreach ($rows as $row) {
            $row->status = (int) $row->status;
            $row->head_name = $row->head_user_id ? ($heads[$row->head_user_id] ?? null) : null;
            $row->departments_count = (int) ($departments[$row->id] ?? 0);
            $row->employees_count = (int) ($employees[$row->id] ?? 0);
        }

        return $rows;
    }

    private function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }

    /** 503, not 500, while the migrations have not run on this database. */
    private function notReady()
    {
        return OrgLocations::ready()
            ? null
            : response()->json(['status' => 0, 'message' => 'Centers are not set up on this database yet.'], 503);
    }

    private function invalid($validator)
    {
        return response()->json([
            'status' => 0,
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422);
    }
}
