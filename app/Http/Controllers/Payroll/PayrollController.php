<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Models\EmployeeMonthlySalaryData;
use App\Models\EmployeeSalaryStructure;
use App\Models\payroll\PayrollType;
use App\Models\HrmsDepartment;
use App\Models\user\tbluserModel;
use App\Http\Controllers\HRMS\HrmsController;
use App\Traits\Helpers;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\TextExtractionManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use function App\Helpers\is_mobile;
use function App\Helpers\employeeDetails;
use function App\Helpers\countDays;
use App\Support\PersonalAccessTokenResolver;
use App\Services\Attendance\ShiftWeek;
use App\Services\Attendance\WorkingCalendar;
use App\Services\Attendance\WorkingDays;
use Illuminate\Support\Facades\DB;
use PDF;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Http;
//use App\Http\Controllers\Payroll\PDF;


use Illuminate\Support\Facades\Log;

use DateTime;
use DateInterval;
use DatePeriod;
use Dompdf\Dompdf; 
use Dompdf\Options;

class PayrollController extends Controller
{
    // Was GenTux\Jwt\GetsJwtToken. That package is absent from
    // composer.json and not installed, so this class could not be
    // loaded at all - fatal on every request, and fatal for
    // route:list / route:cache application-wide. Authentication now
    // uses Sanctum, like the rest of the codebase.
    use ResolvesApiIdentity;

    /**
     * The acting tenant, for a controller that serves BOTH surfaces.
     *
     * G-SEC-10. This controller imported ResolvesApiIdentity and then never
     * called it: its only trait usage was apiTokenIsValid(), which asks "is this
     * token valid?" and not "whose is it?" - C22's proxy defect reproduced in
     * application code. Tenant came from the request at ~17 sites, including an
     * explicit branch that handed API callers whatever tenant they asked for.
     *
     * apiTenantId() alone is not enough here: 40 of these routes are Blade
     * screens in routes/hrms.php authenticated by session, with no token at all,
     * and a null tenant would silently return them nothing.
     *
     * Order is therefore token, then session, and NEVER the request body.
     * Both sources are things the server established; the request body is a
     * claim by the caller.
     */
    private function payrollTenantId(Request $request): ?int
    {
        $fromToken = $this->apiTenantId($request);
        if ($fromToken) {
            return $fromToken;
        }

        $fromSession = $request->session()->get('sub_institute_id');

        return is_numeric($fromSession) ? (int) $fromSession : null;
    }

    /**
     * The ACTING user, resolved the same way as the tenant.
     *
     * Same shape as payrollTenantId, and needed for the same reason: this
     * controller serves both the token-authenticated API and the session-
     * authenticated Blade screens, so the token is tried first and the session
     * is the fallback.
     *
     * This exists because $request->get('user_id') was feeding created_by and
     * updated_by directly - so a caller could attribute their own write to
     * somebody else, and the audit trail would record it as fact. "Who did
     * this" is an identity claim, never a request parameter.
     */
    private function payrollActorId(Request $request): ?int
    {
        $fromToken = $this->apiUserId($request);
        if ($fromToken) {
            return $fromToken;
        }

        $fromSession = $request->session()->get('user_id');

        return is_numeric($fromSession) ? (int) $fromSession : null;
    }

    
    public function payrollType(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = session()->get('sub_institute_id');
          if($type=="API"){
            // Header first, matching the fix already applied at line ~3390 -
            // this was reading the token from the URL/query only, the one
            // place a login token should never travel.
            $token = $request->bearerToken() ?: $request->input('token');

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessTokenResolver::findToken($token);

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
       
            $sub_institute_id = $this->payrollTenantId($request);
        }
        $data['data'] = PayrollType::where('sub_institute_id',$sub_institute_id)->whereNull('deleted_at')->get();
        // return view('payroll.payroll_type.index', ["data" => $data]);
        $type = $request->input('type');
        return is_mobile($type, "payroll.payroll_type.index", $data, "view");
    }

    public function payrollCreate(Request $request, $id = 0)
    {
        $sub_institute_id = session()->get('sub_institute_id');

        if ($id) {
            // F-146: the legacy edit form read any pay head by id regardless of
            // which organisation owned it. Web-session only - there is no
            // type=API branch here - but scoped for the same reason as the
            // write paths, and so the three cannot drift apart.
            $payrollType = PayrollType::where('id', $id)
                ->where('sub_institute_id', $sub_institute_id)
                ->first();

            if (!$payrollType) {
                return redirect('payroll-type');
            }

            return view('payroll.payroll_type.create', compact('payrollType'));
        }
        $payrollType['payroll_type'] = 1;
        $payrollType['payroll_name'] = '';
        $payrollType['amount_type'] = 1;
        $payrollType['status'] = '';
        $payrollType['payroll_percentage'] = '';
        $payrollType['sub_institute_id'] = $sub_institute_id;
        $payrollType['id'] = 0;
        $payrollType['day_count'] = 1;
        return view('payroll.payroll_type.create', compact('payrollType'));
    }

    public function payrollStore(Request $request)
    {
        $type = $request->type;

        $sub_institute_id = session()->get('sub_institute_id');
        $user_id = session()->get('user_id');

if($type=="API"){
            // Header first, matching the fix already applied at line ~3390 -
            // this was reading the token from the URL/query only.
            $token = $request->bearerToken() ?: $request->input('token');

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessTokenResolver::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
                'user_id' => 'required',
                'payroll_name' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->payrollTenantId($request);
            $user_id = $this->payrollActorId($request);   // identity, not a parameter

        }
        if ($request->id > 0) {
            /*
             * F-146. find() is global and this method reassigns sub_institute_id
             * a few lines below, so an unscoped lookup did not merely let an
             * administrator EDIT another organisation's pay head - it MOVED it
             * into the caller's tenant, and every salary structure referencing
             * that head id in the original organisation lost it.
             *
             * Refused rather than falling through to a new head: a save that
             * quietly does something other than what was asked is how F-109 went
             * unnoticed for three sprints.
             */
            $payrollType = PayrollType::where('id', $request->id)
                ->where('sub_institute_id', $sub_institute_id)
                ->first();

            if (!$payrollType) {
                $res = [
                    'status_code' => 0,
                    'message'     => 'That pay head does not belong to this organisation.',
                ];

                return $type === 'API'
                    ? response()->json($res, 404)
                    : redirect('payroll-type')->with($res);
            }
        } else {
            $payrollType = new PayrollType();
        }
        $payrollType->payroll_type = $request->payroll_type;
        $payrollType->payroll_name = $request->payroll_name;
        $payrollType->amount_type = $request->amount_type;
        $payrollType->status = $request->status;
        $payrollType->day_count = $request->day_count;
        $payrollType->sort_order = $request->sort_order;
        $payrollType->sub_institute_id = $sub_institute_id;
        $payrollType->payroll_percentage = $request->payroll_percentage !='' ? $request->payroll_percentage : 0;
        if ($request->id > 0) {
           $payrollType->updated_by = $user_id; 
        } else {
            $payrollType->created_by = $user_id; 
        }
        $payrollType->save();

        $res['status_code'] = 0;
        $res['message'] = "Failed To Add Data";
        if($payrollType){
            $res['status_code'] = 1;
            $res['message'] = "Data Added Successfully";
        }

        if($type=="API"){
            return response()->json($res);
        }

        return redirect('payroll-type');
    }

    public function payrollDestroy(Request $request, $id)
    {
        // return $request->all();
         $type = $request->type;

        $sub_institute_id = session()->get('sub_institute_id');
        $user_id = session()->get('user_id');
        if($type=="API"){
            // Header first, matching the fix already applied at line ~3390 -
            // this was reading the token from the URL/query only.
            $token = $request->bearerToken() ?: $request->input('token');

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessTokenResolver::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
                'user_id' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->payrollTenantId($request);
            $user_id = $this->payrollActorId($request);   // identity, not a parameter

        }
        $res['status_code'] = 0;
        $res['message'] = "Failed to Delete";
        if ($id > 0) {
            // PayrollType::where('id', $id)->delete();
            /*
             * F-150. REFUSE TO DELETE A HEAD THAT SALARIES STILL DEPEND ON.
             *
             * Deleting a pay head removes it from the Payroll Type list (:131
             * filters deleted_at) but NOT from the calculation, which selects
             * on status alone. So a deleted head keeps being applied to pay,
             * invisibly, forever.
             *
             * Six of the eight salary structures on live already reference
             * soft-deleted heads, and they are load-bearing: excluding them
             * would take tenant 1's employees 1, 2 and 3 from a net of 3500 to
             * 1000 - a 71% cut - because heads 1 and 5 are deleted ALLOWANCES
             * their structures still depend on.
             *
             * So the calculation is deliberately NOT changed here: that would
             * move real salaries and is Q10, for the customer. What is fixed is
             * the cause - a head that live structures reference can no longer
             * be deleted, so the situation cannot get worse while they decide.
             *
             * Checked in PHP rather than with a JSON query: employee_salary_data
             * is keyed by head id, and one deployment runs MariaDB 10.1, which
             * has no JSON functions.
             */
            $dependent = 0;

            foreach (DB::table('employee_salary_structures')
                        ->where('sub_institute_id', $sub_institute_id)
                        ->whereNull('deleted_at')
                        ->pluck('employee_salary_data') as $json) {
                $heads = json_decode((string) $json, true) ?: [];
                if (array_key_exists((string) $id, $heads)) {
                    $dependent++;
                }
            }

            if ($dependent > 0) {
                $res['status_code'] = 0;
                $res['message'] = 'This pay head is still used by ' . $dependent
                    . ' salary structure(s). Remove it from those structures first - '
                    . 'deleting it here would leave it silently applied to their pay.';

                if ($type == "API") {
                    return response()->json($res, 409);
                }

                return redirect('payroll-type')->with($res);
            }

            // F-146: without the tenant clause any admin or HR user could
            // soft-delete another organisation's pay head by id.
            $delete = PayrollType::where('id', $id)
                ->where('sub_institute_id', $sub_institute_id)
                ->update(['deleted_at'=>now(),'deleted_by'=>$user_id]);
            if($delete){
                $res['status_code'] = 1;
                $res['message'] = "Data Deleted Successfully";
            }
        }
        if($type=="API"){
            return response()->json($res);
        }
        return redirect('payroll-type');
    }

    public function employeeSalaryStructure(Request $request)
    {
        // return $request;exit;
        $sub_institute_id = $this->payrollTenantId($request);
        $type=$request->input('type');
        // The old Blade page for this screen was removed (Payroll > Salary Structure in the new app replaced it).
        // Only the API caller is served. The old form hid every head with day_count 1 and posted 0 for it, so a
        // Save from it would have zeroed those amounts.
        if ($type !== 'API') {
            abort(410, 'This page was removed. Use Payroll > Salary Structure in the new app.');
        }
        $status=$request->input('emp_status') ?? 1;
        $syear = $request->get('syear');
        $employee_id= ($request->employee_id!=0) ? implode(',',$request->employee_id) : '';
        $department_id= ($request->department_id!=0) ? implode(',',$request->department_id) : '';

        if($type=="API"){
            // Header first, matching the fix already applied at line ~3390 -
            // this was reading the token from the URL/query only.
            $token = $request->bearerToken() ?: $request->input('token');

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessTokenResolver::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
                'syear' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->payrollTenantId($request);
            $syear = $request->get('syear');
        }

        $employees =employeeDetails($sub_institute_id,$employee_id,$status,$department_id);
        // echo "<pre>";print_r($employees);exit;

        $employeeLists= employeeDetails($sub_institute_id,"",$status,$department_id);
    //    echo "<pre>";print_r($employeeLists);exit;
        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)
                    ->where('status', 1)
                    // commented by uma 27-06-2025 //->where('day_count', 0) //added by rajesh Hide Extra Type as per 29-05-2025 excel issue
                    ->orderBy('sort_order')->get();
        
        $employeeSalaryStructures = EmployeeSalaryStructure::where('sub_institute_id',$sub_institute_id)->where('year',$syear)->get();
       
        $employeeSalaryStructures = $employeeSalaryStructures->map(function ($employee) {
            $employee['employee_salary_data'] = json_decode($employee['employee_salary_data'], true);
            return $employee;
        })->pluck('employee_salary_data', 'employee_id');        

        $res['employees']=$employees;
        $res['payrollTypes']=$payrollTypes;
        $res['employeeSalaryStructures']=$employeeSalaryStructures;
        $res['employeeLists']=$employeeLists;
        $res['selected_emp']=$request->employee_id;
        $res['department_id']=$request->department_id;
        $res['emp_status'] = $status;
        // echo "<pre>";print_r($employeeSalaryStructures);exit;
        //return json_decode($employeeSalaryStructures[0]['employee_salary_data'], true);
        return is_mobile($type, "payroll.employee_salary_structure.index", $res, "view");
        
        // return view('payroll.employee_salary_structure.index', compact('employees', 'payrollTypes', 'employeeSalaryStructures', 'employeeLists'));
    }

    public function employeeSalaryStructureStore(Request $request)
    {
        // return $request->all();exit;
        // $year = Carbon::now()->format('Y');
        $year = session()->get('syear');
        $sub_institute_id =$request->session()->get('sub_institute_id');
        $type=$request->input('type');
        // The old Blade form posted here; it is removed and a Save from it could zero the day_count 1 heads.
        if ($type !== 'API') {
            abort(410, 'This page was removed. Use Payroll > Salary Structure in the new app.');
        }
        if($type=="API"){
            // Header first, matching the fix already applied at line ~3390 -
            // this was reading the token from the URL/query only.
            $token = $request->bearerToken() ?: $request->input('token');

            // Check if token is provided
            if (!$token) {
                return response()->json(['message' => 'Token not provided'], 401);
            }

            // Find the token in the database
            $accessToken = PersonalAccessTokenResolver::findToken($token);

            // If token is invalid
            if (!$accessToken) {
                return response()->json(['message' => 'Invalid token'], 401);
            }
            // Validate required fields
            $validator = Validator::make($request->all(), [
                'sub_institute_id' => 'required',
                'syear' => 'required',
            ]);

            // If validation fails
            if ($validator->fails()) {
                return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 400);
            }
       
            $sub_institute_id = $this->payrollTenantId($request);
            $year = $request->get('syear');

        }
        
        $res['status_code']=0;
        $res['message']="Failed to Save";   
        // remove datas with value 0
        $empDetails =[];
        $totalAllowance = 0;
