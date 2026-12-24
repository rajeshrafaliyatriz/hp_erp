<?php

namespace App\Http\Controllers\leave;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Imports\LeaveImport;
use App\Models\HrmsDepartment;
use App\Models\HrmsEmpLeave;
use App\Models\HrmsLeaveType;
use App\Models\user\tbluserModel;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Yajra\DataTables\Facades\DataTables;
use Carbon\Carbon;
use function App\Helpers\is_mobile;
use DB;

class LeaveAuthorisationController extends Controller
{
    /**
     * Master Setup, Track 2. THE CALLER, NOT THE REQUEST, SAYS WHICH ORGANISATION.
     *
     * Three methods here used to read `sub_institute_id` from request input whenever `type=API`, so anybody holding any valid token could list
     * another organisation's leave and decide it by naming the organisation. The organisation (and the acting user) now come from what the
     * server established: the Sanctum token's owner (`ResolvesApiIdentity`, whose organisation is the one on the owner's own `tbluser` row, so a
     * group delegate acts in the branch it was minted for) or the web session. For a `type=API` request the token is asked first, for a web
     * request the session first, as the other legacy leave controllers do (G-SEC-27). The request body is never a source.
     */
    use ResolvesApiIdentity;

    /** What an approver may set. The same list as `LeaveRequestApiController::DECISION_STATUSES`: a status this list does not name is not a decision. */
    private const DECISION_STATUSES = ['approved', 'rejected', 'sent_back', 'cancelled', 'approved_lwp'];

    /** @return array{user_id:int, sub_institute_id:int}|null null when nobody is signed in or the account has no organisation */
    private function caller(Request $request): ?array
    {
        $fromSession = function () use ($request): ?array {
            if (! $request->hasSession()) {
                return null;
            }

            $user = (int) $request->session()->get('user_id');
            $tenant = (int) $request->session()->get('sub_institute_id');

            return $user > 0 && $tenant > 0 ? ['user_id' => $user, 'sub_institute_id' => $tenant] : null;
        };

        $fromToken = function () use ($request): ?array {
            $identity = $this->resolveApiIdentity($request);

            return is_array($identity)
                ? ['user_id' => (int) $identity['user_id'], 'sub_institute_id' => (int) $identity['sub_institute_id']]
                : null;
        };

        return $request->input('type') === 'API'
            ? ($fromToken() ?? $fromSession())
            : ($fromSession() ?? $fromToken());
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $type = $request->input('type');
        $caller = $this->caller($request);
        if ($caller === null) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $sub_institute_id = $caller['sub_institute_id'];

        $from_date_formatted = Carbon::now()->subMonth()->format('Y-m-d');
        $to_date_formatted = Carbon::now()->format('Y-m-d');

        $get_employee_leave_lists = DB::table('hrms_emp_leaves as hel')
        ->selectRaw("hel.*, CONCAT_WS(' ',u.first_name,u.last_name) AS employee_name, hlt.leave_type,u.department_id")
        ->join('tbluser as u', 'u.id', '=', 'hel.user_id')
        ->join('hrms_leave_types as hlt', function($join) use ($sub_institute_id) {
            $join->on('hlt.id', '=', 'hel.leave_type_id')
                 ->where('hlt.sub_institute_id', '=', $sub_institute_id);
        })
        ->where('hel.sub_institute_id', $sub_institute_id)
        ->where('hel.from_date', '>=', $from_date_formatted)
        ->where('hel.to_date', '<=', $to_date_formatted)
       ->where('hel.status','Pending')
        ->get()->toArray();

        $res['get_employee_leave_lists'] = $get_employee_leave_lists;
        $res['from_date_formatted'] = $from_date_formatted;
        $res['to_date_formatted'] = $to_date_formatted;
        $res['defaultSel'] = "Pending";
        // echo "<pre>";print_r($get_employee_leave_lists);exit;
        // return view('leave.leave_authorisation', compact('from_date_formatted', 'to_date_formatted'));
        return is_mobile($type, "leave/leave_authorisation", $res, "view");
    }
    
    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function leaveAuthorisation(Request $request)
    {
        $type = $request->input('type');
        $caller = $this->caller($request);
        if ($caller === null) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $sub_institute_id = $caller['sub_institute_id'];

        $from_date = $request->get('from_date');
        $to_date = $request->get('to_date');
        $get_leave_status = $request->get('leave_status');

        $from_date_formatted = Carbon::createFromFormat('Y-m-d', $from_date)->format('Y-m-d');
        $to_date_formatted = Carbon::createFromFormat('Y-m-d', $to_date)->format('Y-m-d');
        // DB::enableQueryLog();
        $get_employee_leave_lists = DB::table('hrms_emp_leaves as hel')
        ->selectRaw("hel.*, CONCAT_WS(' ',u.first_name,u.last_name) AS employee_name, hlt.leave_type,u.department_id")
        ->join('tbluser as u', 'u.id', '=', 'hel.user_id')
        ->join('hrms_leave_types as hlt', function($join) use ($sub_institute_id) {
            $join->on('hlt.id', '=', 'hel.leave_type_id')
                 ->where('hlt.sub_institute_id', '=', $sub_institute_id);
        })
        ->where('hel.sub_institute_id', $sub_institute_id)
        ->where('hel.from_date', '>=', $from_date_formatted)
        ->where('hel.to_date', '<=', $to_date_formatted)
        // ->whereIn('hel.status', [$get_leave_status])
        ->when($type == "API", function ($query) use ($get_leave_status) {
            return $query->whereIn('hel.status', $get_leave_status);
        }, function ($query) use ($get_leave_status) {
            return $query->whereIn('hel.status', $get_leave_status);
        })
        ->get()->toArray();
        // dd(db::getQueryLog($get_employee_leave_lists));

        $res['get_employee_leave_lists'] = $get_employee_leave_lists;
        $res['from_date_formatted'] = $from_date_formatted;
        $res['to_date_formatted'] = $to_date_formatted;
        $res['get_leave_status'] = $get_leave_status;
        // echo "<pre>";print_r($get_employee_leave_lists);exit;

        // return view('leave.leave_authorisation', compact('get_employee_leave_lists', 'from_date_formatted', 'to_date_formatted', 'get_leave_status'));
        return is_mobile($type, "leave/leave_authorisation", $res, "view");
    }

