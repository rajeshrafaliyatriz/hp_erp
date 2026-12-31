<?php

namespace App\Http\Controllers\HRMS;

use App\Http\Controllers\Controller;
use App\Models\HRMS\HrmsAttendance;
use App\Models\HRMS\hrmsDepartmentModel;
use App\Models\HRMS\HrmsInOutTime;
use App\Models\HRMS\HrmsJobTitle;
use App\Models\payroll\PayrollType;
use App\Models\HRMS\general_dataModel;
use App\Models\user\tbluserModel;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use function App\Helpers\is_mobile;
use function App\Helpers\employeeDetails;
use function App\Helpers\getSubCordinates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\PersonalAccessToken;
use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use App\Support\UserOrganization;


class HrmsController extends Controller
{
    /**
     * G-SEC-29. THE REQUEST IS NO LONGER A TENANT SOURCE IN THIS CONTROLLER.
     *
     * 38 of the 78 leaking sites in the whole finding were here - half the work in
     * one file, which is why it was taken alone and merged with O-05.
     *
     * SESSION READS ARE LEFT IN PLACE. `resolveApiIdentity()` is token-only and
     * does not consult the session; replacing `session() ?? $request` wholesale
     * would return NULL for every Blade caller. Only the request half is gone, so
     * the precedence is G-SEC-27's: session, then token, and the request never.
     *
     * `departmentAttendanceReport` IS DELIBERATELY UNTOUCHED. It was read before
     * any edit here and cleared: its only request read is `$request->type`, its
     * tenant comes from the session, and it varies between identical calls
     * because it embeds `now()`. NON-DETERMINISTIC, never a defect. It is
     * untouched by construction - the substitution matches request-tenant reads
     * and that method has none - and the change script asserts it afterwards.
     */
    use ResolvesApiIdentity;

    public function hrmsJobTitle(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
    }

    public function hrmsCreate(Request $request, $id = 0)
    {
        $type = $request->input('type');
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
        if ($id) {
            $res = HrmsJobTitle::find($id);
            return is_mobile($type, "HRMS.hrms_job_title.create", $res, "view");
            //return view('HRMS.hrms_job_title.create', compact('hrmsJobTitle'));
        }
        $hrmsJobTitle['title'] = '';
        $hrmsJobTitle['description'] = '';
        $hrmsJobTitle['is_active'] = 1;
        $hrmsJobTitle['id'] = 0;
        return is_mobile($type, "HRMS.hrms_job_title.create", $hrmsJobTitle, "view");
        //return view('HRMS.hrms_job_title.create', compact('hrmsJobTitle'));
    }

    public function hrmsStore(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
       
        $sub_institute_id = $request->session()->get('sub_institute_id');
        $type = $request->input('type');
        $request->validate([
            'title' => 'required|unique:hrms_job_titles,title,' . $request->id,
            'status' => 'required',
        ]);

        if ($request->id > 0) {
            $hrmsJobTitle = HrmsJobTitle::find($request->id);
        } else {
            $hrmsJobTitle = new HrmsJobTitle();
        }
        $hrmsJobTitle->title = $request->title;
        $hrmsJobTitle->description = $request->description;
        $hrmsJobTitle->sub_institute_id = $sub_institute_id;
        $hrmsJobTitle->is_active = $request->status;
        $hrmsJobTitle->save();
        return is_mobile($type, "hrms_job_title.index", null, "redirect");
        //        return redirect('hrms-job-title');
    }

    public function hrmsDestroy(Request $request, $id)
    {   
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
     

        $type = $request->input('type');
        if ($id > 0) {
            HrmsJobTitle::where('id', $id)->delete();
        }
        return is_mobile($type, "hrms-job-title", null, "redirect");
        //        return redirect('hrms-job-title');
    }

    public function hrmsInOutTime(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        

        $type = $request->input('type');
        $sub_institute_id = session()->get('sub_institute_id');
        $userId = session()->get('user_id');
        if ($type == "API") {
            $token = $request->input('token');  // get token from input field 'token'

            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            $sub_institute_id = $this->apiTenantId($request);
            $userId = $request->get('user_id');
        }
        // echo "<pre>";print_r(session()->get('data'));exit;
        // if (in_array($type, ['API', 'JSON'])) $userId = $request->input('user_id');
        $hrmsInOutTimeDetails = HrmsAttendance::where([['user_id', $userId], ['day', Carbon::now()->format('Y-m-d')]])->get();

        if (count($hrmsInOutTimeDetails) == 1) {
            $hrmsInOutTimeDetails = $hrmsInOutTimeDetails->first();
            $hrmsInOutTime['hrms_attendance'] = $hrmsInOutTimeDetails;
            $hrmsInOutTime['button'] = 'out';
            if ($hrmsInOutTimeDetails->punchout_time != null) {
                $hrmsInOutTime['time'] = $hrmsInOutTimeDetails->punchout_time;
                $hrmsInOutTime['button_disable'] = true;
            } else {
                $hrmsInOutTime['time'] = Carbon::now()->format('H:i:s');
                $hrmsInOutTime['button_disable'] = false;
            }
        } else {
            $hrmsInOutTime['hrms_attendance'] = $hrmsInOutTimeDetails->isEmpty() ? null : $hrmsInOutTimeDetails;
            $hrmsInOutTime['button'] = 'in';
            $hrmsInOutTime['time'] = Carbon::now()->format('H:i:s');
            $hrmsInOutTime['button_disable'] = false;
        }
        $hrmsInOutTime['date'] = Carbon::now()->format('d-m-Y');
        $hrmsInOutTime['id'] = 0;

        /* echo("<pre>");
        print_r($hrmsInOutTime);
        echo("</pre>");
        die; */

        //return is_mobile($type, "HRMS.hrms_inout_time.index", compact('hrmsInOutTime'), "view",'compact');

        return is_mobile($type, "HRMS.hrms_inout_time.index", $hrmsInOutTime, "view");
        //return view('HRMS.hrms_inout_time.index', compact('hrmsInOutTime'));
    }