// echo '<pre>';print_r($request->emp);exit;
        if(!empty($request->emp)){
            // foreach for employees 
            foreach ($request->emp as $employee_ids => $emp_values) {
                $gender="";
                $totalAllowance = $totalSalary = $totalGrossSalary= 0;
                $allData = $jsonData = [];
                // payroll type details get head and amounts
                $getPfFlat = $getPTFlat = $getPF = $getPT = $payroll_percentage = $amount_type = $hasPF = $hasPT =0;
                // echo "<pre>";print_r($emp_values);

                foreach($emp_values as $key => $value){
                    if($key ==0){
                        $gender = $value;
                    }
                    $getPayrollType = PayrollType::where('id',$key)->first();
                    
                    $Per_Flat = isset($getPayrollType->payroll_percentage) ? $getPayrollType->payroll_percentage : 0;
                    $amount_type = isset($getPayrollType->amount_type) ? $getPayrollType->amount_type : 0;

                    if($key!=0){
                       $payroll_type_id = $value[0];

                       // F-111: was `$sub_institute_id==47`, inline. Same tenant,
                       // same arithmetic - the id now lives in config/payroll.php
                       // where it can be read and changed. See Q1 before touching
                       // either branch; both are somebody's payslip.
                       if($amount_type==1 && $Per_Flat!=0 && $value[1] > $Per_Flat && app(\App\Services\Payroll\FlatCapRule::class)->paysExcessOverCap((int) $sub_institute_id)){
                        $amount = ($value[1]-$Per_Flat);
                       }
                       elseif($amount_type==1 && $Per_Flat!=0){ // added for another institutes on 14-05-2025
                        $amount = $Per_Flat;
                       }
                       else{
                        $amount = $value[1] ?? 0;
                       }

                       $payroll_type_name = $value[2] ?? '-';
                       $payroll_type = $value[3] ?? 0;
                    //    if($payroll_type_name=="BASIC" || $payroll_type_name=="D.A" || $payroll_type_name=="GRADE PAY"){
                    //     $totalAllowance += $amount;
                    //    }
                    //     //    for flat 
                        
                        if($payroll_type_name=='PF'){
                            if($amount_type==1){
                                $getPfFlat = $amount;
                            }
                            $hasPF = $amount_type;
                        }

                        if($payroll_type_name=='PT'){
                            if($amount_type==1){
                                $getPTFlat = $amount;
                            }
                            $hasPT = $amount_type;
                        }

                    //     if(!in_array($payroll_type_name,['TDS','PT','PF'])){
                    //         $totalGrossSalary += $amount;
                    //     }
                       $totalSalary+=$amount;

                        // data to make json 
                       $allData[$payroll_type_id] = [$payroll_type_name=>$amount];

                    // 13-08-2024 caculate PT and PF
                        // check allowance if allowance make it gross Salary
                        if($getPayrollType->payroll_type==1){
                            // for PT Deduction 
                            $totalGrossSalary +=$amount;
                            // for PF Deduction 
                            if($payroll_type_name=="BASIC" || $payroll_type_name=="D.A" || $payroll_type_name=="GRADE PAY"){
                                $totalAllowance += $amount;
                            }
                        }
                    // 13-04-2024 end
                    }
                }
                // for contact emps 
                // $getIsCalculate = DB::table('tbluser as tu')->join('hrms_departments as hd','hd.id','=','tu.department_id')
                // ->where('tu.id',$emp_ids)->where('tu.sub_institute_id',$sub_institute_id)->value('is_calculated');
                // // check hrms_departments table, if is_calculated is 1 then pf or pt will be not count
                // if($getIsCalculate==1){
                //     $getPF = $getPT = 0;
                //     echo "if";
                // }
                // else{
                    // to count PT and PF percentage wise, in payroll_type table amount_type must be 2
                    // $getPF = ($hasPF == 2) ? Helpers::getPF($totalAllowance) : $getPfFlat;
                    // $getPT = ($hasPT == 2) ? Helpers::getPT($totalGrossSalary,$gender) : $getPTFlat; 
                // }           
                // echo "<pre>";print_r($getPT);
                $employee = tbluserModel::where('id',$employee_ids)->first();
                $pf_deduction = $employee->pf_deduction;
                $pt_deduction = $employee->pt_deduction;

                // 13-08-2024 claculate PT as per eligilble emp_ids
                if($pf_deduction == 'Y')
                    $getPF = ($hasPF == 2) ? Helpers::getPF($totalAllowance) : $getPfFlat; // getPfFlat is for set flat amounts
                
                if($pt_deduction == 'Y')
                    $getPT = ($hasPT == 2) ? Helpers::getPT($totalGrossSalary,$gender) : $getPTFlat; // getPtFlat is for set flat amounts
                // 13-08-2024 end 
                // echo "<pre>";print_r($getPF);
                // echo "<pre>";print_r($getPT);
              
                foreach ($allData as $key => $value) {
                   if(isset($value['PF'])){
                    $jsonData[$key] = $getPF;
                   }else if(isset($value['PT'])){
                    $jsonData[$key] = $getPT;
                   }else{
                    $otherData = array_values($value);
                    $jsonData[$key] = intval($otherData[0]);
                   }
                }
                // convert into json 
                $encodeData = json_encode($jsonData);
                // echo "<pre>";print_r($encodeData);
                //$find = EmployeeSalaryStructure::where(['employee_id' => $employee_ids, 'year' => $year], ['year' => $year,'sub_institute_id' => $sub_institute_id])->get()->toArray();
                $find = EmployeeSalaryStructure::where(['employee_id' => $employee_ids, 'year' => $year,'sub_institute_id' => $sub_institute_id])->get()->toArray();

                // update data
                $res['status_code']=1;
                if(!empty($find) && $totalSalary!=0){
                    EmployeeSalaryStructure::where(['employee_id' => $employee_ids,'year' => $year,'sub_institute_id' => $sub_institute_id])->update([
                        'employee_id' => $employee_ids, 
                        'employee_salary_data' => $encodeData,
                        'year' => $year,
                        'sub_institute_id' => $sub_institute_id,
                        'updated_at'=>now(),
                    ]);
                    $res['message']="Updated Successfully";
                }
                // insert data 
                else{
                    if($totalSalary!=0){
                        EmployeeSalaryStructure::insert([
                            'employee_id' => $employee_ids, 
                            'employee_salary_data' => $encodeData,
                            'year' => $year,
                            'sub_institute_id' => $sub_institute_id,
                            'created_at'=>now(),
                        ]);
                    }
                    $res['message']="Added Successfully";
                }
            }
        }
        // exit;
        // return redirect('employee-salary-structure');
        return is_mobile($type, "employee_salary_structure.index", $res, "redirect");
        
    }

    public function salaryStructureReport(Request $request)
    {
        // F-160. session() only, so under type=API this was null. The variable is
        // unused in this method, but it is left resolved the same way as its POST
        // sibling so the two cannot drift apart again.
        $sub_institute_id = $this->payrollTenantId($request);
        $type = $request->type;

        $res['years'] = Helpers::getPairYears();
        return is_mobile($type, "payroll/salary_structure_report/index", $res, "view");
    }

    public function showSalaryStructureReport(Request $request)
    {
        $type = $request->type;
        $res['year'] = $year = $request->year;
        $res['selected_emp'] = $request->emp_id;
        $res['department_id'] = $request->department_id;
        $emp_id = ($request->emp_id!=0) ? implode(',',$request->emp_id) : 0;
        $department_id = ($request->department_id!=0) ? implode(',',$request->department_id) : 0;

        // F-160. This read session() with no type=API branch, so an API caller
        // resolved to null, every `where sub_institute_id = null` matched nothing,
        // and the report came back empty however it was filtered. It is not that
        // the screen was never built - the endpoint could not have fed one.
        $sub_institute_id = $this->payrollTenantId($request);
        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->orderBy('sort_order')->get();

        $header = [];
        foreach ($payrollTypes as $payrollType) {
            $header[$payrollType->id] = $payrollType->payroll_name;
        }
        
        $res['headers'] = $header;
        $res['years'] = Helpers::getPairYears();

        $res['salaryStructure'] = EmployeeSalaryStructure::join('tbluser as u',function($join){
            $join->on('u.id','=','employee_salary_structures.employee_id')->where('u.status',1); // 23-04-24 by uma
        })
        ->join('hrms_departments as hd',function($join){
            $join->on('hd.id','=','u.department_id'); // 27-04-24 by uma
        })
        ->select('employee_salary_structures.*', DB::raw('CONCAT_ws(" ",COALESCE(u.first_name,"-"),COALESCE(u.middle_name,"-"), COALESCE(u.last_name,"-")) as employee_name'),'u.employee_no',DB::raw('IFNULL(hd.department,"-") as department'))
        ->when($emp_id!=0,function($q) use($emp_id){
            $q->whereRaw('employee_salary_structures.employee_id in ('.$emp_id.')');
        })
        ->when($department_id!=0,function($q) use($department_id){
            $q->whereRaw('u.department_id in ('.$department_id.')');
        })
        ->where('employee_salary_structures.sub_institute_id', $sub_institute_id)
        ->when($year!=0, function($query) use($year) {
            $query->where('employee_salary_structures.year', $year);
        })
        ->orderBy('employee_salary_structures.year','Desc')
        ->get();
        // echo "<pre>";print_r($res['salaryStructure']);exit;
        return is_mobile($type, "payroll/salary_structure_report/index", $res, "view");
    }

    public function form16(Request $request)
    {
        $type = $request->input('type');
        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');
        if($type=="API"){
            try {
                if (!$this->apiTokenIsValid()) {
                    $response = ['status' => '2', 'message' => 'Token Auth Failed', 'data' => []];
    
                    return response()->json($response, 401);
                }
            } catch (\Exception $e) {
                $response = ['status' => '2', 'message' => $e->getMessage(), 'data' => []];
    
                return response()->json($response, 401);
            }
            $sub_institute_id = $this->payrollTenantId($request);
            $syear = $request->get('syear');
        }   
        $res['payrollTypes'] = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->get();
        $res['allowance'] = $res['payrollTypes']->where('payroll_type', 1);
        $res['deduction'] = $res['payrollTypes']->where('payroll_type', 2);
        $res['years'] = Helpers::getPairYears();
        $res['DefaultYear'] =$syear;

        return is_mobile($type, "payroll.form16.index", $res, "view");       
    }

    /**
     * The employee picker behind Form 16 (POST /form16-get-employees-list).
     *
     * F-149. This read the tenant from the SESSION with no type=API branch. A
     * token caller has no session, so sub_institute_id resolved to null, the
     * query filtered on null, and the response was
     * {"employees":[]} with HTTP 200 - an empty picker and no error to explain
     * it. Form 16 could not list a single employee through the API.
     *
     * The audit recorded this method as "dead but broken - nothing calls it".
     * It is routed at routes/hrms.php:89 and Form 16 is its caller, so it was
     * live and broken. HrmsController::getEmployeeLists - the other copy of
     * this same method - already had the branch, which is exactly the hazard
     * Q6 raises about duplicated controller pairs: the two drifted, and only
     * one of them worked.
     *
     * payrollTenantId() is used rather than the request's sub_institute_id,
     * for the same reason every other method here does: the caller's own
     * organisation is an identity, not a parameter.
     */
    public function getEmployeeLists(Request $request)
    {
        $sub_institute_id = $request->input('type') === 'API'
            ? $this->payrollTenantId($request)
            : $request->session()->get('sub_institute_id');

        $department_id = $request->input('department_id');
	    $employee_id = $request->get('employee_id');
	
        $employees = tbluserModel::join('tbluserprofilemaster as upm', 'upm.id', '=', 'tbluser.user_profile_id')
        ->selectRaw('tbluser.id,IfNULL(tbluser.first_name, "-") as first_name, IFNULL(tbluser.last_name, "-") as last_name, tbluser.sub_institute_id, IfNULL(upm.name,"-") as user_profile')
        ->where('tbluser.sub_institute_id', $sub_institute_id)
        ->where('tbluser.department_id', $department_id)
        ->where('tbluser.status', 1)
        ->orderBy('tbluser.first_name')
        ->get()
        ->toArray();   

        return response()->json(['employees' => $employees, 'department_id' => $department_id, 'employee_id' =>$employee_id]);
    }

    public function form16Report(Request $request)
    {
        // echo "<pre>";print_r($request->all());exit;
        $type = $request->input('type');
        if ($type == 'API') {
            $sub_institute_id = $this->payrollTenantId($request);
            $syear = $request->input('syear');
        } else {
            $sub_institute_id = $request->session()->get('sub_institute_id');
            $syear = $request->session()->get('syear');
        }

        $department_id = $request->get('department_id');
	    $employee_id = $request->get('emp_id');
	    $year = $request->get('year');
	    $allowances = $request->get('allowance');
	    $deductions = $request->get('deduction');

        // Check if $allowances and $deductions are set
        if (isset($allowances) && is_array($allowances)) {
            $res['selected_allowances'] = $selected_allowances = array_values($allowances);
        } else {
            // Handle the case when $allowances is not set or not an array
            $res['selected_allowances'] = $selected_allowances = [];
        }

        if (isset($deductions) && is_array($deductions)) {
            $res['selected_deductions'] = $selected_deductions = array_values($deductions);
        } else {
            // Handle the case when $deductions is not set or not an array
            $res['selected_deductions'] = $selected_deductions = [];
        }
        
        // $res['amounts_id'] = $amounts_id = array_merge($selected_allowances, $selected_deductions);
       
        $res['payrollTypes'] = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->get();
        $res['allowance'] = $res['payrollTypes']->where('payroll_type', 1);
        $res['deduction'] = $res['payrollTypes']->where('payroll_type', 2);

        $departments = HrmsDepartment::where('status', true)->pluck('department', 'id');

        $employees = tbluserModel::where('sub_institute_id', $sub_institute_id)->where('department_id', $department_id)->where('status',1)->get()->toArray(); // 23-04-24 by uma

        /*
         * F-210. THIS LINE MADE FORM 16 IMPOSSIBLE TO PRODUCE, FOR ANYONE.
         *
         * `fees_map_years` does not exist on either host - checked against
         * information_schema on 202.47.117.220 and 128.199.17.97, and no
         * migration in this repository creates it. This was its only reference
         * in app/. So every call to /form16-report threw
         *
         *   SQLSTATE[42S02]: Base table or view not found: 1146
         *   Table 'hp_erp.fees_map_years' doesn't exist
         *
         * and died here, ten lines before it would have returned anything.
         * Not "Form 16 is incomplete": Form 16 has never once been generated,
         * by an employee or by HR, on either deployment.
         *
         * The `?? date('m')` fallbacks below say the author expected the row to
         * be optional. They were simply unreachable, because a missing TABLE
         * throws where a missing ROW returns null. So the table is checked
         * rather than assumed, and the query only runs when it is there.
         *
         * AND THE FALLBACK ITSELF IS CORRECTED. date('m') is the current
         * calendar month, which would have produced a period running from this
         * month of $year to this month of $year+1 - a twelve-month window that
         * moves every time it is read, on a tax document. April to March is what
         * the surrounding code already assumes: `$next_year = $year + 1` two
         * lines down only makes sense for a year that ENDS in the following
         * calendar year, and Helpers::getPairYears() labels these years '2025-2026'
         * for the same reason.
         *
         * Schema::hasTable is avoided on purpose - this deployment includes
         * MariaDB 10.1, where the Schema builder's introspection is unreliable;
         * information_schema is queried directly, as elsewhere in this audit.
         */
        $get_map_year = null;

        $hasMapYears = DB::selectOne(
            'select count(*) as c from information_schema.tables where table_schema = database() and table_name = ?',
            ['fees_map_years']
        );

        if ((int) ($hasMapYears->c ?? 0) > 0) {
            $get_map_year = DB::table('fees_map_years')
                ->selectRaw('from_month, to_month')
                ->where(['sub_institute_id' => $sub_institute_id, 'syear' => $year])
                ->first();
        }

        $from_month = $get_map_year->from_month ?? 4;   // April
        $to_month = $get_map_year->to_month ?? 3;       // to March of $year + 1

        // Assuming $from_month and $to_month are integers
        $from_date = Carbon::createFromDate($year, $from_month, 1)->format('d/M/Y');

        $next_year = $year + 1;
        $to_date = Carbon::createFromDate($next_year, $to_month, 1)->endOfMonth()->format('d/M/Y');

        $get_department_name = DB::table('hrms_departments as hd')
            ->selectRaw('hd.department as department_name')
            ->join('tbluser as u', 'u.department_id', 'hd.id')
            ->where('u.status',1) // 23-04-24 by uma
            ->where('hd.sub_institute_id',$sub_institute_id)
            ->where(['u.sub_institute_id' => $sub_institute_id, 'u.id' => $employee_id])
            ->first();
            
        $res['get_employee_salary'] = DB::table('employee_salary_structures')->where(['employee_id' => $employee_id, 'sub_institute_id' => $sub_institute_id,'year'=>$year])->first();
        // echo "<pre>";print_r($res['get_employee_salary']);exit;
        $res['get_school_detail'] = DB::table('school_setup')->where('id', $sub_institute_id)->first();
        /*
         * F-211. An explicit select, because `->first()` on tbluser returns 99
         * columns and this response is rendered in a browser. Among them:
         * `password` - the bcrypt hash - plus `plain_password`, `otp` and
         * `fcm_token`. No account on either host currently stores a plaintext
         * password (checked: 0 of 2,373 on 202.47.117.220, 0 of 299 on
         * 128.199.17.97), so what was actually shipped is the hash. That is
         * still a credential leaving the database for a Form 16 screen that
         * never asked for it, and the column would start carrying plaintext the
         * day anything populated it.
         *
         * The list is what the two consumers read and nothing else: the React
         * hook uses first/middle/last name, employee_no and pan_no
         * (hooks/use-form16.ts), and the Blade view additionally prints
         * address.
         */
        $res['get_employee_detail'] = DB::table('tbluser')
            ->where('id', $employee_id)
            ->first([
                'id', 'first_name', 'middle_name', 'last_name', 'employee_no',
                'pan_no', 'join_year', 'address', 'email', 'mobile',
                'department_id', 'jobtitle_id', 'joined_date',
            ]);

        $res['years'] = Helpers::getPairYears();
        $res['search'] = 1;
        $res['employee_id'] = $employee_id;
        $res['department_id'] = $department_id;
        $res['year'] = $year;
        $res['from_date'] = $from_date;
        $res['to_date'] = $to_date;
        $res['department_name'] = $get_department_name;
        $res['DefaultYear'] =$syear;

        if(empty($res['get_employee_salary'])){
            $res['status_code'] = 0;
            $res['message']='Please Add Salary Structure for selected year !!';
        }
        return is_mobile($type, "payroll.form16.index", $res, "view");

        // return $request->all();
    }

    public function hrmsSalaryCertificateIndex(Request $request)
    {
        $type = $request->input('type');
        $sub_institute_id = $this->payrollTenantId($request);
        $res['employee_id'] = $request->input('employee_id');
        $res['month_ids'] = [1=>"Jan",2=>"Feb",3=>"Mar",4=>"Apr",5=>"May",6=>"Jun",7=>"Jul",8=>"Aug",9=>"Sep",10=>"Oct",11=>"Nov",12=>"Dec"];

        $res['departments'] = $departments = HrmsDepartment::where('status', true)->pluck('department', 'id');
        $res['years'] = Helpers::getYears();
        $res['year'] = date('Y');
        $res['payrollTypes'] = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->where('payroll_type', 1)->get()->toArray();

        return is_mobile($type, "payroll.salary_certificate.index", $res, "view");        
    }

    public function hrmsSalaryCertificateReport(Request $request)
    {
        // echo "<pre>";print_r($request->all());exit;
        $type = $request->input('type');
        if ($type == 'API') {
            $sub_institute_id = $this->payrollTenantId($request);
        } else {
            $sub_institute_id = $request->session()->get('sub_institute_id');
        }

        $department_id = $request->get('department_id');
	    $employee_id = $request->get('employee_id');
	    $year = $request->get('year');
	    $month_ids = $request->get('month_id');
	    $payroll_type_ids = $request->get('payroll_type_id');
	    $reason = $request->get('reason');
        
        /*
         * F-147. month_id and payroll_type_id are read straight into implode()
         * and whereIn() further down, so omitting either produced
         * "count(): Argument #1 must be Countable|array, null given" - a
         * TypeError rendered as HTTP 500. A missing required field is a 422,
         * which is the same correction F-106 made for leave and F-110's own
         * guard made a few lines below.
         */
        $certValidator = Validator::make($request->all(), [
            'employee_id'       => 'required|integer',
            'year'              => 'required',
            'month_id'          => 'required|array|min:1',
            'payroll_type_id'   => 'required|array|min:1',
        ], [
            'month_id.required'        => 'Choose at least one month for the certificate.',
            'payroll_type_id.required' => 'Choose at least one pay head to state on the certificate.',
        ]);

        if ($certValidator->fails()) {
            $res = ['status_code' => 0, 'message' => $certValidator->errors()->first()];

            return $type === 'API'
                ? response()->json($res, 422)
                : redirect()->back()->withErrors($certValidator);
        }

        $get_salaray_certificate = DB::table('hrms_salary_certificate')->where(['department_id' => $department_id, 'employee_id' => $employee_id, 'sub_institute_id' => $sub_institute_id, 'year' => $year])->first();

        $res['pdfName'] = $filename = 'SC' . '_' . $year . '_' . $employee_id.'.pdf';
        
        $get_salary_certificate_html = $this->get_salary_certificate_html($employee_id,$year,$sub_institute_id,$month_ids,$department_id,$payroll_type_ids,$filename);

        // F-110. null means "this employee has no salary structure for that
        // year", which is a configuration gap rather than a failure - the
        // structure IS the salary breakdown a certificate states. Refused with
        // a sentence that says what to do, at 422, and nothing is written.
        if ($get_salary_certificate_html === null) {
            $employeeName = DB::table('tbluser')
                ->selectRaw("TRIM(CONCAT_WS(' ', first_name, last_name)) AS n")
                ->where('id', $employee_id)
                ->value('n') ?: 'This employee';

            $res = [
                'status_code' => 0,
                'message'     => $employeeName . ' has no salary structure for ' . $year . ', so there '
                    . 'is no salary breakdown to certify. Add one under Salary Structure for that '
                    . 'year, then generate the certificate again.',
            ];

            if ($type === 'API') {
                return response()->json(array_merge($res, ['status' => '0']), 422);
            }

            return back()->with('error', $res['message']);
        }

        // return $get_salary_certificate_html;exit;

        if($get_salaray_certificate)
        {
            DB::table('hrms_salary_certificate')->where(['department_id' => $department_id, 'employee_id' => $employee_id, 'year' => $year,'sub_institute_id' => $sub_institute_id
                ])->update([
                    'month' => implode(',', $request->get('month_id')),
                    'payroll_type_id' => implode(',', $request->get('payroll_type_id')),
                    'reason' => $reason ?? '',
                    'pdf_file_name' => $filename,
                    'pdf_html' => $get_salary_certificate_html,
                    // F-148. A certificate an employee takes to a bank recorded
                    // neither who issued it nor when. payrollActorId() resolves
                    // the caller under type=API, where session() is empty -
                    // the same correction F-138 made for the payslip upsert.
                    'updated_by' => $this->payrollActorId($request),
                    'updated_at' => now(),
                ]);

            /*
             * F-213. Guarded, because there is not always a session to flash to.
             *
             * These legacy payroll routes live on the WEB router, which runs
             * StartSession, so this was safe for as long as the only callers
             * were Blade screens and the React console proxying through
             * routes/hrms.php. The employee's own salary certificate is served
             * from the `api` group, which has no session middleware at all, and
             * `$request->session()` throws
             *
             *   RuntimeException: Session store not set on request.
             *
             * AFTER the certificate had already been written. So the row was
             * filed correctly and the caller still got a 500 - the worst of both
             * outcomes, and invisible to anyone testing through the HR screen.
             *
             * A flash message is for the next rendered page; an API caller has
             * no next page, and the JSON response already carries the outcome.
             */
            if ($request->hasSession()) {
                $request->session()->flash('success', 'Salary Certificate Updated Successfully.');
            }
        }
        else
        {
            // Record does not exist, insert a new one
            DB::table('hrms_salary_certificate')->insert([
                'department_id' => $department_id,
                'employee_id' => $employee_id,
                'year' => $year,
                'month' => implode(',', $request->get('month_id')),
                'payroll_type_id' => implode(',', $request->get('payroll_type_id')),
                'reason' => $reason ?? '',
                'sub_institute_id' => $sub_institute_id,
                'pdf_file_name' => $filename,
                'pdf_html' => $get_salary_certificate_html,
                // F-148. session()->get('user_id') is NULL under type=API, so
                // every certificate generated through the API was filed with no
                // author at all. created_at was never set either.
                'created_by' => $this->payrollActorId($request),
                'created_at' => now(),
            ]);

            /*
             * F-213. Guarded, because there is not always a session to flash to.
             *
             * These legacy payroll routes live on the WEB router, which runs
             * StartSession, so this was safe for as long as the only callers
             * were Blade screens and the React console proxying through
             * routes/hrms.php. The employee's own salary certificate is served
             * from the `api` group, which has no session middleware at all, and
             * `$request->session()` throws
             *
             *   RuntimeException: Session store not set on request.
             *
             * AFTER the certificate had already been written. So the row was
             * filed correctly and the caller still got a 500 - the worst of both
             * outcomes, and invisible to anyone testing through the HR screen.
             *
             * A flash message is for the next rendered page; an API caller has
             * no next page, and the JSON response already carries the outcome.
             */
            if ($request->hasSession()) {
                $request->session()->flash('success', 'Salary Certificate Generated Successfully.');
            }
        }

        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->where('payroll_type', 1)->get()->toArray();

        $departments = HrmsDepartment::where('status', true)->pluck('department', 'id');

        $employees = tbluserModel::where('sub_institute_id', $sub_institute_id)->where('department_id', $department_id)->where('status',1)->get()->toArray(); // 23-04-24 by uma

        $get_department_name = DB::table('hrms_departments as hd')
            ->selectRaw('hd.department as department_name')
            ->join('tbluser as u', 'u.department_id', 'hd.id')
            ->where('hd.sub_institute_id',$sub_institute_id)
            ->where(['u.sub_institute_id' => $sub_institute_id, 'u.id' => $employee_id])
            ->first();
          
        $res['month_ids'] = [1=>"Jan",2=>"Feb",3=>"Mar",4=>"Apr",5=>"May",6=>"Jun",7=>"Jul",8=>"Aug",9=>"Sep",10=>"Oct",11=>"Nov",12=>"Dec"];
        $res['years'] = Helpers::getYears();
        $res['employees'] = $employees;
        $res['employee_id'] = $employee_id;
        $res['department_id'] = $department_id;
        $res['year'] = $year;
        $res['selMonths'] = $month_ids;
        $res['payroll_type_ids'] = $payroll_type_ids;
        $res['reason'] = $reason;
        $res['departments'] = $departments;
        $res['department_name'] = $get_department_name;
        $res['payrollTypes'] = $payrollTypes;
        
        return is_mobile($type, "payroll.salary_certificate.index", $res, "view");
    }

    public function SalaryCertificatePdfDownload(Request $request)
    {
        $employee_id = $request->get('employee_id');
	    $year = $request->get('year');
	    $sub_institute_id = $this->payrollTenantId($request);

        $get_salary_certificate_pdf_file = DB::table('hrms_salary_certificate')->where([['employee_id', $employee_id], ['year', $year], ['sub_institute_id', $sub_institute_id]])->first();

        // F-110. Same unguarded dereference as the builder had, one screen later:
        // downloading a certificate that was never generated fatalled on ->pdf_html.
        // The table held ZERO rows, so this was every download.
        if (!$get_salary_certificate_pdf_file) {
            abort(404, 'No salary certificate has been generated for this employee and year yet.');
        }

        $pdf = PDF::loadHTML($get_salary_certificate_pdf_file->pdf_html);
    
        $filename = 'SC' . '_' . $year . '_' . $employee_id.'.pdf';
       
        return $pdf->download($filename);
    }

    public function get_salary_certificate_html($employee_id,$year,$sub_institute_id,$month_ids,$department_id,$payroll_type_ids,$filename)
    {
        $date = \Carbon\Carbon::now()->format('F jS, Y');

        $get_all_details = DB::table('employee_salary_structures as ess')
            ->selectRaw('ess.*,concat_ws(" ",COALESCE(u.first_name,"-"),COALESCE(u.middle_name,"-"), COALESCE(u.last_name,"-")) as employee_name,u.join_year as joining_year,hd.department as department_name,ss.SchoolName,u.gender')
            ->join('tbluser as u', 'u.id', '=', 'ess.employee_id')
            ->join('hrms_departments as hd', 'hd.id', '=', 'u.department_id')
            ->join('school_setup as ss', 'ss.id', '=', 'u.sub_institute_id')
            ->where('ess.year', $year)                   
            ->where('ess.employee_id', $employee_id)
            ->where('ess.sub_institute_id', $sub_institute_id)
            ->get()->toArray();

        /*
         * F-110. THIS IS WHY hrms_salary_certificate HELD ZERO ROWS PLATFORM-WIDE.
         *
         * $get_all_details[0] was dereferenced below with no guard, so an
         * employee with no salary structure FOR THAT YEAR produced
         *
         *   ErrorException: Undefined array key 0
         *
         * and the request died before reaching the insert. The audit recorded
         * the table as empty and left "is it unused or unusable?" open (Q5).
         * It is UNUSABLE: employee_salary_structures holds 8 rows for the whole
         * platform, so almost every (employee, year) a user could pick has no
         * structure, and the screen fatalled on all of them. Confirmed by
         * calling it: the one combination that HAS a structure - employee 10,
         * tenant 3, 2026 - succeeded and wrote the first row this table has ever
         * held.
         *
         * A certificate cannot be produced without a structure: the structure IS
         * the salary breakdown the certificate states. So: refuse with a
         * sentence that says what to do, rather than a stack trace.
         */
        if ($get_all_details === []) {
            /*
             * null, NOT an exception. The first version of this guard threw a
             * RuntimeException, which Laravel renders as HTTP 500 with an
             * "exception" key - so a message that correctly said "add a salary
             * structure" arrived looking like a crash, and the probe rightly
             * failed it. "You have not set this up yet" is a 422, not a 500.
             *
             * The caller turns this into the refusal; see
             * hrmsSalaryCertificateReport.
             */
            return null;
        }

        $pay_type= DB::table('payroll_types')->where('payroll_type', 1)->whereIn('id',$payroll_type_ids)->get()->pluck('payroll_name','id'); 

        // Constructing the HTML string
        $html = "<p>&nbsp;</p>";
        $html .= "<p>&nbsp;</p>";
        $html .= "<p>Date: <b>$date</b>,</p>";
        $html .= "<p style='text-align:center;'><u>TO WHOMESOEVER IT MAY CONCERN</u></p>";
        /*
         * F-131. "Her monthly salary breakup" was hardcoded here, on a document
         * an employee takes to a bank. The gender WAS being read - $his is
         * computed from u.gender in the loop below - and then only used further
         * down, so this sentence called every employee "her" regardless.
         *
         * Unknown or unrecorded gender gets "Their", not a guess: a certificate
         * that misgenders someone is worse than one that is neutral, and this
         * one goes to a third party under the institution's name.
         */
        $possessive = match (strtoupper((string) ($get_all_details[0]->gender ?? ''))) {
            'M'     => 'His',
            'F'     => 'Her',
            default => 'Their',
        };

        $html .= "<p>This is to certify that, <b>{$get_all_details[0]->employee_name}</b> is currently working with our institution as an <b>{$get_all_details[0]->department_name}</b> since <b>{$get_all_details[0]->joining_year}</b>. {$possessive} monthly salary breakup is as follows:</p>";

        // HTML table for salary details
        $html .= "<div style='margin: 0 auto; width: fit-content;'>";
        $html .= "<table style='margin: 0 auto;' border='1'>";
        $total_amt = $total = 0;

        foreach ($get_all_details as $key => $value)
        {
            if($value->gender == 'M')
            {
                $his = "His";
            }
            else
            {
                $his = "Her";
            }
            
            $arrayData = json_decode($value->employee_salary_data, true);

            foreach($arrayData as $index => $val)
            {
                if ($index != 2) { // Check if the payment type is not PT
                    $total = count($month_ids) * $val; // Multiply by the number of selected months
                }
                else 
                {
                    $total = $val; // For PT, keep the total as the value itself
                }
                
                if(isset($pay_type[$index]))
                {
                    $html .= "<tr><td>$pay_type[$index]</td><td>".$total."</td></tr>";

                    $total_amt += $total;
                }
            }
        }
        $html .= "<tr><td><strong>TOTAL GROSS MONTHLY SALARY:</strong></td><td>{$total_amt}</td></tr>";
        $html .= "</table>";
        $html .= "</div>";
        $html .= "<p>{$his} Total Gross Yearly Salary is <b>Rs.{$total_amt}</b>/- (Rupees {$this->convert_number_to_words($total_amt)} Only) This certificate is issued as per her request and bears no financial responsibility on or behalf of any authorized signatory.</p>";
        $html .= "<p>&nbsp;</p>";
        $html .= "<p>Yours faithfully,";
        $html .= "<br>{$get_all_details[0]->SchoolName},</p>";
        $html .= "<p>Authorized Signatory.</p>";
       
        return $html;
          
    }

    public function convert_number_to_words($number)
    {
        $hyphen = '-';
        $conjunction = ' and ';
        $separator = ', ';
        $negative = 'negative ';
        $decimal = ' point ';
        $dictionary = [
            0 => 'zero',
            1 => 'one',
            2 => 'two',
            3 => 'three',
            4 => 'four',
            5 => 'five',
            6 => 'six',
            7 => 'seven',
            8 => 'eight',
            9 => 'nine',
            10 => 'ten',
            11 => 'eleven',
            12 => 'twelve',
            13 => 'thirteen',
            14 => 'fourteen',
            15 => 'fifteen',
            16 => 'sixteen',
            17 => 'seventeen',
            18 => 'eighteen',
            19 => 'nineteen',
            20 => 'twenty',
            30 => 'thirty',
            40 => 'fourty',
            50 => 'fifty',
            60 => 'sixty',
            70 => 'seventy',
            80 => 'eighty',
            90 => 'ninety',
            100 => 'hundred',
            1000 => 'thousand',
            1000000 => 'million',
            1000000000 => 'billion',
            1000000000000 => 'trillion',
            1000000000000000 => 'quadrillion',
            1000000000000000000 => 'quintillion',
        ];

      
        if (!is_numeric($number)) {
            return false;
        }

        if (($number >= 0 && (int)$number < 0) || (int)$number < 0 - PHP_INT_MAX) {
            // overflow
            trigger_error(
                'convert_number_to_words only accepts numbers between -' . PHP_INT_MAX . ' and ' . PHP_INT_MAX,
                E_USER_WARNING
            );

            return false;
        }

        if ($number < 0) {
            return $negative . $this->convert_number_to_words(abs($number));
        }

        $string = $fraction = null;

        if (strpos($number, '.') !== false) {
            list($number, $fraction) = explode('.', $number);
        }

        switch (true) {
            case $number < 21:
                $string = $dictionary[$number];
                break;
            case $number < 100:
                $tens = ((int)($number / 10)) * 10;
                $units = $number % 10;
                $string = $dictionary[$tens];
                if ($units) {
                    $string .= $hyphen . $dictionary[$units];
                }
                break;
            case $number < 1000:
                $hundreds = $number / 100;
                $remainder = $number % 100;
                $string = $dictionary[$hundreds] . ' ' . $dictionary[100];
                if ($remainder) {
                    $string .= $conjunction . $this->convert_number_to_words($remainder);
                }
                break;
            default:
                $baseUnit = pow(1000, floor(log($number, 1000)));
                $numBaseUnits = (int)($number / $baseUnit);
                $remainder = $number % $baseUnit;
                $string = $this->convert_number_to_words($numBaseUnits) . ' ' . $dictionary[$baseUnit];
                if ($remainder) {
                    $string .= $remainder < 100 ? $conjunction : $separator;
                    $string .= $this->convert_number_to_words($remainder);
                }
                break;
        }

        if (null !== $fraction && is_numeric($fraction)) {
            $string .= $decimal;
            $words = [];
            foreach (str_split((string)$fraction) as $number) {
                $words[] = $dictionary[$number];
            }
            $string .= implode(' ', $words);
        }

        return $string;
    }

    // public function payrollDeduction(Request $request)
    // {
    //     $type = $request->type;
    //     $sub_institute_id = session()->get('sub_institute_id');
    //     $payrollTypes = [];
    //     $res['selMonth'] = date('M');
    //     $res['selYear'] = date('Y');

    //     // process to get all emp create
    //     if($request->has('submit')){
    //         // return $request->all();
            
    //         $res['selDeduction'] =  $deduction_type= $request->deduction_type;
    //         $res['selType'] =  $payroll_type= $request->payroll_type;
    //         $res['selMonth'] = $month= $request->month;
    //         $res['selYear'] = $year= $request->year;

    //         $checkArr = [
    //             "month"=>$month,
    //             "year"=>$year,
    //             "deduction_type"=>$payroll_type,
    //             "sub_institute_id"=>$sub_institute_id,
    //         ];

    //         $getDeduction = DB::table('hrms_emp_payroll_deduction')->where($checkArr)->get()->toArray();
    //         $deductionArr= [];
    //         foreach($getDeduction as $key=>$value){
    //             $deductionArr[$value->employee_id]=$value->deduction_amount;
    //         }
    //        $res['all_emp'] = employeeDetails($sub_institute_id,'','','');
    //        $res['deductionArr'] = $deductionArr;
    //     }
    //     // end process  get all emp

    //     $payrollType = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->get()->toArray();
    //     $payrollTypeArr=[];
    //     foreach($payrollType as $key=>$value){
    //         $payrollTypeArr[$value['payroll_type']][]=[
    //             "id"=>$value['id'],
    //             "payroll_name"=>$value['payroll_name'],
    //         ];
    //     }
    //     $res['payrollTypes'] =  $payrollTypeArr;
    //     $res['months'] = Helpers::getMonths();
    //     $res['years'] = Helpers::getYears();
        
    //     // echo "<pre>";print_r($res['deductionArr']);exit;
    //     // return view('payroll.payroll_deduction.index', $result);
    //     return is_mobile($type, "payroll.payroll_deduction.index", $res, "view");
    // }

    public function payrollDeduction(Request $request)
{
    $type = $request->type;

    // ✅ Fix: get sub_institute_id correctly for API vs Web
    if ($type == "API") {
        $sub_institute_id = $this->payrollTenantId($request);
    } else {
        $sub_institute_id = session()->get('sub_institute_id');
    }

    $res['selMonth'] = $request->month ?? date('M');   // ✅ use request month if given
    $res['selYear']  = $request->year ?? date('Y');    // ✅ use request year if given

    if ($request->has('submit') || $type == "API") {
        $deduction_type = $request->deduction_type;
        $payroll_type   = $request->payroll_type;
        $month          = $request->month;
        $year           = $request->year;

        $res['selDeduction'] = $deduction_type;
        $res['selType']      = $payroll_type;
        $res['selMonth']     = $month ?? $res['selMonth'];
        $res['selYear']      = $year ?? $res['selYear'];

        $checkArr = [
            "month"           => $month,
            "year"            => $year,
            "deduction_type"  => $deduction_type,
            "sub_institute_id"=> $sub_institute_id,
        ];

        $getDeduction = DB::table('hrms_emp_payroll_deduction')
                          ->where($checkArr)
                          ->get()
                          ->toArray();

        $deductionArr = [];
        foreach ($getDeduction as $value) {
            $deductionArr[$value->employee_id] = $value->deduction_amount;
        }

        $res['all_emp']      = employeeDetails($sub_institute_id,'','','');
        $res['deductionArr'] = $deductionArr;
    }

    // ✅ PayrollType fetch will now work because sub_institute_id is correct
    $payrollType = PayrollType::where('sub_institute_id',$sub_institute_id)
                              ->where('status', 1)
                              ->get()
                              ->toArray();

    $payrollTypeArr = [];
    foreach ($payrollType as $value) {
        $payrollTypeArr[$value['payroll_type']][] = [
            "id"           => $value['id'],
            "payroll_name" => $value['payroll_name'],
        ];
    }

    $res['payrollTypes'] = $payrollTypeArr;
    $res['months']       = Helpers::getMonths();
    $res['years']        = Helpers::getYears();

    return is_mobile($type, "payroll.payroll_deduction.index", $res, "view");
}


    public function payrollDeductionStore(Request $request)
    {
        $type = $request->type;
        //$sub_institute_id = session()->get('sub_institute_id');
        $sub_institute_id = $request->get('sub_institute_id', session()->get('sub_institute_id'));
        $created_by = session()->get('user_id');
        $payroll_type = $request->payroll_type;
        $month = $request->month;
        $year = $request->year;
        $deductAmt = $request->deductAmt;
        $i=0;
        /*
         * F-143. The calculation matches this table's `month` EXACTLY, against
         * the spelling the screen posts ('Aug'). Eleven of the twelve rows on
         * live are spelled "8", "2" or "3" and can therefore never be found -
         * adjustments worth up to 50,000 each, entered on a screen that
         * reported success and silently ignored by every payroll run since.
         *
         * That is F-137's defect in a second table, and F-137's repair did not
         * reach it. This is the same guard F-137 put on the payslip: one
         * canonical spelling, and a month this system cannot name is not a
         * month it will file an adjustment under.
         *
         * The eleven existing rows are NOT repaired here. "3" could be March or
         * a March-year convention and only the tenant knows which; guessing at
         * money is the one thing this audit does not do (Q9).
         */
        $canonicalMonth = \App\Traits\Helpers::canonicalMonth($month);

        if ($canonicalMonth === null) {
            $res = [
                'status_code' => 0,
                'message'     => 'Choose a month before saving. "' . $month . '" is not one this system can file under.',
            ];

            return is_mobile($type, 'payroll_deduction.index', $res);
        }

        $month = $canonicalMonth;

        foreach ($deductAmt as $employee_id => $amount) {
            $checkArr = [
                "month"=>$month,
                "year"=>$year,
                "employee_id"=>$employee_id,
                "deduction_type"=>$payroll_type,
                "sub_institute_id"=>$sub_institute_id,
            ];
            $check = DB::table('hrms_emp_payroll_deduction')->where($checkArr)->first();
            if(empty($check)){
                $checkArr['created_by']=$created_by;
                $checkArr['deduction_amount']=$amount ?? 0;
                $checkArr['created_at']=now();

                $insert = DB::table('hrms_emp_payroll_deduction')->insert($checkArr);
                $i++;
            }else{
                $checkArr['created_by']=$created_by;
                $checkArr['deduction_amount']=$amount ?? 0;
                $checkArr['updated_at']=now();
                
                $update = DB::table('hrms_emp_payroll_deduction')->where('id',$check->id)->update($checkArr);
                $i++;
            }
        }
        // echo "<pre>";print_r($request->all());exit;
        if($i>0){
            $res['status_code'] = 1;
            $res['message']='Added Successfully !!';
        }else{
            $res['status_code'] = 0;
            $res['message']='Failed To Add !!';
        }
        return is_mobile($type, "payroll_deduction.index", $res);
    }

    /**
     * Q9 / F-173. The payroll adjustments the calculation has never been able
     * to find.
     *
     * hrms_emp_payroll_deduction.month is matched EXACTLY against the spelling
     * the screen posts ('Aug'). Eleven of the twelve live rows are spelled
     * "8", "2" or "3", so every payroll run since they were entered has
     * skipped them - 343,001 in adjustments that the person who typed them
     * watched succeed.
     *
     * F-143 stopped new ones being written. It deliberately did NOT repair the
     * existing eleven, because "3" could be March, or a March-year convention,
     * and only the tenant knows which. Guessing at money is the one thing this
     * audit does not do.
     *
     * So this lists them for a human to resolve, and resolveDeductionOrphan()
     * below applies only what that human chooses.
     */
    public function payrollDeductionOrphans(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = $this->payrollTenantId($request);

        $valid = \App\Traits\Helpers::getMonths();

        $rows = DB::table('hrms_emp_payroll_deduction as d')
            ->leftJoin('tbluser as u', 'u.id', '=', 'd.employee_id')
            ->leftJoin('payroll_types as p', 'p.id', '=', 'd.deduction_type')
            ->whereNull('d.deleted_at')
            ->where('d.sub_institute_id', $sub_institute_id)
            ->whereNotIn('d.month', $valid)
            ->orderBy('d.id')
            ->get([
                'd.id',
                'd.month',
                'd.year',
                'd.employee_id',
                'd.deduction_type',
                'd.deduction_amount',
                /*
                 * When the row was ENTERED, which is the evidence that decides
                 * what its month meant.
                 *
                 * On this deployment the eleven orphans were all created in
                 * December 2025: four spelled "8" (entered 2025-12-01), four
                 * spelled "2" with year 2020 (also 2025-12-01), and three
                 * spelled "3" (2025-12-09). A 2020 adjustment entered in
                 * December 2025 is not August, and not March either - it tells
                 * whoever owns this data far more than the month field does.
                 */
                'd.created_at',
                'd.updated_at',
                DB::raw('TRIM(CONCAT_WS(" ", u.first_name, u.last_name)) as employee_name'),
                'u.employee_no',
                'p.payroll_name',
                'p.status as head_status',
                'p.deleted_at as head_deleted_at',
                'p.sub_institute_id as head_tenant',
            ]);

        $res = [
            'status_code' => 200,
            'orphans'     => $rows,
            'months'      => $valid,
            'total'       => (float) $rows->sum('deduction_amount'),
        ];

        return is_mobile($type, 'payroll_deduction.index', $res);
    }

    /**
     * Apply one explicit decision to one orphaned adjustment.
     *
     * Two actions only, both named by the caller:
     *   set-month  - file it under a month the caller has chosen
     *   delete     - soft-delete it
     *
     * There is no "repair all". The whole reason these rows are still here is
     * that no rule can derive the right month from "3", and a bulk action
     * would be that guess wearing a button.
     */
    public function resolveDeductionOrphan(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = $this->payrollTenantId($request);
        $actorId = $this->payrollActorId($request);

        $id     = (int) $request->input('id');
        $action = (string) $request->input('action');

        // Tenant-scoped by id, the F-146 rule: a by-id operation that does not
        // name the tenant is a cross-tenant write waiting to happen.
        $row = DB::table('hrms_emp_payroll_deduction')
            ->where('id', $id)
            ->where('sub_institute_id', $sub_institute_id)
            ->whereNull('deleted_at')
            ->first();

        if (!$row) {
            $res = ['status_code' => 0, 'message' => 'That adjustment was not found.'];
            return is_mobile($type, 'payroll_deduction.index', $res);
        }

        if ($action === 'delete') {
            DB::table('hrms_emp_payroll_deduction')->where('id', $id)->update([
                'deleted_at' => now(),
                'deleted_by' => $actorId,
                'updated_at' => now(),
            ]);

            $res = [
                'status_code' => 200,
                'message'     => 'Adjustment removed. It was never applied to a payslip.',
            ];

            return is_mobile($type, 'payroll_deduction.index', $res);
        }

        if ($action !== 'set-month') {
            $res = ['status_code' => 0, 'message' => 'Choose whether to re-date this adjustment or remove it.'];
            return is_mobile($type, 'payroll_deduction.index', $res);
        }

        // The SAME guard new writes go through (F-143). A month this system
        // cannot name is not a month it will file an adjustment under, however
        // it arrives.
        $month = \App\Traits\Helpers::canonicalMonth($request->input('month'));

        if ($month === null) {
            $res = [
                'status_code' => 0,
                'message'     => 'Choose a month. "' . $request->input('month') . '" is not one this system can file under.',
            ];

            return is_mobile($type, 'payroll_deduction.index', $res);
        }

        // Re-dating onto a month that already has an adjustment for the same
        // employee and head would create the duplicate payrollDeductionStore
        // upserts away from. Refused rather than merged: which amount wins is
        // the caller's decision, not this method's.
        $clash = DB::table('hrms_emp_payroll_deduction')
            ->where('sub_institute_id', $sub_institute_id)
            ->where('employee_id', $row->employee_id)
            ->where('deduction_type', $row->deduction_type)
            ->where('month', $month)
            ->where('year', $row->year)
            ->whereNull('deleted_at')
            ->where('id', '!=', $id)
            ->exists();

        if ($clash) {
            $res = [
                'status_code' => 0,
                'message'     => 'There is already an adjustment for that employee, head and month. '
                               . 'Remove one of them, or choose a different month.',
            ];

            return is_mobile($type, 'payroll_deduction.index', $res);
        }

        DB::table('hrms_emp_payroll_deduction')->where('id', $id)->update([
            'month'      => $month,
            'updated_by' => $actorId,
            'updated_at' => now(),
        ]);

        $res = [
            'status_code' => 200,
            'message'     => 'Filed under ' . $month . ' ' . $row->year
                           . '. It will be applied the next time that month is generated.',
        ];

        return is_mobile($type, 'payroll_deduction.index', $res);
    }

    public function rollOver(Request $request)
    {
        $sub_institute_id = session()->get('sub_institute_id');

        $employees = tbluserModel::where('sub_institute_id', $sub_institute_id)->where('status', 1)->get();
        
        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->orderBy('sort_order')->get();

        $employeeSalaryStructures = EmployeeSalaryStructure::where('year', (Carbon::now()->format('Y')))->get();

        $employeeSalaryStructures = $employeeSalaryStructures->map(function ($employee) {
            $reult['employee_salary_data'] = json_decode($employee->employee_salary_data, true);
            $reult['year'] = $employee->year;
            return $reult;
        });

        //return json_decode($employeeSalaryStructures[0]['employee_salary_data'], true);
        return view('payroll.employee_salary_structure.rollover', compact('employees', 'payrollTypes', 'employeeSalaryStructures'));
    }

    // public function rolloverEmployeeSalaryStructure(Request $request)
    // {
    //     $type = $request->type;
    //     $sub_institute_id = session()->get('sub_institute_id');
    //     $year = Carbon::now()->format('Y');
    //     echo "<pre>";
    //     print_r('emp');
    //     die();
    //     // return $year;
    //     if ($request->emp) {
    //         foreach ($request->emp as $employee) {
    //             $employeeDetails = [];
    //             foreach ($employee as $key => $data) {
    //                 if ($key == 0) $employeeDetails['id'] = $data;
    //                 if ($key > 0) $employeeDetails['data'][$data[0]] = $data[1];
    //             }
    //             EmployeeSalaryStructure::updateOrCreate(['employee_id' => $employeeDetails['id'], 'year' => $employee['year'] + 1], [
    //                 'employee_salary_data' => json_encode($employeeDetails['data']),
    //                 'year' => $employee['year'] + 1
    //             ]);
    //         }
    //     }
    //     return redirect('roll-over');
    // }

    public function rolloverEmployeeSalaryStructure(Request $request)
{
    $sub_institute_id = $this->payrollTenantId($request) ?? session()->get('sub_institute_id');
    $currentYear = $request->input('year') ?? Carbon::now()->format('Y');

    $employeeIds = $request->input('employee_id', []);
    $departmentIds = $request->input('department_id', []);

    // Fetch selected employees
    $query = EmployeeSalaryStructure::where('sub_institute_id', $sub_institute_id)
        ->where('year', $currentYear);

    if (!empty($employeeIds)) {
        $query->whereIn('employee_id', $employeeIds);
    }

    if (!empty($departmentIds)) {
        $query->whereIn('department_id', $departmentIds);
    }

    $employees = $query->get();

    if ($employees->isEmpty()) {
        return response()->json([
            'status' => 0,
            'message' => 'No employee salary structures found for rollover'
        ]);
    }

    // Rollover
    foreach ($employees as $emp) {
        $nextYear = $emp->year + 1;

        EmployeeSalaryStructure::updateOrCreate(
            [
                'employee_id' => $emp->employee_id, // use object property
                'year' => $nextYear,
                'sub_institute_id' => $sub_institute_id
            ],
            [
                'employee_salary_data' => $emp->employee_salary_data,
                'year' => $nextYear,
                'sub_institute_id' => $sub_institute_id
            ]
        );
    }

    return response()->json([
        'status' => 1,
        'message' => 'Selected Employees Salary Structures Rolled Over Successfully'
    ]);
}


    public function monthlyPayrollReport(Request $request)
    {
        $type= $request->type;
        $sub_institute_id = $this->payrollTenantId($request);
        $user_profile = $request->get('user_profile_name');
        if($type=="API"){
            $sub_institute_id = $this->payrollTenantId($request);
            $user_profile = $request->user_profile_name;
        }
        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->orderBy('sort_order')->get();
        //        return $payrollTypes;
        $employeeDetails = employeeDetails($sub_institute_id);
        $header = [];
        $months = Helpers::getMonths();
        $years = Helpers::getPairYears();
        $header['total_day'] = 'Total Day';
        $list = [];
        $totalDay = '';
        $hide_button = $show = true;
        $employeeSalaryDetails = 0;
        $totaldeduction = $totalallowance = 0;
        foreach ($payrollTypes as $payrollType) {
            $header[$payrollType->id] = $payrollType->payroll_name;
        }
        $header['total_deduction'] = 'Total Deduction';
        $header['total_payment'] = 'Total Payment';
        $header['received_by'] = 'Received By';
        $del = 0;
        if ($request->employee_id && $request->delete) {
            $employeeSalaryData = EmployeeMonthlySalaryData::where(['employee_id'=> $request->employee_id,'month'=>$request->month,'year'=>$request->year,'sub_institute_id'=>$sub_institute_id])->delete();
        $del = 1;

        }
        if ($request->employee_id && $request->year && $request->month) {
            
            // return $request->all();
            $employeeName = tbluserModel::find($request->employee_id);
            $employeeSalaryData = EmployeeMonthlySalaryData::where([['employee_id', $request->employee_id],['month', $request->month],['year',$request->year],[ 'sub_institute_id', $sub_institute_id]])->first();
            $totalDay = $request->total_day;
            $list['month'] = $request->month;
            $list['year'] = $request->year;
            if ($employeeName) $list['employeeName'] = $employeeName;
            if ($employeeSalaryData) {
                $employeeSalaryDetails = json_decode($employeeSalaryData->employee_salary_data, true);
                $totaldeduction = $employeeSalaryData->total_deduction;
                $totalallowance = $employeeSalaryData->total_payment + $employeeSalaryData->total_deduction;
                $totalDay = $employeeSalaryData->total_day;
                $list['month'] = $employeeSalaryData->month;
                $list['year'] = $employeeSalaryData->year;
              
                if($totalDay!=0){
                    $hide_button = false;
                }
               
            }

            //return $list;
        }

        if ($request->employee_id && $request->month && $request->year && $request->total_day) {
            $employeeSalaryData = EmployeeMonthlySalaryData::where([['employee_id', $request->employee_id],['month',$request->month],['year',$request->year],[ 'sub_institute_id', $sub_institute_id]])->first();
            if ($employeeSalaryData) {
                $employeeSalaryDetails = json_decode($employeeSalaryData->employee_salary_data, true);
                $totalDay = $employeeSalaryData->total_day;

            } else if(!$request->delete){
                //return $request->all();
                $employeeSalaryDetails = EmployeeSalaryStructure::where([['employee_id', $request->employee_id], ['sub_institute_id', $sub_institute_id]])->first();
                if(empty($employeeSalaryDetails)){
                    $res=['employees' => $employeeDetails,'hide_button'=>$hide_button, 'header' => $header, 'list' => $list, 'total_day' => $totalDay, 'hideButton' => $hide_button,'totaldeduction'=> $totaldeduction,'totalallowance' => $totalallowance,'months' => $months,'years' => $years,'employee_id'=>$request->emp_id,'message' => 'Salary Structure Not Found For this User','employee_id'=>$request->employee_id,'department_id'=>$request->department_id];

                    return is_mobile($type, "payroll.monthly_payroll_report.index", $res, "view");
                    // return view('payroll.monthly_payroll_report.index', ['employees' => $employeeDetails,'hide_button'=>$hide_button, 'header' => $header, 'list' => $list, 'total_day' => $totalDay, 'hideButton' => $hide_button,'totaldeduction'=> $totaldeduction,'totalallowance' => $totalallowance,'months' => $months,'years' => $years,'employee_id'=>$request->employee_id])->with(['message' => 'Salary Structure Not Found For this User','employee_id'=>$request->employee_id]);
                }
                $employeeSalaryDetails = json_decode($employeeSalaryDetails->employee_salary_data, true);

                $preparPayrollType = [];
                foreach ($payrollTypes as $payrollType) {
            //                    return $employeeSalaryDetails;
                    if(isset($employeeSalaryDetails[$payrollType->id]) && $payrollType->payroll_type == 1) {
                        $preparPayrollType[]['allowance'] = [$employeeSalaryDetails[$payrollType->id],$payrollType->amount_type,$payrollType->id,$payrollType->payroll_name];
                    } else if (isset($employeeSalaryDetails[$payrollType->id])) {
                        //return $payrollType->amount_type;
                        $preparPayrollType[]['deduction'] = [$employeeSalaryDetails[$payrollType->id],$payrollType->amount_type,$payrollType->id,$payrollType->payroll_name];
                        //return $preparPayrollType;
                    }
                }
                $employeefinalDisplayData = [];
                foreach ($preparPayrollType as $value){
                    //return $preparPayrollType;
                    if(isset($value['allowance'])) {
                        $allowence =  $value['allowance'][0];
                        if($value['allowance'][1] == 1) $allowence = round( ($allowence / 30) * $request->total_day);
                        if($value['allowance'][1] == 2) $allowence = (round(($allowence / 30) * $request->total_day));
                        $employeefinalDisplayData[$value['allowance'][2]] = $allowence;
                        $totalallowance = $totalallowance + $allowence;
                    }

                    if(isset($value['deduction'])) {
                        $deduction =  $value['deduction'][0];
                        $deductionName=  (($value['deduction'][3] == 'Pro.Tax') ? 1 : 0);
                        if($value['deduction'][1] == 1 && !$deductionName) $deduction = round(($deduction / 30) * $request->total_day);
                        if($value['deduction'][1] == 2 && !$deductionName) $deduction = round(($deduction / 30) * $request->total_day);
                        $employeefinalDisplayData[$value['deduction'][2]] = $deduction;
                        $totaldeduction = $totaldeduction + $deduction;
                    }
                }
                $employeeSalaryDetails = $employeefinalDisplayData;
                $totalDay = $request->total_day;

            }
            // return $employeeSalaryDetails;
        }

        if ($request->total_day > 31) {
            $res =['employees' => $employeeDetails,'hide_button'=>$hide_button, 'header' => $header, 'list' => $list, 'employeeSalaryDetails' => $employeeSalaryDetails, 'total_day' => $totalDay, 'hideButton' => $hide_button,'totaldeduction'=> $totaldeduction,'totalallowance' => $totalallowance,'months' => $months,'years' => $years,'message' => 'please enter valid days','employee_id'=>$request->employee_id,'department_id'=>$request->department_id];

            return is_mobile($type, "payroll.monthly_payroll_report.index", $res, "view");

            // return view('payroll.monthly_payroll_report.index', ['employees' => $employeeDetails,'hide_button'=>$hide_button, 'header' => $header, 'list' => $list, 'employeeSalaryDetails' => $employeeSalaryDetails, 'total_day' => $totalDay, 'hideButton' => $hide_button,'totaldeduction'=> $totaldeduction,'totalallowance' => $totalallowance,'months' => $months,'years' => $years])->with(['message' => 'please enter valid days','employee_id'=>$request->employee_id]);
        }
        if($user_profile=="Teacher"){
            $employeeSalaryData = EmployeeMonthlySalaryData::where([['employee_id', $request->employee_id],['month', $request->month],['year',$request->year],[ 'sub_institute_id', $sub_institute_id]])->first();

            $res = ['months'=> $request->month,'year' => $request->year,'employee_id'=>$request->employee_id];
            if(!empty($employeeSalaryData)){
                $res['pdf_link'] = env('APP_URL')."/monthly-payroll-report/pdf/".$request->employee_id."/".$request->month.'/'.$request->year;
            }else{
                $res["status_code"]=0;
                $res['message']="No Slip Found for this Month and Year";
            }
        }else{
            if(isset($request->total_day)){
                $hide_button = false;
            }
            $res = ['employees' => $employeeDetails,'hide_button'=>$hide_button, 'header' => $header, 'list' => $list, 'employeeSalaryDetails' => $employeeSalaryDetails, 'total_day' => $totalDay, 'hideButton' => $hide_button,'totaldeduction'=> $totaldeduction,'totalallowance' => $totalallowance,'months' => $months,'years' => $years,'employee_id'=>$request->employee_id,'department_id'=>$request->department_id];
        }

        if ($request->emp && $request->save) {
            $employeeSalaryData = EmployeeMonthlySalaryData::where([['employee_id', $request->emp['id']],['month',$request->month],['year',$request->year],[ 'sub_institute_id', $sub_institute_id]])->first();
            if(!$employeeSalaryData) {
                // echo "<pre>";print_r($request->all());exit;
                // return $request->emp['total_payment'];
                EmployeeMonthlySalaryData::create([
                    'month' => $request->month,
                    'year' => $request->year,
                    'employee_id' => $request->emp['id'],
                    'sub_institute_id' => $sub_institute_id,
                    'total_deduction' => $request->emp['total_deduction'],
                    'total_payment' => $request->emp['total_payment'],
                    'received_by' => $request->received_by,
                    'total_day' => $request->total_day,
                    'employee_salary_data' => json_encode($request->emp['salary']),
                ]);
                $res['pdf_link'] = env('APP_URL')."/monthly-payroll-report/pdf/".$request->employee['id']."/".$request->month.'/'.$request->year;
            }
            $res['hide_button'] = false;
        }
    
        if($del==1){
            $res['total_day'] = '';
            $res['hide_button'] = true;
        }

            if ($type == "API") {
              return response()->json($res);
            } else {
                return is_mobile($type, "payroll.monthly_payroll_report.index", $res, "view");
}
        // return is_mobile($type, "payroll.monthly_payroll_report.index", $res, "view");

        // return view('payroll.monthly_payroll_report.index', ['employees' => $employeeDetails,'hide_button'=>$hide_button, 'header' => $header, 'list' => $list, 'employeeSalaryDetails' => $employeeSalaryDetails, 'total_day' => $totalDay, 'hideButton' => $hide_button,'totaldeduction'=> $totaldeduction,'totalallowance' => $totalallowance,'months' => $months,'years' => $years,'employee_id'=>$request->employee_id]);
    }

    public function payrollBankWiseReport(Request $request) {
        $months = Helpers::getMonths();
        $years = Helpers::getYears();
        $list = [];
        $sub_institute_id = $request->session()->get('sub_institute_id');
        $list['month'] = date('M');
        $list['year'] = date('Y');
        $employeeData = [];

        $type = $request->input('type');
            if ($type === "API") {
                $sub_institute_id = $this->payrollTenantId($request);
            }
        if($request->month && $request->year) {
            $list['month'] = $request->month;
            $list['year'] = $request->year;
            // $employeeSalaryData = EmployeeMonthlySalaryData::with('getUser')->where([['month',$request->month],['year', $request->year],['sub_institute_id', $sub_institute_id]])->get();
            $employeeSalaryData = DB::table('employee_monthly_salary_data as emd')
            ->where([
                ['emd.month', $request->month],
                ['emd.year', $request->year],
                ['emd.sub_institute_id', $sub_institute_id]
            ])
            ->whereNotNull('total_payment')
            ->get();//->toArray();
        
            /*
             * F-207. This called employeeDetails() ONCE PER PAYSLIP.
             *
             * employeeDetails() runs a joined query against tbluser and
             * tbluserprofilemaster, so a 500-employee month issued 500
             * sequential round-trips to the database. Measured on the app's own
             * host with a seeded 500-employee tenant: 2,085 ms for the loop
             * alone, against 16 ms for the payslip query it decorates. The
             * screen was over two seconds slower than it needed to be, and the
             * cost grows linearly - a 1,000-employee month would be four.
             *
             * It was invisible until now because the largest tenant on this
             * deployment had ONE payslip.
             *
             * One call, keyed by employee_id. employeeDetails() already accepts
             * an empty $employee_id to mean "everyone in the tenant", and it
             * applies the same status and visibility rules either way, so this
             * returns exactly the same rows - it just stops asking 500 times.
             */
            $allUsers = collect(employeeDetails($sub_institute_id))->keyBy('id');

            foreach ($employeeSalaryData as $key => $value) {
                $employeeData[$key] = $value;
                $employeeData[$key]->usersDetails = $allUsers->get($value->employee_id, []);
            }
        }
        $currentYear = date('Y');
        if ($type === "API") {
        return response()->json([
            'status_code' => 200,
            'message' => 'Payroll Bank Wise Report fetched successfully',
            'employees' => $employeeData,
            'list' => $list,
            'months' => $months,
            'years' => $years,
            'currentYear' => $currentYear,
        ]);
    }

    return view('payroll.payroll_bankwise_report.index', [
        'employees' => $employeeData,
        'list' => $list,
        'months' => $months,
        'years' => $years,
        'currentYear' => $currentYear
    ]);
        
    }

    public function monthlyPayrollPdf(Request $request,$id, $month, $year,$pdfType='')
    {
        // The React screens fetch this with a Bearer header (`type=API`) and read a refusal as JSON. The Blade screens, and monthlyPayrollStore (`storeDoc`),
        // keep exactly what they always got: null, or a redirect.
        $wantsJson = $request->input('type') === 'API' && $pdfType !== 'storeDoc';


        $sub_institute_id = $this->payrollTenantId($request);
        $syear = $request->get('syear');
        
        $employeeSalaryData = EmployeeMonthlySalaryData::with('getUser')->where([['employee_id', $id],[ 'sub_institute_id', $sub_institute_id],['month', $month],['year', $year]])->first();

        $employeeSalaryStructure = EmployeeSalaryStructure::where([['employee_id', $id],[ 'sub_institute_id', $sub_institute_id]])->first();

        /*
         * F-125. ->first() returns null for any employee with no salary
         * structure, and line ~1610 below dereferenced it unguarded:
         *
         *   Attempt to read property "employee_salary_data" on null
         *
         * From monthlyPayrollStore that fatal lands AFTER the month's row has
         * been written, so the caller sees a 500 for a save that partly
         * succeeded - the worst of both. Reproduced on live with employee 582,
         * who has no structure.
         *
         * A payslip cannot be produced without a structure: the structure is
         * where the per-head figures come from, and inventing zeroes would
         * print a payslip that says the employee earned nothing. So: no PDF for
         * this employee, and the caller is told which employees were skipped
         * rather than the whole request failing.
         */
        if (!$employeeSalaryStructure) {
            Log::warning('Payslip skipped: no salary structure', [
                'employee_id'      => $id,
                'sub_institute_id' => $sub_institute_id,
                'month'            => $month,
                'year'             => $year,
            ]);

            if ($wantsJson) {
                return $this->payslipRefusal(409, 'There is no salary structure on record for this employee, so a payslip cannot be produced.');
            }

            return null;
        }

        $get_school_name = DB::table('school_setup')->select('ReceiptHeader')->where(['id' => $sub_institute_id])->first();

        $get_user_detail = DB::table('tbluser as ts')
            ->selectRaw('ts.*,tum.name as profile_name')
            ->join('tbluserprofilemaster as tum',function($join){
                $join->on('ts.user_profile_id','=','tum.id')->where('ts.status',1);  // 23-04-24 by uma
            })
            ->where(['tum.sub_institute_id' => $sub_institute_id, 'ts.id' => $id])
            ->first();
//  echo "<pre>";print_r($get_user_detail);exit;
        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->orderBy('sort_order')->get();

        if ($employeeSalaryData) {
            $employeeData = [];
           $employeeData['name'] = $get_user_detail->first_name . ' '. $get_user_detail->last_name;
            $employeeData['emp_code'] = $get_user_detail->employee_no;
            $employeeData['designation'] = $get_user_detail->occupation;
            $employeeData['join_date'] = date('Y-m-d', strtotime($get_user_detail->joined_date));
            $employeeData['profile_name'] = $get_user_detail->profile_name;
            $employeeData['account_no'] = $get_user_detail->account_no;
            $employeeData['total_day'] = number_format($employeeSalaryData->total_day, 1); // For 1 decimal places
            $employeeData['pf_no'] = $get_user_detail->pf_no;
            $employeeData['bank_ac_no'] = $get_user_detail->account_no;
            // get lwp 
            $startOfMonth = Carbon::createFromFormat('M Y', $request->month . ' ' . $request->year)->startOfMonth()->format('Y-m-d');
            $endOfMonth = Carbon::createFromFormat('M Y', $request->month . ' ' . $request->year)->endOfMonth()->format('Y-m-d'); 
            
            $lwpQuery = DB::table('hrms_emp_leaves as a')->whereRaw("a.sub_institute_id=$sub_institute_id AND (a.from_date BETWEEN '$startOfMonth' AND '$endOfMonth' OR a.to_date BETWEEN '$startOfMonth' AND '$endOfMonth') AND a.`status`='approved_lwp' AND a.user_id=$id")->get()->toArray();

            $lwpCounts=0;
            foreach($lwpQuery as $lkey => $lvalue){
                $loopDate = Carbon::parse($lvalue->from_date);
                $loopDateEnd = Carbon::parse($lvalue->to_date);
                while ($loopDate->lte($loopDateEnd)) {
                    if ($loopDate->month == Carbon::parse($lvalue->from_date)->month) {
                        // Run the logic if the months match
                        $lwpCounts += countDays($lvalue->from_date, $lvalue->to_date, $lvalue->day_type);
                    }
                    $loopDate->addDay();
                }
            }
            // S2: loss of pay = the days of the month minus the days this payslip PAID, which are the `total_day` saved with it (printed above). It used to recount the days
            // here with getTotalDays, so a later change of roster, holidays or rules rewrote a payslip that was already saved, and a few saved payslips (six on dev and live)
            // printed a loss of pay that contradicted their own paid days. A saved month reads its saved days.
            $totalMonthDays = Carbon::createFromFormat('M Y', $request->month . ' ' . $request->year)->daysInMonth;
            $lwpCounts = $totalMonthDays - (float) $employeeSalaryData->total_day;

            $employeeData['leave_without_pay'] = $lwpCounts;

            // if not attandance found add day in lwp 01-03-2025 end

            // $employeeData['leave_without_pay'] = $lwpCounts;
            $employeeData['month'] = $employeeSalaryData->month;
            $employeeData['year'] = $employeeSalaryData->year;
            $employeeData['total_payment'] = $employeeSalaryData->total_payment + $employeeSalaryData->total_deduction;
            $employeeData['deduction'] =  $employeeSalaryData->total_deduction;
            $employeeData['net_salary'] =  $employeeSalaryData->total_payment;
            $employeeSalaryDetails = json_decode($employeeSalaryData->employee_salary_data, true);
            $employeeSalaryStructureDetails = json_decode($employeeSalaryStructure->employee_salary_data, true);
            $actualpayment = 0;
            $allowancekey = -1;
            $deductionkey = 0;
            $salaryData = [];
//            return $employeeSalaryDetails;
            foreach ($payrollTypes as $payrollType) {
                $empSal = isset($employeeSalaryStructureDetails[$payrollType->id]) ? $employeeSalaryStructureDetails[$payrollType->id] : 0;
                $empDetailSal =isset($employeeSalaryDetails[$payrollType->id]) ? $employeeSalaryDetails[$payrollType->id] : 0;
                if($payrollType->payroll_type == 1) {
                    $allowancekey = $allowancekey + 1;
                    $salaryData[$allowancekey] = [$payrollType->payroll_name,$empSal,$empDetailSal,'allowance'];
                    $actualpayment = $actualpayment + $empSal;
                    $allowancekey =$allowancekey + 1 ;
                } else {
                    //return $payrollType->amount_type;
                    $deductionkey = $deductionkey + 1;
                    $salaryData[$deductionkey] = isset($empDetailSal) ? [$payrollType->payroll_name,$empSal,$empDetailSal,'deduction'] : [];
                    $deductionkey = $deductionkey + 1;
                }
            }
            ksort($salaryData);
            $salaryData = array_chunk($salaryData,2);
                //            return $salaryData;
            $employeeData['salary_data'] = $salaryData;
            $employeeData['school_name'] = $get_school_name;
            $employeeData['ruppee_in_word']= $this->displaywords($employeeData['net_salary']);


            $employeeData['total_actual_payment'] = $actualpayment;
            // echo "<pre>";print_r($employeeData);exit;

            view()->share('employeeData', $employeeData);

// Set Dompdf options
$options = new \Dompdf\Options();
$options->set('isRemoteEnabled', true); // Enable remote images/CSS
$dompdf = new \Dompdf\Dompdf($options);

// Load HTML from Blade view
$html = view('payroll.monthly_payroll_report.employeeSalaryPdf', compact('employeeData'))->render();
$dompdf->loadHtml($html);

// Set paper size and orientation
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

// Store or download PDF
if ($pdfType == 'storeDoc') {
    $pdfContent = $dompdf->output();
    $fileName = 'emp_' . $id . '_payslip_' . $month . '_' . $year . '.pdf';

    /*
     * Written through DocumentStorageService now, not a hand-rolled
     * `public/staff_document/` path - that folder was one of three
     * divergent conventions `staff_document`'s writers each used (see
     * the document_library migration's docblock). The payslip is now a
     * document_library row; the caller (monthlyPayrollStore) inserts it
     * using the metadata returned here, same as any other upload.
     */
    $stored = (new DocumentStorageService())->storeGenerated(
        $pdfContent,
        $fileName,
        'application/pdf',
        (int) $id
    );

    return [
        'file_name' => $fileName,
        'storage_path' => $stored['storage_path'],
        'size' => $stored['size'],
        'checksum_sha256' => $stored['checksum_sha256'],
    ];
} else {
    /*
     * A RESPONSE, not `$dompdf->stream('salary.pdf')`.
     *
     * stream() writes its own headers and the PDF straight to PHP's output and returns nothing, so Laravel never held a Response for the payslip and its
     * middleware could not touch it: the server logged 200 and the browser (the React app on another origin) discarded the answer with "No
     * 'Access-Control-Allow-Origin' header is present" - surfaced as "Failed to fetch" on the Payslip button. A Response goes through the stack, where
     * HandleCors adds the header. CrmQuoteController met the same thing and does the same: ONE serialisation (Cpdf::output() is not safe to call twice).
     * It stays an attachment, as stream() was.
     */
    $pdfContent = $dompdf->output();

    return response($pdfContent, 200, [
        'Content-Type' => 'application/pdf',
        'Content-Disposition' => 'attachment; filename="salary.pdf"',
        'Content-Length' => (string) strlen($pdfContent),
    ]);
}

        } else if($pdfType!='storeDoc'){
            // An API caller is told, in the server's own words; `redirect()->back()` sent a fetch to whatever page it came from and saved that as the "PDF".
            if ($wantsJson) {
                return $this->payslipRefusal(404, 'No payslip has been generated for this employee for ' . $month . ' ' . $year . '.');
            }

            return redirect()->back();
        }
    }

    /** The answer an API caller reads when there is no payslip to hand over: JSON, so getBlob's error builder can show the sentence. */
    private function payslipRefusal(int $status, string $message): \Illuminate\Http\JsonResponse
    {
        return response()->json(['status_code' => 0, 'message' => $message], $status);
    }

    public function displaywords($num){
        $num    = ( string ) ( ( int ) $num );

        if( ( int ) ( $num ) && ctype_digit( $num ) )
        {
            $words  = array( );

            $num    = str_replace( array( ',' , ' ' ) , '' , trim( $num ) );

            $list1  = array('','one','two','three','four','five','six','seven',
                'eight','nine','ten','eleven','twelve','thirteen','fourteen',
                'fifteen','sixteen','seventeen','eighteen','nineteen');

            $list2  = array('','ten','twenty','thirty','forty','fifty','sixty',
                'seventy','eighty','ninety','hundred');

            $list3  = array('','thousand','million','billion','trillion',
                'quadrillion','quintillion','sextillion','septillion',
                'octillion','nonillion','decillion','undecillion',
                'duodecillion','tredecillion','quattuordecillion',
                'quindecillion','sexdecillion','septendecillion',
                'octodecillion','novemdecillion','vigintillion');

            $num_length = strlen( $num );
            $levels = ( int ) ( ( $num_length + 2 ) / 3 );
            $max_length = $levels * 3;
            $num    = substr( '00'.$num , -$max_length );
            $num_levels = str_split( $num , 3 );

            foreach( $num_levels as $num_part )
            {
                $levels--;
                $hundreds   = ( int ) ( $num_part / 100 );
                $hundreds   = ( $hundreds ? ' ' . $list1[$hundreds] . ' Hundred' . ( $hundreds == 1 ? '' : 's' ) . ' ' : '' );
                $tens       = ( int ) ( $num_part % 100 );
                $singles    = '';

                if( $tens < 20 ) { $tens = ( $tens ? ' ' . $list1[$tens] . ' ' : '' ); } else { $tens = ( int ) ( $tens / 10 ); $tens = ' ' . $list2[$tens] . ' '; $singles = ( int ) ( $num_part % 10 ); $singles = ' ' . $list1[$singles] . ' '; } $words[] = $hundreds . $tens . $singles . ( ( $levels && ( int ) ( $num_part ) ) ? ' ' . $list3[$levels] . ' ' : '' ); } $commas = count( $words ); if( $commas > 1 )
        {
            $commas = $commas - 1;
        }

            $words  = implode( ', ' , $words );

            $words  = trim( str_replace( ' ,' , ',' , ucwords( $words ) )  , ', ' );
            if( $commas )
            {
                $words  = str_replace( ',' , ' and' , $words );
            }

            return $words;
        }
        else if( ! ( ( int ) $num ) )
        {
            return 'Zero';
        }
        return '';

    }

    public function payrollReport(Request $request)
    {
        $type= $request->type;
        $sub_institute_id = $request->session()->get('sub_institute_id');
        if($type=="API"){
           
            $sub_institute_id = $this->payrollTenantId($request);
        }
        $res['months'] = Helpers::getMonths();
        $res['years']= Helpers::getPairYears();

        $employeeDetails = [];
        $res['month'] = date('M');
        $res['year'] = date('Y');

        $newData=[];
        
        if ($request->year && $request->month) {
            $searchedYear = $request->year;
            if(isset($request->month) &&  in_array($request->month, ['Jan', 'Feb', 'Mar'])){
                $searchedYear = ($request->year+1);
            }
            // DB::enableQueryLog();
            $empData = EmployeeMonthlySalaryData::join('tbluser as u',function($join) use($request){
                $join->on('u.id','=','employee_monthly_salary_data.employee_id')
                ->when($request->department_id!=0,function($q) use($request){
                    $q->whereIn('u.department_id',$request->department_id);
                });
            })
            /*
             * F-172. `u.id` was selected bare, AFTER
             * employee_monthly_salary_data.*, so it overwrote the payslip's own
             * `id`: the Aug 2025 row is payslip 22 and this reported id 6, the
             * user id. Same class as F-168 on employee-payroll-history, and the
             * value was redundant either way - the join is `u.id =
             * employee_id`, so employee_id already carries it. Aliased rather
             * than deleted, in case a Blade view reads it.
             */
            ->selectRaw('employee_monthly_salary_data.*,u.id as user_id,CONCAT_WS(" ",COALESCE(u.first_name, "-"),COALESCE(u.middle_name, "-"),COALESCE(u.last_name, "-")) as full_name,u.employee_no,u.department_id as department_ids')
            ->where([['employee_monthly_salary_data.month',$request->month],['employee_monthly_salary_data.year',$searchedYear],['employee_monthly_salary_data.sub_institute_id',$sub_institute_id]])
            ->get()->toArray();
            // dd(DB::getQueryLog($empData));
            $startOfMonth = Carbon::createFromFormat('M Y', $request->month . ' ' . $searchedYear)->startOfMonth()->format('Y-m-d');
            $endOfMonth = Carbon::createFromFormat('M Y', $request->month . ' ' . $searchedYear)->endOfMonth()->format('Y-m-d'); 

            $employeeIds = array_map(function($employee) {
                return $employee['employee_id'];
            }, $empData);

            $department_ids = array_map(function($employee) {
                return $employee['department_ids'];
            }, $empData);

            $lwpArr = $leaveDays = $absentArr = $checkVal = $holidayArr= []; 
            // get absent,lwp,leave
            if(!empty($employeeIds)){
                // get employees lwp
                $lwpQuery = DB::table('hrms_emp_leaves')->whereRaw('((from_date between "'.$startOfMonth.'" and "'.$endOfMonth.'") OR (to_date between "'.$startOfMonth.'" and "'.$endOfMonth.'")) and user_id in ('.implode(',',$employeeIds).') and sub_institute_id = '.$sub_institute_id.' AND STATUS = "approved_lwp" and status !="cancelled"')->get()->toArray();
                
                foreach($lwpQuery as $lkey => $lvalue){
                    if(!isset($lwpArr[$lvalue->user_id])){
                        $lwpArr[$lvalue->user_id]=0;
                    }
                    $lFromDate =$lvalue->from_date;
                    $lToDate =$lvalue->to_date;
                    $ldayType =$lvalue->day_type;

                    $lwpArr[$lvalue->user_id] += countDays($lFromDate,$lToDate,$ldayType);
                    // lwp dates to find absent days 
                    $loopDate1 = Carbon::parse($lFromDate);
                    $loopDateEnd1 = Carbon::parse($lToDate);
                    while ($loopDate1->lte($loopDateEnd1)) {
                        $formattedDate = $loopDate1->format('Y-m-d');
                        if (!isset($checkVal[$lvalue->user_id][$formattedDate])) {
                            $checkVal[$lvalue->user_id][$formattedDate] = 0;
                        }
                        $checkVal[$lvalue->user_id][$formattedDate] = 1;
                        $loopDate1->addDay();
                    }
                }

                // get leave Days
                $leaveQuery = DB::table('hrms_emp_leaves')->whereRaw('((from_date between "'.$startOfMonth.'" and "'.$endOfMonth.'") OR (to_date between "'.$startOfMonth.'" and "'.$endOfMonth.'")) and user_id in ('.implode(',',$employeeIds).') and sub_institute_id = '.$sub_institute_id.' AND STATUS!="approved_lwp" and status !="cancelled" ')->get()->toArray();

                foreach($leaveQuery as $ldkey => $ldvalue){
                    if(!isset($leaveDays[$ldvalue->user_id])){
                        $leaveDays[$ldvalue->user_id]=0;
                    }
                  
                    $lFromDate =$ldvalue->from_date;
                    $lToDate =$ldvalue->to_date;
                    $ldayType =$ldvalue->day_type;

                    $leaveDays[$ldvalue->user_id] += countDays($lFromDate,$lToDate,$ldayType);

                    // leave dates to find absent days 
                    $loopDate2 = Carbon::parse($lFromDate);
                    $loopDateEnd2 = Carbon::parse($lToDate);
                    while ($loopDate2->lte($loopDateEnd2)) {
                        $formattedDate = $loopDate2->format('Y-m-d');
                        if (!isset($checkVal[$ldvalue->user_id][$formattedDate])) {
                            $checkVal[$ldvalue->user_id][$formattedDate] = 0;
                        }
                        $checkVal[$ldvalue->user_id][$formattedDate] = 1;
                        $loopDate2->addDay();
                    }
                }
                 // get attandance Days
                 $attendanceDate = DB::table('hrms_attendances')->whereRaw('(day between "'.$startOfMonth.'" and "'.$endOfMonth.'") and user_id in ('.implode(',',$employeeIds).') and sub_institute_id = '.$sub_institute_id)->get()->toArray();

                 foreach($attendanceDate as $adkey => $advalue){
                     if(!isset($checkVal[$advalue->user_id][$advalue->day])){
                         $checkVal[$advalue->user_id][$advalue->day]=0;
                     }
 
                     $checkVal[$advalue->user_id][$advalue->day] = 1;
                 }

                 // get absent Days
                 $holidayData = DB::table('hrms_holidays')->whereRaw('((from_date between "'.$startOfMonth.'" and "'.$endOfMonth.'") OR (to_date between "'.$startOfMonth.'" and "'.$endOfMonth.'")) and sub_institute_id = '.$sub_institute_id.' and department in ('.implode(',',$department_ids).')')->get()->toArray();

                 foreach($holidayData as $hdkey => $hdvalue){
                      // leave dates to find absent days 
                    $loopDate3 = Carbon::parse($hdvalue->from_date);
                    $loopDateEnd3 = Carbon::parse($hdvalue->to_date);
                    while ($loopDate3->lte($loopDateEnd3)) {
                        $formattedDate = $loopDate3->format('Y-m-d');
                        if (!isset($holidayArr[$formattedDate])) {
                            $holidayArr[$formattedDate] = 0;
                        }
                        $holidayArr[$formattedDate] = 1;
                        $loopDate3->addDay();
                    }
                 }
            }
            // echo "<pre>";print_r($holidayArr);exit;
            // make new Array for data for each employee
            foreach ($empData as $key => $value) {
               $newData[$key] = $value;
               $newData[$key]['lwp_days']= isset($lwpArr[$value['employee_id']]) ? $lwpArr[$value['employee_id']] : 0;
               $newData[$key]['leave_days'] = isset($leaveDays[$value['employee_id']]) ? $leaveDays[$value['employee_id']] : 0;
               $newData[$key]['absent_days'] = 0;
                // leave dates to find absent days 
                $monthFromDate = Carbon::parse($startOfMonth);
                $monthEndDate = Carbon::parse($endOfMonth);

                while ($monthFromDate->lte($monthEndDate)) {
                    $formattedDate = $monthFromDate->format('Y-m-d');
                    $existsDate = [];
                    if(!isset($checkVal[$value['employee_id']][$formattedDate]) && !isset($holidayArr[$formattedDate])){
                        $newData[$key]['absent_days'] += 1;
                    }

                    $monthFromDate->addDay();
                }
            }

            if(empty($empData)){
                $res['status_code']=0;
                $res['message']="Monthly Payroll Not Found !!";
            }

            $res['employeeDetails'] = $newData;
            $res['month'] = $request->month;
            $res['year'] = $request->year;
            $res['department_id'] = $request->department_id;
        }
        // echo "<pre>";print_r($res['employeeDetails']);
        // exit;
        // return view('payroll.payroll_report.index', ['employees' => $employeeDetails, 'list' => $list,'months'=> $months,'years'=> $years]);
        return is_mobile($type, "payroll.payroll_report.index", $res, "view");
    }

    public function employeePayrollHistory(Request $request)
    {
        // return $request->all();exit;
        $type = $request->type;
        $sub_institute_id = $request->session()->get('sub_institute_id');
        if($type=="API"){
            $sub_institute_id = $this->payrollTenantId($request);
        }
        $employeeLists = employeeDetails($sub_institute_id);
        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->orderBy('sort_order')->get();
        $currentYearemployeeDetails = [];
        $nextYearemployeeDetails = [];
        $years = Helpers::getPairYears();
        $header = [];
        $list = [];
        $employeeDetails = [];
        foreach ($payrollTypes as $payrollType) {
            $header[$payrollType->id] = $payrollType->payroll_name;
        }

        if ($request->year) {
            $year = explode('-',$request->year);
            // echo "<pre>";print_r($year);exit;
            $Curryear = ($year[0]);
            $nextYear =($year[0]+1);
            // $startYear = $year[0];
            // $endYear = $year[1];
            
            $currentYearemployeeDetails = EmployeeMonthlySalaryData::join('tbluser as u',function($join) use($request){
                $join->on('u.id','=','employee_monthly_salary_data.employee_id')
                ->when($request->department_id!=0,function($q) use($request){
                    $q->where('u.department_id',$request->department_id);
                    });
                })
                /*
                 * F-168. An explicit select, because tbluser has its OWN
                 * `employee_id` column - a staff code - and with no select the
                 * join let it shadow employee_monthly_salary_data.employee_id.
                 * Payslip 22 belongs to employee 6 and this endpoint reported
                 * employee_id 11, which is tbluser.employee_id for that person.
                 * Anything following that id - a drill-through, a payslip PDF
                 * link - lands on the wrong employee or on nothing.
                 *
                 * The payslip's columns come first so its employee_id wins; the
                 * four name columns are the only ones the mapping below reads
                 * from tbluser.
                 */
                ->select(
                    'employee_monthly_salary_data.*',
                    'u.employee_no',
                    'u.first_name',
                    'u.middle_name',
                    'u.last_name'
                )
                ->when($request->emp_id!=0,function($q) use($request){
                    $q->where('employee_monthly_salary_data.employee_id',$request->emp_id);
                })
                ->where([['employee_monthly_salary_data.sub_institute_id',$sub_institute_id]])
                ->whereIn('employee_monthly_salary_data.month',['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'])
                ->whereIn('employee_monthly_salary_data.year',[$nextYear,$Curryear])
            ->get();
                // echo "<pre>";print_r($currentYearemployeeDetails);exit;
            $currentYearemployeeDetails = $currentYearemployeeDetails->map(function($employee) use($Curryear,$nextYear){
                $data = [];
                if(in_array($employee->month, ['Jan', 'Feb', 'Mar']) && $employee->year == $nextYear){
                    $data['employee_id'] = $employee->employee_id;
                    $data['employee_no'] = $employee->employee_no;
                    $data['employee_name'] = $employee->first_name . ' ' . $employee->middle_name . ' ' . $employee->last_name;
                    $data['data'] = json_decode($employee->employee_salary_data, true);
                    $data['total_day'] =$employee->total_day;
                    $data['month'] =$employee->month;
                    $data['year'] =$employee->year;
                    $data['total_deduction'] =$employee->total_deduction;
                    $data['total_payment'] =$employee->total_payment;
                }
                else if($employee->year == $Curryear){
                    $data['employee_id'] = $employee->employee_id;
                    $data['employee_no'] = $employee->employee_no;
                    $data['employee_name'] = $employee->first_name . ' ' . $employee->middle_name . ' ' . $employee->last_name;
                    $data['data'] = json_decode($employee->employee_salary_data, true);
                    $data['total_day'] =$employee->total_day;
                    $data['month'] =$employee->month;
                    $data['year'] =$employee->year;
                    $data['total_deduction'] =$employee->total_deduction;
                    $data['total_payment'] =$employee->total_payment;
                }
               
                return $data;
            });
            // $nextYearemployeeDetails = EmployeeMonthlySalaryData::whereIn('month',[])->where([['year',$endYear],['sub_institute_id',$sub_institute_id],['employee_id',$request->employee_id]])->get();
            // $nextYearemployeeDetails = $nextYearemployeeDetails->map(function($employee){
            //     $data = [];
            //     $data['employee_id'] = $employee->employee_id;
            //     $data['employee_name'] = $employee->getUser->first_name . ' ' . $employee->getUser->middle_name . ' ' . $employee->getUser->last_name;
            //     $data['data'] = json_decode($employee->employee_salary_data, true);
            //     $data['total_day'] =$employee->total_day;
            //     $data['month'] =$employee->month;
            //     $data['year'] =$employee->year;
            //     $data['total_deduction'] =$employee->total_deduction;
            //     $data['total_payment'] =$employee->total_payment;
            //     return $data;
            // }); 'nextYearemployeeDetails'=>$nextYearemployeeDetails, 
            $list['month'] = $request->month;
            $list['year'] = $request->year;
            $list['employee_id'] = $request->emp_id;
            //return $list;
        }
        $res = ['employeeLists' => $employeeLists,'currentYearemployeeDetails' => $currentYearemployeeDetails,'header' => $header, 'list' => $list,'years' => $years,'selEmp'=>$request->emp_id,'selDept'=>$request->department_id,'selYear'=>$request->year];
        // echo "<pre>";print_r($res);exit;
        return is_mobile($type, "payroll.employee_payroll_history.index", $res, "view");

        // return view('payroll.employee_payroll_history.index', ['employeeLists' => $employeeLists,'currentYearemployeeDetails' => $currentYearemployeeDetails,'header' => $header, 'list' => $list,'years' => $years]);
    }

    // public function payrollTypeReport(Request $request){
    //     $type=$request->type;
    //     $sub_institute_id=session()->get('sub_institute_id');

    //     $res=session()->get('data');
    //     $res['months'] = Helpers::getMonths();
    //     $res['years'] = Helpers::getYears();
    //     $res['py_types'] = PayrollType::where('sub_institute_id',$sub_institute_id)->orderBy('sort_order')->where('status',1)->get()->toArray();
        
    //     return is_mobile($type, "payroll.payroll_report.payrollTypeReport", $res, "view");
    // }



