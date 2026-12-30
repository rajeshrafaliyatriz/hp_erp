<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Http\Controllers\auth\authController;
use App\Http\Controllers\api\NewLMS_ApiController;
use App\Http\Controllers\api\NewLMS_StudentApiController;
use App\Http\Controllers\AJAXController;
use App\Http\Controllers\dashboardController;
use App\Http\Controllers\loginController;
use App\Http\Controllers\leave\HrmsDepartment;
use App\Http\Controllers\school_setup\batchController;
/*
 * `use App\Http\Controllers\school_setup\changePasswordController;` was here.
 *
 * THAT CLASS DOES NOT EXIST - app/Http/Controllers/school_setup/ holds only
 * masterSetupController and sub_std_mapController - and no route referenced it.
 * An import of a missing class is harmless until somebody reads this file
 * looking for where passwords are changed and concludes there is a controller
 * for it. There is not; that is what this work is building.
 */
use App\Http\Controllers\school_setup\classteacherController;
use App\Http\Controllers\school_setup\classteacherReportController;
use App\Http\Controllers\easy_com\send_birthday_notification\send_birthday_notification_controller;
use App\Http\Controllers\dashboards\orgDashboardContorller;
use App\Http\Controllers\libraries\skillLibraryController;
use App\Http\Controllers\libraries\jobroleLibraryController;
use App\Http\Controllers\libraries\SkillMatrixController;
use App\Http\Controllers\custom_module\CustomModuleController;
use App\Http\Controllers\school_setup\masterSetupController;
use App\Http\Controllers\school_setup\sub_std_mapController;
use App\Http\Controllers\CkeditorFileUploadController;
use App\Http\Controllers\front_desk\syllabus\syllabusController;
use App\Http\Controllers\libraries\levelOfResponsibilityController;
use App\Http\Controllers\auth\ForgotPasswordController;
use App\Http\Controllers\dashboards\SkillDashboardController;
use App\Http\Controllers\school_setup\classwisetimetableController;
use App\Http\Controllers\school_setup\dashboardSettingController;
use App\Http\Controllers\school_setup\divisionCapacityMasterController;
use App\Http\Controllers\school_setup\erpstatusController;
use App\Http\Controllers\school_setup\facultywisetimetableController;
use App\Http\Controllers\school_setup\lessonplanningController;
use App\Http\Controllers\school_setup\lessonplanningReportController;
use App\Http\Controllers\school_setup\periodController;
use App\Http\Controllers\school_setup\proxyController;
use App\Http\Controllers\school_setup\proxyReportController;
use App\Http\Controllers\school_setup\schoolController;
use App\Http\Controllers\school_setup\std_divController;
use App\Http\Controllers\school_setup\subject1Controller;
use App\Http\Controllers\school_setup\teacherdailyReportController;
use App\Http\Controllers\school_setup\teachertransferController;
use App\Http\Controllers\school_setup\timetableController;
use App\Http\Controllers\school_setup\todaysproxyReportController;
use App\Http\Controllers\school_setup\topicController;
use App\Http\Controllers\school_setup\workflowController;
use App\Http\Controllers\school_setup\subjectElectiveController;
use App\Http\Controllers\school_setup\mapTeacherController;
use App\Http\Controllers\school_setup\docStdMappingController;
use App\Http\Controllers\signupController;
use App\Http\Controllers\institute_detail;
use App\Http\Controllers\normClatureController;
use App\Http\Controllers\lms\questionWiseReportController;
use App\Http\Controllers\template_result\TemplateResult;
use App\Http\Controllers\tourController;
use App\Http\Controllers\used_storage_graphController;
use App\Http\Controllers\UserFormbuilderController;
use App\Models\general_dataModel;
use App\Http\Controllers\Import\ImportController;
use App\Http\Controllers\Import\questionExcelDownloadController;
use App\Http\Controllers\leave\ApplyLeaveController;
use App\Http\Controllers\leave\HolidayController;
use App\Http\Controllers\leave\LeaveController;
use App\Http\Controllers\leave\LeaveTypeController;
use App\Http\Controllers\Payroll\PayrollController;
use App\Http\Controllers\HRMS\HrmsController;
use App\Http\Controllers\library\BookController;
use App\Http\Controllers\library\LibraryReportController;
use App\Http\Controllers\sqaa\sqaa_controller;
use App\Http\Controllers\sqaa\sqaaReportController;
use App\Http\Controllers\sqaa\sqaaScoreReportController;
use App\Http\Controllers\leave\LeaveAuthorisationController;
use App\Http\Controllers\leave\leave_report\LeaveReportController;
use App\Http\Controllers\leave\leave_summary_report\LeaveSummaryReportController;
use App\Http\Controllers\superAdminController;
use App\Http\Controllers\WhatsappController;
use App\Http\Controllers\oldDocumentTransfer;
use App\Http\Controllers\BotManController;
use App\Http\Controllers\reuirementController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\lms\chapterController as LmsChapterController;
use App\Http\Controllers\library\itemVerificationController;
use App\Http\Controllers\library\itemScanController;
use App\Http\Controllers\DataMigrationController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\library\LostandDamage;
use App\Services\Neo4jService;