    /**
     * WHO A PUNCH THROUGH THE OLD IN/OUT ROUTES IS FOR (S2 / E, 30 Dec 2026, the owner's yes).
     *
     * These two routes (`hrms-in-time/store`, `hrms-out-time/store`) took the person from the REQUEST (`user_id`), so any caller the route lets in (administrator, HR, executive, auditor)
     * could punch for anybody, of ANY organisation: only the organisation written on the row came from the token. The token decides now:
     *   - a caller always may punch for themselves;
     *   - for somebody else only an administrator or HR (SubjectAuthority::RECORD_OWNERS: executive and auditor read the organisation and change nothing), and only for a person of their
     *     OWN organisation;
     *   - anything else is refused in one plain sentence and nothing is written.
     * The web screens (a session, no token) never come here with `type=API`, so they are unchanged.
     *
     * @return array{user_id: ?int, tenant: ?int, actor: ?int, refusal: ?\Illuminate\Http\JsonResponse}
     */
    private function punchSubject(Request $request): array
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return ['user_id' => null, 'tenant' => null, 'actor' => null, 'refusal' => $identity];
        }

        $actor = (int) $identity['user_id'];
        $tenant = (int) $identity['sub_institute_id'];
        $asked = (int) $request->input('user_id');

        if ($asked <= 0 || $asked === $actor) {
            return ['user_id' => $actor, 'tenant' => $tenant, 'actor' => $actor, 'refusal' => null];
        }

        if (! SubjectAuthority::roleSatisfies(RoleKey::forUser($identity['user']), SubjectAuthority::RECORD_OWNERS)) {
            return ['user_id' => null, 'tenant' => $tenant, 'actor' => $actor, 'refusal' => response()->json([
                'status' => '0', 'message' => 'You can punch only for yourself.',
            ], 403)];
        }

        $person = DB::table('tbluser')->where('id', $asked)->first(['id', 'sub_institute_id']);

        if (! $person || UserOrganization::idOf($person) !== $tenant) {
            return ['user_id' => null, 'tenant' => $tenant, 'actor' => $actor, 'refusal' => response()->json([
                'status' => '0', 'message' => 'That person was not found in your organisation.',
            ], 404)];
        }

        return ['user_id' => $asked, 'tenant' => $tenant, 'actor' => $actor, 'refusal' => null];
    }

    public function hrmsInTimeStore(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
      

        $type = $request->input('type');
        $sub_institute_id = session()->get('sub_institute_id');
        $userId = session()->get('user_id');
        if ($type == "API") {
            $token = $request->input('token');  // get token from input field 'token'

            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            $sub_institute_id = $this->apiTenantId($request);
            $userId = $request->get('user_id');
            $punchin_time = $request->input('punchin_time');
            $address_in = $request->input('address_in');
            // $photo_in = $request->input('photo_in');

            $photo_in = null;

            // echo "<pre>";print_r($request->all());exit;

            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required|numeric',
                'user_id' => 'required|numeric',
                'punchin_time' => 'required|date_format:Y-m-d H:i:s',
                'address_in' => 'required',
                // 'photo_in' => 'required',
            ]);

            if ($validator->fails()) {
                $res['status'] = 0;
                $res['message'] = $validator->messages()->first();
                return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
            }

            // the token decides who the punch is for, never the request alone (see punchSubject)
            $subject = $this->punchSubject($request);
            if ($subject['refusal'] !== null) {
                return $subject['refusal'];
            }
            $userId = $subject['user_id'];
            $sub_institute_id = $subject['tenant'];
            $actorId = $subject['actor'];
        } else {
            $userId = $request->session()->get('user_id');
            $sub_institute_id = $request->session()->get('sub_institute_id');
            $punchin_time = Carbon::now()->format('Y-m-d H:i:s'); // Default for web
            $address_in = request()->ip();
            $photo_in = null;
        }

        // Check if $punchin_time is set and not empty
        $punchin_time = !empty($punchin_time) ? $punchin_time : Carbon::now()->format('Y-m-d H:i:s');

        // Now parse the date part
        $day = Carbon::parse($punchin_time)->format('Y-m-d');

        // nobody punches in for a day after their last working day (S2 / E, 30 Dec 2026); this endpoint takes the person from the request, so the person's own row decides
        if ($leftSentence = \App\Support\CurrentEmployee::punchRefusal((int) $userId, $day)) {
            $res['status_code'] = 0;
            $res['message'] = $leftSentence;
            return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
        }

        // Check if a punchin already exists for this user on the same day
        $alreadyExists = HrmsAttendance::where('user_id', $userId)
            ->whereDate('day', $day)
            ->whereNotNull('punchin_time')
            ->exists();

        if ($alreadyExists) {
            $res['status_code'] = 0;
            $res['message'] = "Already punch in";
            return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
        }

        // Save the punch-in record
        $hrmsInOutTime = new HrmsAttendance();
        $hrmsInOutTime->user_id = $userId;
        $hrmsInOutTime->sub_institute_id = $sub_institute_id;
        $hrmsInOutTime->day = $day;
        $hrmsInOutTime->punchin_time = $punchin_time;
        $hrmsInOutTime->ipaddress_in = $address_in;
        $hrmsInOutTime->photo_in = $photo_in;
        $hrmsInOutTime->created_by = $actorId ?? $userId; // whoever pressed it: HR punching for somebody is on the record
        $hrmsInOutTime->save();

        $res['status_code'] = 1;
        $res['message'] = "Success to time in";

        return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
    }

    public function hrmsOutTimeStore(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
       

        $type = $request->input('type');

        if ($type == "API") {
            $token = $request->input('token');  // get token from input field 'token'

            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            $sub_institute_id = $this->apiTenantId($request);
            $userId = $request->get('user_id');
            $punchout_time = $request->input('punchout_time');
            $address_out = $request->input('address_out');
            // $photo_out = $request->input('photo_out');

            $photo_out = null;

            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required|numeric',
                'user_id' => 'required|numeric',
                'punchout_time' => 'required',
                'address_out' => 'required',
                // 'photo_out' => 'required',                
            ]);

            if ($validator->fails()) {
                $res['status'] = 0;
                $res['message'] = $validator->messages()->first();
                return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
            }

            // the token decides who the punch is for, never the request alone (see punchSubject)
            $subject = $this->punchSubject($request);
            if ($subject['refusal'] !== null) {
                return $subject['refusal'];
            }
            $userId = $subject['user_id'];
            $sub_institute_id = $subject['tenant'];
            $actorId = $subject['actor'];
        } else {
            $userId = $request->session()->get('user_id');
            $sub_institute_id = $request->session()->get('sub_institute_id');
            $punchout_time = Carbon::now()->format('Y-m-d H:i:s'); // Default for web
            $address_out = request()->ip();
            $photo_out = null;
        }

        // Check if $punchout_time is set and not empty
        $punchout_time = !empty($punchout_time) ? $punchout_time : Carbon::now()->format('Y-m-d H:i:s');

        // Now parse the date part
        $day = Carbon::parse($punchout_time)->format('Y-m-d');

        // Check if a punchin already exists for this user on the same day
        $alreadyExists = HrmsAttendance::where('user_id', $userId)
            ->whereDate('day', $day)
            ->whereNotNull('punchout_time')
            ->exists();

        if ($alreadyExists) {
            $res['status_code'] = 0;
            $res['message'] = "Already punch out";
            return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
        }

        $hrmsInOutTime = HrmsAttendance::where([['user_id', $userId], ['sub_institute_id', $sub_institute_id], ['day', $day], ['punchout_time', null]])->first();

        if ($hrmsInOutTime) {
            // $punchout_time = Carbon::parse($punchout_time);
            // $punchin_time = Carbon::parse($hrmsInOutTime->punchin_time);

            // $min = $punchout_time->diffInMinutes($punchin_time);
            // $diff = date('H:i', mktime(0, $min));
            $punchout_time = Carbon::parse($punchout_time);
            $punchin_time  = Carbon::parse($hrmsInOutTime->punchin_time);

            // Always absolute difference in minutes
            $min = $punchout_time->diffInMinutes($punchin_time, true);

            // Convert minutes into H:i format
            $hours   = floor($min / 60);
            $minutes = $min % 60;

            $diff = sprintf('%02d:%02d', $hours, $minutes);

            // Strat overtime calculation
            $overtime = null;
            $overtimeMinutes = 0;
            $standardMinutes = 9 * 60; // 9 hour standard worked hours
            if ($min > $standardMinutes) {
                $overtimeMinutes = $min - $standardMinutes;
                $overtime = date('H:i', mktime(0, $overtimeMinutes));
            }
            // End overtime calculation

            //echo "Min-".$min."#";echo "overtimeMinutes-".$overtimeMinutes."#";echo "overtime-".$overtime."#";die();

            $hrmsInOutTime->punchout_time = $punchout_time;
            $hrmsInOutTime->timestamp_diff = $diff;
            // $hrmsInOutTime->overtime = $overtime;
            $hrmsInOutTime->ipaddress_out = $address_out;
            $hrmsInOutTime->photo_out = $photo_out;
            $hrmsInOutTime->updated_by = $actorId ?? $userId; // whoever pressed it
            $hrmsInOutTime->save();
        }

        $res['status_code'] = 1;
        $res['message'] = "Success to time out";
        return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
        //return redirect('hrms-inout-time')->with(['message' =>'check Out successfully']);
    }

    public function hrmsAttendance(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
      

        $type = $request->input('type');
        // $hrmsAttendanceDetails = '';

        if ($type == "API") {
            $token = $request->input('token');  // get token from input field 'token'

            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            $sub_institute_id = $this->apiTenantId($request);
            $userId = $request->get('user_id');

            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required|numeric',
                'user_id' => 'required|numeric',
                'formType' => 'required|in:MyAttendance,UserAttendance'
            ]);

            if ($validator->fails()) {
                $res['status'] = 0;
                $res['message'] = $validator->messages()->first();
                return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
            }
        } else {
            $userId = $request->session()->get('user_id');
            $sub_institute_id = $request->session()->get('sub_institute_id');
        }
        $res['status_code'] = 0;
        $res['message'] = "Failed to Find Data";

        if ($request->has('formType') && $request->formType == 'MyAttendance') {
            $attendanceData = HrmsAttendance::with([
                'getUser' => function ($query) {
                    $query->select(
                        'tbluser.id',
                        DB::raw('CONCAT_WS(" ", COALESCE(first_name,"-"), COALESCE(middle_name,"-"), COALESCE(last_name,"-")) as employee_name')
                    );
                },
                'getDepartment' => function ($query) {
                    $query->select(
                        'hrms_departments.id',
                        'department'
                    );
                },
            ])
                ->where([['user_id', $userId], ['sub_institute_id', $sub_institute_id], ['day', Carbon::now()->format('Y-m-d')], ['status', 1]])->whereNull('deleted_at')
                ->get()
                ->map(function ($item) {
                    $item->employee_name = $item->getUser ? $item->getUser->employee_name : '';
                    $item->department = $item->getDepartment ? $item->getDepartment->department : '';
                    unset($item->getUser);
                    unset($item->getDepartment);
                    return $item;
                });

            $monthAttendance = HrmsAttendance::where([
                ['user_id', $userId],
                ['sub_institute_id', $sub_institute_id],
                ['status', 1]
            ])
                ->whereNull('deleted_at')
                ->whereMonth('day', Carbon::now()->month)
                ->whereYear('day', Carbon::now()->year)
                ->where('day', '<=', Carbon::now()->format('Y-m-d'))
                ->get();
        } elseif ($request->has('formType') && $request->formType == 'UserAttendance') {
            $attendanceData = HrmsAttendance::with([
                'getUser' => function ($query) {
                    $query->select(
                        'tbluser.id',
                        DB::raw('CONCAT_WS(" ", COALESCE(first_name,"-"), COALESCE(middle_name,"-"), COALESCE(last_name,"-")) as employee_name'),
                        'tbluser.image',
                    );
                },
                'getDepartment' => function ($query) {
                    $query->select(
                        'hrms_departments.id',
                        'department'
                    );
                },
            ])
                ->where([
                    ['sub_institute_id', $sub_institute_id],
                    ['status', 1]
                ])
                ->whereNull('deleted_at')
                ->when($request->has('from_date') && $request->has('to_date'), function ($q) use ($request) {
                    $q->whereBetween('day', [$request->from_date, $request->to_date]);
                })
                ->when($request->has('employee_id'), function ($q) use ($request) {
                    $q->whereIn('user_id', $request->employee_id);
                })
                ->when($request->has('department_id'), function ($q) use ($request) {
                    $q->whereHas('getUser', function ($q) use ($request) {
                        $q->whereIn('department_id', $request->department_id);
                    });
                })
                ->get()
                ->map(function ($item) {
                    $item->employee_name = $item->getUser ? $item->getUser->employee_name : '';
                    $item->employee_image = $item->getUser ? $item->getUser->image : '';
                    $item->department = $item->getDepartment ? $item->getDepartment->department : '';
                    unset($item->getUser);
                    unset($item->getDepartment);
                    return $item;
                });
        }

        if ($attendanceData) {
            $res['status_code'] = 1;
            $res['message'] = "Success to Find Data";
            if ($request->has('formType') && $request->formType == 'MyAttendance') {
                $res['daysInMonth'] = $daysInMonth = Carbon::now()->day;
                $res['presentDays'] = $presentDays = $monthAttendance->count();
                $res['absentDays'] = $absentDays = $daysInMonth - $presentDays;
                $res['percentege'] = $percentege = ($presentDays / $daysInMonth) * 100;
            }
            $res['attendanceData'] = $attendanceData;
        }

        // if ($request->employee_id) {
        //     $hrmsAttendanceInOutTime['employee_id'] = $request->employee_id;
        //     $date = $request->date ? Carbon::parse($request->date)->format('Y-m-d') : Carbon::now()->format('Y-m-d');

        //     if ($date) {
        //         $hrmsAttendanceInOutTime['date'] = Carbon::parse($request->date);

        //         $hrmsAttendanceDetails = HrmsAttendance::where([['user_id', $request->employee_id], ['day', $date]])->first();

        //         if ($hrmsAttendanceDetails) {
        //             $hrmsAttendanceInOutTime['hrms_attendance'] = $hrmsAttendanceDetails ? $hrmsAttendanceDetails : null;
        //             $hrmsAttendanceInOutTime['button'] = 'out';
        //             $hrmsAttendanceInOutTime['note'] = 2;
        //         } else {
        //             $hrmsAttendanceInOutTime['hrms_attendance'] = $hrmsAttendanceDetails ? $hrmsAttendanceDetails : null;
        //             $hrmsAttendanceInOutTime['button'] = 'in';
        //             $hrmsAttendanceInOutTime['note'] = 1;
        //             //$hrmsAttendanceInOutTime['date'] = Carbon::now();
        //         }
        //     }
        // } else {
        //     $hrmsAttendanceInOutTime['button'] = 'in';
        //     $hrmsAttendanceInOutTime['note'] = 1;
        //     $hrmsAttendanceInOutTime['employee_id'] = 0;
        //     $hrmsAttendanceInOutTime['date'] = Carbon::now();
        // }

        // $employeeLists = tbluserModel::where('sub_institute_id', $sub_institute_id)->where('status', 1)->orderBy('first_name')->get();

        // $hrmsAttendanceInOutTime['id'] = 0;
        // $hrmsAttendanceInOutTime['time'] = Carbon::now()->format('H:i:s');
        // $hrmsAttendanceInOutTime['employeeLists'] = $employeeLists;
        //return $hrmsAttendanceInOutTime;
        //return is_mobile($type, "HRMS.hrms_attendance.index", compact('hrmsAttendanceInOutTime','employeeLists'), "view",'compact');
        return is_mobile($type, "HRMS.hrms_attendance.index", $res, "view");
        //return view('HRMS.hrms_attendance.index', compact('hrmsAttendanceInOutTime', 'employeeLists'));
    }

    public function hrmsAttendanceInTimeStore(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
       

        $request->validate([
            'employee' => 'required',
            'indate' => 'required',
            'intime' => 'required'
        ]);

        /*
         * THE SUBJECT IS THE CALLER. F-225.
         *
         * `$request->employee` was used raw: these two routes sit OUTSIDE the
         * role group in routes/hrms.php, gated only by "is logged in", so any
         * authenticated user could write any employee's punch times - and the
         * out-time lookup did not filter sub_institute_id either, so it reached
         * across tenants.
         *
         * The route comment has always described these as "the employee's own
         * attendance, and their own punches". The code did not enforce it. This
         * does, in the same shape as AttendanceTrackingApiController::punchSubject.
         *
         * Forcing the subject rather than moving the routes behind an HR gate is
         * deliberate: no React or Blade screen calls them, but they carry the
         * `type=API` shape a mobile client would use, and a role gate would stop
         * an employee punching for themselves - breaking the very thing the
         * routes are for. A caller naming somebody else is refused; a caller
         * naming nobody, or themselves, proceeds exactly as before.
         */
        $callerId = $type === 'API'
            ? $this->apiUserId($request)
            : (int) session()->get('user_id');

        if (!$callerId) {
            return response()->json([
                'status'  => 0,
                'message' => 'You must be signed in to record attendance.',
            ], 401);
        }

        $requestedSubject = $request->input('employee');

        if ($requestedSubject !== null && $requestedSubject !== '' && (int) $requestedSubject !== (int) $callerId) {
            return response()->json([
                'status'  => 0,
                'message' => 'You may only record your own attendance.',
            ], 403);
        }

        $subjectId = (int) $callerId;


       

        $formattedDate = Carbon::parse($request->indate)->format('Y-m-d');

        $existingRecord = HrmsAttendance::where('user_id', $subjectId)
            ->where('sub_institute_id', $sub_institute_id)
            ->whereDate('day', $formattedDate)
            ->first();

        if ($existingRecord) {
            /*
             * The DATE comes from $formattedDate, not from Carbon::parse($intime)
             * alone. Parsing a bare "09:15" yields TODAY at 09:15, so editing
             * yesterday's punch stamped it with today's date - the insert branch
             * below always concatenated the two correctly, and only this branch
             * was wrong.
             */
            $existingRecord->punchin_time = Carbon::parse($formattedDate . ' ' . $request->intime)->format('Y-m-d H:i:s');
            $existingRecord->ipaddress_in = $request->ip();
            $existingRecord->in_note = 1;
            $existingRecord->save();
        } else {
            $hrmsAttendanceInTime = new HrmsAttendance();
            $hrmsAttendanceInTime->user_id = $subjectId;
            $hrmsAttendanceInTime->punchin_time = Carbon::parse($request->indate . ' ' . $request->intime)->format('Y-m-d H:i:s');
            $hrmsAttendanceInTime->day = $formattedDate;
            $hrmsAttendanceInTime->in_note = 1;
            $hrmsAttendanceInTime->ipaddress_in = $request->ip();
            $hrmsAttendanceInTime->sub_institute_id = $sub_institute_id;
            $hrmsAttendanceInTime->save();
        }
        // An answer, not an empty body. These two routes returned `null` under
        // type=API, which a client cannot distinguish from a failure - and did
        // not, because the helper then threw on it.
        return is_mobile($type, "hrms_attendance.index", [
            'status'  => 1,
            'message' => 'Punch in recorded.',
        ], "redirect");
    }

    public function hrmsAttendanceOutTimeStore(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
     

        $request->validate([
            'employee' => 'required',
            'outdate' => 'required',
            'outtime' => 'nullable'
        ]);

        /*
         * THE SUBJECT IS THE CALLER. F-225, the out-time half.
         *
         * Same hole as the in-time route above, with one more leak: the lookup
         * below filtered on user_id and day but NOT on sub_institute_id, so a
         * caller could reach an attendance row in another organisation entirely.
         * Both are closed here - the subject is forced to the caller, and every
         * lookup is tenant-scoped.
         */
        $callerId = $type === 'API'
            ? $this->apiUserId($request)
            : (int) session()->get('user_id');

        if (!$callerId) {
            return response()->json([
                'status'  => 0,
                'message' => 'You must be signed in to record attendance.',
            ], 401);
        }

        $requestedSubject = $request->input('employee');

        if ($requestedSubject !== null && $requestedSubject !== '' && (int) $requestedSubject !== (int) $callerId) {
            return response()->json([
                'status'  => 0,
                'message' => 'You may only record your own attendance.',
            ], 403);
        }

        $subjectId = (int) $callerId;

        $dateOnly = Carbon::parse($request->outdate)->format('Y-m-d');
        $punchoutTime = $request->outtime ? Carbon::parse($request->outdate . ' ' . $request->outtime) : null;

        // Find existing record (either with null punchout or latest for the day)
        $attendance = HrmsAttendance::where('user_id', $subjectId)
            ->where('sub_institute_id', $sub_institute_id)
            ->where('day', $dateOnly)
            ->when(!$punchoutTime, function ($query) {
                return $query->whereNull('punchout_time');
            }, function ($query) {
                return $query->orderBy('id', 'desc');
            })
            ->first();

        if ($attendance) {
            $attendance->punchout_time = $punchoutTime?->format('Y-m-d H:i:s');
            $attendance->ipaddress_out = $request->ip();
            $attendance->out_note = 1;

            if ($punchoutTime && $attendance->punchin_time) {
                // $minutes = $punchoutTime->diffInMinutes(Carbon::parse($attendance->punchin_time));
                // $attendance->timestamp_diff = date('H:i', mktime(0, $minutes));
                 $min = $punchoutTime->diffInMinutes($attendance->punchin_time, true);
                // Convert minutes into H:i format
                $hours   = floor($min / 60);

                $minutes = $min % 60;

                $attendance->timestamp_diff = sprintf('%02d:%02d', $hours, $minutes);
            }

            $attendance->save();
        } else {
            // ✅ Already punched out before — overwrite with current time
            $existingRecord = HrmsAttendance::where([
                ['user_id', $subjectId],
                ['sub_institute_id', $sub_institute_id],
                ['day', $dateOnly]
            ])->orderBy('id', 'desc')->first();

            if ($existingRecord && $existingRecord->punchin_time) {
                $now = Carbon::now();
                $punchin_time = Carbon::parse($existingRecord->punchin_time);

                $existingRecord->punchout_time = ($request->outtime == "") ? null : $now->format('Y-m-d H:i:s');
                $existingRecord->ipaddress_out = $request->ip();

                // $minutes = $now->diffInMinutes($punchin_time);
                // $diff = date('H:i', mktime(0, $minutes));

                // Always absolute difference in minutes
                $min = $now->diffInMinutes($punchin_time, true);

                // Convert minutes into H:i format
                $hours   = floor($min / 60);
                $minutes = $min % 60;

                $diff = sprintf('%02d:%02d', $hours, $minutes);

                $existingRecord->out_note = 1;
                $existingRecord->timestamp_diff = $diff;
                $existingRecord->save();
            }
        }

        // See the note on the in-time route: a null payload returned 500 from
        // is_mobile(), after the row had already been written.
        return is_mobile($request->input('type'), "hrms_attendance.index", [
            'status'  => 1,
            'message' => 'Punch out recorded.',
        ], "redirect");
    }


    public function hrmsAttendanceReportIndex(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
 

       

        $res['employee_id'] = $employee_id = $request->get('employee_id');
        $res['department_id'] = $department_id = $request->get('department_id');

        $res['from_date_formatted'] = $from_date_formatted = Carbon::now()->format('Y-m-d');
        $res['to_date_formatted'] = $to_date_formatted = Carbon::now()->format('Y-m-d');

        $res['departments'] = $departments = hrmsDepartmentModel::where('status', true)->pluck('department', 'id');

        // return view('HRMS.hrms_attendance_report.index', compact('from_date_formatted', 'to_date_formatted', 'departments', 'employee_id', 'department_id'));
        return is_mobile($type, "HRMS/hrms_attendance_report/index", $res, "view");
    }

    public function getEmployeeLists(Request $request)
    {

        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
    

        $sub_institute_id = $request->session()->get('sub_institute_id');
        $department_id = $request->input('department_id');
        $employee_id = $request->get('employee_id');

        $employees = tbluserModel::where('sub_institute_id', $sub_institute_id)->where('status', 1)->where('department_id', $department_id)->get()->toArray(); // 23-04-24 by uma

        return response()->json(['employees' => $employees, 'department_id' => $department_id, 'employee_id' => $employee_id]);
    }

    public function hrmsAttendanceReport(Request $request)
    {

        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
       

        

        $from_date = $request->get('from_date');
        $to_date = $request->get('to_date');
        $department_id = $request->get('department_id');
        $employee_id = $request->get('emp_id');

        $from_date_formatted = Carbon::createFromFormat('Y-m-d', $from_date)->format('Y-m-d');
        $to_date_formatted = Carbon::createFromFormat('Y-m-d', $to_date)->format('Y-m-d');

        $departments = hrmsDepartmentModel::where('status', true)->pluck('department', 'id');

        $employees = tbluserModel::where('sub_institute_id', $sub_institute_id)->where('status', 1)->where('department_id', $department_id)->get()->toArray();  // 23-04-24 by uma

        $hrmsList = DB::table('hrms_attendances as ha')
            ->join('tbluser as u', 'u.id', '=', 'ha.user_id')
            ->selectRaw("DISTINCT ha.*, ha.id as atten_id,  u.*, CONCAT_WS(' ',COALESCE(u.first_name,'-'),COALESCE(u.middle_name,'-'),COALESCE(u.last_name,'-')) AS employee_name ")
            ->where('ha.sub_institute_id', $sub_institute_id)
            ->whereBetween('ha.day', [$from_date_formatted, $to_date_formatted])
            ->where('ha.user_id', $employee_id)
            ->where('u.status', 1)  // 23-04-24 by uma
            ->get()
            ->toArray();

        $get_hrms_emp_leaves = DB::table('hrms_emp_leaves as hel')
            ->join('tbluser as u', 'u.id', '=', 'hel.user_id')
            ->join('hrms_leave_types as hlt', 'hlt.id', '=', 'hel.leave_type_id')
            ->selectRaw("hel.*, hlt.*, u.*,CONCAT_WS(' ',COALESCE(u.first_name,'-'),COALESCE(u.middle_name,'-'),COALESCE(u.last_name,'-')) AS employee_name ,hel.leave_type_id as leave_id")
            ->where('hel.sub_institute_id', $sub_institute_id)
            ->where('hel.from_date', '>=', $from_date_formatted)
            ->where('hel.to_date', '<=', $to_date_formatted)
            ->where('hel.user_id', $employee_id)
            ->where('u.status', 1)  // 23-04-24 by uma
            ->get()->toArray();

        $get_hrms_holidays = DB::table('hrms_holidays')
            ->where('sub_institute_id', $sub_institute_id)
            ->where('from_date', '>=', $from_date_formatted)
            ->where('to_date', '<=', $to_date_formatted)
            ->get()->toArray();

        $departments = hrmsDepartmentModel::where('status', true)->pluck('department', 'id');

        foreach ($hrmsList as $key => $value) {
            $hrms_date = $value->day;
            $hrms_date = Carbon::createFromFormat('Y-m-d', $hrms_date);

            $day_name = lcfirst($hrms_date->format('l'));
            $hrmsList[$value->day][] = $value;

            $punchin_time = $value->punchin_time;
            if (!is_null($punchin_time)) {
                $punchin_time = Carbon::createFromFormat('Y-m-d H:i:s', $punchin_time);
                $punchin_time = strtolower($punchin_time->format('H:i:s'));
            } else {
                $punchin_time = 'null'; // Or handle as needed
            }

            $punchout_time = $value->punchout_time;
            if (!is_null($punchout_time)) {
                $punchout_time = Carbon::createFromFormat('Y-m-d H:i:s', $punchout_time);
                $punchout_time = strtolower($punchout_time->format('H:i:s'));
            } else {
                $punchout_time = 'null'; // Or handle as needed
            }


            $user_day_in = $day_name . '_in_date';
            $user_in_set_time = $value->$user_day_in;

            $user_day_out = $day_name . '_out_date';
            $user_out_set_time = $value->$user_day_out;
        }

        foreach ($get_hrms_emp_leaves as $key => $value) {
            $get_hrms_emp_leaves[$value->from_date][] = $value;
        }

        foreach ($get_hrms_holidays as $key => $value) {
            $get_hrms_holidays[$value->from_date][] = $value;
        }

        $report_data = [];
        $i = 0;
        $from_date_new = $from_date_formatted;

        while (strtotime($from_date_new) <= strtotime($to_date_formatted)) {
            $i++;

            if (array_key_exists($from_date_new, $hrmsList)) {
                $report_data[$from_date_new] = $hrmsList[$from_date_new];
            } else {
                $report_data[$from_date_new] = array();
            }

            if (array_key_exists($from_date_new, $get_hrms_emp_leaves)) {
                $report_data[$from_date_new]['leave'] = $get_hrms_emp_leaves[$from_date_new];
            }

            if (array_key_exists($from_date_new, $get_hrms_holidays)) {
                $report_data[$from_date_new]['holiday'] = $get_hrms_holidays[$from_date_new];
            }

            $from_date_new = date("Y-m-d", strtotime("+1 day", strtotime($from_date_new)));
        }

        $res['employees'] = $employees;
        $res['from_date_formatted'] = $from_date_formatted;
        $res['to_date_formatted'] = $to_date_formatted;
        $res['report_data'] = $report_data;
        $res['selEmp'] = $employee_id;
        $res['selDept'] = $department_id;
        $res['departments'] = $departments;

        //return view('HRMS.hrms_attendance_report.index', compact('employees', 'from_date_formatted', 'to_date_formatted', 'report_data', 'employee_id', 'department_id', 'departments'));
        return is_mobile($type, "HRMS/hrms_attendance_report/index", $res, "view");
    }

    public function generalSettingIndex(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
        

        $get_sandwich_leave_data = DB::table('general_data')->where(['fieldname' => 'sandwich_leave', 'sub_institute_id' => $sub_institute_id])->first();

        $get_casual_leave_data = DB::table('general_data')->where(['fieldname' => 'casual_leave_apply', 'sub_institute_id' => $sub_institute_id])->first();

        $get_sat_late_day = DB::table('general_data')->where(['fieldname' => 'sat_late_day', 'sub_institute_id' => $sub_institute_id])->first();

        $get_earned_leave_data = DB::table('general_data')->where(['fieldname' => 'earned_leave_apply', 'sub_institute_id' => $sub_institute_id])->first();
        // get leave types rather then casual and earne
        $leaveTypeArr = DB::table('hrms_leave_types')->whereNotIn('leave_type_id', ['LTY001', 'LTY009'])->where(['status' => 1, 'sub_institute_id' => $sub_institute_id])->orderBy('sort_order')->get()->toArray();
        // echo "<pre>";print_r($leaveTypes);exit;

        $get_parent_communication = DB::table('general_data')->where(['fieldname' => 'parent_communication', 'sub_institute_id' => $sub_institute_id])->first();

        $get_multi_login = DB::table('general_data')->where(['fieldname' => 'multi_login', 'sub_institute_id' => $sub_institute_id])->first();

        $get_timetable_teacher = DB::table('general_data')->where(['fieldname' => 'timetable_teacher', 'sub_institute_id' => $sub_institute_id])->first();

        $get_timetable_ai = DB::table('general_data')->where(['fieldname' => 'timetable_ai', 'sub_institute_id' => $sub_institute_id])->first();

        $get_bulkDiscount = DB::table('general_data')->where(['fieldname' => 'fees_bulk_discount', 'sub_institute_id' => $sub_institute_id])->first();

        $get_studentName = DB::table('general_data')->where(['fieldname' => 'student_name', 'sub_institute_id' => $sub_institute_id])->first();
        $get_previousAdmission = DB::table('general_data')->where(['fieldname' => 'previous_year_admission', 'sub_institute_id' => $sub_institute_id])->first();

        $getallow_leave_days = DB::table('general_data')->where(['fieldname' => 'half_days_allowed', 'sub_institute_id' => $sub_institute_id])->first();

        $res['leaveTypeArr'] = $leaveTypeArr;
        $res['get_sandwich_leave_data'] = $get_sandwich_leave_data;
        $res['get_casual_leave_data'] = $get_casual_leave_data;
        $res['get_sat_late_day'] = $get_sat_late_day;
        $res['get_earned_leave_data'] = $get_earned_leave_data;
        $res['get_parent_communication'] = $get_parent_communication;
        $res['get_multi_login'] = $get_multi_login;
        $res['get_timetable_teacher'] = $get_timetable_teacher;
        $res['get_timetable_ai'] = $get_timetable_ai;
        $res['get_bulkDiscount'] = $get_bulkDiscount;
        $res['get_studentName'] = $get_studentName;
        $res['get_previousAdmission'] = $get_previousAdmission;
        $res['getallow_leave_days'] = $getallow_leave_days;


        // echo "<pre>";print_r($res);exit;  

        return is_mobile($type, "HRMS/general_setting/general_setting", $res, "view");
    }

    public function generalSettingStore(Request $request)
    {

        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        

        // echo "<pre>";print_r($request->all());exit;        
       

        $sandwich_leave = $request->input('sandwich_leave');
        $casual_leave_at_one_time = $request->input('casual_leave_at_one_time');
        $sat_late_day = $request->input('sat_late_day');
        $earned_leave_days = $request->input('earned_leave_days');
        $parent_communication = $request->input('parent_communication');
        $multi_login = $request->input('multi_login');
        $timetable_teacher = $request->input('timetable_teacher');
        $bulkDiscount = $request->input('bulkDiscount');
        $bulkDiscountAmt = isset($request->bulkDiscountAmt) ? $request->bulkDiscountAmt : 0;

        $studentName = $request->input('studentName');
        $previousAdmission = $request->previousAdmission;

        $half_days_allowed = $request->half_days_allowed; // added on 08-05-2025

        if ($sandwich_leave !== null) {
            // Check if a record with fieldname 'sandwich_leave' and sub_institute_id exists
            $existingSandwichLeave = general_dataModel::where('fieldname', 'sandwich_leave')
                ->where('sub_institute_id', $sub_institute_id)
                ->first();

            if ($existingSandwichLeave) {
                // If exists, update the record
                $existingSandwichLeave->fieldvalue = $sandwich_leave;
                $existingSandwichLeave->save();
            } else {
                // If not exists, insert a new record
                $general_data = new general_dataModel();
                $general_data->fieldname = 'sandwich_leave';
                $general_data->fieldvalue = $sandwich_leave;
                $general_data->sub_institute_id = $sub_institute_id;
                $general_data->type = 'hrms';
                $general_data->save();
            }
        }

        if ($casual_leave_at_one_time !== null) {
            // Check if a record with fieldname 'casual_leave_apply' and sub_institute_id exists
            $existingCasualLeaveApply = general_dataModel::where('fieldname', 'casual_leave_apply')
                ->where('sub_institute_id', $sub_institute_id)
                ->first();

            if ($existingCasualLeaveApply) {
                // If exists, update the record
                $existingCasualLeaveApply->fieldvalue = $casual_leave_at_one_time;
                $existingCasualLeaveApply->save();
            } else {
                // If not exists, insert a new record
                $general_data = new general_dataModel();
                $general_data->fieldname = 'casual_leave_apply';
                $general_data->fieldvalue = $casual_leave_at_one_time ?? 0;
                $general_data->sub_institute_id = $sub_institute_id;
                $general_data->type = 'hrms';
                $general_data->save();
            }
        }
        // added on 08-05-2025
        if ($half_days_allowed !== null) {
            // Check if a record with fieldname 'casual_leave_apply' and sub_institute_id exists
            $updateAllowedLeaveDay = general_dataModel::where('fieldname', 'half_days_allowed')
                ->where('sub_institute_id', $sub_institute_id)
                ->first();
            $leaveIds = '';
            if (isset($request->leave_types) && !empty($request->leave_types)) {
                $leaveIds = json_encode($request->leave_types, true);
            }
            // echo "<pre>";print_r($leaveIds);exit;

            if ($updateAllowedLeaveDay) {
                // If exists, update the record
                $updateAllowedLeaveDay->fieldvalue = $half_days_allowed;
                $updateAllowedLeaveDay->extra_field1 = $leaveIds;
                $updateAllowedLeaveDay->save();
            } else {
                // If not exists, insert a new record
                $general_data = new general_dataModel();
                $general_data->fieldname = 'half_days_allowed';
                $general_data->fieldvalue = $half_days_allowed ?? 0;
                $general_data->extra_field1 = $leaveIds;
                $general_data->sub_institute_id = $sub_institute_id;
                $general_data->type = 'hrms';
                $general_data->save();
            }
        }
        // end on 08-05-2025
        // earned_leave_days
        if ($earned_leave_days !== null) {
            // Check if a record with fieldname 'earned_leave_apply' and sub_institute_id exists
            $existingearnedLeaveApply = general_dataModel::where('fieldname', 'earned_leave_apply')
                ->where('sub_institute_id', $sub_institute_id)
                ->first();

            if ($existingearnedLeaveApply) {
                // If exists, update the record
                $existingearnedLeaveApply->fieldvalue = $earned_leave_days;
                $existingearnedLeaveApply->save();
            } else {
                // If not exists, insert a new record
                $general_data = new general_dataModel();
                $general_data->fieldname = 'earned_leave_apply';
                $general_data->fieldvalue = $earned_leave_days ?? 0;
                $general_data->sub_institute_id = $sub_institute_id;
                $general_data->type = 'hrms';
                $general_data->save();
            }
        }
        // for parent communication 
        if ($parent_communication !== "Y") {
            $parent_communication = 'N';
        }
        $existingParentCommunication = general_dataModel::where('fieldname', 'parent_communication')
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $general_data = new general_dataModel();

        if ($existingParentCommunication) {
            $existingParentCommunication->fieldvalue = $parent_communication;
            $existingParentCommunication->save();
        } else {
            $general_data->fieldname = 'parent_communication';
            $general_data->fieldvalue = $parent_communication;
            $general_data->sub_institute_id = $sub_institute_id;
            $general_data->type = 'hrms';
            $general_data->save();
        }

        if ($multi_login !== "No") {
            $multi_login = 'Yes';
        }
        $existingmulti_login = general_dataModel::where('fieldname', 'multi_login')
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $general_data = new general_dataModel();

        if ($existingmulti_login) {
            $existingmulti_login->fieldvalue = $multi_login;
            $existingmulti_login->save();
        } else {
            $general_data->fieldname = 'multi_login';
            $general_data->fieldvalue = $multi_login;
            $general_data->sub_institute_id = $sub_institute_id;
            $general_data->type = 'hrms';
            $general_data->save();
        }
        // get_timetable_teacher
        $existingTimetableTeacher = general_dataModel::where('fieldname', 'timetable_teacher')
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $general_data = new general_dataModel();

        if ($existingTimetableTeacher) {
            $existingTimetableTeacher->fieldvalue = $timetable_teacher;
            $existingTimetableTeacher->save();
        } else {
            $general_data->fieldname = 'timetable_teacher';
            $general_data->fieldvalue = ($timetable_teacher == 'Yes') ? $timetable_teacher : 'No';
            $general_data->sub_institute_id = $sub_institute_id;
            $general_data->type = 'hrms';
            $general_data->save();
        }

        // timetable AI
        // get_timetable_teacher
        $existingTimetableTeacher = general_dataModel::where('fieldname', 'timetable_ai')
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $general_data = new general_dataModel();

        if ($existingTimetableTeacher) {
            $existingTimetableTeacher->fieldvalue = $request->timetable_ai;
            $existingTimetableTeacher->save();
        } else {
            $general_data->fieldname = 'timetable_ai';
            $general_data->fieldvalue = $request->timetable_ai;
            $general_data->sub_institute_id = $sub_institute_id;
            $general_data->type = 'hrms';
            $general_data->save();
        }

        // Fees Bulk Discount
        $existingTimetableTeacher = general_dataModel::where('fieldname', 'fees_bulk_discount')
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $general_data = new general_dataModel();

        if ($existingTimetableTeacher) {
            $existingTimetableTeacher->fieldvalue = $bulkDiscount;
            $existingTimetableTeacher->extra_field1 = $bulkDiscountAmt;
            $existingTimetableTeacher->save();
        } else {
            $general_data->fieldname = 'fees_bulk_discount';
            $general_data->fieldvalue = $bulkDiscount;
            $general_data->extra_field1 = $bulkDiscountAmt;
            $general_data->sub_institute_id = $sub_institute_id;
            $general_data->type = 'hrms';
            $general_data->save();
        }

        // Fees Bulk Discount
        $existingTimetableTeacher = general_dataModel::where('fieldname', 'fees_bulk_discount')
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $general_data = new general_dataModel();

        if ($existingTimetableTeacher) {
            $existingTimetableTeacher->fieldvalue = $bulkDiscount;
            $existingTimetableTeacher->extra_field1 = $bulkDiscountAmt;
            $existingTimetableTeacher->save();
        } else {
            $general_data->fieldname = 'fees_bulk_discount';
            $general_data->fieldvalue = $bulkDiscount;
            $general_data->extra_field1 = $bulkDiscountAmt;
            $general_data->sub_institute_id = $sub_institute_id;
            $general_data->type = 'hrms';
            $general_data->save();
        }

        // Student Name
        $existingTimetableTeacher = general_dataModel::where('fieldname', 'student_name')
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $general_data = new general_dataModel();

        if ($existingTimetableTeacher) {
            $existingTimetableTeacher->fieldvalue = $studentName;
            $existingTimetableTeacher->extra_field1 = null;
            $existingTimetableTeacher->save();
        } else {
            $general_data->fieldname = 'student_name';
            $general_data->fieldvalue = $studentName;
            $general_data->extra_field1 = null;
            $general_data->sub_institute_id = $sub_institute_id;
            $general_data->type = 'hrms';
            $general_data->save();
        }

        // Allow previous year admission
        $existingTimetableTeacher = general_dataModel::where('fieldname', 'previous_year_admission')
            ->where('sub_institute_id', $sub_institute_id)
            ->first();
        $general_data = new general_dataModel();

        if ($existingTimetableTeacher) {
            $existingTimetableTeacher->fieldvalue = $previousAdmission;
            $existingTimetableTeacher->extra_field1 = null;
            $existingTimetableTeacher->save();
        } else {
            $general_data->fieldname = 'previous_year_admission';
            $general_data->fieldvalue = $previousAdmission;
            $general_data->extra_field1 = null;
            $general_data->sub_institute_id = $sub_institute_id;
            $general_data->type = 'hrms';
            $general_data->save();
        }

        if ($sat_late_day !== null) {
            $existingsat_late_day = general_dataModel::where('fieldname', 'sat_late_day')
                ->where('sub_institute_id', $sub_institute_id)
                ->first();

            if ($existingsat_late_day) {
                // If exists, update the record
                $existingsat_late_day->fieldvalue = $sat_late_day;
                $existingsat_late_day->save();
            } else {
                // If not exists, insert a new record
                $general_data = new general_dataModel();
                $general_data->fieldname = 'sat_late_day';
                $general_data->fieldvalue = $sat_late_day ?? 0;
                $general_data->sub_institute_id = $sub_institute_id;
                $general_data->type = 'hrms';
                $general_data->save();
            }
        }

        $res['status_code'] = 1;
        $res['message'] = "General setting information add/updated successfully";

        return is_mobile($type, "hrms_general_setting.index", $res, "redirect");
    }

    public function earlyGoingHrmsAttendanceReportIndex(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
        $employee_id = $request->get('employee_id');
        $department_id = $request->get('department_id');

        $date_formatted = Carbon::now()->format('Y-m-d');

        $departments = hrmsDepartmentModel::where('status', true)->pluck('department', 'id');

        $res['employee_id'] = $employee_id;
        $res['department_id'] = $department_id;
        $res['date_formatted'] = $date_formatted;
        $res['departments'] = $departments;

        // return view('HRMS.hrms_attendance_report.early_going_report', compact('date_formatted', 'departments', 'employee_id', 'department_id'));
        return is_mobile($type, "HRMS/hrms_attendance_report/early_going_report", $res, "view");
    }

    public function earlyGoingHrmsAttendanceReport(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
            
        $department_id = ($request->department_id != 0) ? implode(',', $request->department_id) : 0;
        // F-162. This read `employee_id`. Nothing sends that: the frontend sends
        // `emp_id[]` (services/hrms/index.ts:369) and the Blade branch below
        // reads `emp_id` too. So under type=API $employee_id was ALWAYS 0 and
        // the employee filter on this report was silently ignored - the report
        // answered for the whole department however the user narrowed it.
        //
        // `emp_id` first because that is what every caller actually sends;
        // `employee_id` still honoured so that any caller outside this repo
        // which did send it keeps working.
        $emp_param = $request->emp_id ?? $request->employee_id;
        $employee_id = ($emp_param != 0) ? implode(',', (array) $emp_param) : 0;
        }
        else{

        $department_id = ($request->department_id != 0) ? implode(',', $request->department_id) : 0;
        $employee_id = ($request->emp_id != 0) ? implode(',', (array) $request->emp_id) : 0;
        }
       
        // echo "<pre>";print_r($request->all());exit; 

        $date = $request->date;

        $date_formatted = Carbon::createFromFormat('Y-m-d', $date)->format('Y-m-d');
        $timestamp = strtotime($date_formatted);
        $day = date('D', $timestamp);

        $departments = hrmsDepartmentModel::where('status', true)->where('sub_institute_id',$sub_institute_id)->pluck('department', 'id');

        $employeeDep = DB::table('tbluser')->where('sub_institute_id', $sub_institute_id)->when($department_id != 0, function ($q) use ($department_id) {
            $q->whereRaw('department_id in (' . $department_id . ')');
        })->where('status', 1)->selectRaw('GROUP_CONCAT(DISTINCT id) as user_id')->groupBy('sub_institute_id')->first();
        // echo "<pre>";print_r($departments);exit;  

        $hrmsList = HrmsAttendance::join('tbluser as u', 'u.id', '=', 'hrms_attendances.user_id')->where('hrms_attendances.sub_institute_id', $sub_institute_id);

        if ($employee_id != 0) {
            // F-161. `echo $employee_id;` stood here - left-over debugging. It
            // wrote the id into the response body BEFORE is_mobile() returned the
            // JSON, so the body was `12{"employees":...}` and response.json()
            // threw a SyntaxError on the client. Because the Attendance Report
            // loads its four datasets in one Promise.all whose catch clears all
            // four, selecting any single employee blanked the entire screen -
            // KPIs, charts, table and highlights - while three of the four
            // endpoints had answered perfectly.
            $hrmsList = $hrmsList->when(isset($employee_id), function ($q) use ($employee_id) {
                $q->whereRaw('user_id in (' . $employee_id . ')');
            });
        } else if ($department_id != 0) {

            $hrmsList = $hrmsList->when(isset($employeeDep->user_id), function ($q) use ($employeeDep) {
                $q->whereRaw('user_id in (' . $employeeDep->user_id . ')');
            });
        }

        $hrmsList = $hrmsList->where('day', $date_formatted)->whereNotNull('punchout_time')->get();
        // echo "<pre>";print_r($hrmsList);exit;
        /*
         * Left before the end of the day. Two faults are fixed here (Shift / Attendance / Schedule merge):
         *   - it was only ever evaluated on a day the person is NOT rostered to work (`flag == 0`), so nobody who was supposed to be at work could appear on it;
         *   - on a Thursday it reported SATURDAY's end time as the expected one (the comparison used Thursday's, the number shown was Saturday's).
         * Now a person rostered for the day (flag 1) who punched out before that weekday's end time is early, and the end time shown is that weekday's own. Compared to
         * the minute, as every other attendance screen does.
         */
        $weekdayOf = ['Mon' => 'monday', 'Tue' => 'tuesday', 'Wed' => 'wednesday', 'Thu' => 'thursday', 'Fri' => 'friday', 'Sat' => 'saturday', 'Sun' => 'sunday'];
        $hrmsList = $hrmsList->map(function ($e) use ($day, $weekdayOf) {
            $weekday = $weekdayOf[$day] ?? null;
            $user = $e->getUser;

            if ($weekday !== null && $user && (int) ($user[$weekday] ?? 0) === 1) {
                $expected = $user[$weekday . '_out_date'] ?? null;

                if ($expected && substr((string) $expected, 0, 5) > date('H:i', strtotime($e->punchout_time))) {
                    $e['is_late'] = 1;
                    $e['expected_time'] = $expected;
                }
            }

            return $e;
        });
        $res['employees'] = $employeeDep;
        $res['date_formatted'] = $date_formatted;
        $res['hrmsList'] = $hrmsList;
        // $res['employee_id'] = $employee_id;
        // $res['selEmp'] = $request->emp_id;
        // $res['department_id'] = $request->department_id;
        $res['departments'] = $departments;

        //return view('HRMS.hrms_attendance_report.early_going_report', compact('employees', 'employee_id', 'date_formatted', 'hrmsList', 'type', 'departments', 'department_id'));
        return is_mobile($type, "HRMS/hrms_attendance_report/early_going_report", $res, "view");
    }

    public function departmentAttendanceReport(Request $request)
    {
        
        $type = $request->type;
        $res = session()->get('data');
        $sub_institute_id = session()->get('sub_institute_id');
        $start_date = now()->startOfMonth();
        $res['start_date'] = $start_date->format('Y-m-d');
        $res['end_date'] = now();

        $res['department'] = DB::table('hrms_departments')->where('sub_institute_id', $sub_institute_id)->where('status', 1)->whereNull('deleted_at')->pluck('department', 'id');

        return is_mobile($type, "HRMS/hrms_attendance_report/departmentwiseReport", $res, "view");
    }

    public function departmentAttendanceReportCreate(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
        
        if (in_array($type, ['API', 'JSON'])) {
            $sub_institute_id = $this->apiTenantId($request);
        }
        $res['selDepartments'] = $department_ids = $request->department_id;
        $res['emp_id'] = $emp_id = $request->emp_id ?? $request->employee_id;
        $res['selectedFromDate'] = $from_date = $request->from_date;
        $res['selectedToDate'] = $to_date = $request->to_date;

        $empData = DB::table('tbluser as tu')
            ->join('tbluserprofilemaster as upm', 'upm.id', '=', 'tu.user_profile_id')
            ->leftJoin('hrms_attendances as ha', function ($join) use ($from_date, $to_date, $sub_institute_id) {
                $join->on('tu.id', '=', 'ha.user_id')->whereBetween('ha.day', [$from_date, $to_date])->where(['ha.sub_institute_id' => $sub_institute_id, "ha.status" => 1]);
            })
            // Master Setup, Track 1c: an organisation whose leave engine is on also counts its unpaid leave (`approved_lwp`) as leave; every other organisation: approved leave only, as ever.
            ->leftJoin('hrms_emp_leaves as hel', function ($join) use ($from_date, $to_date, $sub_institute_id) {
                $join->on('hel.user_id', '=', 'ha.user_id')->where('hel.from_date', '>=', $from_date)->where('hel.to_date', '<=', $to_date)->where('hel.sub_institute_id', $sub_institute_id)
                    ->when(\App\Services\Leave\Policy\LeaveEngineSwitch::isOn((int) $sub_institute_id), fn ($j) => $j->whereIn('hel.status', ['approved', 'approved_lwp']), fn ($j) => $j->where('hel.status', 'approved'));
            })
            ->join('hrms_departments as hd', 'tu.department_id', '=', 'hd.id')
            /*
             * '>=' and '<=', not '=>'. '=>' is not a SQL operator, and Laravel
             * does not reject it - Builder::where() sees an unknown operator and
             * rewrites the clause as `hh.from_date = '=>'`, binding the operator
             * itself as the value:
             *
             *   where `from_date` = ?   bindings: ["=>"]
             *
             * No error, no warning, and a condition that can never be true. So
             * the holiday join has never matched a single row, total_holidays
             * has always been 0, and working days have always been overstated by
             * however many holidays fell in the period.
             *
             * The direction is the pair the author meant: a holiday counts when
             * it falls wholly inside the reported range.
             */
            ->leftJoin('hrms_holidays as hh', function ($join) use ($from_date, $to_date, $sub_institute_id) {
                $join->on('hh.department', '=', 'hd.id')->where('hh.from_date', '>=', $from_date)->where('hh.to_date', '<=', $to_date)->where(['hh.sub_institute_id' => $sub_institute_id]);
            })
            ->selectRaw('tu.id as user_id, tu.employee_no, CONCAT_WS(" ", COALESCE(tu.first_name, "-"), COALESCE(tu.middle_name, "-"),COALESCE(tu.last_name, "-")) as full_name, tu.sub_institute_id, IFNULL(upm.name, "-") as user_profile, hd.department, COUNT(DISTINCT ha.id) as total_att_day, GROUP_CONCAT(DISTINCT ha.id) as worked_days, COUNT(DISTINCT hel.id) as total_ab_day, GROUP_CONCAT(DISTINCT hel.id) as ab_days, COUNT(DISTINCT hh.id) as total_holidays, GROUP_CONCAT(DISTINCT hh.id) as holidays,GROUP_CONCAT(DISTINCT hd.id) as department_id')
            ->where('tu.sub_institute_id', $sub_institute_id)
            ->when($department_ids != 0, function ($q) use ($department_ids) {
                $q->whereRaw('tu.department_id in (' . implode(',', $department_ids) . ')');
            })
            ->where('tu.status', 1)
            ->when($emp_id != 0, function ($q) use ($emp_id) {
                $q->where('tu.id', $emp_id);
            })
            ->orderBy('tu.first_name')
            ->groupBy('tu.id')->get()->toArray();

        // THE WEEKLY OFF OF EACH PERSON COMES FROM THE ONE WORKING-DAYS SERVICE payroll and the Attendance grid read (S2, the owner's yes, 30 Dec 2026): a five-day person's Saturday is a
        // weekly off here too, not an absent day, and the "Week Off" column agrees with payroll. A person with no roster keeps Sunday, so nobody who worked Monday to Saturday changes.
        // A range the service refuses (not two dates, or longer than it takes) keeps the old Sunday count.
        $calendars = [];
        try {
            $calendars = \App\Services\Attendance\WorkingDays::forUsers((int) $sub_institute_id, array_map(fn ($row) => (int) $row->user_id, $empData), (string) $from_date, (string) $to_date);
        } catch (\InvalidArgumentException $e) {
            $calendars = [];
        }

        $newEmpData = [];
        foreach ($empData as $key => $value) {
            $newEmpData[] = $value;
            // add half days
            $ab = $value->ab_days ?? 0;
            $totAb = $value->total_ab_day ?? 0;
            $getHlafDays = DB::table('hrms_emp_leaves')->whereRaw('id in (' . $ab . ')')->where('day_type', '0.5')->count();
            $newEmpData[$key]->half_day = $getHlafDays ?? 0;
            // add late comes 
            $wkDay = $value->worked_days ?? 0;
            $getPunchTime = DB::table('hrms_attendances')->whereRaw('id in (' . $wkDay . ')')->get()->toArray();
            // get user working time 
            $late = 0;
            $lateArr = $punchDates = [];
            foreach ($getPunchTime as $punchkey => $punchvalue) {
                $dayOfWeek = Carbon::parse($punchvalue->day)->dayOfWeek;
                $dayName = strtolower(Carbon::parse($punchvalue->day)->format('l'));

                $getUserInTime = DB::table('tbluser')->where('id', $value->user_id)->value($dayName . '_in_date') ?? 0;
                $punchInTime = Carbon::parse($punchvalue->punchin_time)->toTimeString();

                $punchDates[] = $punchvalue->day;

                if (isset($getUserInTime) && $getUserInTime != 0) {

                    $punchInTimeCarbon = Carbon::createFromFormat('H:i:s', $punchInTime);
                    $getUserInTimeCarbon = Carbon::createFromFormat('H:i:s', $getUserInTime);

                    if ($punchInTimeCarbon > $getUserInTimeCarbon) {
                        $late++;
                        $lateArr[] = $punchvalue->id;
                    }
                }
            }
            // exit;
            $newEmpData[$key]->late = $late;
            $newEmpData[$key]->lateAtt = $lateArr;

            // week off days sunday 
            $startDate = Carbon::parse($from_date);
            $endDate = Carbon::parse($to_date);

            $countSundays = $totalDays = $attAb = 0;
            $ownCalendar = $calendars[(int) $value->user_id] ?? null;
            $weeklyOff = $ownCalendar !== null ? array_flip($ownCalendar->weekOffFlagDates()) : null;

            for ($date = $startDate; $date->lte($endDate); $date->addDay()) {
                $totalDays++;

                // `$countSundays` is the weekly off of the person's own week now (Sundays only for a person without a roster, and for the old fallback)
                if ($weeklyOff !== null ? isset($weeklyOff[$date->format('Y-m-d')]) : $date->isSunday()) {
                    $countSundays++;
                } else {
                    // Check if the current date is in $punchDates
                    $found = false;
                    foreach ($punchDates as $punchDate) {
                        if ($date->isSameDay($punchDate)) {
                            $found = true;
                            break;
                        }
                    }

                    if (!$found) {
                        $attAb++;
                    }
                }
            }
            /*
             * total_holidays (a COUNT), not holidays (a GROUP_CONCAT).
             *
             * `holidays` is GROUP_CONCAT(DISTINCT hh.id) - a string of ids like
             * "12,45,7". Subtracting it from a day count made PHP cast it to an
             * int, which takes the digits up to the first comma: that expression
             * removed 12 days for three holidays, and would remove 4 days for a
             * single holiday whose id happened to be 4. The count sitting right
             * beside it in the same select is what was wanted.
             */
            $holidays = (int) ($value->total_holidays ?? 0);
            $newEmpData[$key]->weekday_off = $countSundays;
            $newEmpData[$key]->totalDays = $totalDays;
            $newEmpData[$key]->workingDays = max(0, $totalDays - $countSundays - $holidays);
            $newEmpData[$key]->total_ab_day = ($totAb + $attAb);
        }

        if (!empty($newEmpData)) {
            $res['status_code'] = 1;
            $res['message'] = "Success";
        } else {
            $res['status_code'] = 0;
            $res['message'] = "No Employee Found";
        }

        $res['empData'] = $newEmpData;
        // echo "<pre>";print_r($newEmpData);exit;

        return is_mobile($type, "department_attendance_report.index", $res);
    }

    public function getHolidays(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        return  $request;
        
    }

    public function getPresentDays(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
    }

    public function getAbsentDays(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
    }

    public function getHalfDays(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
    }
    // multi Employee Attendance Report
    public function multipleAttendanceReportIndex(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
    }

    public function multipleAttendanceReportCreate(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        

        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');
        $userId = session()->get('user_id');
        $userProfileName = session()->get('user_profile_name');
        if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
                'syear' => 'required',
                'user_id'=>'required',
                'user_profile_name'=>'required',
                'employee_id'=>'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
            $syear = $request->get('syear');
            $userId = $request->get('user_id');
            $userProfileName = $request->get('user_profile_name');
            $department_id = $request->has('department_id') && !empty($request->department_id) ? implode(',',$request->department_id) : 0;
            $employee_id = implode(',',$request->employee_id);
        }else{
        $department_id = ($request->department_id != 0) ? implode(',', $request->department_id) : 0;
        $employee_id = ($request->emp_id != 0) ? implode(',', $request->emp_id) : 0;
        }
        $from_date = $request->from_date;
        $to_date = $request->to_date;
        $currentMonth = '';

        // sub cordinates 02-08-2024
        $SubCordinates = [];
        $profileArr = ["ADMIN", "SUPER ADMIN", "SCHOOL ADMIN", "ASSISTANT ADMIN"];
        if ($employee_id == 0 && !in_array($userProfileName, $profileArr)) {
            $SubCordinates = getSubCordinates($sub_institute_id, $userId);
            if (!empty($SubCordinates)) {
                $employee_id = implode(',', $SubCordinates);
            }
        }
        // echo "<pre>"; print_r($SubCordinates);exit;
        // end  02-08-2024
        $from_date_formatted = (isset($from_date)) ? Carbon::createFromFormat('Y-m-d', $from_date)->format('Y-m-d') : date('Y-m-d');
        $to_date_formatted = (isset($to_date)) ? Carbon::createFromFormat('Y-m-d', $to_date)->format('Y-m-d') : date('Y-m-d');
        // echo $from_date_formatted;exit;
        // DB::enableQueryLog();
        $hrmsAtt = DB::table('hrms_attendances as ha')
            ->join('tbluser as u', function ($join) use ($sub_institute_id) {
                $join->on('u.id', '=', 'ha.user_id')->where(['u.sub_institute_id' => $sub_institute_id, 'u.status' => 1]);
            })
            ->leftJoin('hrms_departments as hd', function ($join) use ($sub_institute_id) {
                $join->on('hd.id', '=', 'u.department_id')->where('hd.status', 1)->where('hd.sub_institute_id', $sub_institute_id);
            })
            ->where(['ha.sub_institute_id' => $sub_institute_id, 'ha.status' => 1])
            ->whereBetween('day', [$from_date_formatted, $to_date_formatted])
            ->when($department_id != 0, function ($query) use ($department_id) {
                $query->whereRaw('u.department_id in (' . $department_id . ')');
            })
            ->when($employee_id != 0, function ($query) use ($employee_id) {
                $query->whereRaw('u.id in (' . $employee_id . ')');
            })
            ->selectRaw("ha.*,u.id AS empId,CONCAT_WS(' ',COALESCE(u.first_name,'-'),COALESCE(u.middle_name,'-'),COALESCE(u.last_name,'-')) AS full_name,COALESCE(hd.department,'-') AS depName,u.monday,u.tuesday,u.wednesday,u.thursday,u.friday,u.saturday,u.sunday,u.monday_in_date,u.tuesday_in_date,u.wednesday_in_date,u.thursday_in_date,u.friday_in_date,u.saturday_in_date,u.sunday_in_date,u.monday_out_date,u.tuesday_out_date,u.wednesday_out_date,u.thursday_out_date,u.friday_out_date,u.saturday_out_date,u.sunday_out_date")
            ->groupBy('ha.id')
            ->orderBy('ha.day')
            ->orderBy('u.first_name')
            ->get()->toArray();
        // dd(DB::getQueryLog($hrmsAtt));exit;

        $get_hrms_emp_leaves = DB::table('hrms_emp_leaves as hel')
            ->join('tbluser as u', 'u.id', '=', 'hel.user_id')
            ->join('hrms_leave_types as hlt', 'hlt.id', '=', 'hel.leave_type_id')
            ->selectRaw("hel.*, hlt.*, u.*, CONCAT_WS(' ',COALESCE(u.first_name,'-'),COALESCE(u.middle_name,'-'),COALESCE(u.last_name,'-')) AS employee_name ,hel.leave_type_id as leave_id")
            ->where('hel.sub_institute_id', $sub_institute_id)
            ->where('hel.from_date', '>=', $from_date_formatted)
            ->where('hel.to_date', '<=', $to_date_formatted)
            // ->where('hel.user_id', $employee_id)
            ->when($employee_id != 0, function ($query) use ($employee_id) {
                $query->whereRaw('hel.user_id in (' . $employee_id . ')');
            })
            ->where('u.status', 1)  // 23-04-24 by uma
            ->get()->toArray();
        // echo "<pre>";print_r($get_hrms_emp_leaves);exit;

        $get_hrms_holidays = DB::table('hrms_holidays')
            ->where('sub_institute_id', $sub_institute_id)
            ->where('from_date', '>=', $from_date_formatted)
            ->where('to_date', '<=', $to_date_formatted)
            ->get()->toArray();

        $newHrmsAtt = [];
        // echo "<pre>";print_r($hrmsAtt);exit;
        // Lateness by the one rule: each punch against the week that person was on THAT day (Shift / Attendance / Schedule merge).
        $lateTimeline = \App\Services\Attendance\RosterTimeline::load(
            (int) $sub_institute_id,
            array_values(array_unique(array_map(fn ($row) => (int) $row->empId, $hrmsAtt))),
            $from_date_formatted,
            $to_date_formatted
        );
        foreach ($hrmsAtt as $key => $value) {
            $newHrmsAtt[$value->empId][$value->day] = $value;

            $hrms_date = $value->day;
            $hrms_date = Carbon::createFromFormat('Y-m-d', $hrms_date);

            $day_name = lcfirst($hrms_date->format('l'));

            $punchin_time = $value->punchin_time;
            if (!is_null($punchin_time)) {
                $punchin_time = Carbon::createFromFormat('Y-m-d H:i:s', $punchin_time);
                $punchin_time = strtolower($punchin_time->format('H:i:s'));
            } else {
                $punchin_time = 'null'; // Or handle as needed
            }

            $punchout_time = $value->punchout_time;
            if (!is_null($punchout_time)) {
                $punchout_time = Carbon::createFromFormat('Y-m-d H:i:s', $punchout_time);
                $punchout_time = strtolower($punchout_time->format('H:i:s'));
            } else {
                $punchout_time = 'null'; // Or handle as needed
            }
            $newHrmsAtt[$value->empId][$value->day]->att_id = $value->id;
            $newHrmsAtt[$value->empId][$value->day]->att_punch_in = $punchin_time;
            $newHrmsAtt[$value->empId][$value->day]->att_punch_out = $punchout_time;

            $newHrmsAtt[$value->empId][$value->day]->day_name = $day_name;
            $user_day_in = $day_name . '_in_date';
            $newHrmsAtt[$value->empId][$value->day]->in_time = $value->$user_day_in;

            $user_day_out = $day_name . '_out_date';
            $newHrmsAtt[$value->empId][$value->day]->out_time = $value->$user_day_out;

            // L-6: this compared the punch time with the COLUMN NAME ('monday_in_date'), a text comparison that was true only when the punch time was the literal 'null'.
            $newHrmsAtt[$value->empId][$value->day]->is_late = $lateTimeline->evaluate(
                (int) $value->empId,
                (string) $value->day,
                $value->punchin_time ? (string) $value->punchin_time : null,
                $value->punchout_time ? (string) $value->punchout_time : null
            )['is_late'] ? 1 : 0;
        }
        $empLeaves = $empHolidays = [];
        foreach ($get_hrms_emp_leaves as $value) {
            $empLeaves[$value->user_id][$value->from_date][] = (array) $value;
        }

        foreach ($get_hrms_holidays as $value) {
            $depExplode = explode(',', $value->department);
            foreach ($depExplode as $key => $values) {
                $empHolidays[$values][$value->from_date][] = (array) $value;
            }
        }
        //    echo "<pre>";print_r($empHolidays);exit;
        $getUsers = DB::table('tbluser as u')->leftJoin('hrms_departments as hd', function ($join) use ($sub_institute_id) {
            $join->on('hd.id', '=', 'u.department_id')->where('hd.status', 1)->where('hd.sub_institute_id', $sub_institute_id);
        })
            ->selectRaw("u.*,CONCAT_WS(' ',COALESCE(u.first_name,'-'),COALESCE(u.middle_name,'-'),COALESCE(u.last_name,'-')) AS full_name,COALESCE(hd.department,'-') AS depName")
            ->where(['u.sub_institute_id' => $sub_institute_id, 'u.status' => 1])
            ->when($department_id != 0, function ($query) use ($department_id) {
                $query->whereRaw('u.department_id in (' . $department_id . ')');
            })
            ->when($employee_id != 0, function ($query) use ($employee_id) {
                $query->whereRaw('u.id in (' . $employee_id . ')');
            })
            ->groupBy('u.id')->orderBy('u.first_name')->get()->toArray();

        // echo "<pre>";print_r($getUsers);exit;

        $report_data = [];
        foreach ($getUsers as $key => $value) {
            $i = 0;
            $from_date_new = $from_date_formatted;
            while (strtotime($from_date_new) <= strtotime($to_date_formatted)) {
                $i++;
                if (isset($newHrmsAtt[$value->id]) && array_key_exists($from_date_new, $newHrmsAtt[$value->id])) {
                    $report_data[$from_date_new][$value->id] = (array) $newHrmsAtt[$value->id][$from_date_new];
                } else {
                    $report_data[$from_date_new][$value->id] = (array) $value;
                }
                if (isset($empLeaves[$value->id]) && array_key_exists($from_date_new, $empLeaves[$value->id])) {
                    $report_data[$from_date_new][$value->id]['leave'] = $empLeaves[$value->id][$from_date_new];
                }
                if (isset($empHolidays[$value->department_id]) && array_key_exists($from_date_new, $empHolidays[$value->department_id])) {
                    $report_data[$from_date_new][$value->id]['holiday'] = $empHolidays[$value->department_id][$from_date_new];
                }
                $from_date_new = date("Y-m-d", strtotime("+1 day", strtotime($from_date_new)));
            }
        }

        $res['users'] = $getUsers;
        $res['allData'] = $report_data;
        $res['leaveData'] = $empLeaves;
        $res['holidayData'] = $empHolidays;
        $res['from_date'] = $request->from_date;
        $res['to_date'] = $request->to_date;
        $res['selEmp'] = $request->emp_id;
        $res['selDept'] = $request->department_id;
        // echo "<pre>";print_r($report_data);exit;
        return is_mobile($type, "HRMS.hrms_attendance_report.multiEmpAttendanceReport", $res, 'view');
    }

    public function getAttandanceData(Request $request)
    {

        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
       
       
    }

    // for employees day wise Attendance A/P/L/H 02-09-2024
    public function DaywiseAttendanceReportIndex(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
           }

    public function DaywiseAttendanceportCreate(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
        

        $get_hrms_holidays = DB::table('hrms_holidays')
            ->where('sub_institute_id', $sub_institute_id)
            ->whereBetween('from_date', [$from_date, $to_date])
            ->oRwhereBetween('to_date', [$from_date, $to_date])
            ->get()->toArray();
        $holidays = [];
        foreach ($get_hrms_holidays as $key => $value) {
            $hfrom_date = $value->from_date;
            $ht_date = $value->to_date;
            while (strtotime($hfrom_date) <= strtotime($ht_date)) {
                $holidays[] = $hfrom_date;
                $hfrom_date = date("Y-m-d", strtotime("+1 day", strtotime($hfrom_date)));
            }
        }
        // echo "<pre>";print_r($employee_id);exit;
        $getLeave = DB::table('hrms_emp_leaves')->where('sub_institute_id', $sub_institute_id)
            ->whereBetween('from_date', [$from_date, $to_date])
            ->oRwhereBetween('to_date', [$from_date, $to_date])
            ->when($employee_id != '', function ($q) use ($employee_id) {
                $q->whereRaw('user_id IN (' . $employee_id . ')');
            })
            ->get()->toArray();
        $leaveUsers = [];

        foreach ($getLeave as $key => $value) {
            $leaveDates = $value->from_date;
            while (strtotime($leaveDates) <= strtotime($value->to_date)) {
                $leaveUsers[$value->user_id][$leaveDates] = $value;
                $leaveDates = date("Y-m-d", strtotime("+1 day", strtotime($leaveDates)));
            }
        }
        // echo "<pre>";print_r($leaveUsers);exit; 
        $selDates = $selDays = [];
        foreach ($getUsers as $key => $value) {
            $attData = [];
            $from_date_new = $from_date;
            while (strtotime($from_date_new) <= strtotime($to_date)) {
                $date = Carbon::createFromFormat('Y-m-d', $from_date_new);
                $dayName = strtolower($date->format('l'));

                $inDay = $dayName . '_in_date';
                $outDay = $dayName . '_out_date';
                $userPunchIn = Carbon::parse($value[$inDay])->format('H:i:S');
                $userPunchOut = Carbon::parse($value[$outDay])->format('H:i:s');
                $att = DB::table('hrms_attendances')->where(['sub_institute_id' => $sub_institute_id, 'user_id' => $value['id']])->where('day', $from_date_new)->first();
                // echo "<pre>";print_r($value['id']);
                $thisDate = Carbon::parse($from_date_new);
                if ($att) {
                    $attPunchIn = Carbon::parse($att->punchin_time)->format('H:i:s');
                    $attPunchOut = Carbon::parse($att->punchout_time)->format('H:i:s');

                    $attData[$value['id']][$from_date_new] = "P";
                    // late Come or half day  leave
                    if ($userPunchIn < $attPunchIn && $attPunchIn != null && $attPunchIn != '') {
                        if (isset($leaveUsers[$value['id']][$from_date_new])) {
                            if ($leaveUsers[$value['id']][$from_date_new]->day_type == "0.5") {
                                $attData[$value['id']][$from_date_new] = "HD";
                            } else {
                                $attData[$value['id']][$from_date_new] = "LT";
                            }
                        } else {
                            $attData[$value['id']][$from_date_new] = "LT";
                        }
                    }
                    // early going 
                    if ($userPunchOut > $attPunchOut && $attPunchOut != null && $attPunchOut != '') {
                        $attData[$value['id']][$from_date_new] = "ED";
                    }
                } else if (isset($leaveUsers[$value['id']][$from_date_new])) {
                    if ($leaveUsers[$value['id']][$from_date_new]->day_type == "0.5") {
                        $attData[$value['id']][$from_date_new] = "HD";
                    } else {
                        $attData[$value['id']][$from_date_new] = "A";
                    }
                } else if (in_array($from_date_new, $holidays)  && !in_array($from_date_new, $attData)) {
                    $attData[$value['id']][$from_date_new] = "-";
                } else if ($thisDate->isSunday() && !in_array($from_date_new, $attData)) {
                    $attData[$value['id']][$from_date_new] = "Sun";
                } else {
                    $attData[$value['id']][$from_date_new] = "N/A";
                }
                // fill array in user Data
                if (!in_array($from_date_new, $selDates)) {
                    $selDates[$from_date_new] = carbon::parse($from_date_new)->format('d-m-Y');
                }
                if (!in_array($from_date_new, $selDays)) {
                    $selDays[$from_date_new] = carbon::parse($from_date_new)->format('l');
                }
                $from_date_new = date("Y-m-d", strtotime("+1 day", strtotime($from_date_new)));
            }

            $getUsers[$key]['attData'] = $attData;
        }
        $res['selDates'] = $selDates;
        $res['selDays'] = $selDays;
        $res['attDetails'] = $getUsers;
        // echo "<pre>";print_r($res['attDetails']);
        // exit;
        return is_mobile($type, "HRMS.hrms_attendance_report.daywiseAttendanceReport", $res, 'view');
    }

    public function edit(Request $request,$id)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
    }

    public function update(Request $request, $id)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
    }

    public function destroy(Request $request, $id)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
    }

    public function updateUserAttendance(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            $token = $request->input('token');  // get token from input field 'token'

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->apiTenantId($request);
        }
        
        // echo "<pre>";print_r($request->all());exit;
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
        $user_id = session()->get('user_id');
        if ($type == "API") {
            $token = $request->input('token');  // get token from input field 'token'

            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessToken::findToken($token);

            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            $sub_institute_id = $this->apiTenantId($request);
            $user_id = $request->get('user_id');
            // $photo_out = $request->input('photo_out');

            $photo_out = null;

            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required|numeric',
                'user_id' => 'required|numeric',
                'formType' => 'required|in:add,update,delete',
            ]);

            if ($validator->fails()) {
                $res['status'] = 0;
                $res['message'] = $validator->messages()->first();
                return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
            }
        }
        $res['status_code'] = 0;
        $res['message'] = "Failed to Update";
        $i = 0;
        if ($request->has('deleteAtt') && !empty($request->deleteAtt) && $request->formType == "delete") {
            foreach ($request->deleteAtt as $attId => $value) {
                $this->destroy($request, $attId);
            }
            $res['status_code'] = 1;
            $res['message'] = "Deleted Successfully";
        } elseif ($request->has('in_time') && !empty($request->in_time) && $request->formType == "update") {
            foreach ($request->in_time as $attDate => $inTimeData) {
                foreach ($inTimeData as $empId => $inTime) {
                    try {
                        // echo "<pre>";print_r($empId);exit;
                        $punchin_time = Carbon::parse($inTime);

                        $updateArr = [
                            'punchin_time' => Carbon::parse($attDate . ' ' . $punchin_time->format('H:i:s'))->format('Y-m-d H:i:s'),
                            'in_note' => 1,
                        ];

                        // Check if out_time exists and is valid
                        if (isset($request->out_time[$attDate][$empId])) {
                                            //  echo $empId."<pre>";print_r($updateArr);exit;

                           
                                $outTime = $request->out_time[$attDate][$empId];

                                $punchout_time = Carbon::parse($outTime);
                                $punchin_time = Carbon::parse($punchin_time);

                                // $min = $punchout_time->diffInMinutes($punchin_time);
                                // $diff = date('H:i', mktime(0, $min));
                                $min = $punchout_time->diffInMinutes($punchin_time, true);
                                // Convert minutes into H:i format
                                $hours   = floor($min / 60);

                                $minutes = $min % 60;

                                $formattedDiff = sprintf('%02d:%02d', $hours, $minutes);

                                $updateArr['punchout_time'] = Carbon::parse($attDate . ' ' . $punchout_time->format('H:i:s'))->format('Y-m-d H:i:s');
                                $updateArr['out_note'] = 1;
                                $updateArr['timestamp_diff'] = $formattedDiff;
                                $updateArr['updated_at'] = now();
                                $updateArr['updated_by'] = $user_id;

                           
                        }

                        $exists = DB::table('hrms_attendances')
                            ->where([
                                'day' => $attDate,
                                'user_id' => $empId,
                            ])
                            ->exists();

                        if ($exists) {
                            DB::table('hrms_attendances')
                                ->where([
                                    'day' => $attDate,
                                    'user_id' => $empId,
                                ])
                                ->update($updateArr);
                        } else {
                            $updateArr['user_id'] = $empId;
                            $updateArr['status'] = 1;
                            $updateArr['day'] = $attDate;
                            $updateArr['created_at'] = now();
                            DB::table('hrms_attendances')
                                ->insert($updateArr);
                        }
                        // echo $empId."<pre>";print_r($updateArr);
                        $i++;
                    } catch (\Exception $e) {
                        // Log invalid in_time format if needed
                        continue;
                    }
                }
            }
        } elseif ($request->has('punch_in') && !empty($request->punch_in) && $request->formType == "add") {
            $punch_out = $addressout = $diff = null;
            $outnote = 0;
            $day = $request->day;
            $department_id = $request->department_id;
            $emp_id = $request->employee_id;
            $punch_in = Carbon::parse($day . ' ' . $request->punch_in)->format('Y-m-d H:i:s');
            $address = $request->address;
            $innote = 1;
            if ($request->has('punch_out') && !empty($request->punch_out)) {
                $punch_out = Carbon::parse($day . ' ' . $request->punch_out)->format('Y-m-d H:i:s');
                $addressout = $address;
                $outnote = 1;
              $punchout_time = Carbon::parse($day . ' ' . $request->punch_out);
                $punchin_time  = Carbon::parse($day . ' ' . $request->punch_in);

                if ($punchout_time->lessThan($punchin_time)) {
                    // punch out is next day
                    $punchout_time->addDay();
                }

                $min = $punchin_time->diffInMinutes($punchout_time);
                $hours = floor($min / 60);
                $minutes = $min % 60;

                $diff = sprintf('%02d:%02d', $hours, $minutes);

            }
            $check = hrmsAttendance::where([
                'user_id' => $emp_id,
                'sub_institute_id' => $sub_institute_id,
                'day' => $day,
            ])->whereNull('deleted_at')->first();
            // return $check;
            if ($check && isset($check->id)) {
                $res['status_code'] = 0;
                $res['message'] = "Already Punched in! please edit data";
                return is_mobile($type, "hrms_inout_time.index", $res, "redirect");
            }
            $insertData = [
                'user_id' => $emp_id,
                'sub_institute_id' => $sub_institute_id,
                'day' => $day,
                'punchin_time' => $punch_in,
                'punchout_time' => $punch_out,
                'in_note' => $innote,
                'out_note' => $outnote,
                'timestamp_diff' => $diff,
                'status' => 1,
                'ipaddress_in' => $address,
                'ipaddress_out' => $addressout,
                'created_by' => $user_id,
                'created_at' => now(),
            ];
            $insert = hrmsAttendance::insert($insertData);
            if ($insert) {
                $res['status_code'] = 1;
                $res['message'] = "Added Successfully";
            } else {
                $res['status_code'] = 0;
                $res['message'] = "Failed to Add";
            }
        }
        // exit;
        if ($i > 0) {
            $res['status_code'] = 1;
            $res['message'] = "Updated Successfully";
        }
        return is_mobile($type, 'multiple_attendance_report.index', $res);
    }
}