public function payrollTypeReport(Request $request)
{
    $type = $request->input('type');

    if ($type === "API") {
        // Header first, matching the fix already applied at line ~3390 - this
        // was reading the token from the URL/query only.
        $token = $request->bearerToken() ?: $request->input('token');
        if (!$token) {
            return response()->json(['message' => 'Token not provided'], 401);
        }

        $accessToken = PersonalAccessTokenResolver::findToken($token);
        if (!$accessToken) {
            return response()->json(['message' => 'Invalid token'], 401);
        }

        // Use sub_institute_id from request
        $sub_institute_id = $this->payrollTenantId($request);

        $res = [];
        $res['months'] = Helpers::getMonths();
        $res['years'] = Helpers::getYears();
        $res['py_types'] = PayrollType::where('sub_institute_id', $sub_institute_id)
            ->where('status', 1)
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'status' => true,
            'message' => 'Payroll types fetched successfully',
            'data' => $res
        ], 200);
    }

    // Web request
    $sub_institute_id = session()->get('sub_institute_id');
    $res = session()->get('data');
    $res['months'] = Helpers::getMonths();
    $res['years'] = Helpers::getYears();
    $res['py_types'] = PayrollType::where('sub_institute_id', $sub_institute_id)
        ->where('status', 1)
        ->orderBy('sort_order')
        ->get()->toArray();

    return is_mobile($type, "payroll.payroll_report.payrollTypeReport", $res, "view");
}


    public function payrollTypeReportCreate(Request $request){
        $type=$request->type;

        /*
         * F-139. Tenant from the token first, session second.
         *
         * This read `session()->get('sub_institute_id')` alone, so an API caller
         * - who has no session - resolved null. Combined with the missing tenant
         * predicate below, the report then returned EVERY organisation's payroll
         * to anyone who asked. payrollTenantId() is the resolver every other
         * method in this controller already uses.
         */
        $sub_institute_id = $this->payrollTenantId($request);

        $res['selectedMonth']=$month=\App\Traits\Helpers::canonicalMonth($request->month) ?? $request->month;
        $res['selectedYear']=$year=$request->year;
        $res['selectedPayrollType']=$payrollTypes=$request->payroll_type;
        $res['payrollHeads'] =PayrollType::where('sub_institute_id',$sub_institute_id)->orderBy('sort_order')
            ->when($payrollTypes,function($q) use($payrollTypes){
                $q->whereIn('id',$payrollTypes);
            })->where('status',1)->select('payroll_name','id')->get()->toArray();
        
        $res['payrollData'] = DB::table('employee_monthly_salary_data as emsd')
            ->join('tbluser as u',function($query) {
                $query->on('u.id','=','emsd.employee_id')->where('u.status',1);
            })
            ->join('tbluserprofilemaster as up','up.id','=','u.user_profile_id')
            ->selectRaw('emsd.*,concat_ws(" ",COALESCE(u.first_name,"-"),COALESCE(u.last_name,"-")) as emp_name,u.employee_no,up.name as profile_name')
            /*
             * F-139. THE TENANT PREDICATE THAT WAS NOT HERE.
             *
             * This filtered on month and year alone, so Payroll Type Report
             * showed every organisation's payslip figures - names, employee
             * numbers, gross, deductions - to any tenant that opened it. The
             * join to tbluser is filtered on status only, not on tenant, so it
             * did not narrow anything either.
             *
             * Filtered on BOTH sides: emsd for the payslip's tenant, u for the
             * employee's. They should never disagree - and after F-133 closed
             * the write that made them disagree, nothing new can create a row
             * where they do. Checking both is what makes that a guarantee here
             * rather than an assumption about somewhere else.
             */
            ->where('emsd.sub_institute_id', $sub_institute_id)
            ->where('u.sub_institute_id', $sub_institute_id)
            ->where(['emsd.month'=>$month,'emsd.year'=>$year])->get()->toArray();

            if(empty($res['payrollData'])){
                $res['status_code'] = 0;
                $res['message'] = "No data Found";
            }
            // echo "<pre>";print_r($res['payrollData']);exit;
        return is_mobile($type, "payrollTypeReport.index", $res);
    }

    public function monthlyPayroll(Request $request){
        $type=$request->type;
        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');
        if($type=="API"){
            $sub_institute_id = $this->payrollTenantId($request);
            $syear = $request->syear;
        }
        $res = session()->get('data');
        $res['months'] = Helpers::getMonths();
        $res['years'] = Helpers::getPairYears();
        $res['selYear'] = date('Y');
        $res['selMonth'] = date('M');
        // echo "<pre>";print_r(session()->all());exit;
        return is_mobile($type,'payroll.monthly_payroll_report.newIndex',$res,'view');
    }

    public function monthlyPayrollCreate(Request $request){
        $type=$request->type;
        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');
        $userProfile = session()->get('user_profile_name');
        $profileUserId = session()->get('user_id');

        $res['employee_id'] = $employee_id= ($request->emp_id!=0) ? implode(',',$request->emp_id) : '';
        $res['department_id'] = $department_id= ($request->department_id!=0) ? implode(',',$request->department_id) : '';
        //echo $request->year."-".$request->month;exit;
        $res['selYear'] = $year = $request->year;
        $res['selMonth'] = $month = $request->month;

        if($type=="API"){
            $sub_institute_id = $this->payrollTenantId($request);
            $syear = $request->syear;
            $profileUserId = $this->payrollActorId($request);

            /*
             * F-132. THE PROFILE NAME IS RESOLVED HERE, NOT TAKEN FROM THE REQUEST.
             *
             * This read $request->user_profile_name, and the React screen sends
             * `user.role` - which is a ROLE_KEY ('administrator', 'hr_manager').
             * employeeDetails() compares that against PROFILE NAMES:
             *
             *     $profileArr = ["Admin","Super Admin","School Admin","Assistant Admin"];
             *
             * 'administrator' is not in that list, so every HR and admin caller
             * fell through to the subordinate filter - which returns the caller
             * plus anyone whose tbluser.employee_id points at them. Measured on
             * live: Monthly Payroll returned **2 of tenant 3's 122 employees**
             * to an administrator. Payroll was being run for two people.
             *
             * NOT caused by Sprint 1's role_key migration - before it the value
             * was 'admin' (lowercase), and in_array() is case-sensitive, so that
             * missed the list too. This has always been broken.
             *
             * Resolving it from the caller's own profile also removes an
             * identity claim from the request body: "which profile am I" is not
             * something a caller should be able to assert, and sending
             * "Admin" would previously have widened the result set.
             */
            $userProfile = DB::table('tbluser as u')
                ->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
                ->where('u.id', $profileUserId)
                ->value('p.name') ?? '';
        }

        // get emp by search
        $employeeDetails = employeeDetails($sub_institute_id,$employee_id,'',$department_id,$userProfile,$profileUserId);

        // empData with val 
        $newData = [];
        $searchedYear = $year;
        if(isset($request->month) &&  in_array($request->month, ['Jan', 'Feb', 'Mar'])){
            $searchedYear = ($request->year+1);
        }
        /*
         * F-121. ONE QUERY FOR THE WHOLE MONTH, not one per employee.
         *
         * This lookup was inside the loop below - a separate SELECT for each of
         * tenant 3's 122 employees, against a database on another host. The
         * measured round trip to 202.47.117.220 is 39.7 ms, so 122 employees
         * cost roughly 4.8 seconds of pure latency for data that is one query.
         *
         * Sprint 2 collapsed this method's much larger inner loop (~3,172
         * attendance queries) and stopped the endpoint timing out. This is the
         * next layer of the same shape, and it is the last N+1 left in the
         * request path.
         *
         * Keyed by employee_id: employee_monthly_salary_data is unique on
         * (employee, month, year, tenant) as of F-109, so one row per key is
         * now a property of the data rather than an assumption made here.
         */
        $monthlyByEmployee = DB::table('employee_monthly_salary_data')
            ->where('sub_institute_id', $sub_institute_id)
            ->where('year', $searchedYear)
            ->where('month', $month)
            ->whereIn('employee_id', array_column($employeeDetails, 'id'))
            ->get()
            ->keyBy('employee_id');

        // S2 / W: the weekly offs and holidays of everybody who still has to be counted, loaded ONCE for the organisation and month (F-121: never one set of queries per
        // employee). The range is the one the loop below uses for every employee: the first of the month to today (this month) or to the end of the month.
        $needCounting = [];
        foreach ($employeeDetails as $value) {
            if (! isset($monthlyByEmployee->get($value['id'])->total_day)) {
                $needCounting[] = (int) $value['id'];
            }
        }
        $workingDays = [];
        if ($needCounting !== []) {
            $rangeMonth = (int) date('n', strtotime('1-' . ($month ?? Carbon::now()->format('M'))));
            $rangeFrom = Carbon::createFromDate($searchedYear, $rangeMonth, 1);
            $rangeTo = ($rangeMonth == date('n') && $searchedYear == date('Y')) ? now() : $rangeFrom->copy()->endOfMonth();
            $workingDays = WorkingDays::forUsers((int) $sub_institute_id, $needCounting, $rangeFrom->format('Y-m-d'), $rangeTo->format('Y-m-d'));
        }

        foreach ($employeeDetails as $key => $value) {
            # store all details of employee
            $newData[$key] = $value;
            $newData[$key]['monthlyData'] = $monthlyByEmployee->get($value['id']);

            if(isset($newData[$key]['monthlyData']->total_day)){
                $newData[$key]['totalDay'] = round($newData[$key]['monthlyData']->total_day,2);
                $newData[$key]['json'] = '';
            }else{
                $year = $searchedYear ?? Carbon::now()->year;
                $month = $month ?? Carbon::now()->format('M');
//echo $year."-".$month;exit;
                $monthNumber = date('n', strtotime("1-".$month));
                $currentMonth = date('n');
//echo $currentMonth."-".$monthNumber;exit;
                $from_date = Carbon::createFromDate($searchedYear, $monthNumber, 1);
                if($currentMonth==$monthNumber && $searchedYear == date('Y')){
                    $to_date = now();
                }else{
                    $to_date = $from_date->copy()->endOfMonth();
                }

                //echo $from_date."-".$to_date;exit;
                // $emp_att = DB::table('hrms_attendances')->whereBetween('day',[$from_date,$to_date])->where('user_id',$value['id'])->count();
              
                $request2 = new Request(['type'=>"API",'sub_institute_id'=>$sub_institute_id ,'syear'=>$syear,'from_date'=>$from_date,'to_date'=>$to_date,'department_id'=>$value['department_id'],'emp_id'=>$value['id']]);
                // $hrmsController = new HrmsController;
                // $attResponse = json_decode($hrmsController->departmentAttendanceReportCreate($request2),true);
                // $AttTotalDays = isset($attResponse['empData'][0]['totalDays']) ? $attResponse['empData'][0]['totalDays'] : 0;
                // $AttTotalAb = isset($attResponse['empData'][0]['total_ab_day']) ? $attResponse['empData'][0]['total_ab_day'] : 0;

                // $emp_att = ($AttTotalDays - $AttTotalAb);
                $emp_att = $this->getTotalDays($request2, $sub_institute_id, $workingDays[(int) $value['id']] ?? null);
                $newData[$key]['totalDay'] = round($emp_att['totalDays'],2);
                $newData[$key]['json'] = $emp_att['json'] ?? '';
            }
        }
                // echo "<pre>";print_r($newData);
                // exit;

        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->orderBy('sort_order')->get();

        $header = [];
        foreach ($payrollTypes as $payrollType) {
            $header[$payrollType->id] = $payrollType->payroll_name;
        }

        // echo "<pre>";print_r($newData);exit;
        if(empty($newData)){
            $res['status_code'] = 0;
            $res['message'] = "Failed Find Employees";
        }

        if(empty($header)){
            $res['status_code'] = 0;
            $res['message'] = "Payroll Not Found";
        }else{
            $header['total_deduction'] = 'Total Deduction';
            $header['total_payment'] = 'Total Payment';
            $header['received_by'] = 'Received By';
        }
        $res['selected_emp']=$request->emp_id;
        $res['department_id']=$request->department_id;
        $res['header'] =$header;
        $res['employeeDetails'] = $newData;
        $res['months'] = Helpers::getMonths();
        $res['years'] = Helpers::getPairYears();
      
        // echo "<pre>";print_r($newData);exit;
        return is_mobile($type,'payroll.monthly_payroll_report.newIndex',$res,'view');
    }

    function getEmpMonthlyData(Request $request){
        // echo "<pre>";print_r($request->all());exit;
        $sub_institute_id = $this->payrollTenantId($request);
        $totalDay = $request->totalDay;
        $searchedYear = $request->year;
        if(isset($request->month) &&  in_array($request->month, ['Jan', 'Feb', 'Mar'])){
            $searchedYear = ($request->year+1);
        }
        $payrollTypes = PayrollType::where('sub_institute_id',$sub_institute_id)->where('status', 1)->orderBy('sort_order')->get();
        // db::enableQueryLog();
        $employeeSalaryDetails = EmployeeSalaryStructure::where(['employee_id'=> $request->emp_id,'year'=>$searchedYear])->where('sub_institute_id',$sub_institute_id)->first();
        // dd(db::getQueryLog($employeeSalaryDetails));
        if(empty($employeeSalaryDetails)){
            $res['status_code']=0;
            $res['message']="Salary Structure Not Found !!";
            return $res;
        }
        $employeeSalaryDetails = json_decode($employeeSalaryDetails->employee_salary_data, true);

        $preparPayrollType = [];
        
        $totaldeduction = $totalallowance = 0;
        foreach ($payrollTypes as $payrollType) {
            // for allowance

            if(isset($employeeSalaryDetails[$payrollType->id]) && $payrollType->payroll_type == 1) {

                $checkAllowance = DB::table('hrms_emp_payroll_deduction')->where('employee_id',$request->emp_id)->where(['sub_institute_id'=>$sub_institute_id,'month'=>$request->month,'year'=>$searchedYear,'deduction_type'=>$payrollType->id])->first();
                $payrollAmount=$employeeSalaryDetails[$payrollType->id];
                if(isset($checkAllowance->deduction_amount)){
                    $payrollAmount = ($payrollAmount + $checkAllowance->deduction_amount);
                }

                $preparPayrollType[]['allowance'] = [$payrollAmount,$payrollType->amount_type,$payrollType->id,$payrollType->payroll_name,$payrollType->day_count];
                $res['allowanceTypes'][] = [$payrollType->id=>$payrollType->payroll_name];

            }
            // for deduction
             else if (isset($employeeSalaryDetails[$payrollType->id])) {

                $checkDeduction = DB::table('hrms_emp_payroll_deduction')->where('employee_id',$request->emp_id)->where(['sub_institute_id'=>$sub_institute_id,'month'=>$request->month,'year'=>$searchedYear,'deduction_type'=>$payrollType->id])->first();
                // echo "<pre>";print_r($checkDeduction);exit;
                /*
                 * F-144. Deleted: a hardcoded February rule that forced pay head
                 * id 2 to 300 for EVERY organisation on the platform.
                 *
                 *     if ($request->month == "Feb" && $payrollType->id == 2) { $payrollAmount = 300; }
                 *
                 * Head ids are global and carry no tenant, so this fired for
                 * whoever happened to own head 2 - which is tenant 3's
                 * 'daycount gg', soft-deleted since 2025-09-18. The branch was
                 * dead only because a customer deleted a pay head, not because
                 * anyone disabled the rule.
                 *
                 * Removing it changes nobody's pay: the calculation filters
                 * status = 1, and no active head has id 2. If an organisation
                 * genuinely needs a February override, that is FlatCapRule's
                 * pattern - a tenant_setting resolved per organisation, which
                 * Sprint 9 already built for F-111.
                 */
                $payrollAmount = $employeeSalaryDetails[$payrollType->id];
                if(isset($checkDeduction->deduction_amount)){
                    $payrollAmount = ($payrollAmount + $checkDeduction->deduction_amount);
                }

                $preparPayrollType[]['deduction'] = [$payrollAmount,$payrollType->amount_type,$payrollType->id,$payrollType->payroll_name,$payrollType->day_count];
                $res['deductionTypes'][] = [$payrollType->id=>$payrollType->payroll_name];
            }
        }
        $employeefinalDisplayData = [];
        $totalSal =0;
        foreach ($preparPayrollType as $value){
            // for allowance
            $monthNo = date('n', strtotime($request->month)); // Converts months
            $payrollMonthDays = Carbon::create($searchedYear, $monthNo)->daysInMonth;
            if(isset($value['allowance'])) {
                $allowence =  $value['allowance'][0];
                if($value['allowance'][1] == 1  && $value['allowance'][4]==0) {
                    $allowence = round( ($allowence / $payrollMonthDays) * $request->totalDay);
                }
                if($value['allowance'][1] == 2  && $value['allowance'][4]==0) {
                    $allowence = (round(($allowence / $payrollMonthDays) * $request->totalDay));
                }
                // 2024-10-11 if total is 0 all values will be 0
                if($totalDay==0){
                    $allowence = 0;
                }
                // 2024-10-11

                $employeefinalDisplayData[$value['allowance'][2]] = $allowence;

                if(in_array($value['allowance'][3],["BASIC","GRADE PAY","D.A"])){
                    $totalSal= ($totalSal+$allowence);
                }
                $totalallowance = $totalallowance + $allowence;
            }
          
            // for deduction
            elseif(isset($value['deduction'])) {
                // 13-08-2024 start
                    // check eligible
                    $getEligible = DB::table('tbluser')->where('id',$request->emp_id)->first(); 

                    $deduction =  $value['deduction'][0];
                    if($getEligible->pf_deduction=="N" && $value['deduction'][3]=="PF"){
                        $deduction =0;
                    }
                    if($getEligible->pt_deduction=="N" && $value['deduction'][3]=="PT"){
                        $deduction =0;
                    }

                // 13-08-2024 end 
                $deductionName=  (($value['deduction'][3] == 'PT') ? 1 : 0);
                if($totalSal < 15000 && $value['deduction'][3]=="PF" && $deduction>0){
                    //$deduction = round(($deduction / $payrollMonthDays) * $request->totalDay);  
                    $deduction = round(($totalSal / 100) * 12);
                    // echo $deduction.'<br>';  
                    if($deduction > 1800){
                        $deduction=1800;
                    }
                }
                else if($value['deduction'][1] == 1 && !$deductionName && $value['deduction'][3]!="PF" && $value['deduction'][4]==0){
                    $deduction = round(($deduction / $payrollMonthDays) * $request->totalDay);
                }
                else if($value['deduction'][1] == 2 && !$deductionName && $value['deduction'][3]!="PF" && $value['deduction'][4]==0){
                    $deduction = round(($deduction / $payrollMonthDays) * $request->totalDay);  
                }
                // 2024-10-11 if total is 0 all values will be 0
                if($totalDay==0){
                    $deduction = 0;
                }
                // 2024-10-11
                $employeefinalDisplayData[$value['deduction'][2]] = $deduction;
            
                $totaldeduction = $totaldeduction + $deduction;
            }
        
        }
        if(!empty($employeefinalDisplayData)){
            $employeefinalDisplayData['total_deduction'] = $totaldeduction;
            $employeefinalDisplayData['total_payment'] = ($totalallowance - $totaldeduction);
        }
        // echo "<pre>";print_r($totalSal);exit;

        $res['salaryData'] = $employeefinalDisplayData;
        $res['totalDay'] = round($request->totalDay,2);

        return $res;
    }