Route::get('/neo4j-test', function (Neo4jService $neo4j) {
    return $neo4j->testConnection();
});

Route::resource('skill_dashboard', SkillDashboardController::class);

Route::get('/', function () {
    return view('welcome');
});

/*
 * POST is the canonical login contract: credentials belong in a request body, never in a URL (browser history,
 * access logs, proxy logs and Referer headers keep URLs). The deployed front end has signed in with POST since
 * 11 Dec 2026, so the old GET client bridge is OFF by default (config auth.legacy_get_login, env
 * AUTH_LEGACY_GET_LOGIN). Turning it on is an emergency switch for an old client; each use is logged
 * (the e-mail address only, never the password) and the response is marked deprecated.
 */
Route::post('/login', [authController::class, 'index'])->name('login.store');
Route::get('/login', function (Request $request) {
    if (! config('auth.legacy_get_login') || ! $request->has(['email', 'password'])) {
        return response()->json([
            'status' => false,
            'message' => 'Login requires POST /login with a request body.',
        ], 405, ['Allow' => 'POST']);
    }

    \Illuminate\Support\Facades\Log::warning('Legacy GET /login used (credentials in a URL); move this client to POST /login.', [
        'email' => (string) $request->query('email'),
        'ip' => $request->ip(),
    ]);

    $response = app(authController::class)->index($request);
    $response->headers->set('Deprecation', 'true');

    return $response;
})->name('login.legacy');

/*
 * THE SIGN-OUT LINK THAT TWO VIEWS HAVE POINTED AT ALL ALONG.
 *
 * `header.blade.php:242` renders `<a href="{{ url('/logout') }}">` and
 * `footer.blade.php:27` navigates to `/logout`. Neither route existed: the resource
 * above declares login.index/store/show/edit/update/destroy and nothing named
 * logout. So the ERP's Sign out returned a 404 and left the person signed in - a
 * broken button hiding a real hole, because `authMiddleware` is satisfied by
 * `session('user_id')` and that key was never removed.
 *
 * GET rather than POST, because that is what the two existing links send and the
 * point is to make them work. Deliberately outside any middleware group: somebody
 * whose session is half broken must still be able to leave, and a guard that
 * refused them would trap them in it.
 */