    /**
     * Decide the selected leave requests (the legacy and mobile "approve / reject" door).
     *
     * Master Setup, Track 2. This used to
     *   - take the organisation from request input when `type=API`, and update `hrms_emp_leaves` by `id` ALONE (no organisation, no status),
     *   - let any status string through, including none (`'status' => ''`),
     *   - name the approver from a `user_id` the CALLER typed (a null lookup, for an approver who is not an active member of the organisation, was a 500),
     *   - and `return` inside its own loop, so only the first selected request was ever processed.
     *
     * Now: the organisation and the approver are the signed-in caller's (see `caller()`); every selected request must carry a real decision or the whole call is refused
     * before anything is written; each update is limited to a live, still-`pending` request of the caller's organisation; all selected requests are processed, in one
     * transaction. The approver's name is looked up by the caller's id alone, the way `LeaveRequestApiController::applyDecision` does, so a group delegate (whose own row
     * is in the branch but is not an active member) can decide the branch's requests.
     *
     * The response for a call that updates something is exactly what it always was: `{"message": "Leave updated successfully"}`, 200.
     *
     * NOT CHANGED, on purpose, and reported: this door still does not ask `hrms_leave_role_permissions` (`approve_leave`, scope), still lets a person decide their own
     * request, and still does not walk the approval chain (`hrms_leave_approval_steps`). Enforcing the matrix here would refuse every approver of an organisation whose matrix
     * has no rows (an unconfigured role is "deny" there) and every group delegate in such a branch; that needs the owner's word and a count of who it would refuse first.
     */
    public function leaveAuthorisationStore(Request $request)
    {
        $caller = $this->caller($request);
        if ($caller === null) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $sub_institute_id = $caller['sub_institute_id'];
        $hodComments = (array) $request->input('hod_comment');
        $hrRemarks = (array) $request->input('hr_remarks');
        $leaveStatuses = (array) $request->input('single_leave_status');
        $checkedEmp = $request->input('checkedEmp');

        $ids = [];
        foreach (is_array($checkedEmp) ? array_keys($checkedEmp) : [] as $id) {
            if (ctype_digit((string) $id) && (int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }

        if ($ids === []) {
            return response()->json(['message' => 'No leave updated'], 400);
        }

        // A decision for every selected request, or nothing is written. 'Approved' from an older client is the same enum value as 'approved'.
        $decisions = [];
        foreach ($ids as $id) {
            $status = strtolower(trim((string) ($leaveStatuses[$id] ?? '')));
            if (! in_array($status, self::DECISION_STATUSES, true)) {
                return response()->json([
                    'message' => 'Choose a decision (' . implode(', ', self::DECISION_STATUSES) . ') for every selected leave.',
                ], 422);
            }
            $decisions[$id] = $status;
        }

        $approver = DB::table('tbluser')->where('id', $caller['user_id'])->first(['first_name', 'last_name']);
        $approverName = trim(implode(' ', array_filter([$approver->first_name ?? null, $approver->last_name ?? null], fn ($part) => $part !== null && $part !== '')));
        $approverName = $approverName !== '' ? $approverName : 'User #' . $caller['user_id'];

        $updated = 0;

        DB::transaction(function () use ($decisions, $hodComments, $hrRemarks, $sub_institute_id, $caller, $approverName, &$updated) {
            foreach ($decisions as $id => $status) {
                $payload = [
                    'status' => $status,
                    'approved_by' => $approverName,
                    'updated_at' => now(),
                    'updated_by' => $caller['user_id'],
                ];

                if (($hodComments[$id] ?? '') !== '') {
                    $payload['hod_comment'] = $hodComments[$id];
                    $payload['hod_comment_date'] = now();
                }

                if (($hrRemarks[$id] ?? '') !== '') {
                    $payload['hr_remarks'] = $hrRemarks[$id];
                    $payload['hr_remark_date'] = now();
                }

                // the organisation is the caller's, the request is live, and it is still waiting: a finished request is not decided a second time
                $updated += DB::table('hrms_emp_leaves')
                    ->where('id', $id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->whereNull('deleted_at')
                    ->where('status', 'pending')
                    ->update($payload);
            }
        });

        if ($updated > 0) {
            return response()->json(['message' => 'Leave updated successfully'], 200);
        }

        return response()->json(['message' => 'No leave updated'], 400);
    }
}