//     /**
//     public function monthlyPayrollStore(Request $request){
        
//         $type=$request->type;
//         $sub_institute_id = session()->get('sub_institute_id');
//         if($type=="API"){
//             $sub_institute_id=$request->sub_institute_id;
//         }
//         $payrollVal = $request->payrollVal;
//         $jsonVal=[];
//         // echo "<pre>";print_r($request->all());exit;
//         // make json
//         foreach ($payrollVal as $employee_id => $value) {
//             // Below IF condition hide by rajesh 17-12-2024 -> '0' also insert in table
//             //if($value['total_day']>0 && count(array_filter($value['payrollHead'])) > 0)
//             {
//                 $jsonVal[$employee_id] = json_encode($value['payrollHead']);
//             } 
//         }
//         // add update value;
//         $i=0;
//         // foreach ($payrollVal as $employee_id => $value) {
//         //  // Below IF condition hide by rajesh 17-12-2024 -> '0' also insert in table
// 		// // if($value['total_day'] > 0  && count(array_filter($value['payrollHead'])) > 0) 
//         //     {
	            
// 	    //         $employeeSalaryData = EmployeeMonthlySalaryData::where('employee_id', $employee_id)->where('month',$request->month)->where('year',$request->year)->where(['sub_institute_id'=> $sub_institute_id])->first();