Route::get('/logout', [authController::class, 'logout'])->name('logout');
Route::post('user_login', [authController::class, 'user_login']);
Route::post('user_check_otp', [authController::class, 'user_check_otp']);
Route::middleware(['auth','session','menu'])->group(function () {
    Route::resource('dashboard', dashboardController::class);
    Route::resource('organization_dashboard', orgDashboardContorller::class);

    // Nango Google OAuth routes
    Route::get('nango/google/connect/{userId}', [App\Http\Controllers\NangoController::class, 'connectGoogle'])->name('nango.google.connect');
    Route::get('nango/google/callback', [App\Http\Controllers\NangoController::class, 'googleCallback'])->name('nango.google.callback');
    
    Route::get('menu_lists', [authController::class, 'menu_lists'])->name('menu_lists');
    Route::resource('skill_library', skillLibraryController::class);
    Route::resource('jobrole_library', jobroleLibraryController::class);
    Route::resource('level_of_responsibility', levelOfResponsibilityController::class);

    Route::post('skill_library/add_category', [skillLibraryController::class, 'AddCategory'])->name('add_category');

    Route::post('skill_library/attributes_taxonomy', [skillLibraryController::class, 'AddAttributeTaxonomy'])->name('attributes_taxonomy');

    Route::post('skill_library/delete', [skillLibraryController::class, 'delete']);

    Route::get('search_data', [AJAXController::class, 'searchSkill'])->name('search_skill');

    Route::resource('jobrole', skillLibraryController::class);

    Route::resource('profeciency_level', skillLibraryController::class);
    Route::resource('knowledge_ability', skillLibraryController::class);
    Route::resource('application', skillLibraryController::class);

    Route::resource('leave-type', LeaveTypeController::class);
    // Also declared in routes/hrms.php, which serves the same controller under
    // the hrms/ prefix. Two resources cannot share the holiday.* names -
    // route:cache refuses to serialise the second - and hrms.php loads last, so
    // it is the one route('holiday.index') already resolved to. This keeps the
    // /holiday URLs working under distinct names rather than removing them.
    Route::resource('holiday', HolidayController::class)->names('web.holiday');
    Route::resource('leave-apply', ApplyLeaveController::class);
    Route::post('/get-employees', [ApplyLeaveController::class, 'getEmployees'])->name('get-employees');
    Route::get('my-leave', [ApplyLeaveController::class,'myLeave'])->name('my-leave');
    Route::post('my-leave-update', [ApplyLeaveController::class,'updateLeave'])->name('my_leave_update');
    Route::get('get-leave', [ApplyLeaveController::class,'getYearwiseleave'])->name('get-leave');
    Route::get('import-leave', [ApplyLeaveController::class,'importLeave'])->name('import-leave');
    Route::post('import-leave', [ApplyLeaveController::class,'importOldLeave']);
    Route::get('holiday.weekdays', [HolidayController::class,'getWeekdays']);
    Route::post('holiday.weekdays', [HolidayController::class,'storeWeekdays']);
    
    //Get Holiday Ajax
    Route::get('/getHolidays',[ApplyLeaveController::Class,'getHolidays'])->name('getHolidays');

    //Leave Authorisation
    Route::resource('leave-authorisation', LeaveAuthorisationController::class);
    Route::get('show-leave-authorisation', [LeaveAuthorisationController::class,'leaveAuthorisation'])->name('leave.authorisation.index');
    Route::post('leave-authorisation-store', [LeaveAuthorisationController::class,'leaveAuthorisationStore'])->name('leave.authorisation.store');

    //Leave Report
    Route::get('leave-report', [LeaveReportController::class,'leaveReport'])->name('leave.report');
    Route::post('leave-report-show', [LeaveReportController::class,'leaveReportShow'])->name('leave.report.show');
    Route::post('/get-emp-list', [LeaveReportController::class, 'getEmpLists'])->name('get-emp-list');

    //Leave Summary Report
    Route::get('leave-summary-report', [LeaveSummaryReportController::class,'leaveSummaryReport'])->name('leave.summary.report');
    Route::post('leave-summary-report-show', [LeaveSummaryReportController::class,'leaveSummaryReportShow'])->name('leave.summary.report.show');
    Route::post('/emp-list', [LeaveSummaryReportController::class, 'EmpLists'])->name('emp-list');
    Route::get('leave-summary-report/create', [LeaveSummaryReportController::class,'leaveSummaryReportShow'])->name('leavesummary.create');
    Route::get('leave-list', [LeaveSummaryReportController::class,'leaveLists'])->name('leavelist');
});

// Route::group(['prefix' => 'school_setup', 'middleware' => ['auth','session','menu']]), function () {
// route::resource('forget_password',ForgotPasswordController::class);
/*
 * The GET route is gone. It pointed at `showForgetPasswordForm()`, which is
 * COMMENTED OUT in the controller - so `GET /forget-password` raised
 * BadMethodCallException and returned a 500 to anybody who reached it. That
 * broken entry point is why the login screen could not offer a working
 * "Forgot password?" link.
 *
 * The form now lives in the Next.js app, which posts to the route below.
 */
Route::post('forget-password', [ForgotPasswordController::class, 'submitForgetPasswordForm'])->name('forget.password.post');
Route::get('reset-password/{token}/{email}', [ForgotPasswordController::class, 'showResetPasswordForm'])->name('reset.password.get');
Route::post('reset-password', [ForgotPasswordController::class, 'submitResetPasswordForm'])->name('reset.password.post');

Route::group(['prefix' => 'school_setup', 'middleware' => ['auth','session','menu']], function () {
    Route::resource('master_setup', masterSetupController::class);
    Route::post('insert_data', [masterSetupController::class, 'insert_data'])->name('insert_data');
    Route::resource('sub_std_map', sub_std_mapController::class);
    Route::post('sub_std_map/store', [sub_std_mapController::class, 'store']);
});
Route::post('collectsct', [AJAXController::class, 'collectsct'])->name('collectsct');