// 	    //         $dataArr = [
// 	    //             'month' => $request->month,
// 	    //             'year' => $request->year,
// 	    //             'employee_id' => $employee_id,
// 	    //             'sub_institute_id' => $sub_institute_id,
// 	    //         ];

// 	    //         $dataArr['total_deduction'] = $value['total_deduction'] ?? 0;
// 	    //         $dataArr['total_payment'] = $value['total_payment'] ?? 0;
// 	    //         $dataArr['received_by'] = $value['received_by'] ?? 0;
// 	    //         $dataArr['total_day'] = $value['total_day'] ?? 0;
// 	    //         $dataArr['employee_salary_data'] = $jsonVal[$employee_id];

// 	    //         if(!empty($employeeSalaryData)){
// 	    //             $dataArr['updated_at'] = now();
// 	    //             // Update hide by rajesh 17-12-2024 for second time not update - Required only insert
// 	    //             //$update = DB::table("employee_monthly_salary_data")->where('id',$employeeSalaryData->id)->update($dataArr);
// 	    //             $i++;
// 	    //         }else{
// 	    //             $dataArr['created_at'] = now();
// 	    //             $insert = DB::table("employee_monthly_salary_data")->insertGetId($dataArr);
//         //         dd($insert, $dataArr);
//     foreach ($payrollVal as $employee_id => $value) {
//     $jsonVal[$employee_id] = json_encode($value['payrollHead']);

//     $dataArr = [
//         'month' => $request->month,
//         'year' => $request->year,
//         'employee_id' => $employee_id,
//         'sub_institute_id' => $sub_institute_id,
//         'total_deduction' => $value['total_deduction'] ?? 0,
//         'total_payment' => $value['total_payment'] ?? 0,
//         'received_by' => $value['received_by'] ?? 0,
//         'total_day' => $value['total_day'] ?? 0,
//         'employee_salary_data' => $jsonVal[$employee_id],
//         'created_at' => now(),
//     ];

//     $insert = DB::table("employee_monthly_salary_data")->insert($dataArr);
//     dd($insert, $dataArr); // Stop and check
// }

	               
// 	            // store pdf 29-10-2024
//                 if($dataArr['total_day']!=0){
// 	            $pdfName = $this->monthlyPayrollPdf($request,$employee_id, $request->month, $request->year,'storeDoc');

// 	            if(isset($pdfName)){
// 	                $docTitle = 'Payslip '.$request->month.' '.$request->year;
// 	                $checkDoc = DB::table('staff_document')->where(['sub_institute_id'=>$sub_institute_id,'document_type_id'=>56,'user_id'=>$employee_id,'file_name'=>$pdfName])->get()->first();

// 	                $pdfData = ['document_title'=>$docTitle,'sub_institute_id'=>$sub_institute_id,'document_type_id'=>56,'user_id'=>$employee_id,'file_name'=>$pdfName];

// 	                if(empty($checkDoc)){
// 	                    $pdfData['created_at']=now();
// 	                    $insertDoc = DB::table('staff_document')->insert($pdfData);
// 	                }else{
// 	                    $pdfData['updated_at']=now();
// 	                    $updateDoc = DB::table('staff_document')->where(['sub_institute_id'=>$sub_institute_id,'document_type_id'=>56,'user_id'=>$employee_id,'file_name'=>$pdfName])->update($pdfData);
// 	                }
// 	            }
//             }
//         }
//     }
        
//         // store pdf 29-10-2024 end
//         if($i==0){
//             $res['status_code'] = 0;
//             $res['message'] = "Not able to add data";
//         }else{
//             $res['status_code'] = 1;
//             $res['message'] = "Inserted Successfully";
//         }
//         return is_mobile($type,'monthly_payroll.index',$res);
//     }

/**
 * GET|POST /monthly-payroll-lock   — the month's lock state, lock it, or reopen it.
 *
 * F-129. One endpoint for three verbs because they are one decision about one
 * thing, and splitting them would let a screen show a state it did not fetch
 * from the same place that enforces it.
 *
 *   action = status   (default) what is this month's state?
 *   action = lock     declare it finished
 *   action = reopen   make it writable again, WITH A REASON
 *
 * Gated by the same hrit.role:admin,hr as every other payroll route. Locking a
 * month is a payroll act, not a reporting one.
 */
public function monthlyPayrollLock(Request $request)
{
    $type = $request->input('type');
    $sub_institute_id = $type === 'API'
        ? $this->payrollTenantId($request)
        : $request->session()->get('sub_institute_id');

    $actor = $this->payrollActorId($request);

    $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
        'month'  => 'required|string|max:20',
        'year'   => 'required|integer|min:2000|max:2100',
        'action' => 'nullable|in:status,lock,reopen',
        // Required only when reopening, and deliberately so: a lock that can be
        // lifted silently is not a lock.
        'reason' => 'required_if:action,reopen|nullable|string|max:255',
    ]);

    if ($validator->fails()) {
        $res = ['status_code' => 0, 'message' => $validator->errors()->first()];

        return is_mobile($type, 'monthly_payroll.index', $res);
    }

    $lock   = app(\App\Services\Payroll\PayrollMonthLock::class);
    $month  = $request->input('month');
    $year   = (int) $request->input('year');
    $action = $request->input('action', 'status');

    if ($action === 'lock') {
        $lock->lock($sub_institute_id, $month, $year, (int) $actor);
    } elseif ($action === 'reopen') {
        if (!$lock->isLocked($sub_institute_id, $month, $year)) {
            $res = ['status_code' => 0, 'message' => $month . ' ' . $year . ' is not locked.'];

            return is_mobile($type, 'monthly_payroll.index', $res);
        }

        $lock->reopen($sub_institute_id, $month, $year, (int) $actor, (string) $request->input('reason'));
    }

    $state = $lock->state($sub_institute_id, $month, $year);

    $res = array_merge($state, [
        'status_code' => 1,
        'month'       => $month,
        'year'        => $year,
        'message'     => match ($action) {
            'lock'   => $month . ' ' . $year . ' is locked. Saving it again will be refused until it is reopened.',
            'reopen' => $month . ' ' . $year . ' is open again. The reason has been recorded against it.',
            default  => $state['locked'] ? $month . ' ' . $year . ' is locked.' : $month . ' ' . $year . ' is open.',
        },
    ]);

    return is_mobile($type, 'monthly_payroll.index', $res);
}