Route::get('table_data',[AJAXController::class, 'GetTableData'])->middleware(\App\Http\Middleware\LegacyRouteHitCounter::class . ':table_data')->name('table_data');

// Was missing the login check every sibling group here has (see school_setup
// above) — every endpoint in this group read the tenant straight from the
// session with nothing verifying a real, logged-in session even existed.
Route::group(['prefix' => 'custom-module', 'middleware' => ['auth','session','menu']], function () {
    Route::get('/tables',[CustomModuleController::class,'tables'])->name('custom-module.tables');
    Route::get('/table-create/{id?}',[CustomModuleController::class,'tableCreate'])->name('custom_module_table.create');
    Route::post('/table-store',[CustomModuleController::class,'tableStore'])->name('custom_module_table.store');
    Route::delete('/table-delete/{id}',[CustomModuleController::class,'tableDelete'])->name('custom_module_table.delete');


    Route::get('/table-column-create/{id}',[CustomModuleController::class,'tableColumnCreate'])->name('custom_module_table_column.create');
    Route::post('/table-column-store/{id}',[CustomModuleController::class,'tableColumnStore'])->name('custom_module_table_column.store');
    Route::get('/table-column-create/{id}/column/{colId}',[CustomModuleController::class,'tableColumnCreate']);
    Route::delete('/table-column-delete/{id}/column/{colId}',[CustomModuleController::class,'tableColumnDelete'])->name('custom_module_table_column.delete');

    Route::get('/create-db-table/{id}',[CustomModuleController::class,'createDBTable']);
   
    Route::get('/{id}',[CustomModuleController::class,'crudIndex'])->name('custom_module_crud.index');
    Route::get('/create-view/{id}',[CustomModuleController::class,'crudCreate'])->name('custom_module_crud.create');
    Route::get('/create-view/{id}/update/{recordId}',[CustomModuleController::class,'crudCreate']);
    Route::post('/create-view-store/{id}',[CustomModuleController::class,'crudStore'])->name('custom_module_crud.store');
    Route::delete('/view-delete/{id}',[CustomModuleController::class,'viewDelete'])->name('custom_module_crud.delete');
    // StandardwiseSubject lives on the LMS chapter controller - the
    // school_setup\chapterController this used to reference does not exist.
    Route::get('ajax_StandardwiseSubject', [LmsChapterController::class, 'StandardwiseSubject'])->name('ajax_StandardwiseSubject');
    Route::get('/matrix', [SkillMatrixController::class, 'index'])->name('matrix');
});

/*
 * THESE TWO WERE OPEN TO THE INTERNET.
 *
 * Both sat outside the ['auth','session','menu'] group that closes above, and
 * routes/web.php is registered with only the `web` group - so neither had any
 * authentication at all.
 *
 *   /get-kaba            read seven TENANTED tables by raw id, taking
 *                        sub_institute_id from the query string, with no
 *                        tenant filter on the rows it returned. Any caller
 *                        could read any organisation's job roles, tasks,
 *                        skills, knowledge, abilities, attitudes and
 *                        behaviours.
 *   /skill-matrix/store-bulk  wrote competency ratings for any user_id
 *                        against any skill_id, with no caller identity at all.
 *
 * The write hole was not theoretical: live carries 20 rows where the rated
 * employee's tenant differs from the rated skill's tenant, and 52 rows whose
 * user_id matches no employee.
 *
 * `api.token` requires a valid Sanctum token; the controllers now take the
 * tenant from that token and ignore any sub_institute_id in the request.
 */
Route::post('/skill-matrix/store-bulk', [SkillMatrixController::class, 'storeBulk'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':store-bulk', 'api.token'])->name('skill-matrix.store-bulk');
Route::get('/get-kaba', [SkillMatrixController::class, 'getKaba'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':get-kaba', 'api.token']);
Route::get('studentLists', [AJAXController::class, 'studentLists'])->name('studentLists');

Route::get('menuLevel2', [CustomModuleController::class, 'menuLevel2'])->name('menuLevel2.index');

Route::get('api/get-standard-list', [AJAXController::class, 'getStandardList']);
Route::get('api/get-subject-list', [AJAXController::class, 'getSubjectList']);
Route::get('api/get-all-subject-list', [AJAXController::class, 'getAllSubjectList']);
/** get exam list */
Route::get('api/get-exam-name-list', [AJAXController::class, 'getExamsList']);
Route::get('api/get-exam-master-list', [AJAXController::class, 'getExamsMasterList']);