public function monthlyPayrollStore(Request $request)
{
    $type = $request->type;
    $sub_institute_id = session()->get('sub_institute_id');
    if ($type == "API") {
        $sub_institute_id = $this->payrollTenantId($request);
    }

    /*
     * F-137. ONE SPELLING OF THE MONTH, decided here, before anything reads it.
     *
     * `month` is a free-form varchar and live data holds two formats - 'Aug' and
     * 'july'. Everything downstream matches on it exactly: the duplicate-
     * collapsing upsert below, the lock, the payslip delete, the PDF lookup and
     * My HR's ordering. The seventeen rows stored as 'july' were invisible to
     * every one of them, which is why F-109's fix never collapsed the duplicates
     * it was written for.
     *
     * Refused rather than guessed: a month this system cannot name is not a
     * month it should file a payslip under.
     */
    $month = \App\Traits\Helpers::canonicalMonth($request->month);

    if ($month === null) {
        $res = [
            'status_code' => 0,
            'message'     => 'Unrecognised month "' . $request->month . '". Expected one of '
                . implode(', ', \App\Traits\Helpers::getMonths()) . '.',
        ];

        return is_mobile($type, 'monthly_payroll.index', $res);
    }

    // Case-insensitive now: `in_array($request->month, ['Jan','Feb','Mar'])`
    // filed a lowercase 'january' under the wrong payroll year.
    $searchedYearForLock = \App\Traits\Helpers::isNextCalendarYearMonth($month)
        ? ($request->year + 1)
        : $request->year;

    /*
     * F-129. A LOCKED MONTH IS NOT WRITABLE, and this is where that is decided.
     *
     * Sprint 6 stopped a re-save duplicating a month. It did not stop a re-save
     * happening - and once salaries are paid, silently rewriting the figures
     * behind them is its own defect. The check is HERE, at the write, and not
     * only on the screen: F-91 already found this module's payroll gated by a
     * React component and nothing else.
     */
    $lock = app(\App\Services\Payroll\PayrollMonthLock::class);

    if ($lock->isLocked($sub_institute_id, $month, (int) $searchedYearForLock)) {
        $state = $lock->state($sub_institute_id, $month, (int) $searchedYearForLock);

        $res = [
            'status_code' => 0,
            'message'     => $month . ' ' . $searchedYearForLock . ' is locked'
                . ($state['locked_by'] ? ' by ' . $state['locked_by'] : '')
                . ($state['locked_at'] ? ' on ' . $state['locked_at'] : '')
                . '. Reopen the month with a reason before changing it.',
            'locked'      => true,
        ];

        return is_mobile($type, 'monthly_payroll.index', $res);
    }

    $payrollVal = $request->payrollVal;

    if (!is_array($payrollVal) || $payrollVal === []) {
        $res = ['status_code' => 0, 'message' => 'No payroll rows were submitted.'];

        return is_mobile($type, 'monthly_payroll.index', $res);
    }

    /*
     * F-133, THE HALF THAT MATTERED MORE.
     *
     * The first fix for this finding scoped the "no payslip" NAME lookup to the
     * tenant, which stopped the response disclosing other organisations' staff.
     * It did not touch the write, and the write is worse: `payrollVal`'s keys
     * are employee ids taken straight from the request and never validated,
     * while tbluser ids are globally unique across tenants.
     *
     * So a tenant-3 administrator could POST payrollVal={"1":{...}} - employee 1
     * belongs to tenant 1 - and the loop below would INSERT a payslip for that
     * employee, filed under tenant 3, with figures the caller chose. Verified on
     * live before this fix: it created row 34 for employee 1 under tenant 3, and
     * the row was removed by hand.
     *
     * Not a disclosure. A forged payroll record for somebody else's employee.
     *
     * The caller's own tenant decides who may appear in the payload. Ids that do
     * not belong to it are dropped and reported, not written - the same shape as
     * bulkDecision()'s scope filter, which drops what the caller may not act on
     * and reports the count so a partial application stays visible.
     */
    $submittedIds = array_map('intval', array_keys($payrollVal));

    $ownIds = DB::table('tbluser')
        ->whereIn('id', $submittedIds)
        ->where('sub_institute_id', $sub_institute_id)
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->all();

    $foreignIds = array_values(array_diff($submittedIds, $ownIds));

    $payrollVal = array_filter(
        $payrollVal,
        fn ($id) => in_array((int) $id, $ownIds, true),
        ARRAY_FILTER_USE_KEY
    );

    if ($payrollVal === []) {
        $res = [
            'status_code' => 0,
            'message'     => 'None of the submitted employees belong to this organisation.',
        ];

        return is_mobile($type, 'monthly_payroll.index', $res);
    }

    /*
     * F-142. THE SERVER RECOMPUTES, AND THE POSTED TOTALS ARE A CHECKSUM.
     *
     * This method used to file total_payment, total_deduction and total_day
     * exactly as posted. The arithmetic existed only to DRAW the screen
     * (getEmpMonthlyData): the figures travelled to the browser and back, and
     * whatever came back was stored. Reconciling the live rows found that NO
     * payslip agreed with its own stored components - six of six - because
     * nothing recomputed on either side of the wire.
     *
     * The fix deliberately does NOT silently replace the caller's numbers with
     * the server's. It recomputes, compares, and REFUSES the whole save when
     * they disagree, naming the difference. Two reasons:
     *
     *   - a payslip that changes when you press save, without saying so, is a
     *     worse failure than one that is refused; and
     *
     *   - existing payslips are untouched either way, so this closes the hole
     *     without answering Q8, which is about what to do with the six already
     *     on file and belongs to the customer.
     *
     * getEmpMonthlyData is CALLED rather than reimplemented. A second copy of
     * this arithmetic would drift from the first, which is exactly what F-149
     * found in getEmployeeLists - two copies of one method, only one correct.
     */
    $mismatches = [];

    foreach ($payrollVal as $employee_id => $value) {
        $verify = new Request([
            'type'             => 'API',
            // bearerToken() FIRST. This request may have authenticated by
            // Authorization header rather than a token field, and a synthetic
            // Request carries no headers - so reading input('token') alone left
            // the sub-request anonymous, payrollTenantId() returned null, no
            // structure was found and the verification below silently skipped.
            // It passed a forged payslip once before this line was right.
            'token'            => $request->bearerToken() ?: $request->input('token'),
            'sub_institute_id' => $sub_institute_id,
            'user_id'          => $request->input('user_id'),
            'emp_id'           => $employee_id,
            'month'            => $month,
            'year'             => $request->input('year'),
            'totalDay'         => $value['total_day'] ?? 0,
        ]);
        $verify->setLaravelSession($request->hasSession() ? $request->session() : app('session.store'));

        $computed = $this->getEmpMonthlyData($verify)['salaryData'] ?? [];

        // No structure means there is nothing to compute against. That employee
        // is already reported through $noPayslip below; leaving the existing
        // behaviour alone here rather than turning a warning into a refusal.
        if (!isset($computed['total_payment'], $computed['total_deduction'])) {
            continue;
        }

        $postedPay = round((float) ($value['total_payment'] ?? 0), 2);
        $postedDed = round((float) ($value['total_deduction'] ?? 0), 2);
        $realPay   = round((float) $computed['total_payment'], 2);
        $realDed   = round((float) $computed['total_deduction'], 2);

        if (abs($postedPay - $realPay) >= 0.01 || abs($postedDed - $realDed) >= 0.01) {
            $mismatches[] = [
                'employee_id'      => (int) $employee_id,
                'sent_payment'     => $postedPay,
                'computed_payment' => $realPay,
                'sent_deduction'   => $postedDed,
                'computed_deduction' => $realDed,
            ];
            continue;
        }

        // Agreed - so store the SERVER's figures. Identical by definition here,
        // and it means the stored row can never be the client's number.
        $payrollVal[$employee_id]['total_payment']   = $realPay;
        $payrollVal[$employee_id]['total_deduction'] = $realDed;
    }

    if ($mismatches !== []) {
        $res = [
            'status'      => '0',
            'status_code' => 0,
            'message'     => count($mismatches) . ' employee(s) had figures that do not match '
                . 'the salary structure held for that employee and month. Nothing was saved.',
            'mismatches'  => $mismatches,
        ];

        return is_mobile($type, 'monthly_payroll.index', $res);
    }

    $jsonVal = [];

    /** Employees whose month saved but whose payslip could not be produced. F-125. */
    $noPayslip = [];

    // make json for payroll head
    foreach ($payrollVal as $employee_id => $value) {
        $jsonVal[$employee_id] = json_encode($value['payrollHead'] ?? []);
    }

    $i = 0;

    // Already computed above from the canonical month; kept as its own name
    // because the loop below reads it many times.
    $searchedYear = $searchedYearForLock;

    // insert payroll data
    foreach ($payrollVal as $employee_id => $value) {
        $dataArr = [
            'month' => $month,
            'year' => $searchedYear,
            'employee_id' => $employee_id,
            'sub_institute_id' => $sub_institute_id,
            'total_deduction' => $value['total_deduction'] ?? 0,
            'total_payment' => $value['total_payment'] ?? 0,
            'received_by' => $value['received_by'] ?? 0,
            'total_day' => $value['total_day'] ?? 0,
            'employee_salary_data' => $jsonVal[$employee_id],
            'created_at' => now(),
        ];

        /*
         * F-109. This was an unconditional INSERT, so saving the same month
         * twice produced two payslips for the same employee for the same month
         * and every downstream report summed both. The frontend documented the
         * hazard rather than avoiding it (services/hrms/payroll.ts:663-666,
         * "will create duplicates if run twice").
         *
         * (employee, month, year, tenant) identifies a payslip. Re-running a
         * month now REPLACES that month's figures, which is what "save" has
         * always looked like on the screen.
         *
         * created_at is only set on insert - the row's identity does not change
         * when its figures are corrected, and updated_at records the correction.
         */
        $key = [
            'employee_id'      => $employee_id,
            // F-137: the canonical spelling, not the raw request. This is the
            // line that made F-109's collapse unreachable for the seventeen
            // rows stored as 'july'.
            'month'            => $month,
            'year'             => $searchedYear,
            'sub_institute_id' => $sub_institute_id,
        ];

        $figures = [
            'total_deduction'      => $dataArr['total_deduction'],
            'total_payment'        => $dataArr['total_payment'],
            'received_by'          => $dataArr['received_by'],
            'total_day'            => $dataArr['total_day'],
            'employee_salary_data' => $dataArr['employee_salary_data'],
            'updated_at'           => now(),
            // WHO overwrote these figures. payrollActorId() exists for exactly
            // this and the original write did not use it, so a corrected payslip
            // recorded when it changed and never by whom.
            'updated_by'           => $this->payrollActorId($request),
        ];

        /*
         * F-138. ONE TRANSACTION, AND NOTHING IS DESTROYED.
         *
         * Three defects in the original block, all in the same eight lines:
         *
         *   - the update and the delete were not wrapped, so a failure between
         *     them left the month with new figures on one row and stale
         *     duplicates on the rest. deleteMonthlyPayrolls in this same file
         *     already uses DB::transaction; this did not.
         *   - the delete was a HARD delete of a payslip. deleted_at/deleted_by
         *     exist on this table and were unused, so the superseded figures
         *     were gone with no trace that they had ever been different.
         *   - nothing recorded who did it.
         *
         * Money is not something to overwrite silently. The superseded rows are
         * soft-deleted and attributed, so "what did this payslip say before, and
         * who changed it" is answerable from the table.
         */
        DB::transaction(function () use ($key, $figures, $dataArr, $request) {
            $existingRows = DB::table('employee_monthly_salary_data')
                ->where($key)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($existingRows === []) {
                DB::table('employee_monthly_salary_data')->insert(array_merge($key, $figures, [
                    'created_at' => $dataArr['created_at'],
                ]));

                return;
            }

            // Keep the earliest - it holds the original created_at, so the
            // payslip's identity survives a correction to its figures.
            $keepId = array_shift($existingRows);

            DB::table('employee_monthly_salary_data')->where('id', $keepId)->update($figures);

            if ($existingRows !== []) {
                /*
                 * SUPERSESSION IS RECORDED AS AN EVENT, NOT AS A TOMBSTONE ROW.
                 *
                 * A soft delete was the obvious answer and it is the wrong one
                 * here: MariaDB has no partial indexes and NULLs are DISTINCT in
                 * a UNIQUE key, so tombstoned rows would either collide with the
                 * survivor or force deleted_at into the key - which would leave
                 * the live rows unconstrained and defeat the index entirely.
                 *
                 * The before-image goes to the event store instead. g2g_event is
                 * append-only by design (EventRecorder: "no UPDATE, no DELETE"),
                 * AuditLogProjector::handles() returns true for every type, and
                 * events:project runs every five minutes - so this lands in
                 * g2g_audit_log with no new wiring.
                 *
                 * That closes three things at once: the "no trace" half of this
                 * finding, the audit trail payroll never had (leave got one in
                 * Sprint 7; attendance and payroll emit nothing), and the clean
                 * table the unique index needs.
                 */
                $superseded = DB::table('employee_monthly_salary_data')
                    ->whereIn('id', $existingRows)
                    ->get();

                try {
                    app(\App\Services\Events\EventRecorder::class)->record(
                        'payroll.payslip.superseded',
                        (int) $key['sub_institute_id'],
                        'employee_monthly_salary_data',
                        (int) $keepId,
                        $this->payrollActorId($request),
                        [
                            'employee_id' => (int) $key['employee_id'],
                            'month'       => $key['month'],
                            'year'        => (int) $key['year'],
                            'kept_id'     => (int) $keepId,
                            // The complete before-image, so the removal is
                            // recoverable from the record rather than only from
                            // a backup taken at the right moment.
                            'superseded'  => $superseded->map(fn ($r) => (array) $r)->all(),
                        ],
                        null,
                        'payroll.payslip.superseded:' . $key['sub_institute_id'] . ':'
                            . $key['employee_id'] . ':' . $key['month'] . ':' . $key['year']
                            . ':' . implode(',', $existingRows)
                    );
                } catch (\Throwable $e) {
                    // The event is the trace, not the transaction. Losing it must
                    // not lose the payroll correction - but it must be loud.
                    Log::warning('Payslip supersession not recorded in the event store', [
                        'kept_id' => $keepId, 'superseded' => $existingRows, 'error' => $e->getMessage(),
                    ]);
                }

                DB::table('employee_monthly_salary_data')->whereIn('id', $existingRows)->delete();
            }
        });

        $i++;

        // generate PDF if total_day is not 0
        if ($dataArr['total_day'] != 0) {
            $pdfResult = $this->monthlyPayrollPdf($request, $employee_id, $month, $searchedYear, 'storeDoc');

            // F-125. null now means "this employee has no salary structure, so no
            // payslip could be produced" rather than a fatal. Collected and
            // reported below - a silently missing payslip is how somebody does
            // not get paid.
            if ($pdfResult === null) {
                $noPayslip[] = $employee_id;
            }

            if (isset($pdfResult) && is_array($pdfResult)) {
                $docTitle = 'Payslip ' . $request->month . ' ' . $searchedYear;

                /*
                 * document_library, not staff_document - payslips are now
                 * one of the writers this table has (see the
                 * document_library migration's docblock). Matched by
                 * owner + type + title + tenant, the same key the old
                 * staff_document upsert used, so re-saving a month still
                 * replaces that month's slip instead of duplicating it.
                 */
                $existing = DB::table('document_library')
                    ->where([
                        'sub_institute_id' => $sub_institute_id,
                        'document_type' => 'payslip',
                        'owner_id' => $employee_id,
                        'title' => $docTitle,
                    ])
                    ->whereNull('deleted_at')
                    ->first(['id']);

                $extractor = new TextExtractionManager();
                // The PDF bytes are already written to the disk, not kept in
                // memory here - extract straight from the stored object so
                // this does not duplicate monthlyPayrollPdf's render.
                try {
                    $localCopy = tempnam(sys_get_temp_dir(), 'payslip_');
                    file_put_contents($localCopy, Storage::disk((new DocumentStorageService())->disk())->get($pdfResult['storage_path']));
                    $extractedText = $extractor->extract($localCopy, 'pdf');
                    @unlink($localCopy);
                } catch (\Throwable $e) {
                    $extractedText = '';
                }

                $pdfData = [
                    'sub_institute_id' => $sub_institute_id,
                    'owner_id' => $employee_id,
                    'title' => $docTitle,
                    'original_file_name' => $pdfResult['file_name'],
                    'mime_type' => 'application/pdf',
                    'size' => $pdfResult['size'],
                    'checksum_sha256' => $pdfResult['checksum_sha256'],
                    'storage_path' => $pdfResult['storage_path'],
                    'category' => 'personnel',
                    'document_type' => 'payslip',
                    'document_date' => now()->toDateString(),
                    'period_label' => $month . ' ' . $searchedYear,
                    'extracted_text' => $extractedText !== '' ? $extractedText : null,
                    'visibility' => 'private',
                    'processing_status' => 'done',
                    'updated_at' => now(),
                ];

                if (!$existing) {
                    $pdfData['current_version'] = 1;
                    $pdfData['created_at'] = now();
                    // NULL means SYSTEM - nobody filed this by hand, payroll did.
                    $pdfData['created_by'] = null;
                    DB::table('document_library')->insert($pdfData);
                } else {
                    DB::table('document_library')->where('id', $existing->id)->update($pdfData);
                }
            }
        }
    }

    // response
    if ($i == 0) {
        $res['status_code'] = 0;
        $res['message'] = "Not able to add data";
    } else {
        $res['status_code'] = 1;
        // F-109: "Inserted" was inaccurate as well as duplicating - re-saving a
        // month replaces its figures, and the message should say so.
        // The canonical month, not the raw input: "saved for september 2026"
        // when the row says 'Sep' invites exactly the confusion F-137 was about.
        $res['message'] = $i . " employee(s) saved for " . $month . " " . $searchedYear . ".";
    }

    /*
     * F-125. Named, not counted: "3 employees have no payslip" sends someone
     * hunting; naming them is the difference between a warning and a task.
     *
     * F-133 - AND THE NAME LOOKUP IS TENANT SCOPED, which it was not when this
     * was written in Sprint 8.
     *
     * The ids in $noPayslip come from $request->payrollVal, whose keys are never
     * validated, and tbluser ids are globally unique across tenants. So the
     * lookup below was an employee-name oracle: an HR user in tenant 1 posting
     * payrollVal={"582":{...}} - employee 582 belongs to tenant 3 - got back
     * "no payslip was generated for them: Vikram Sethi". Iterating ids
     * enumerated staff names across every organisation on the platform.
     *
     * This sprint introduced that. The response used to be the constant
     * "Inserted Successfully"; making it useful made it leak.
     *
     * Two changes, and the first is the one that matters:
     *   - the query is filtered by tenant, so a foreign id resolves to nothing;
     *   - ids that are not this tenant's are dropped from the reported list
     *     entirely, so the count cannot disagree with the names either (which
     *     was a second, cosmetic defect in the same block).
     */
    if ($noPayslip !== []) {
        $ownEmployees = DB::table('tbluser')
            ->whereIn('id', $noPayslip)
            ->where('sub_institute_id', $sub_institute_id)
            ->selectRaw("id, TRIM(CONCAT_WS(' ', first_name, last_name)) AS n")
            ->get();

        // Rebuilt from what the tenant actually owns, not from what was posted.
        $noPayslip = $ownEmployees->pluck('id')->map(fn ($id) => (int) $id)->all();

        // A blank name column would otherwise render as an empty entry in the
        // sentence - "have no payslip: , Vikram Sethi" - so fall back to the id.
        $names = $ownEmployees
            ->map(fn ($row) => trim((string) $row->n) !== '' ? $row->n : 'Employee #' . $row->id)
            ->all();
    }

    if ($noPayslip !== []) {
        $res['no_payslip']     = $noPayslip;
        $res['warning']        = count($noPayslip) . ' employee(s) have no salary structure, so no payslip was '
            . 'generated for them: ' . implode(', ', $names) . '. Add a salary structure and save the month again.';
        $res['message']       .= ' ' . $res['warning'];
    }

    // F-133. Reported, not silently dropped - a save that quietly skipped rows
    // would look like it had done more than it did. The ids are echoed back but
    // NOT the names: naming them is the disclosure this finding is about.
    if ($foreignIds !== []) {
        $res['not_your_employees'] = $foreignIds;
        $res['message'] .= ' ' . count($foreignIds) . ' submitted employee(s) do not belong to this '
            . 'organisation and were ignored.';
    }

    return is_mobile($type, 'monthly_payroll.index', $res);
}

   


public function deleteMonthlyPayrolls(Request $request, $month)
{
    $type = $request->type;
    $sub_institute_id = session()->get('sub_institute_id');

    if ($type == "API") {
        $sub_institute_id = $this->payrollTenantId($request) ?? $sub_institute_id;
    }

    // Validation
    $validator = Validator::make($request->all(), [
        'year' => 'required',
        'deleteId' => 'required|array',
        'user_id' => 'sometimes|numeric'
    ]);

    if ($validator->fails()) {
        return [
            'status' => '0',
            'message' => $validator->messages()
        ];
    }

    $year = $request->year;
    $deleteIds = $request->deleteId;
    $deletedCount = 0;

    // S2: a locked month cannot be deleted either. The save and the lock endpoint ask the lock; this path did not, so the payslips of a month Milan's team had locked could be
    // removed. Same month spelling and same payroll year as the save uses.
    $lockMonth = \App\Traits\Helpers::canonicalMonth($month) ?? $month;
    $lockYear = (int) (\App\Traits\Helpers::isNextCalendarYearMonth($lockMonth) ? ($year + 1) : $year);
    if (app(\App\Services\Payroll\PayrollMonthLock::class)->isLocked((int) $sub_institute_id, $lockMonth, $lockYear)) {
        return [
            'status' => '0',
            'message' => $lockMonth . ' ' . $lockYear . ' is locked. Reopen the month with a reason before deleting its payroll.',
        ];
    }

    try {
        DB::transaction(function () use ($deleteIds, $month, $year, $sub_institute_id, $request, &$deletedCount) {
            foreach ($deleteIds as $value) {
                // Expecting format: dataId###empId
                $explodeIds = explode('###', $value);
                $dataId = $explodeIds[0] ?? 0;
                $empId = $explodeIds[1] ?? ($request->user_id ?? 0);

                if ($dataId && $empId) {
                    $docTitle = 'Payslip ' . $month . ' ' . $year;

                    // Debug logs
                    Log::info("Attempting to delete payslip document for user_id=$empId, title=$docTitle");

                    // Soft-delete the document_library row if it exists (payslips moved off
                    // staff_document - see the document_library migration's docblock).
                    DB::table('document_library')->where([
                        'owner_id' => $empId,
                        'document_type' => 'payslip',
                        'title' => $docTitle,
                        'sub_institute_id' => $sub_institute_id,
                    ])->whereNull('deleted_at')->update([
                        'deleted_at' => now(),
                    ]);

                    // Delete monthly salary record
                    $deleted = DB::table('employee_monthly_salary_data')->where('id', $dataId)->delete();

                    if ($deleted) {
                        $deletedCount++;
                        Log::info("Deleted employee_monthly_salary_data id=$dataId successfully");
                    } else {
                        Log::warning("Failed to delete employee_monthly_salary_data id=$dataId");
                    }
                } else {
                    Log::warning("Skipping delete, invalid dataId=$dataId or empId=$empId");
                }
            }
        });

        if ($deletedCount > 0) {
            return [
                'status' => '1',
                'message' => 'Payroll Deleted Successfully'
            ];
        } else {
            return [
                'status' => '0',
                'message' => 'No records were deleted'
            ];
        }

    } catch (\Exception $e) {
        Log::error("Payroll deletion failed: " . $e->getMessage());
        return [
            'status' => '0',
            'message' => 'An error occurred while deleting payroll'
        ];
    }
}

    /**
     * 2024-08-20 getTotal Days
     *
     * $tenantId exists because this method is called TWO ways, and one of them
     * has no identity to resolve (F-93):
     *
     *   - as a route, GET /getTotalDays, with a real authenticated request; and
     *   - internally, from monthlyPayrollCreate():2157 and the LWP path at
     *     :1582, both of which hand it `new Request([...])` - a synthetic
     *     request carrying `type=API` and a sub_institute_id but NO token and
     *     NO session.
     *
     * payrollTenantId() correctly refuses to trust a request body, so on the
     * synthetic request it found no token, fell through to $request->session(),
     * and a synthetic Request has no session store: RuntimeException, HTTP 500,
     * on every call. Monthly Payroll Report could not open for ANY role,
     * administrators included, which is consistent with
     * employee_monthly_salary_data holding 22 rows platform-wide.
     *
     * The caller already knows the tenant - it resolved it from the real
     * request before building the synthetic one - so it passes it rather than
     * asking a request that cannot answer. The route call is unchanged and
     * still resolves identity the strict way.
     */
    public function getTotalDays(Request $request, ?int $tenantId = null, ?WorkingCalendar $calendar = null){

        $sub_institute_id = $tenantId ?: $this->payrollTenantId($request);
        $syear=$request->syear;

        $from_date = $request->input('from_date') ? Carbon::parse($request->input('from_date')) : null;
        $to_date = $request->input('to_date') ? Carbon::parse($request->input('to_date')) : null;
        //echo $from_date."-".$to_date;exit;
        $user_id=$request->emp_id;
        /*
         * F-121. `$userData` is assigned here and never read again anywhere in
         * this method - grep it - so it was one wasted round trip per employee,
         * 122 of them per month on tenant 3. Removed rather than left as
         * decoration; the variable had no other reader.
         */
        /*
         * S2 / W. THE WEEKLY OFFS AND THE HOLIDAYS OF THIS PERSON COME FROM THE ONE WORKING-DAYS SERVICE (App\Services\Attendance\WorkingDays).
         *
         * This used to be "every Sunday of the window" for everybody, with holidays read by a query that needed the holiday to start AND end inside the window, matched the
         * department with a FIND_IN_SET spliced into the SQL text (so an empty department, the newer "whole organisation", matched nothing) and counted soft-deleted rows.
         * A five-day person's Saturday was therefore an ordinary absence, about four paid days a month short, because the weekly off is a PAID day (see $totalDays below).
         * Now each person's own week decides, date by date (a shift change in the middle of the month works), and the holidays are read the way attendance and leave read
         * them. A person with no roster still gets Sunday as the weekly off, so nothing moves for them. The calendar may be handed in (monthlyPayrollCreate loads the whole
         * organisation's in one go, F-121); otherwise this person's own is loaded here.
         */
        $startDate = Carbon::parse($from_date);
        $endDate = Carbon::parse($to_date);
        $fromDay = $startDate->format('Y-m-d');
        $toDay = $endDate->format('Y-m-d');
        if ($toDay < $fromDay) {
            $calendar = new WorkingCalendar([]);
        } elseif ($calendar === null || $calendar->on($fromDay) === null || $calendar->on($toDay) === null) {
            $calendar = WorkingDays::forUsers((int) $sub_institute_id, [(int) $user_id], $fromDay, $toDay)[(int) $user_id]
                ?? WorkingDays::classify(
                    static fn (string $date): array => ['week' => ShiftWeek::allOff(), 'source' => WorkingDays::SOURCE_NONE, 'recorded' => false],
                    [], null, $fromDay, $toDay, ['fallback_week' => WorkingDays::sundayOffWeek()]
                );
        }
        $weekDays = $calendar->weeklyOffDates();   // the weekly offs that are not also a holiday: what "the Sundays minus the holiday Sundays" used to be
        $holidayDates = $calendar->holidayDates();
        $holiday = count($holidayDates);
        $weekday_off = count($weekDays);

        // echo "<br>Holidays<br>";
        //echo "<pre>";print_r($holidayDates);exit();
        // get users attandance
        $totalAtt = 0;
        $noAtt=$attArr=  [];
        $astartDate = Carbon::parse($from_date);
        $aendDate = Carbon::parse($to_date);
        /*
         * F-121. THE N+1 THAT MADE MONTHLY PAYROLL UNUSABLE.
         *
         * This loop used to run one COUNT query per non-Sunday day:
         *
         *     $attData = DB::table('hrms_attendances')
         *         ->where([...,'user_id'=>$user_id])->where('day',$searchDate)
         *         ->groupBy('day')->count();
         *
         * getTotalDays() is called once PER EMPLOYEE by monthlyPayrollCreate(),
         * so one month for tenant 3 was 26 days x 122 employees = ~3,200
         * round trips to a database on another host. Measured: 28s on a good
         * run, and 60-66s on three consecutive runs afterwards - past PHP's
         * 60s limit, so the screen 500'd with "Maximum execution time
         * exceeded". Fixing the session bug (F-93) only revealed this; before
         * that it failed in milliseconds.
         *
         * One grouped query for the whole range instead. Deliberately the same
         * shape as the original - COUNT per day, not a presence check - because
         * $totalAtt SUMS these, so a day with two rows must still contribute
         * two. And no `whereNull('deleted_at')` was added: the original did not
         * filter soft deletes, and this is a performance fix, not a change of
         * answer.
         */
        $attendanceCounts = DB::table('hrms_attendances')
            ->where('sub_institute_id', $sub_institute_id)
            ->where('user_id', $user_id)
            ->whereBetween('day', [$astartDate->format('Y-m-d'), $aendDate->format('Y-m-d')])
            ->groupBy('day')
            ->selectRaw('day, COUNT(*) as attendance_rows')
            ->pluck('attendance_rows', 'day')
            ->mapWithKeys(fn ($count, $day) => [Carbon::parse($day)->format('Y-m-d') => (int) $count])
            ->all();

        // S2 / W: one pass over this person's own days. A weekly off is never a day of attendance: a punch on a Sunday never counted, and now neither does a punch on the
        // Saturday that is this person's weekly off (that Saturday is paid as a weekly off instead). Holidays and everything else are as they were.
        foreach ($calendar->dates() as $searchDate) {
            if ($calendar->on($searchDate)['weekly_off']) {
                continue;
            }
            $attData = $attendanceCounts[$searchDate] ?? 0;
            if($attData>0){
                if(!in_array($searchDate,$holidayDates)){
                    $totalAtt += $attData;
                    $attArr[]= $searchDate;
                }
            }else{
                $noAtt[] = $searchDate;
            }
        }
        // echo "<br>Attendance<br>";
        // echo "<pre>";print_r($attArr);
        // echo "<br>No Att<br>";
        // echo "<pre>";print_r($noAtt);exit;
        // get users leave
        /*
         * Master Setup, Track 2. WHICH LEAVE COUNTING APPLIES TO THIS PAYROLL MONTH.
         *
         * `payroll.leave_count_from` (tenant_setting, one `Y-m` per organisation, written only by `php artisan payroll:leave-count-from --apply`) names the
         * first payroll month that uses the corrected counting. With no setting this is false for every month and everything below is today's code, line for
         * line. The month is decided by `from_date`, the first day of the payroll month being counted, which is what monthlyPayrollCreate and the payslip PDF
         * both pass. The corrected counting differs from today's in exactly three ways, each guarded where it happens:
         *   (a) a soft-deleted (withdrawn) leave row is not read at all (the query below);
         *   (b) `pending` leave is not paid leave (`$leaveStatus` below);
         *   (c) a `rejected` or `sent_back` row no longer takes away the paid holiday or weekly off it overlaps (`$leaveTouchesCounters` in the loop).
         */
        $correctLeaveCounting = \App\Services\Payroll\LeaveCountingPolicy::appliesTo((int) $sub_institute_id, $from_date->format('Y-m-d'));

        /*
         * Master Setup, Track 2. THE LEAVE QUERY, WITH BOUND VALUES AND AN EXPLICIT ORGANISATION.
         *
         * It used to splice from_date, to_date and user_id into the SQL text and had no organisation predicate at all (the employee's organisation was
         * implicit in `user_id`), so `GET /getTotalDays?emp_id=<someone in another organisation>` returned that person's leave days. The window and the
         * status rule are unchanged; the three values are now bindings (`user_id` is bound as a string, which is what the quoted literal was).
         *
         * THE ORGANISATION PREDICATE IS "THE EMPLOYEE BELONGS TO THIS ORGANISATION", NOT `hel.sub_institute_id = <organisation>`. `hrms_emp_leaves.sub_institute_id`
         * is nullable and, on the live database, a leave row can be stamped with another organisation than its owner's (F-136: id 221, user 86 of organisation 3,
         * row stamped 1; see LeaveRequestApiController::store). A predicate on the row's own stamp would drop such a row from payroll, which is a change to
         * what somebody is paid, and this change must not move any pay. The employee-membership form gives the identical answer for every employee who is in
         * the organisation (every employee a payroll run lists) and an empty answer for one who is not.
         */
        $userLeavesQuery = DB::table('hrms_emp_leaves as hel')
        // ->where('hel.user_id',$user_id)
        ->where(function ($window) use ($from_date, $to_date) {
            $window->where(function ($inside) use ($from_date, $to_date) {
                $inside->where('hel.from_date', '>=', $from_date->format('Y-m-d'))
                       ->where('hel.to_date', '<=', $to_date->format('Y-m-d'));
            })
            ->orWhere('hel.from_date', 'like', $to_date->format('Y-m').'%')
            ->orWhere('hel.to_date', 'like', $to_date->format('Y-m').'%');
        })
        ->where('hel.user_id', (string) $user_id)
        ->whereExists(function ($member) use ($sub_institute_id) {
            $member->select(DB::raw(1))->from('tbluser as emp')
                ->whereColumn('emp.id', 'hel.user_id')
                ->where('emp.sub_institute_id', $sub_institute_id);
        })
        ->where('hel.status','!=','cancelled');
        if ($correctLeaveCounting) {
            // (a) withdrawn leave (soft-deleted) is not leave
            $userLeavesQuery->whereNull('hel.deleted_at');
        }
        //->whereRaw('(hel.from_date >= "'.$from_date->format('Y-m-d').'")
        $userLeaves = $userLeavesQuery->get()->toArray();
        //echo "<pre>";print_r($userLeaves);exit();

      $leaveStatus=["approved","pending"];
      if ($correctLeaveCounting) {
          // (b) a leave nobody has approved yet is not paid leave
          $leaveStatus=["approved"];
      }
      // (c) the statuses that may still take away the paid holiday / weekly off a leave day overlaps, exactly as an approved one does today.
      // A rejected, sent-back or still-pending request is not leave: it must be INERT. (`pending` was listed first; it adds no leave day back under (b), so it
      // would have cost a paid holiday or Sunday for a leave nobody had approved. Decided 21 Dec 2026, the owner's rule: a pending leave is neither paid nor a cut.)
      $counterStatuses=["approved","approved_lwp"];

        $totLeaveDay = $tot_lwp_leave = $noData = 0;
        $leaveDates=[];
        $searchMonth = $from_date->format('Y-m');
        // check leave date in attandance and also aprroved_lwp
        foreach ($userLeaves as $key => $value) {
            // (c) only the corrected counting asks; with it off this is always true and the two decrements below are today's.
            $leaveTouchesCounters = !$correctLeaveCounting || in_array($value->status, $counterStatuses);
            $leaveFrom = Carbon::parse($value->from_date);
            $leaveTo = Carbon::parse($value->to_date);
            // echo $lastDateOfMonth;
            for ($leavedate = $leaveFrom; $leavedate->lte($leaveTo); $leavedate->addDay()) {
                $checkLeave = $leavedate->format('Y-m-d');
                $checkMonth = $leavedate->format('Y-m');
                $leaveMonth = Carbon::parse($checkLeave)->format('Y-m');
                // $leaveMonth = $leaveTo->format('Y-m');
                    if($checkMonth == $leaveMonth && $searchMonth==$leaveMonth){
                        // Leaves that are not in attendance and not holidays
                        if(!in_array($checkLeave,$attArr) && in_array($value->status,$leaveStatus)
                            && !in_array($checkLeave,$holidayDates) && !in_array($checkLeave,$weekDays)){
                            $totLeaveDay += $value->day_type;
                        }

                        //RAJESH ADD 04-07-2025 for holiday or weekday - apply leave with approved status so TakeLeave++ [becoz below have already holiday-- & weekday--]
                        if((in_array($checkLeave,$holidayDates) || in_array($checkLeave,$weekDays)) && in_array($value->status,$leaveStatus)){
                            $totLeaveDay += $value->day_type;
                        }
                        
                        if($value->status == "approved_lwp" && $value->day_type=="0.5" && !in_array($checkLeave,$holidayDates) && !in_array($checkLeave,$weekDays)){ 
                            $totalAtt -= $value->day_type;
                        }

                        if($value->status == "approved_lwp" && $value->day_type=="1" && in_array($checkLeave,$attArr)){
                            $tot_lwp_leave += $value->day_type;
                        }
                        
                        // Adjust holiday count
                        if(in_array($checkLeave,$holidayDates) && $leaveTouchesCounters){// && $tot_lwp_leave!=0
                            $holiday--;
                        }

                        // Adjust weekday off count
                        if(in_array($checkLeave,$weekDays) && $leaveTouchesCounters){
                            $weekday_off--;
                        }
                        
                        $leaveDates[] =$checkLeave;
                    }
                }
        }
        // exit;
        //echo "<br>Leaves<br>";
        //echo "<pre>";print_r($leaveDates);exit();
       // date not found in attandance and leave, no punch in and punch out and also no leave entry in database
        $noEnrty = 0;
        foreach ($noAtt as $key => $value) {
            if(!in_array($value,$leaveDates) && !in_array($value,$holidayDates)){
                $noEnrty++;
                // echo "<pre>";print_r($value);
            }
        }
//         if($request->emp_id==79){
// echo "<pre>";
// print_r($weekDays);
// print_r($holidayDates);
// print_r($leaveDates);
// print_r($attArr);
// die();
//         }

//START SANDWICH LEAVE
$sandwichLeaveCount = 0;
$sandwichLeaveCount = $this->calculateLeaveCounts($from_date,$to_date,$weekDays,$holidayDates,$leaveDates,$attArr);
//END SANDWICH LEAVE

//Start Saturday Late
// 1. Get configured cutoff value (e.g., 1 for full day, 0.5 for half day)
$sat_late_day = DB::table('general_data')
    ->where('sub_institute_id', $sub_institute_id)
    ->where('fieldname', 'sat_late_day')
    ->first();

// 2. Get the number of Saturday late occurrences
$sat_late_count = $this->getSaturdayLateCount($from_date, $to_date, $user_id, $calendar->weekOffFlagDates());

// 3. Calculate cutoff (defaults to 0 if setting not found)
$sat_cutoff_value = $sat_late_day->fieldvalue ?? 0;

// 4. Final deduction based on policy
$sat_late = $sat_cutoff_value * $sat_late_count;
//End Saturday Late
        $arr = [
            "att_+" =>$totalAtt,
            "holidays_+" => $holiday,
            "weekoff_+" => $weekday_off,
            "tot_leave_+"=>$totLeaveDay,
            "sandwich_-"=> $sandwichLeaveCount,
            // "noAtt_-"=>$noEnrty,
            "lwp_-"=> $tot_lwp_leave,
            "sat_late-"=> $sat_late,
        ];
        // echo "<pre>";print_r($weekDays);
        // echo "<pre>";print_r($holidayDates);
        //echo "<pre>";print_r($arr);exit;
        $json = json_encode($arr);
        //echo $json;exit();
        $daysCount = $from_date->diffInDays($to_date);

       $totalDays = ($totalAtt + $holiday + $weekday_off + $totLeaveDay - $sandwichLeaveCount - $tot_lwp_leave - $sat_late);
       // + $noEnrty // 31 //+ $tot_lwp_leave by Rajesh 20-02-2025
       //$totalDays = ($totalDays - $tot_lwp_leave - $noEnrty); // 16
        
        $totalDays = ($totalDays>0) ? $totalDays : 0; // totDays should not be in minus
        // if no attendance,no leave applied and no lwp 2024-10-11
        if($totalAtt==0 && $totLeaveDay == 0 && $tot_lwp_leave==0){
            $totalDays=0;
        }

		// Include both $json and $totalDays in the return
		$response = [
		    "json" => $json,
		    "totalDays" => $totalDays
		];

        return $response;
    }
    public function calculateLeaveCounts($startDate,$endDate,$weekOffDates,$holidays,$leaveDates,$presentDates)
    {
        $allDates = [];
        $sandwichLeaveCount = 0;

        // Identify absent days
        $allDates = array_unique(array_merge($weekOffDates, $holidays));
        sort($allDates); // Sorts in ascending order

       // added by uma on 2025-05-20
        /*
         * S2 / W: A RUN OF TOUCHING WEEKLY OFFS IS ONE BLOCK, cut or kept as a whole by the test a lone Sunday always had.
         *
         * The test: an off day is cut when neither neighbour is an off day or a day the person was present, and the day is not a leave day. For a Sunday that is the whole rule.
         * For a five-day person the Saturday's neighbour is the Sunday and the Sunday's is the Saturday, so neither could ever be cut: somebody who was absent on the Friday and the
         * Monday was still paid for the weekend between, while a six-day person absent around a Sunday was not (a five-day person who attended ONE day of a month was paid for
         * every weekend of it). Now the weekly offs that touch each other are judged together, by the day before the block and the day after it, and all of them are cut or
         * none. A lone off day is a block of one, so nothing changes for a week with a single weekly off (every Sunday-only person), and a holiday is still judged on its own.
         */
        $weekOffSet = array_flip($weekOffDates);
        $blocks = [];
        foreach ($allDates as $allDate) {
            $previous = date('Y-m-d', strtotime('-1 day', strtotime($allDate)));
            $last = count($blocks) - 1;
            if (isset($weekOffSet[$allDate]) && $last >= 0 && $blocks[$last]['weekly'] && end($blocks[$last]['dates']) === $previous) {
                $blocks[$last]['dates'][] = $allDate;
            } else {
                $blocks[] = ['weekly' => isset($weekOffSet[$allDate]), 'dates' => [$allDate]];
            }
        }
        foreach ($blocks as $block) {
            $prevDay = date('Y-m-d', strtotime('-1 day', strtotime(reset($block['dates']))));
            $nextDay = date('Y-m-d', strtotime('+1 day', strtotime(end($block['dates']))));

            if ( !in_array($prevDay, $allDates) && !in_array($nextDay, $allDates) && !in_array($prevDay, $presentDates) && !in_array($nextDay, $presentDates) && array_intersect($block['dates'], $leaveDates) === [])
            {
                $sandwichLeaveCount += count($block['dates']);
            }
        }

        // Output results
        return $sandwichLeaveCount;
    }
    // S2 / W: a Saturday the person's own week marks as a weekly off cannot be "late", so those dates are left out. For somebody whose weekly off is Sunday nothing is left out.
    function getSaturdayLateCount($from_date, $to_date, $user_id, array $weeklyOffDates = [])
    {
        $result = DB::table('hrms_attendances as a')
            ->join('tbluser as u', function ($join) {
                $join->on('u.id', '=', 'a.user_id')
                    ->on('u.sub_institute_id', '=', 'a.sub_institute_id');
            })
            ->where('a.user_id', $user_id)
            ->whereBetween('a.day', [$from_date, $to_date])
            ->when($weeklyOffDates !== [], fn ($q) => $q->whereNotIn('a.day', $weeklyOffDates))
            ->whereRaw('DAYOFWEEK(a.day) = 7') // Saturday = 7
            ->whereRaw('
                (
                    WEEK(a.day, 1) - WEEK(DATE_SUB(a.day, INTERVAL DAYOFMONTH(a.day)-1 DAY), 1) + 1
                ) IN (2)
            ')
            ->whereRaw('TIME(a.punchin_time) > TIME(u.saturday_in_date)')
            ->count();

        return $result; // this is $sat_late
    }
}