// The editor's image upload sat outside every auth group and accepted ANY file type from an anonymous caller into a public folder (S1, 30 Dec 2026). Every page that uses it is a signed-in Blade page.
Route::get('ckeditor/create', [CkeditorFileUploadController::class, 'create'])->middleware(['auth', 'session'])->name('ckeditor.create');
Route::post('ckeditor', [CkeditorFileUploadController::class, 'store'])->middleware(['auth', 'session'])->name('uploadimage');
Route::get('ajax_checkEmailExist', [AJAXController::class, 'ajax_checkEmailExist'])->name('ajax_checkEmailExist');
Route::get('getUsersMappings', [AJAXController::class, 'getUsersMappings'])->name('getUsersMappings');
/*
 * THE FIVE AI ROUTES AND getSupervisor (S1, 30 Dec 2026). They sat outside every auth group; `api.token` is the same login-and-organisation gate routes/api.php uses, and
 * LegacyRouteHitCounter (listed FIRST, so a refused call is counted too) writes `route / organisation-or-anonymous / status` per request: after a deploy, lines with
 * `org=anonymous status=401` in storage/logs/legacy-route-hits.log are callers that are not our own front end (an n8n flow, say), which no grep of the repositories can find.
 */
Route::get('DeepSeekChat', [AJAXController::class, 'DeepSeekChat'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':deepseek-chat', 'api.token'])->name('DeepSeekChat');
Route::get('AIassignTask', [AJAXController::class, 'AIassignTask'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':ai-assign-task', 'api.token'])->name('AIassignTask');

/*Rajesh for only API temporary created for data fetch*/
Route::get('getSkillCompetency', [AJAXController::class, 'getSkillCompetency'])->name('getSkillCompetency');
// 'sendEmail' retired (centralized email-sending gap-closure, 2026-11) - a hand-built
// PHPMailer bulk sender reachable with NO auth middleware and NO MailGate check,
// confirmed to have zero live frontend callers before removal. See AJAXController's
// own docblock on the removed method for the full reasoning.

// `gemini_chat` is the paid shared-key route behind Assign Task's "Autofill details": the token is the ONLY identity it accepts (never the cookie), so it is exempt from CSRF in bootstrap/app.php,
// and a per-minute limit keeps one signed-in person from emptying the shared keys.
Route::post('gemini_chat',[AJAXController::class,'geminiChat'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':gemini-chat', 'api.token', 'throttle:20,1']);
Route::get('AICourseGeneration',[AJAXController::class,'AICourseGeneration'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':ai-course-generation', 'api.token']);
Route::get('gammaContent',[AJAXController::class,'GammaContentGeneration'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':gamma-content', 'api.token']);
// The Import screens (S1, 30 Dec 2026): Blade pages for a signed-in person. The organisation comes from the SESSION only, so an anonymous caller had no organisation at all, yet could park a CSV
// (`import_parse`) and then have `import_process` insert its rows into the table the request names. Same login check as the Blade group around them; the only callers are resources/views/import/*.
Route::get('/import-data',[ImportController::class,'getImport'])->middleware(['auth', 'session'])->name('import.data');
Route::get('/marks-import',[ImportController::class,'Import'])->middleware(['auth', 'session']);
Route::post('/custom_import_parse', [ImportController::class,'customParseImport'])->middleware(['auth', 'session'])->name('custom_import_parse');
Route::post('/import_parse', [ImportController::class,'parseImport'])->middleware(['auth', 'session'])->name('import_parse');
Route::post('/import_parse_fields', [ImportController::class,'matchFields'])->middleware(['auth', 'session'])->name('update.match_fields');
Route::post('/import_process', [ImportController::class,'processImport'])->middleware(['auth', 'session'])->name('import_process');
Route::get('getSupervisor',[AJAXController::class,'getSupervisor'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':get-supervisor', 'api.token']);

/*
 * Group of institutes: enter a branch / come back. Web routes (not api.php) because they REPLACE the server session as well as the token; they pass CSRF only
 * with a live token and `type=API` (VerifyCsrfTokenExceptApi). `group.admin` answers 404 to anyone who is not a group admin of the caller's parent institute.
 */
Route::post('/group/switch', [\App\Http\Controllers\Api\Group\GroupController::class, 'enter'])
    ->middleware(['api.token', 'group.admin']);
Route::post('/group/return', [\App\Http\Controllers\Api\Group\GroupController::class, 'leave'])
    ->middleware(['api.token', 'group.admin']);
