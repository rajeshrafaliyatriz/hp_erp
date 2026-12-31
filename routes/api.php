<?php
use Illuminate\Support\Facades\Route;
use App\Support\ModuleGate;
use App\Http\Controllers\Api\IndustryController;
use App\Http\Controllers\Api\jobrolecontroller;
use App\Http\Controllers\Api\skillcontroller;
use App\Http\Controllers\Api\SkillDevelopmentController;
use App\Http\Controllers\Api\LmsAssessmentController;
use App\Http\Controllers\Api\LmsCourseController;
use App\Http\Controllers\Api\LmsGovernanceController;
use App\Http\Controllers\Api\LmsPartnerController;
use App\Http\Controllers\Api\AiCourseController;
use App\Http\Controllers\Api\LmsLearningController;
use App\Http\Controllers\Api\LmsSessionController;
use App\Http\Controllers\Api\LmsTeamLearningController;
use App\Http\Controllers\Api\LmsSimulationController;
use App\Http\Controllers\libraries\jobroletexonomycontroller;
use App\Http\Controllers\libraries\jobroletaskcontroller;
use App\Http\Controllers\libraries\jobroleskillcontroller;
use App\Http\Controllers\HRMS\HrmsController;
use App\Http\Controllers\Api\CompetencyDashboard\CompetencyDashboardController as SubCompetencyDashboardController;
use App\Http\Controllers\Api\Competency\CommandCenterController as CompetencyCommandCenterController;
// NAMED FOR WHAT IT DOES. CompetencyController manages SKILL LIBRARY entries -
// its store() inserts into s_users_skills, a flat skill row. It does NOT create a
// competency in Q-A2's sense (a named bundle of KASBA items); that is
// CompetencyDefinitionController, on /competency/definitions.
use App\Http\Controllers\Api\Competency\CompetencyController as SkillLibraryCrudController;
use App\Http\Controllers\Api\Competency\JobRoleMergeController;
use App\Http\Controllers\Api\Competency\FrameworkController as CompetencyFrameworkController;
use App\Http\Controllers\Api\Competency\AssessmentController as CompetencyAssessmentController;
use App\Http\Controllers\Api\Competency\AssessmentCycleController as CompetencyAssessmentCycleController;
use App\Http\Controllers\Api\Competency\EmployeeCompetencyProfileController;
use App\Http\Controllers\Api\Competency\CertificationController as CompetencyCertificationController;
use App\Http\Controllers\Api\Competency\CertificationRequirementController as CompetencyCertificationRequirementController;
use App\Http\Controllers\Api\Competency\DevelopmentPlanController as CompetencyDevelopmentPlanController;
use App\Http\Controllers\Api\Competency\StudioController as CompetencyStudioController;
use App\Http\Controllers\Api\Competency\RoleMappingController as CompetencyRoleMappingController;
use App\Http\Controllers\Api\Competency\MappingReviewController as CompetencyMappingReviewController;
use App\Http\Controllers\Api\Competency\CareerPathController as CompetencyCareerPathController;
use App\Http\Controllers\Api\Competency\LearningAssignmentController as CompetencyLearningAssignmentController;
use App\Http\Controllers\Api\Competency\AuditController as CompetencyAuditController;
use App\Http\Controllers\Api\Competency\LibraryController as CompetencyLibraryController;
use App\Http\Controllers\Api\Competency\ApprovalController as CompetencyApprovalController;
use App\Http\Controllers\Api\Agentic\AgentController as AgenticAgentController;
use App\Http\Controllers\Api\Agentic\ConfigController as AgenticConfigController;
use App\Http\Controllers\Api\Agentic\RunController as AgenticRunController;
use App\Http\Controllers\Api\Agentic\ToolController as AgenticToolController;
use App\Http\Controllers\Api\Agentic\WorkflowController as AgenticWorkflowController;
use App\Http\Controllers\Api\Agentic\AnalyticsController as AgenticAnalyticsController;
use App\Http\Controllers\Api\Agentic\ReflectionController as AgenticReflectionController;
// Talent Management -> Performance & Rewards Center (new module, see the route
// block at the end of this file).
use App\Http\Controllers\Api\Performance\PerformanceOverviewController;
use App\Http\Controllers\Api\Performance\PerformanceCycleController;
use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use App\Http\Controllers\Api\Performance\PerformanceGoalController;
use App\Http\Controllers\Api\Performance\PerformanceAppraisalController;
use App\Http\Controllers\Api\Performance\PerformanceCompensationController;
use App\Http\Controllers\Api\Performance\PerformanceBonusController;
use App\Http\Controllers\Api\Performance\PerformanceCalibrationController;
use App\Http\Controllers\Api\Performance\PerformanceActivityController;
use App\Http\Controllers\Api\Performance\PerformanceSavedViewController;
// Talent Management: dashboard, onboarding, mobility & succession, offboarding
// (routes in the "Talent Management -> Lifecycle" block at the end of this file).
use App\Http\Controllers\Api\TalentDashboardController;
// Talent Management -> Onboarding & Employee Lifecycle Center (route block at the
// end of this file).
use App\Http\Controllers\Api\Onboarding\OnboardingOverviewController;
use App\Http\Controllers\Api\Onboarding\OnboardingJourneyController as V2OnboardingJourneyController;
use App\Http\Controllers\Api\Onboarding\OnboardingTaskController as V2OnboardingTaskController;
use App\Http\Controllers\Api\Onboarding\OnboardingDocumentController as V2OnboardingDocumentController;
use App\Http\Controllers\Api\Onboarding\OnboardingNoteController;
use App\Http\Controllers\Api\Onboarding\OnboardingProbationController;
use App\Http\Controllers\Api\DBController;
use App\Http\Controllers\talent\talent_jobpostingcontroller;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Http\Controllers\talent\talent_interviewschedulescontroller;
use App\Http\Controllers\talent\talent_screening_results_controller;
use App\Http\Controllers\Api\Onboarding\OnboardingWorkstreamController;
use App\Http\Controllers\Api\Talent\TalentAssessmentController;
use App\Http\Controllers\talent\CandidateAssessmentResponseController;
use App\Http\Controllers\talent\TalentOfferController;
use App\Http\Controllers\talent\CareersController;
use App\Http\Controllers\talent\PosterController;
use App\Http\Controllers\talent\OfferResponseController;
use App\Http\Controllers\talent\TalentAcquisition\TalentAcquisitionController;
use App\Http\Controllers\talent\TalentAcquisition\CandidateDropoffController;
use App\Http\Controllers\AJAXController;
use App\Http\Controllers\Api\HRITDashboard\AttendanceApiController;
use App\Http\Controllers\Api\HRITDashboard\JobroleApiController;
use App\Http\Controllers\Api\HRITDashboard\LeaveDistribution;
use App\Http\Controllers\HRMS\HrmsLeaveController;
use App\Http\Controllers\HRMS\DepartmentManagementController;
use App\Http\Controllers\HRMS\EmployeeDirectoryController;
use App\Http\Controllers\build_with_AI\buildwithAIController;
use App\Http\Controllers\Api\GammaApiController;
use App\Http\Controllers\Api\Gemini\AnalyzeJDController;
use App\Http\Controllers\Api\Gemini\SaveJDController;
use App\Http\Controllers\Api\Gemini\GenerateQuestionsController;
use App\Http\Controllers\Api\SkillMatchingController;
use App\Http\Controllers\Api\SuggestedCourseController;
use App\Http\Controllers\user\UserSkillController;
use App\Http\Controllers\lms_course_enroll\LmsCourseEnrollController;
use App\Http\Controllers\ai_generated_assessment\generateQuestionController;
use App\Http\Controllers\ai_generated_assessment\generateAssessmentController;
use App\Http\Controllers\libraries\skillLibraryController;
use App\Http\Controllers\talent\InterviewController;
use App\Http\Controllers\talent\interview_panel\talent_interviewpanelController;
use App\Http\Controllers\talent\feedback\feedbackController;
use App\Http\Controllers\talent\candidate\candidateController;
use App\Http\Controllers\Reports\KpiController;
use App\Http\Controllers\Reports\HiringAnalyticsController;
use App\Http\Controllers\Reports\DepartmentDistributionController;
use App\Http\Controllers\Reports\DepartmentSizeController;
use App\Http\Controllers\Reports\EmployeeLifecycleController;
use App\Http\Controllers\Reports\OrganizationGrowthController;
use App\Http\Controllers\Reports\EmployeeSkillCoverageMatrix\EmployeeSkillCoverageMatrixController;
use App\Http\Controllers\Reports\EmployeeDirectoryAnalytics\EmployeeDirectoryAnalyticsController;
use App\Http\Controllers\front_desk\BulkTaskController;
use App\Http\Controllers\JobRoleGraphController;
use App\Http\Controllers\OrganizationGraphController;
use App\Http\Controllers\DepartmentGraphController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TaskManagement\MyTasksController;
use App\Http\Controllers\Api\TaskManagement\CapacityController;
use App\Http\Controllers\Api\TaskManagement\ActivityController;
use App\Http\Controllers\Api\TaskManagement\TaskListController;
use App\Http\Controllers\Api\TaskManagement\ReportController;
use App\Http\Controllers\Api\TaskManagement\AuditLogController;
use App\Http\Controllers\Api\TaskManagement\TaskAttachmentVersionController;
use App\Http\Controllers\Api\TaskManagement\GlobalSearchController;
use App\Http\Controllers\Api\TaskManagement\TaskScheduleController;
use App\Http\Controllers\Api\TaskManagement\VersionedLegacyTaskController;
use App\Http\Controllers\Api\TaskManagement\IdempotentTaskController;
use App\Http\Controllers\Api\TaskManagement\TaskRecurrenceController;
use App\Http\Controllers\Api\TaskManagement\TaskTemplateController;
use App\Http\Controllers\Api\TaskManagement\TaskSubtaskController;
use App\Http\Controllers\Api\TaskManagement\TaskTimeTrackingController;
use App\Http\Controllers\Api\TaskManagement\NotificationController;
use App\Http\Controllers\Api\TaskManagement\LegacyTaskController;
use App\Http\Controllers\Api\TaskManagement\SessionController;
use App\Http\Controllers\Api\TaskManagement\SupportQueueController;
use App\Http\Controllers\Api\TaskManagement\ProjectController;
use App\Http\Controllers\Api\TaskManagement\BacklogController;
use App\Http\Controllers\Api\TaskManagement\WorkstreamController;
use App\Http\Controllers\Api\TaskManagement\WorkstreamRecordController;
use App\Http\Controllers\Api\TaskManagement\WorkspaceController;
use App\Http\Controllers\Api\TaskManagement\TaskCompetencyLinkController;
use App\Http\Controllers\Api\TaskManagement\TaskBulkActionController;
use App\Http\Controllers\Api\TaskManagement\DependencyController;
use App\Http\Controllers\Api\TaskManagement\DeadlineExtensionController;
use App\Http\Controllers\Api\TaskManagement\TaskOptionController;
use App\Http\Controllers\Api\TaskManagement\CalendarController;
use App\Http\Controllers\Api\TaskManagement\CalendarReminderController;
use App\Http\Controllers\Api\TaskManagement\CalendarShareController;
use App\Http\Controllers\Api\UserJourneyLogController;
use App\Http\Controllers\Api\signup_api\SchoolSetupController;
use App\Http\Controllers\Api\signup_api\UserSignupController;
use App\Http\Controllers\Api\SkillHeatmapController;
use App\Http\Controllers\signupOtpController;
use App\Http\Controllers\Api\UserImportController;
use App\Http\Controllers\user\tbluserController;
use App\Http\Controllers\Api\ExcelAutomationAgentController;
use App\Http\Controllers\Api\GoogleAuthController;
use App\Http\Controllers\Api\UserProfileController;
use App\Http\Controllers\HRMS\DepartmentJobRoleExportController;
use App\Http\Controllers\HRMS\DepartmentSkillController;
use App\Http\Controllers\HRMS\DepartmentSopController;
use App\Http\Controllers\HRMS\DepartmentPolicyController;
use App\Http\Controllers\HRMS\DepartmentRuleController;
use App\Http\Controllers\HRMS\DepartmentProcessController;
use App\Http\Controllers\HRMS\DepartmentProcessRunController;
use App\Http\Controllers\HRTemplates\TemplateController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\CareerJourneyController;
use App\Http\Controllers\Api\Leave\LeaveDashboardController;
use App\Http\Controllers\Api\Leave\LeaveRequestApiController;
use App\Http\Controllers\Api\Leave\LeaveOptionsController;
use App\Http\Controllers\Api\Leave\LeaveReportApiController;
use App\Http\Controllers\Api\Leave\LeaveTypeApiController;
use App\Http\Controllers\Api\Leave\HolidayApiController;
use App\Http\Controllers\Api\Leave\LeaveWorkflowApiController;
use App\Http\Controllers\Api\Leave\LeaveAllocationApiController;
use App\Http\Controllers\Api\Leave\LeaveDistributionApiController;
use App\Http\Controllers\Api\Attendance\AttendanceTrackingApiController;
use App\Http\Controllers\Api\Attendance\AttendanceReportApiController;
use App\Http\Controllers\Api\Attendance\AttendanceDashboardApiController;
use App\Http\Controllers\Api\Attendance\AttendanceAdminController;
use App\Http\Controllers\Api\Attendance\DepartmentScheduleController;
use App\Http\Controllers\Api\Attendance\EmployeeScheduleRequestController;
use App\Http\Controllers\Api\Attendance\AttendanceRegularisationApiController;


/*
|--------------------------------------------------------------------------
| Careers - the candidate surface. PUBLIC, and deliberately so.
|--------------------------------------------------------------------------
|
| A candidate is not a user of this product: no account, no token, no tenant of
| their own. Until Sprint 4a that meant they had no surface at all, and every
| application had to be typed in by somebody inside the company.
|
| These three routes are the entire public surface. The tenant comes from the
| careers slug in the PATH - which is the resource identifier, uniquely indexed,
| and used only to scope reads and to stamp a new application. It is not the
| "tenant from the request" defect: there is no token here to contradict.
|
| RATE LIMITED, which is a new control rather than an existing pattern - the
| application had no throttling anywhere. Reads are generous; apply is tight
| because it writes a row and accepts a file upload.
|
| Everything else about recruitment stays authenticated and role-gated: see the
| block further down for job-applications, candidates and offers.
*/
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/careers/{slug}', [CareersController::class, 'organisation']);
    Route::get('/careers/{slug}/postings/{id}', [CareersController::class, 'posting'])->whereNumber('id');

    /*
     * The hiring poster. Same surface and the same allow-list as the two reads
     * above - it prints what the careers page already shows, so it belongs on
     * the public side rather than behind a token that Next.js server code
     * cannot read anyway.
     */
    Route::get('/careers/{slug}/poster-content', [PosterController::class, 'content']);
});

/*
| Pictures of the G2G sales presentation, stored in the sales_training_images table.
| Public and read-only (illustrations and diagrams only), throttled like the careers reads.
*/
Route::middleware('throttle:120,1')->group(function () {
    Route::get('/sales-training/images/{slug}', [\App\Http\Controllers\Api\SalesTrainingImageController::class, 'show'])
        ->where('slug', '[a-z0-9-]{1,80}');
});

/*
| The poster PDF, throttled harder than the reads above: dompdf renders
| synchronously and a poster is downloaded once, never polled.
*/
Route::middleware('throttle:10,1')->group(function () {
    Route::get('/careers/{slug}/poster.pdf', [PosterController::class, 'pdf']);
});
/*
| A candidate following their OWN application. Public, and the token is the
| credential - the same contract as the offer and assessment links.
|
| Declared BEFORE nothing and constrained to 64 alphanumerics so it can never
| collide with /careers/{slug}: a slug is a hyphenated name, never 64 characters
| of [A-Za-z0-9]. Unknown, expired and malformed all answer 410 alike.
*/
Route::get('/careers/track/{token}', [CareersController::class, 'track'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:30,1');
Route::post('/careers/{slug}/postings/{id}/apply', [CareersController::class, 'apply'])
    ->whereNumber('id')
    ->middleware('throttle:5,1');

/*
| The offer decision, answered by the candidate themselves.
|
| The 64-character token in the path IS the authorisation: its sha256 is the
| unique key of exactly one acceptance row, and it expires and burns on use. It
| opens one offer and nothing else - it cannot list, cannot reach another offer,
| and cannot read the application behind it.
|
| Throttled harder than the careers reads because the token is the only secret:
| 20/min is ample for a person reading their own offer and useless for guessing
| a 64-character string.
*/
Route::get('/offer-response/{token}', [OfferResponseController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:20,1');
Route::post('/offer-response/{token}', [OfferResponseController::class, 'respond'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:10,1');

/*
| The assessment, sat by the candidate themselves. Same contract as the offer
| link above: the 64-character token IS the authorisation, its sha256 is the
| unique key of exactly one row, and unknown / expired / used all return 410.
|
| The answer route is throttled MORE GENEROUSLY than the offer's write, because
| it is an autosave: a candidate typing a long written answer saves repeatedly,
| and 10/min would start rejecting saves mid-sitting and lose their work.
| Submit stays tight - it is once per sitting by definition.
*/
// Each of the three has its OWN throttle name (the third parameter): an unnamed `throttle:N,M` keys a visitor with no login on the address alone, so the three counted in ONE bucket and
// the strictest limit (submit, 10) refused a candidate at Submit after about ten page loads and autosaves in a minute (found 26 Dec 2026, Talent interviewer programme, wave 2). The limits are unchanged.
Route::get('/candidate-assessment/{token}', [CandidateAssessmentResponseController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:20,1,candidate-assessment-open');
Route::post('/candidate-assessment/{token}/answer', [CandidateAssessmentResponseController::class, 'saveAnswer'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:120,1,candidate-assessment-answer');
Route::post('/candidate-assessment/{token}/submit', [CandidateAssessmentResponseController::class, 'submit'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:10,1,candidate-assessment-submit');

Route::post('/send-otp', [signupOtpController::class, 'sendOtp']);
Route::post('/verify-otp', [signupOtpController::class, 'verifyOtp']);
Route::post('/newsletter/send', [NewsletterController::class, 'sendNewsletter'])->middleware('api.token');
Route::match(['get', 'post'], '/user/profile', [UserProfileController::class, 'show']);

Route::get('/jobroles/{jobRoleId}/graph', [JobRoleGraphController::class, 'show'])->middleware('api.token');
Route::get('/organizations/{orgId}/graph', [OrganizationGraphController::class, 'show'])->middleware('api.token');
Route::get('/departments/{deptId}/graph', [DepartmentGraphController::class, 'show'])->middleware('api.token');
Route::post('/ai-generated-assessment/question/store',[generateQuestionController::class, 'store']);
Route::get('/ai-generated-assessment/question/index',[generateQuestionController::class, 'index']);

Route::post('/ai-generated-assessment/assessment/store', [generateAssessmentController::class, 'store'])->middleware('api.token');
Route::get('/ai-generated-assessment/assessment/index',[generateAssessmentController::class, 'index'])->middleware('api.token');


/*
|--------------------------------------------------------------------------
| Recruitment - candidate data is personal data about non-users
|--------------------------------------------------------------------------
|
| These endpoints carry applicants' names, email addresses, mobile numbers,
| expected salary and CV paths. Until Sprint 1 they were reachable by any
| authenticated employee: a token whose profile is "Employee" (role_key
| employee, data_scope self) returned all 22 live applications for its tenant.
|
| profile:admin,hr,recruiter resolves through RequireProfile::ALIASES to
| administrator, hr_manager, hr_executive and recruiter. A hiring manager who
| needs candidate visibility should be granted it deliberately, by adding a
| role here - not by the absence of a gate.
|
| The candidate-facing apply flow does NOT go through these routes; it gets its
| own public, throttled endpoint in Sprint 4a.
*/
Route::resource('interview-schedules', talent_interviewschedulescontroller::class)
    ->middleware('profile:admin,hr,recruiter');
Route::get('/candidate-pipeline', [talent_interviewschedulescontroller::class, 'candidatepipeline'])
    ->middleware('profile:admin,hr,recruiter');

Route::get('job-applications/shortlisted', [talent_jobapplicationcontroller::class, 'getShortlistedCandidates'])
    ->middleware('profile:admin,hr,recruiter');
Route::resource('job-applications', talent_jobapplicationcontroller::class)
    ->middleware('profile:admin,hr,recruiter');

// Creating a posting is gated on the SAME right the sidebar uses for the Recruitment page
// (tblgroupwise_rights_g2g, menu "Recruitment", action `add`). The POST was open to any token
// holder, so an Employee could publish a job to the careers page by calling it directly.
// Reads/updates are untouched. `store` is kept out of the resource and re-declared so its URL
// and route name (job-postings.store) are unchanged.
Route::post('job-postings', [talent_jobpostingcontroller::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/talent-management/recruitment@view')
    ->name('job-postings.store');
// READS carry the same gate as the writes below: the Recruitment page right, or the administrator/HR role. This list (every status, with the salary band) was readable
// by ANY signed-in employee token - 20 postings, 19 of them Inactive, all with a salary band, returned to an Employee login on 21 Dec 2026. The only caller is the
// Recruitment screen (services/talent/recruitment.ts); the public careers page uses CareersController.
Route::resource('job-postings', talent_jobpostingcontroller::class)->except(['store', 'update', 'destroy'])
    ->middleware('anyaccess:admin+hr,/module/talent-management/recruitment@view');
// Editing and deleting a posting (delete cascades to its applications, interviews and offers) had
// the same hole as store(); same gate, same Recruitment page right. URLs and route names unchanged.
// The gate is the page right OR the administrator/HR role, so an admin in an organisation whose
// rights rows are missing (some tenants hold none for this page) is not locked out of their own data.
Route::match(['put', 'patch'], 'job-postings/{job_posting}', [talent_jobpostingcontroller::class, 'update'])
    ->middleware('anyaccess:admin+hr,/module/talent-management/recruitment@view')
    ->name('job-postings.update');
Route::delete('job-postings/{job_posting}', [talent_jobpostingcontroller::class, 'destroy'])
    ->middleware('anyaccess:admin+hr,/module/talent-management/recruitment@view')
    ->name('job-postings.destroy');
Route::get('/talent/team-overview', [talent_jobpostingcontroller::class, 'getHiringStatus'])
    ->middleware('profile:admin,hr,recruiter,executive,auditor');
// ROUND 5. The internal sign-off talent.recruitment.requisition declares,
// for a posting a platform chain has gated before it can go live.
Route::post('job-postings/{id}/decision', [talent_jobpostingcontroller::class, 'decideRequisition'])
    ->whereNumber('id');

Route::post('talent-screening-results', [talent_screening_results_controller::class, 'store'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('talent-screening-results/candidate/{candidate_id}', [talent_screening_results_controller::class, 'show'])
    ->middleware('profile:admin,hr,recruiter');

/*
| A recruiter's own review of one CV - the score, the keywords, the comments and
| the reviewer's name. Distinct from talent-screening-results above, which is the
| AI verdict on a candidate; these two sit side by side in the Screening tab.
|
| Same gate as the rest of the recruitment surface: this is candidate PII plus a
| hiring judgement, and F-53 was exactly the finding that this class of data was
| readable by any employee.
*/
Route::middleware('profile:admin,hr,recruiter')->group(function () {
    Route::get('talent/resume-screenings', [App\Http\Controllers\talent\ResumeScreeningController::class, 'index']);
    Route::post('talent/resume-screenings', [App\Http\Controllers\talent\ResumeScreeningController::class, 'store']);
    Route::put('talent/resume-screenings/{id}', [App\Http\Controllers\talent\ResumeScreeningController::class, 'update'])->whereNumber('id');
    Route::delete('talent/resume-screenings/{id}', [App\Http\Controllers\talent\ResumeScreeningController::class, 'destroy'])->whereNumber('id');
});

/*
| Who in this institute recruits, screens and interviews.
|
| Reads are gated too, not just writes: the roster names individual employees and
| what they are trusted to do in hiring. Admin and HR maintain it; a recruiter can
| see who else is on the team without being able to change it.
|
| 25 Dec 2026 (Talent round 2): the gates are the rights of the Administration screen in
| Roles & Permissions, OR the role that always had them. A READ needs the administrator, HR
| or recruiter role, or EDIT on the screen; a write needs Add / Edit / Delete on it (or the
| administrator or HR role). View alone is NOT enough to read: many ordinary roles hold View
| on this row so that they see the menu item (on the dev matrix of 21 Dec, 22 of 32 Employee
| profiles and 13 Department head profiles do), and the roster names individual employees
| and what they are trusted to do in hiring. The roster answer carries `permissions`, so the
| screen hides what the server would refuse.
*/
Route::get('talent/hiring-team', [App\Http\Controllers\talent\HiringTeamController::class, 'index'])
    ->middleware('anyaccess:admin+hr+recruiter,/module/talent-management/administration@edit');
// The hiring roles a team member is given a role from: the list, the two flags each carries and the system role each is linked to. Same read gate as the roster (Edit on the screen, not View).
Route::get('talent/hiring-roles', [App\Http\Controllers\talent\HiringRolesController::class, 'index'])
    ->middleware('anyaccess:admin+hr+recruiter,/module/talent-management/administration@edit');
// The hiring stages (Master Setup > Hiring stages, 23 Dec 2026): the seven fixed stages, this organisation's word for each and the stored statuses that are in each, for the Recruitment
// board's column words. Same tier as /job-applications; the organisation is the token's, never the request's.
Route::get('talent/hiring-stages', [App\Http\Controllers\talent\HiringStagesController::class, 'index'])
    ->middleware('profile:admin,hr,recruiter');
// Writes: the administrator or HR role, or any role holding the right on the Administration screen in Roles & Permissions (Add to add a member or a role, Edit to change one,
// Delete to remove a member). The same rights the `hiring-team` rule of config/menu_rights_enforcement.php judges.
Route::post('talent/hiring-team', [App\Http\Controllers\talent\HiringTeamController::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@add');
Route::put('talent/hiring-team/{id}', [App\Http\Controllers\talent\HiringTeamController::class, 'update'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@edit');
Route::delete('talent/hiring-team/{id}', [App\Http\Controllers\talent\HiringTeamController::class, 'destroy'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@delete');
Route::post('talent/hiring-roles', [App\Http\Controllers\talent\HiringRolesController::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@add');
Route::put('talent/hiring-roles/{id}', [App\Http\Controllers\talent\HiringRolesController::class, 'update'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/talent-management/administration@edit');

// Bulk actions on candidates (build order item 3, 22 Dec 2026): who can be a recruiter, the tags in use, and the three bulk writes. Same tier as editing an application today
// (admin, HR, recruiter); every id is looked up inside the caller's tenant by the controller. The e-mail batch is throttled (6 a minute PER PERSON, not per office address: see
// ThrottleByTokenOwner) on top of its own 50-candidate limit; `{batch_id}` says what a batch has sent so far, for a person whose answer never arrived (23 Dec 2026, cold review).
Route::middleware('profile:admin,hr,recruiter')->group(function () {
    Route::get('talent/recruiters', [\App\Http\Controllers\talent\BulkApplicationController::class, 'recruiters']);
    Route::get('talent/application-tags', [\App\Http\Controllers\talent\BulkApplicationController::class, 'tags']);
    Route::post('talent/applications/bulk/recruiter', [\App\Http\Controllers\talent\BulkApplicationController::class, 'assignRecruiter']);
    Route::post('talent/applications/bulk/tags', [\App\Http\Controllers\talent\BulkApplicationController::class, 'changeTags']);
    Route::post('talent/applications/bulk/email', [\App\Http\Controllers\talent\BulkApplicationController::class, 'sendEmail'])->middleware(\App\Http\Middleware\ThrottleByTokenOwner::class . ':bulk-email,6,1');
    Route::get('talent/applications/bulk/email/{batch_id}', [\App\Http\Controllers\talent\BulkApplicationController::class, 'emailBatch'])->whereUuid('batch_id');
});

// Offers carry salary, start date and the candidate's identity - same class as
// /job-applications above. job-postings deliberately stays open: a posting is the
// thing a candidate is meant to read, and it becomes the public careers page.
Route::get('offers', [TalentOfferController::class, 'index'])
    ->middleware('profile:admin,hr,recruiter');
Route::post('talent-offers', [TalentOfferController::class, 'store'])
    ->middleware('profile:admin,hr,recruiter');
Route::post('talent-offers/{id}/reject', [TalentOfferController::class, 'reject'])
    ->middleware('profile:admin,hr,recruiter');
// ROUND 4. The INTERNAL sign-off talent.recruitment.offer declares, distinct
// from reject()/accept() above (the candidate's own answer). Only does
// anything when a real approval step is open for this offer.
Route::post('talent-offers/{id}/decision', [TalentOfferController::class, 'decideOffer'])
    ->middleware('profile:admin,hr,recruiter');
// The other half of the decision. Until Sprint 2 an offer could be rejected but
// never accepted, so the hire stopped here and the employee was retyped by hand.
Route::post('talent-offers/{id}/accept', [TalentOfferController::class, 'accept'])
    ->middleware('profile:admin,hr,recruiter');
// Mint (or re-issue) the candidate's link and try to email it. Re-issuing
// invalidates the previous link - the stored hash is overwritten.
Route::post('talent-offers/{id}/candidate-link', [TalentOfferController::class, 'candidateLink'])
    ->middleware('profile:admin,hr,recruiter');
/*
| Candidate assessment, HR side.
|
| Same role gate as offers: a blueprint sets the pass mark that decides who
| reaches an interview, and an invitation reveals a candidate's email address.
| Both are recruiting decisions, so both are admin/hr/recruiter only.
|
| The candidate's own side of this is the PUBLIC token route further up the
| file - it carries no session and must never be inside this middleware.
*/
Route::get('talent/assessment/blueprints', [TalentAssessmentController::class, 'blueprints'])
    ->middleware('profile:admin,hr,recruiter');
Route::post('talent/assessment/blueprints', [TalentAssessmentController::class, 'storeBlueprint'])
    ->middleware('profile:admin,hr,recruiter');
Route::delete('talent/assessment/blueprints/{id}', [TalentAssessmentController::class, 'destroyBlueprint'])
    ->whereNumber('id')
    ->middleware('profile:admin,hr,recruiter');
// The Assessment sub-module's own tab: every assessment sent, who sent it, and
// how it ended. Same role gate - a candidate's score and email are both on it.
Route::get('talent/assessment/candidates', [TalentAssessmentController::class, 'candidates'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('talent/assessment/applications', [TalentAssessmentController::class, 'applications'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('talent/assessment/jobroles', [TalentAssessmentController::class, 'jobroles'])
    ->middleware('profile:admin,hr,recruiter');
Route::post('talent/applications/{id}/assessment/invite', [TalentAssessmentController::class, 'invite'])
    ->whereNumber('id')
    ->middleware('profile:admin,hr,recruiter');
Route::get('talent/applications/{id}/assessment', [TalentAssessmentController::class, 'result'])
    ->whereNumber('id')
    ->middleware('profile:admin,hr,recruiter');

Route::get('talent-offer-letter/{offerId}', [TalentOfferController::class, 'getOfferLetter'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('talent-templates', [TalentOfferController::class, 'getTemplates'])
    ->middleware('profile:admin,hr,recruiter');

// Talent-acquisition aggregates expose candidate pipeline counts and requisition
// details. They belong to the same recruiting surface as applications, offers,
// interviews and screening; a valid token alone must not make them available to
// ordinary employees.
Route::middleware('profile:admin,hr,recruiter')->group(function () {
    Route::post('/talent-acquisition/kpis', [TalentAcquisitionController::class, 'getKpis']);
    Route::post('/talent-acquisition/dropoff', [CandidateDropoffController::class, 'getDropoff']);
    Route::post('/talent-acquisition/funnel', [CandidateDropoffController::class, 'getFunnelData']);
    Route::post('/talent-acquisition/requisitions', [CandidateDropoffController::class, 'getRequisitions']);
});

Route::post('designation_leave', [HrmsLeaveController::class, 'store'])->middleware('api.token');

Route::post('/jobrole-skill/store', [jobroleskillcontroller::class, 'storeSkill']);


Route::resource('job-role-tasks', jobroletaskcontroller::class);


Route::resource('jobroletexonomies', jobroletexonomycontroller::class);

Route::resource('skills', skillcontroller::class);

// Removed duplicate route declaration - exact duplicate of the declaration above.
Route::put('/interview-schedules', [talent_interviewschedulescontroller::class, 'customUpdate'])
    ->middleware('profile:admin,hr,recruiter');
// ---- BE-6 (finish run, 24 Dec 2026, decision D2): cancel an interview that has not started. Same gate as the other schedule writes (the resource above): admin, HR, recruiter. ----
Route::post('interview-schedules/{id}/cancel', [talent_interviewschedulescontroller::class, 'cancel'])
    ->whereNumber('id')
    ->middleware('profile:admin,hr,recruiter');
// ---- end BE-6 ----
Route::post('job-applications/{id}/status', [talent_jobapplicationcontroller::class, 'updateStatus'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('job-applications/candidate/{candidate_id}', [talent_jobapplicationcontroller::class, 'getCandidateApplications'])
    ->middleware('profile:admin,hr,recruiter');
// Removed duplicate route declaration - exact duplicate.
// F-158. `Route::post('designation_leave', [HrmsController::class, 'store'])` was
// here. HrmsController has no `store` method at all, and because this line came
// AFTER the real registration on line 400, Laravel resolved THIS one - so every
// call to designation_leave 500'd on a missing method. The earlier dedup pass
// missed it precisely because it is not an *exact* duplicate: same URI and verb,
// different controller. That difference is what made it harmful rather than inert.
// The token-gated HrmsLeaveController@store on line 400 is the real one.
// Removed duplicate route declaration - exact duplicate of line 402.
// Removed duplicate route declaration - exact duplicate.
// Removed duplicate route declaration - exact duplicate.
// Removed duplicate route declaration - exact duplicate.
Route::get('skills/search', [jobrolecontroller::class, 'searchskills']);
Route::get('jobrole/{id}/skills', [jobrolecontroller::class, 'skills']);
Route::get('/department/{id}/jobroles', [jobrolecontroller::class, 'getJobRolesByDepartment']);
Route::get('/industry/{id}/departments', [IndustryController::class, 'departments']);
Route::get('/industries', [IndustryController::class, 'index']);
// REMOVED 2026-08-19: GET /competency-dashboard returned 350 lines of hardcoded
// mock (total_roles=247, completion_rate="87%") and had zero callers across the
// frontend. Replaced by /api/dashboard/hr/* below. A live mock that looks
// plausible is how the wrong endpoint gets wired later.
Route::get('/skill-development/progress', [SkillDevelopmentController::class, 'getSkillProgress']);
Route::get('/skill-development/streak', [SkillDevelopmentController::class, 'getLearningStreak']);
Route::get('/skill-development/weekly-goal', [SkillDevelopmentController::class, 'getWeeklyLearningGoal']);
Route::get('/skill-development/achievements', [SkillDevelopmentController::class, 'getUserAchievements']);
Route::get('/skill-development/peer-comparison', [SkillDevelopmentController::class, 'getPeerComparison']);
Route::get('/skill-development/calendar', [SkillDevelopmentController::class, 'getLearningCalendar']);
Route::get('/skill-development/recent-activity', [SkillDevelopmentController::class, 'getRecentActivity']);
// Phase 7.4 - graph-grounded explanation of the recommended development path,
// grounded in this controller's own skill-progress snapshot plus the shared
// competency-gap comparison. GET, read-only, no write.
Route::get('/skill-development/explain', [SkillDevelopmentController::class, 'explainDevelopmentPath']);

Route::get('/competency/workload-heatmap', [SubCompetencyDashboardController::class, 'getWorkloadHeatmap'])->middleware('api.token');
Route::get('/competency/kpi', [SubCompetencyDashboardController::class, 'getKPI'])->middleware('api.token');
Route::get('/competency/role-similarity', [SubCompetencyDashboardController::class, 'getRoleSimilarity'])->middleware('api.token');
Route::get('/competency/coverage-scorecards', [SubCompetencyDashboardController::class, 'getCoverageScorecards'])->middleware('api.token');
Route::get('/competency/health-radar', [SubCompetencyDashboardController::class, 'getHealthRadar'])->middleware('api.token');
Route::get('/competency/skills-management-funnel', [SubCompetencyDashboardController::class, 'getSkillsManagementFunnel'])->middleware('api.token');
Route::get('/competency/alignment', [SubCompetencyDashboardController::class, 'getAlignment'])->middleware('api.token');

/*
| Competency Command Center + domain CRUD (token authenticated, tenant scoped
| via App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyContext).
| Additive - does not touch the read-only /competency/* analytics routes above.
*/
// QF24 (5 Dec 2026): the Dashboard's organisation-wide numbers, the approvals queue and the assessment-campaign data are for the people who read people records (`subject:record_readers`);
// an employee is sent to My Capability by the screen. A role tier, because the Employee profile holds `view` on these screens' menu rows in every organisation (QF28 settles the sidebar).
Route::get('/competency/command-center', [CompetencyCommandCenterController::class, 'index'])->middleware('subject:record_readers');
// The Dashboard's calendar: counts of what falls due on which day (assessments, credentials, plans, learning, cycles), the same people and filters as the read above, so the same tier.
Route::get('/competency/command-center/calendar', [CompetencyCommandCenterController::class, 'calendar'])->middleware('subject:record_readers');
Route::get('/competency/command-center/analytics', [CompetencyCommandCenterController::class, 'analytics'])->middleware('subject:record_readers');
// The competencies somebody is below target on that have NO working course, ranked: the Dashboard's "Competencies without a course". Its own read because the dashboard payload's keys are pinned; same people, same tier.
Route::get('/competency/command-center/courseless-top', [\App\Http\Controllers\Api\Competency\CourselessTopController::class, 'index'])->middleware('subject:record_readers');
// OPEN ON PURPOSE (QF24): this is the list of department, job-role, location, business-unit, job-family and Center NAMES - reference data, no people and no counts. The Development & Career Paths screen
// (which an employee may open) loads it for its department filter, so locking it made every employee's visit fire a 403. Same reasoning as the library lists below: reference data stays readable.
Route::get('/competency/command-center/filters', [CompetencyCommandCenterController::class, 'filters']);
// Phase 7.4 - organisation-wide executive narrative, grounded in index()'s own
// dashboard payload plus aggregate (role-level, never per-person) graph facts.
// Merge note (7 Dec): this route came from main with NO role gate, which would hand the Dashboard's institute-wide figures (through an AI summary) to any signed-in employee; it carries the same
// tier as the Dashboard read above.
Route::get('/competency/command-center/narrative', [CompetencyCommandCenterController::class, 'narrative'])->middleware('subject:record_readers');

/*
| Libraries & Taxonomy - the eight library tabs (Skill, Jobrole, Jobrole Task,
| Knowledge, Ability, Attitude, Behaviour, Invisible), their taxonomy editors
| and the skill taxonomy tree.
|
| Fixed segments (meta, taxonomy, skill-taxonomy-tree) are declared before the
| {id} routes so they are never read as an id, and every {id} is whereNumber.
*/
/*
| Approval queue. One inbox governing competencies and frameworks; the existing
| role-mapping reviews are unioned in for reading and still actioned through
| /competency/mapping-reviews.
*/
Route::get('/competency/approvals', [CompetencyApprovalController::class, 'index'])->middleware('subject:record_readers');
Route::post('/competency/approvals', [CompetencyApprovalController::class, 'store']);
Route::post('/competency/approvals/bulk-approve', [CompetencyApprovalController::class, 'bulkApprove'])->middleware('subject:record_owners');
Route::get('/competency/approvals/for/{type}/{id}', [CompetencyApprovalController::class, 'forSubject'])->whereNumber('id')->middleware('subject:record_readers');
Route::put('/competency/approvals/{id}', [CompetencyApprovalController::class, 'update'])->whereNumber('id')->middleware('subject:record_owners');
// FO10 (5 Dec 2026, DEC6 = A): the approval gate's two switches, and "approve existing" (a preview, then an apply). The `{id}` routes above are whereNumber, so these fixed segments cannot clash with them.
// Reading the switches is for the people who read the queue; changing them and approving in bulk is for the tier that approves.
Route::get('/competency/approvals/settings', [\App\Http\Controllers\Api\Competency\ApprovalSettingsController::class, 'show'])->middleware('subject:record_readers');
Route::put('/competency/approvals/settings', [\App\Http\Controllers\Api\Competency\ApprovalSettingsController::class, 'update'])->middleware('subject:record_owners');
Route::get('/competency/approvals/approve-existing', [CompetencyApprovalController::class, 'approveExistingPreview'])->middleware('subject:record_owners');
Route::post('/competency/approvals/approve-existing', [CompetencyApprovalController::class, 'approveExisting'])->middleware('subject:record_owners');
// FO2 (DEC5 = A, DEC16 = A): the Competency Taxonomy, a two-level tree (group, then category) and the filing of a competency under a category. Reads carry no role check, like the library list they
// sit beside (reference data plus the organisation's own rows; the organisation comes from the token). Writes carry the matrix lock on the Competency Library screen: nothing here is `competency-library/...`, so no `{id}` route can clash.
Route::get('/competency/competency-taxonomy', [\App\Http\Controllers\Api\Competency\CompetencyTaxonomyController::class, 'index']);
Route::get('/competency/competency-taxonomy/assignments', [\App\Http\Controllers\Api\Competency\CompetencyTaxonomyController::class, 'assignments']);
Route::get('/competency/competency-taxonomy/competencies', [\App\Http\Controllers\Api\Competency\CompetencyTaxonomyController::class, 'competencies']);
Route::post('/competency/competency-taxonomy/nodes', [\App\Http\Controllers\Api\Competency\CompetencyTaxonomyController::class, 'storeNode'])->middleware('capgate:/module/capability-intelligence/competency-library@add');
Route::put('/competency/competency-taxonomy/nodes/{id}', [\App\Http\Controllers\Api\Competency\CompetencyTaxonomyController::class, 'updateNode'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-library@edit');
Route::delete('/competency/competency-taxonomy/nodes/{id}', [\App\Http\Controllers\Api\Competency\CompetencyTaxonomyController::class, 'destroyNode'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-library@delete');
Route::post('/competency/competency-taxonomy/assign', [\App\Http\Controllers\Api\Competency\CompetencyTaxonomyController::class, 'assign'])->middleware('capgate:/module/capability-intelligence/competency-library@edit');

Route::get('/competency/library/meta', [CompetencyLibraryController::class, 'meta']);
Route::get('/competency/library/skill-taxonomy-tree', [CompetencyLibraryController::class, 'skillTaxonomyTree']);
Route::get('/competency/library/levels-of-responsibility', [CompetencyLibraryController::class, 'levelsOfResponsibility']);
Route::get('/competency/library/work-functions', [CompetencyLibraryController::class, 'workFunctions']);

// QF25 (5 Dec 2026): every WRITE on the Capability Library and Competency Library carries the matrix lock (App\Http\Middleware\RequireMatrixGate; decisions DEC22 / DEC22b): an administrator, or a
// profile holding the add / edit / delete right on the screen that performs the write. A write two screens perform lists both (taxonomy: both libraries; a job role: Capability Library or
// Department Management). The three creates below that already carry `anyaccess:admin+hr,...@add` are left as they are.
Route::get('/competency/library/taxonomy/{type}', [CompetencyLibraryController::class, 'taxonomy']);
Route::post('/competency/library/taxonomy/{type}', [CompetencyLibraryController::class, 'storeTaxonomy'])->middleware('capgate:/module/capability-intelligence/capability-library@add,/module/capability-intelligence/competency-library@add');
Route::put('/competency/library/taxonomy/{type}', [CompetencyLibraryController::class, 'updateTaxonomy'])->middleware('capgate:/module/capability-intelligence/capability-library@edit,/module/capability-intelligence/competency-library@edit');
Route::delete('/competency/library/taxonomy/{type}', [CompetencyLibraryController::class, 'destroyTaxonomy'])->middleware('capgate:/module/capability-intelligence/capability-library@delete,/module/capability-intelligence/competency-library@delete');

Route::get('/competency/library/skills', [CompetencyLibraryController::class, 'skills']);
// Library creates took any token. The Capability Library page (the only screen that adds skills or
// Knowledge / Ability / Attitude / Behaviour entries) is open to every profile for reading, and its rights row carries `add` for
// administrator/HR/HR executive, so that is the gate.
Route::post('/competency/library/skills', [CompetencyLibraryController::class, 'storeSkill'])
    ->middleware('anyaccess:admin+hr,/module/capability-intelligence/capability-library@add');
Route::get('/competency/library/skills/{id}', [CompetencyLibraryController::class, 'showSkill'])->whereNumber('id');
Route::put('/competency/library/skills/{id}', [CompetencyLibraryController::class, 'updateSkill'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@edit');
Route::delete('/competency/library/skills/{id}', [CompetencyLibraryController::class, 'destroySkill'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@delete');

Route::get('/competency/library/jobroles', [CompetencyLibraryController::class, 'jobroles']);
// A job role is added from the Capability Library (`add` there) AND, in place, from a department's
// own panel in Department Management (a department edit: `edit` on that page, which department
// heads hold). Both doors stay open; everyone else is refused.
Route::post('/competency/library/jobroles', [CompetencyLibraryController::class, 'storeJobrole'])
    ->middleware('anyaccess:admin+hr,/module/capability-intelligence/capability-library@add,/module/organizational-management/organization-setup/department-management@edit');
Route::get('/competency/library/jobroles/{id}', [CompetencyLibraryController::class, 'showJobrole'])->whereNumber('id');
Route::put('/competency/library/jobroles/{id}', [CompetencyLibraryController::class, 'updateJobrole'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@edit,/module/organizational-management/organization-setup/department-management@edit');
Route::delete('/competency/library/jobroles/{id}', [CompetencyLibraryController::class, 'destroyJobrole'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@delete,/module/organizational-management/organization-setup/department-management@edit');

/*
 * MERGING TWO JOB ROLES.
 *
 * Literal segments before any resource route, or /{id}/merge dispatches to
 * showJobrole($id = 'merge').
 *
 * Gated profile:admin,hr. The department merge deliberately is NOT - its only
 * gate is the frontend hiding the button - but merging a job role retires a
 * role, moves every employee on it and rewrites tens of thousands of rows, so
 * it is gated the same way the neighbouring competency routes already are.
 */
/*
 * What deleting a job role would cost, asked before the dialog opens.
 *
 * Literal segment before the resource routes, for the same reason merge-impact is:
 * otherwise /{id}/impact dispatches to showJobrole($id = 'impact').
 *
 * Not gated like the merge pair - it reads only who holds a role, which the
 * directory already shows to any token-holder. The delete itself refuses on its
 * own, so this endpoint is not what protects anything.
 */
Route::get('/competency/library/jobroles/{id}/impact', [CompetencyLibraryController::class, 'jobroleImpact'])->whereNumber('id');

Route::get('/competency/library/jobroles/{id}/merge-impact', [JobRoleMergeController::class, 'impact'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/competency/library/jobroles/{id}/merge', [JobRoleMergeController::class, 'merge'])->whereNumber('id')->middleware('profile:admin,hr');

Route::get('/competency/library/jobrole-tasks', [CompetencyLibraryController::class, 'jobroleTasks']);
Route::post('/competency/library/jobrole-tasks', [CompetencyLibraryController::class, 'storeJobroleTask'])->middleware('capgate:/module/capability-intelligence/capability-library@add');
Route::get('/competency/library/jobrole-tasks/{id}', [CompetencyLibraryController::class, 'showJobroleTask'])->whereNumber('id');
Route::put('/competency/library/jobrole-tasks/{id}', [CompetencyLibraryController::class, 'updateJobroleTask'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@edit');
Route::delete('/competency/library/jobrole-tasks/{id}', [CompetencyLibraryController::class, 'destroyJobroleTask'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@delete');

// One set of routes for the Knowledge, Ability, Attitude and Behaviour tabs: {type} is knowledge|ability|attitude|behaviour (Skill has its own routes).
Route::get('/competency/library/kasa/{type}', [CompetencyLibraryController::class, 'kasa']);
Route::post('/competency/library/kasa/{type}', [CompetencyLibraryController::class, 'storeKasa'])
    ->middleware('anyaccess:admin+hr,/module/capability-intelligence/capability-library@add');
// Where a knowledge / ability / attitude / behaviour item is actually used:
// which skills reference it, at which levels, and the job roles that inherit
// it. Declared before the {id} show route so 'usage' is not read as an id.
Route::get('/competency/library/kasa/{type}/{id}/usage', [CompetencyLibraryController::class, 'usageKasa'])->whereNumber('id');
Route::get('/competency/library/kasa/{type}/{id}', [CompetencyLibraryController::class, 'showKasa'])->whereNumber('id');
Route::put('/competency/library/kasa/{type}/{id}', [CompetencyLibraryController::class, 'updateKasa'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@edit');
Route::delete('/competency/library/kasa/{type}/{id}', [CompetencyLibraryController::class, 'destroyKasa'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@delete');

Route::get('/competency/library/invisible', [CompetencyLibraryController::class, 'invisible']);
Route::post('/competency/library/invisible', [CompetencyLibraryController::class, 'storeInvisible'])->middleware('capgate:/module/capability-intelligence/capability-library@add');
Route::post('/competency/library/invisible/{id}/clone', [CompetencyLibraryController::class, 'cloneInvisible'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@add');
Route::get('/competency/library/invisible/{id}', [CompetencyLibraryController::class, 'showInvisible'])->whereNumber('id');
Route::put('/competency/library/invisible/{id}', [CompetencyLibraryController::class, 'updateInvisible'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@edit');
Route::delete('/competency/library/invisible/{id}', [CompetencyLibraryController::class, 'destroyInvisible'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/capability-library@delete');

Route::get('/competency/assessment-cycles', [CompetencyAssessmentCycleController::class, 'index'])->middleware('subject:record_readers');
// QF25b (5 Dec 2026): assessment-cycle writes (create, edit, configuration) carry the matrix lock on the Assessments screen (menu 155, /module/lms/assessments).
Route::post('/competency/assessment-cycles', [CompetencyAssessmentCycleController::class, 'store'])->middleware('capgate:/module/lms/assessments@add');
Route::get('/competency/assessment-cycles/metrics', [CompetencyAssessmentCycleController::class, 'metrics'])->middleware('subject:record_readers');
Route::get('/competency/assessment-cycles/participant-ratings', [CompetencyAssessmentCycleController::class, 'participantRatings'])->middleware('subject:record_readers');
Route::get('/competency/assessment-cycles/calibration', [CompetencyAssessmentCycleController::class, 'calibration'])->middleware('subject:record_readers');
Route::get('/competency/assessment-cycles/approvals', [CompetencyAssessmentCycleController::class, 'approvals'])->middleware('subject:record_readers');
Route::get('/competency/assessment-cycles/closed', [CompetencyAssessmentCycleController::class, 'closed'])->middleware('subject:record_readers');
Route::put('/competency/assessment-cycles/assessments/{id}/review', [CompetencyAssessmentCycleController::class, 'reviewAssessment'])->whereNumber('id')->middleware('subject:record_owners');
// "View Configuration" - declared BEFORE /{id} so the word is not read as an id.
Route::get('/competency/assessment-cycles/configuration', [CompetencyAssessmentCycleController::class, 'configuration'])->middleware('subject:record_readers');
Route::put('/competency/assessment-cycles/configuration', [CompetencyAssessmentCycleController::class, 'saveConfiguration'])->middleware('capgate:/module/lms/assessments@edit');
Route::get('/competency/assessment-cycles/{id}/participants', [CompetencyAssessmentCycleController::class, 'participants'])->whereNumber('id')->middleware('subject:record_readers');
// Campaign detail panel: Overview / Edit / Ratings / Calibration / Audit Trail.
Route::get('/competency/assessment-cycles/{id}/ratings', [CompetencyAssessmentCycleController::class, 'ratings'])->whereNumber('id')->middleware('subject:record_readers');
Route::get('/competency/assessment-cycles/{id}/calibration-queue', [CompetencyAssessmentCycleController::class, 'calibrationQueue'])->whereNumber('id')->middleware('subject:record_readers');
Route::get('/competency/assessment-cycles/{id}/audit-trail', [CompetencyAssessmentCycleController::class, 'auditTrail'])->whereNumber('id')->middleware('subject:record_readers');
Route::get('/competency/assessment-cycles/{id}', [CompetencyAssessmentCycleController::class, 'show'])->whereNumber('id')->middleware('subject:record_readers');
Route::put('/competency/assessment-cycles/{id}', [CompetencyAssessmentCycleController::class, 'update'])->whereNumber('id')->middleware('capgate:/module/lms/assessments@edit');

// The employee LIST. Employee Profiles took a userId prop and nothing ever passed
// one, because no index endpoint existed - only show/{id}. HR saw their own record.
Route::get('/competency/employee-profiles', [EmployeeCompetencyProfileController::class, 'index'])->middleware('profile:admin,hr');
Route::get('/competency/employee-profiles/{id}', [EmployeeCompetencyProfileController::class, 'show'])->whereNumber('id');
Route::get('/competency/employee-profiles/{id}/available-skills', [EmployeeCompetencyProfileController::class, 'availableSkills'])->whereNumber('id');
Route::post('/competency/employee-profiles/{id}/skills', [EmployeeCompetencyProfileController::class, 'addSkill'])->whereNumber('id')->middleware('profile:admin,hr,manager');
// BEFORE the {matrixId} route: '/skills/by-skill/...' would otherwise be a
// candidate for it, and whereNumber('matrixId') is the only thing stopping the
// router from trying. Declared first, it wins outright.
Route::put('/competency/employee-profiles/{id}/skills/by-skill/{skillId}', [EmployeeCompetencyProfileController::class, 'upsertSkillBySkillId'])->whereNumber('id')->whereNumber('skillId')->middleware('profile:admin,hr,manager');
Route::put('/competency/employee-profiles/{id}/skills/{matrixId}', [EmployeeCompetencyProfileController::class, 'updateSkill'])->whereNumber('id')->whereNumber('matrixId')->middleware('profile:admin,hr,manager');
Route::get('/competency/employee-profiles/{id}/skills/{skillId}/history', [EmployeeCompetencyProfileController::class, 'skillHistory'])->whereNumber('id')->whereNumber('skillId');
Route::get('/competency/employee-profiles/{id}/notes', [EmployeeCompetencyProfileController::class, 'notes'])->whereNumber('id');
Route::put('/competency/employee-profiles/{id}/notes', [EmployeeCompetencyProfileController::class, 'saveNotes'])->whereNumber('id')->middleware('profile:admin,hr,manager');
Route::get('/competency/employee-profiles/{id}/certifications', [EmployeeCompetencyProfileController::class, 'certifications'])->whereNumber('id');
Route::get('/competency/employee-profiles/{id}/development-plans', [EmployeeCompetencyProfileController::class, 'developmentPlans'])->whereNumber('id');
Route::get('/competency/employee-profiles/{id}/evidence', [EmployeeCompetencyProfileController::class, 'evidence'])->whereNumber('id');
Route::post('/competency/employee-profiles/{id}/evidence', [EmployeeCompetencyProfileController::class, 'storeEvidence'])->whereNumber('id')->middleware('profile:admin,hr,manager');
Route::delete('/competency/employee-profiles/{id}/evidence/{evidenceId}', [EmployeeCompetencyProfileController::class, 'deleteEvidence'])->whereNumber('id')->whereNumber('evidenceId')->middleware('profile:admin,hr,manager');
Route::get('/competency/employee-profiles/{id}/career-path', [EmployeeCompetencyProfileController::class, 'careerPath'])->whereNumber('id');
// Phase 9, item 8 - "Summarize this employee's capability profile."
// Graph-grounded via GraphRagRetriever, same explain()/narrative() pattern
// as the other nine controllers. GET, read-only, no write.
Route::get('/competency/employee-profiles/{id}/explain', [EmployeeCompetencyProfileController::class, 'explain'])->whereNumber('id');

/* SLICE 1 item 1 - competency DEFINITIONS (competency + competency_kasba_item).
 * Distinct from /competency/competencies above, which serves the SKILL library
 * (s_users_skills). Writes are HR/Admin only; the gate is RequireProfile, exact
 * role_key matching since G-AUTH-02. */
/* SLICE 1 item 7 - THE GAP. Read-only, so no profile gate: an employee may read
 * their OWN gap (competencySubject), anyone else needs an elevated role_key. */
Route::get('/competency/gap', [\App\Http\Controllers\Api\Competency\CompetencyGapController::class, 'show']);
Route::get('/competency/gap/narrative', [\App\Http\Controllers\Api\Competency\CompetencyGapController::class, 'narrative']);

/* "Which employees best fit this role?" - new feature, elevated-role only (see
 * RoleFitController::rank() for why: it reads many employees' ratings at once). */
Route::get('/competency/role-fit', [\App\Http\Controllers\Api\Competency\RoleFitController::class, 'rank']);

/* "Summarize this employee's capability profile" - own profile, or an elevated
 * role, same gate as /competency/gap (competencySubject). Built on
 * competency_kasba_rating (the active system), not the legacy skill matrix
 * EmployeeCompetencyProfileController reads. */
Route::get('/competency/profile/{id}', [\App\Http\Controllers\Api\Competency\CompetencyProfileController::class, 'show']);

/* SLICE 1 item 3 - what a job role REQUIRES. jobrole_competency_map holds NO
 * text key, which is what makes the rename proof possible. Writes are HR/Admin. */
Route::get('/competency/role-map', [\App\Http\Controllers\Api\Competency\RoleCompetencyMapController::class, 'index']);
Route::post('/competency/role-map', [\App\Http\Controllers\Api\Competency\RoleCompetencyMapController::class, 'store'])->middleware('profile:admin,hr');
// L1-B (7 Dec 2026): HR promotes an old role-skill reference into a real requirement (a wrapper competency + a role requirement); all-or-nothing, tenant-scoped, audited, idempotent
Route::post('/competency/role-skill-references/promote', [\App\Http\Controllers\Api\Competency\RoleSkillReferenceController::class, 'promote'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
Route::delete('/competency/role-map/{id}', [\App\Http\Controllers\Api\Competency\RoleCompetencyMapController::class, 'destroy'])->whereNumber('id')->middleware('profile:admin,hr');

// FO6 (5 Dec 2026): "what this role / task needs" by Knowledge, Ability, Skill, Behaviour, Attitude - derived, read only. Gated like the two reads it sits beside (role-map above, task-map below):
// no role check at the route (reference data); the organisation comes from the token inside the controller and every read is limited to it.
Route::get('/competency/role-needs', [\App\Http\Controllers\Api\Competency\RoleNeedsController::class, 'role']);
Route::get('/competency/task-needs', [\App\Http\Controllers\Api\Competency\RoleNeedsController::class, 'task']);

// COURSE -> COMPETENCY. The table had two shipped consumers (LearningAssigner,
// RemediationRecommender) and NO writer: 56 seeded rows and no way to add a 57th.
// R-03 - the development plan report. Built STANDALONE: the plan says it gates
// on R-01 (a 'consolidated reporting home'), and measurement says R-01 is a
// container rather than a gate. 160 real plans, never reported on.
Route::get('/competency/reports/development-plans', [\App\Http\Controllers\Api\Competency\DevelopmentPlanReportController::class, 'index']);
Route::get('/competency/course-map', [\App\Http\Controllers\Api\Competency\CourseCompetencyMapController::class, 'index']);
Route::post('/competency/course-map', [\App\Http\Controllers\Api\Competency\CourseCompetencyMapController::class, 'store'])->middleware('profile:admin,hr');
// ADD ONE competency to a course (store above is a SYNC that deletes what the list leaves out): same gate as store, one row in, nothing out.
Route::post('/competency/course-map/append', [\App\Http\Controllers\Api\Competency\CourseCompetencyMapController::class, 'append'])->middleware('profile:admin,hr');
Route::delete('/competency/course-map/{id}', [\App\Http\Controllers\Api\Competency\CourseCompetencyMapController::class, 'destroy'])->whereNumber('id')->middleware('profile:admin,hr');

/*
 * Capability Gap Inbox - HR's queue for "a gap exists and no course closes
 * it" (capability_course_requests). Gated admin+hr, unlike /competency/
 * approvals: these rows name every employee's measured shortfall against
 * their own role. Literal segments declared before {id}, {id} numeric-only -
 * the convention jobroles/{id}/merge exists to protect.
 */
Route::get('/competency/course-requests/summary', [\App\Http\Controllers\Api\Competency\CapabilityCourseRequestController::class, 'summary'])->middleware('profile:admin,hr');
Route::get('/competency/course-requests/filter-options', [\App\Http\Controllers\Api\Competency\CapabilityCourseRequestController::class, 'filterOptions'])->middleware('profile:admin,hr');
Route::get('/competency/course-requests', [\App\Http\Controllers\Api\Competency\CapabilityCourseRequestController::class, 'index'])->middleware('profile:admin,hr');
Route::get('/competency/course-requests/{id}', [\App\Http\Controllers\Api\Competency\CapabilityCourseRequestController::class, 'show'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/competency/course-requests/{id}/dismiss', [\App\Http\Controllers\Api\Competency\CapabilityCourseRequestController::class, 'dismiss'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/competency/course-requests/{id}/reopen', [\App\Http\Controllers\Api\Competency\CapabilityCourseRequestController::class, 'reopen'])->whereNumber('id')->middleware('profile:admin,hr');
// EV-B (7 Dec 2026): the "Needs an assessment" tab of the Capability Gap Inbox. The list is the existing GET /competency/course-requests?kind=assessment; these four act on ONE alert of a course with no valid assessment.
Route::get('/competency/course-requests/assessment-alerts/{id}/papers', [\App\Http\Controllers\Api\Competency\CourseAssessmentAlertController::class, 'papers'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/competency/course-requests/assessment-alerts/{id}/link', [\App\Http\Controllers\Api\Competency\CourseAssessmentAlertController::class, 'link'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/competency/course-requests/assessment-alerts/{id}/dismiss', [\App\Http\Controllers\Api\Competency\CourseAssessmentAlertController::class, 'dismiss'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/competency/course-requests/assessment-alerts/{id}/reopen', [\App\Http\Controllers\Api\Competency\CourseAssessmentAlertController::class, 'reopen'])->whereNumber('id')->middleware('profile:admin,hr');

// KASBA RATINGS - the write half of the last link before the gap.
// competency_kasba_rating had 160 seeded rows and NO writer anywhere: both
// existing rating routes are GET and ProficiencyService only LEFT JOINs it.
// These are NEW routes; the assessment-cycle GETs are untouched.
// THE EMPLOYEE'S OWN CAPABILITY. Guarded by api.token only - every authenticated
// employee may see their own, and no profile is required for that. It takes NO
// user_id, so there is no subject to authorise: the endpoint cannot return
// anybody else's data because it has no way to name anybody else.
Route::get('/competency/my-capability', [\App\Http\Controllers\Api\Competency\MyCapabilityController::class, 'index'])->middleware('api.token');
/*
 * How somebody's capability got to where it is - the history behind the number.
 *
 * Defaults to the caller and applies competencySubject(), so the employee's own
 * profile, the HR drawer and the Talent progress record share one endpoint
 * without any of them being able to read a record they should not.
 */
Route::get('/competency/capability-progress/roster', [\App\Http\Controllers\Api\Competency\CapabilityProgressController::class, 'roster'])->middleware('api.token');
Route::get('/competency/capability-progress', [\App\Http\Controllers\Api\Competency\CapabilityProgressController::class, 'index'])->middleware('api.token');

// SELF-RATING. `api.token`, like the read above and for the same reason: these
// accept NO user_id, so there is no subject to tamper with and nothing for a
// profile guard to protect. Employees could always SEE their capability and
// never record a view of it â€” every kasba-rating write route is admin-only, so
// self-rating returned 403 while `source = 'self'` rows sat in the table.
// THE EMPLOYEE'S OWN CERTIFICATIONS. Read-only, `api.token`, and it takes NO
// user_id - same reasoning as my-capability above, and for a sharper reason.
//
// The Certification Center's "My Certifications" TAB filters on a user_id sent
// by the browser, over an endpoint that accepts any id it is handed. So an
// administrator granting that module to an employee so they can see their own
// certificate also grants edit, verify, revoke and delete on everyone else's;
// withholding it leaves the employee unable to see their own at all. A tab
// cannot express ownership - only a separate endpoint can.
//
// Documents come back inside this response rather than from
// /certifications/{id}/documents, which is tenant-scoped only and would hand
// every employee a read of any colleague's evidence one id at a time.
Route::get('/competency/my-certifications', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'index'])->middleware('api.token');
// PL4a (7 Dec): the person adds, edits, withdraws and attaches a file to THEIR OWN waiting credential. The holder is always the caller (never read from the body) and the
// controller refuses a credential HR recorded, or one HR has already verified or rejected, so api.token is the whole route gate (the same shape as my-rating above).
Route::post('/competency/my-certifications', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'store'])->middleware('api.token');
Route::put('/competency/my-certifications/{id}', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'update'])->whereNumber('id')->middleware('api.token');
Route::delete('/competency/my-certifications/{id}', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'destroy'])->whereNumber('id')->middleware('api.token');
// PL4c: the person's OWN certificate. No subject; the controller answers 404 / 403 / 409 itself, so api.token is the whole route gate.
Route::get('/competency/my-certifications/{id}/certificate', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'certificate'])->whereNumber('id')->middleware('api.token');
Route::post('/competency/my-certifications/{id}/documents', [\App\Http\Controllers\Api\Competency\MyCertificationsController::class, 'storeDocument'])->whereNumber('id')->middleware('api.token');

Route::post('/competency/my-rating', [\App\Http\Controllers\Api\Competency\MyRatingController::class, 'store'])->middleware('api.token');
Route::delete('/competency/my-rating', [\App\Http\Controllers\Api\Competency\MyRatingController::class, 'destroy'])->middleware('api.token');

// The candidate list the write half never had. Guarded the same as the write:
// a rating names a person, so reading who can be rated is not a public question.
Route::get('/competency/kasba-rating', [\App\Http\Controllers\Api\Competency\KasbaRatingController::class, 'index'])->middleware('profile:admin,hr');
Route::post('/competency/kasba-rating', [\App\Http\Controllers\Api\Competency\KasbaRatingController::class, 'store'])->middleware('profile:admin,hr');
// Rate a LIBRARY ITEM directly, by (kasba_type, item_id), rather than by a
// competency link that mostly does not exist yet - see storeByItem(). Declared
// before nothing in particular, but guarded identically to its siblings: a
// rating names a person either way.
Route::post('/competency/kasba-rating/by-item', [\App\Http\Controllers\Api\Competency\KasbaRatingController::class, 'storeByItem'])->middleware('profile:admin,hr');
Route::delete('/competency/kasba-rating', [\App\Http\Controllers\Api\Competency\KasbaRatingController::class, 'destroy'])->middleware('profile:admin,hr');

// L-14: the TASK CATALOGUE -> COMPETENCY write path. Mirrors role-map one level
// down. jobrole_task_id points at s_jobrole_task, a GLOBAL seed library with no
// tenant column, so the task is checked for EXISTENCE and the competency for
// OWNERSHIP - see the controller header.
// Per-role browse for the task->competency panel. `index()` answers what is
// MAPPED; these answer what EXISTS, including the unmapped tasks that by
// definition have no row in the map.
Route::get('/competency/task-map/roles', [\App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController::class, 'roles']);
Route::get('/competency/task-map/tasks', [\App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController::class, 'tasks']);
// What ONE task exercises, plus where the person being assigned it stands.
// Built for the assign-task modal: the mapping belongs where the judgement is
// made, not on a matrix screen somebody must remember to open.
Route::get('/competency/task-map/for-task', [\App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController::class, 'forTask'])->middleware('api.token');
// Read-only, and an employee may read their OWN readiness - so `api.token`,
// with the elevated-role check applied per subject inside competencySubject().
// A blanket profile gate here would lock a person out of their own answer.
Route::get('/competency/task-map/readiness', [\App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController::class, 'readiness'])->middleware('api.token');
Route::get('/competency/task-map', [\App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController::class, 'index']);
Route::post('/competency/task-map', [\App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController::class, 'store'])->middleware('profile:admin,hr');
Route::delete('/competency/task-map/{id}', [\App\Http\Controllers\Api\Competency\JobroleTaskCompetencyMapController::class, 'destroy'])->middleware('profile:admin,hr');

Route::get('/competency/definitions', [\App\Http\Controllers\Api\Competency\CompetencyDefinitionController::class, 'index']);
Route::post('/competency/definitions', [\App\Http\Controllers\Api\Competency\CompetencyDefinitionController::class, 'store'])->middleware('profile:admin,hr');

Route::get('/competency/competencies', [SkillLibraryCrudController::class, 'index']);
Route::post('/competency/competencies', [SkillLibraryCrudController::class, 'store'])->middleware('capgate:/module/capability-intelligence/competency-library@add');
Route::delete('/competency/competencies/{id}', [SkillLibraryCrudController::class, 'destroy'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-library@delete');

// QF20 (5 Dec 2026): every WRITE on the Competency Framework screen carries the matrix lock - an administrator, or a profile holding the add / edit / delete right on that screen in Role &
// Permissions (App\Http\Middleware\RequireMatrixGate, decisions DEC22 / DEC22b). POST = add, PUT = edit, DELETE = delete; clone = add; approving mapping reviews = edit.
Route::get('/competency/frameworks', [CompetencyFrameworkController::class, 'index']);
Route::post('/competency/frameworks', [CompetencyFrameworkController::class, 'store'])->middleware('capgate:/module/capability-intelligence/competency-framework@add');
Route::delete('/competency/frameworks/{id}', [CompetencyFrameworkController::class, 'destroy'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@delete');

Route::get('/competency/assessments', [CompetencyAssessmentController::class, 'index']);
Route::post('/competency/assessments', [CompetencyAssessmentController::class, 'store'])->middleware('subject:people_managers');
Route::delete('/competency/assessments/{id}', [CompetencyAssessmentController::class, 'destroy'])->whereNumber('id')->middleware('subject:people_managers');

// QF23 (5 Dec 2026): the certification register is read only by the people who read people records (`subject:record_readers`: administrator, HR, executive, auditor, reporting manager,
// department head), like its writes (`subject:record_owners`). A ROLE tier, not the screen right: on live tenant 7 the Employee profile holds `view` on the Certifications screen, so a matrix gate
// would still let 72 employees read 246 certifications. An employee's own certifications are on My Certifications (a different endpoint).
Route::get('/competency/certifications', [CompetencyCertificationController::class, 'index'])->middleware('subject:record_readers');
Route::post('/competency/certifications', [CompetencyCertificationController::class, 'store'])->middleware('subject:record_owners');
Route::delete('/competency/certifications/{id}', [CompetencyCertificationController::class, 'destroy'])->whereNumber('id')->middleware('subject:record_owners');

Route::get('/competency/development-plans', [CompetencyDevelopmentPlanController::class, 'index']);
Route::post('/competency/development-plans', [CompetencyDevelopmentPlanController::class, 'store'])->middleware('subject:people_managers');
Route::delete('/competency/development-plans/{id}', [CompetencyDevelopmentPlanController::class, 'destroy'])->whereNumber('id')->middleware('subject:people_managers');

/*
| Development & Career Path Workspace (token authenticated, tenant scoped).
| Additive on top of the three development-plan routes above, which keep their
| existing contract. Reuses s_skill_matrix + s_user_skill_jobrole for gaps,
| s_competency_activity_log for history, career_journey + s_user_jobrole for the
| progression graph and sub_std_map + lms_assignments for learning; adds
| s_competency_plan_actions and s_competency_career_paths/_steps.
*/

// Static segments first so they cannot be swallowed by /{id}.
Route::get('/competency/development-plans/metrics', [CompetencyDevelopmentPlanController::class, 'metrics']);
Route::get('/competency/development-plans/owners', [CompetencyDevelopmentPlanController::class, 'owners']);
Route::get('/competency/employee-options', [CompetencyDevelopmentPlanController::class, 'employees']);

Route::get('/competency/development-plans/{id}', [CompetencyDevelopmentPlanController::class, 'show'])->whereNumber('id');
Route::put('/competency/development-plans/{id}', [CompetencyDevelopmentPlanController::class, 'update'])->whereNumber('id')->middleware('subject:people_managers');
// PL2a: the approver's yes / no. `api.token` only on purpose: the approver named on a plan may be a plain employee, so a people-manager gate would lock them out. The controller refuses everybody except
// the named approver and the administrator / HR tier, and the plan's own person.
Route::post('/competency/development-plans/{id}/decision', [CompetencyDevelopmentPlanController::class, 'decide'])->whereNumber('id');
// PL2b (7 Dec): close a plan - only when the ONE engine says the gap is met, or a manager / HR gives a reason. api.token only: the named approver may be a plain employee, so no role tier fits; the
// controller refuses everybody except the manager tier and the named approver, and the plan's own person never closes their own plan. With the organisation's `plans` switch OFF (the default) it answers 409.
Route::post('/competency/development-plans/{id}/close', [CompetencyDevelopmentPlanController::class, 'close'])->whereNumber('id');
Route::get('/competency/development-plans/{id}/gaps', [CompetencyDevelopmentPlanController::class, 'gaps'])->whereNumber('id');
Route::get('/competency/development-plans/{id}/history', [CompetencyDevelopmentPlanController::class, 'history'])->whereNumber('id');
Route::get('/competency/development-plans/{id}/actions', [CompetencyDevelopmentPlanController::class, 'actions'])->whereNumber('id');
Route::get('/competency/development-plans/{id}/narrative', [CompetencyDevelopmentPlanController::class, 'narrative'])->whereNumber('id');
// Phase 7.4 - graph-grounded explanation of WHY this plan was recommended
// (the competency-gap arm, via GraphRagRetriever), separate from the
// progress-only narrative above. See DevelopmentPlanController::explain().
Route::get('/competency/development-plans/{id}/explain', [CompetencyDevelopmentPlanController::class, 'explain'])->whereNumber('id');
Route::post('/competency/development-plans/{id}/actions', [CompetencyDevelopmentPlanController::class, 'storeAction'])->whereNumber('id')->middleware('subject:people_managers');
// PL2a (DEC20, 7 Dec 2026): the plan's own person may tick off their own actions, so this route has no role gate; the controller enforces who may do what (a people manager as before; the plan's person: `status` only,
// only while approval is not waiting or refused; everybody else is refused). POST / DELETE of actions and PUT / POST of the plan keep their gate.
Route::put('/competency/development-plans/{id}/actions/{actionId}', [CompetencyDevelopmentPlanController::class, 'updateAction'])->whereNumber('id')->whereNumber('actionId');
Route::delete('/competency/development-plans/{id}/actions/{actionId}', [CompetencyDevelopmentPlanController::class, 'destroyAction'])->whereNumber('id')->whereNumber('actionId')->middleware('subject:people_managers');

// Named career paths + the Career Path Explorer.
Route::get('/competency/career-paths/explorer', [CompetencyCareerPathController::class, 'explorer']);
Route::get('/competency/career-paths/role-options', [CompetencyCareerPathController::class, 'roleOptions']);
Route::get('/competency/career-paths', [CompetencyCareerPathController::class, 'index']);
// QF21 (5 Dec 2026): career-path writes carry the matrix lock on the Development & Career Paths screen (the only screen that calls them).
Route::post('/competency/career-paths', [CompetencyCareerPathController::class, 'store'])->middleware('capgate:/module/talent-management/development-and-career-paths@add');
Route::get('/competency/career-paths/{id}', [CompetencyCareerPathController::class, 'show'])->whereNumber('id');
Route::put('/competency/career-paths/{id}', [CompetencyCareerPathController::class, 'update'])->whereNumber('id')->middleware('capgate:/module/talent-management/development-and-career-paths@edit');
Route::delete('/competency/career-paths/{id}', [CompetencyCareerPathController::class, 'destroy'])->whereNumber('id')->middleware('capgate:/module/talent-management/development-and-career-paths@delete');

// Learning assignments (lms_assignments rows tagged source='competency').
Route::get('/competency/learning-assignments/courses', [CompetencyLearningAssignmentController::class, 'courses']);
Route::get('/competency/learning-assignments', [CompetencyLearningAssignmentController::class, 'index']);
Route::post('/competency/learning-assignments', [CompetencyLearningAssignmentController::class, 'store'])->middleware('subject:people_managers');
Route::put('/competency/learning-assignments/{id}', [CompetencyLearningAssignmentController::class, 'update'])->whereNumber('id')->middleware('subject:people_managers');
Route::delete('/competency/learning-assignments/{id}', [CompetencyLearningAssignmentController::class, 'destroy'])->whereNumber('id')->middleware('subject:people_managers');

/*
| Framework & Role Mapping Studio (token authenticated, tenant scoped).
| Additive: reuses existing tables (s_users_skills, s_user_jobrole,
| s_user_skill_jobrole, s_proficiency_levels, s_competency_frameworks/_items)
| plus two new studio tables (s_competency_framework_weights, _mapping_reviews).
*/
Route::get('/competency/studio/summary', [CompetencyStudioController::class, 'summary']);
Route::get('/competency/studio/framework-structure', [CompetencyStudioController::class, 'frameworkStructure']);
// The requirements grid on COMPETENCIES: rows are `competency`, columns are job
// roles by id and scoped to a department, cells are the effective target with
// `source` saying whether it was chosen for the role or inherited from its
// framework. `/competency/role-mapping/matrix` stays for the skill grid.
Route::get('/competency/studio/requirements-matrix', [CompetencyStudioController::class, 'requirementsMatrix']);
// The broken links between frameworks and roles, as rows rather than counts.
Route::get('/competency/studio/reconciliation', [CompetencyStudioController::class, 'reconciliation']);
Route::get('/competency/studio/proficiency-scale', [CompetencyStudioController::class, 'proficiencyScale']);
Route::post('/competency/studio/proficiency-scale', [CompetencyStudioController::class, 'storeLevel'])->middleware('capgate:/module/capability-intelligence/competency-framework@add');
Route::put('/competency/studio/proficiency-scale/{id}', [CompetencyStudioController::class, 'updateLevel'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
Route::delete('/competency/studio/proficiency-scale/{id}', [CompetencyStudioController::class, 'deleteLevel'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@delete');
Route::get('/competency/studio/weights', [CompetencyStudioController::class, 'weights']);
Route::put('/competency/studio/weights', [CompetencyStudioController::class, 'saveWeights'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
// Scoring rules behind the weights (s_competency_settings, scope='weighting').
Route::get('/competency/studio/weighting-config', [CompetencyStudioController::class, 'weightingConfig']);
Route::put('/competency/studio/weighting-config', [CompetencyStudioController::class, 'saveWeightingConfig'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
// FO1 (5 Dec 2026): the three per-organisation ENGINE SWITCHES (a missing target is "no target", a self-rating is "unverified", a rating goes stale after N days), all OFF by default. Reading them is for the people who
// read people records; changing one is the lock the weighting configuration above already uses (the matrix decides, an administrator is always in). The controller has no role check of its own: this gate is the only lock.
Route::get('/competency/engine-settings', [\App\Http\Controllers\Api\Competency\EngineSettingsController::class, 'show'])->middleware('subject:record_readers');
Route::put('/competency/engine-settings', [\App\Http\Controllers\Api\Competency\EngineSettingsController::class, 'update'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
// FO1d (7 Dec): what turning each switch on WOULD change for the caller's organisation (SELECT only, nothing is stored); the panel on Competency Framework shows these numbers.
Route::get('/competency/engine-settings/preview', [\App\Http\Controllers\Api\Competency\EngineSettingsController::class, 'preview'])->middleware('subject:record_readers');
Route::get('/competency/evidence-settings', [\App\Http\Controllers\Api\Competency\EvidenceSettingsController::class, 'show'])->middleware('subject:record_readers');
Route::put('/competency/evidence-settings', [\App\Http\Controllers\Api\Competency\EvidenceSettingsController::class, 'update'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
// PL2b (7 Dec): the organisation's "a plan closes only when the gap is met" switch (scope `plans`, OFF everywhere) and what turning it on would change. Same locks as the engine switches above.
// FO8 (7 Dec): the weight of each Competency Taxonomy group and the organisation's `role_fit_uses_weights` switch (scope `group_weights`, OFF everywhere). Reads like the switches beside it; the write is on the same matrix lock.
Route::get('/competency/group-weights', [\App\Http\Controllers\Api\Competency\GroupWeightsController::class, 'show'])->middleware('subject:record_readers');
Route::get('/competency/group-weights/preview', [\App\Http\Controllers\Api\Competency\GroupWeightsController::class, 'preview'])->middleware('subject:record_readers');
Route::put('/competency/group-weights', [\App\Http\Controllers\Api\Competency\GroupWeightsController::class, 'update'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
Route::get('/competency/plan-settings', [\App\Http\Controllers\Api\Competency\PlanSettingsController::class, 'show'])->middleware('subject:record_readers');
Route::get('/competency/plan-settings/preview', [\App\Http\Controllers\Api\Competency\PlanSettingsController::class, 'preview'])->middleware('subject:record_readers');
Route::put('/competency/plan-settings', [\App\Http\Controllers\Api\Competency\PlanSettingsController::class, 'update'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
// Capability-gap due-date governance (s_competency_settings, scope='remediation').
Route::get('/competency/studio/remediation-config', [CompetencyStudioController::class, 'remediationConfig']);
Route::put('/competency/studio/remediation-config', [CompetencyStudioController::class, 'saveRemediationConfig'])->middleware('profile:admin,hr');

// Framework show / update / clone / items / weighting (list/create/delete are above).
Route::get('/competency/frameworks/{id}', [CompetencyFrameworkController::class, 'show'])->whereNumber('id');
Route::put('/competency/frameworks/{id}', [CompetencyFrameworkController::class, 'update'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
Route::post('/competency/frameworks/{id}/clone', [CompetencyFrameworkController::class, 'clone'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@add');
Route::get('/competency/frameworks/{id}/items', [CompetencyFrameworkController::class, 'items'])->whereNumber('id');
Route::post('/competency/frameworks/{id}/items', [CompetencyFrameworkController::class, 'storeItem'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@add');
Route::delete('/competency/frameworks/{id}/items/{itemId}', [CompetencyFrameworkController::class, 'destroyItem'])->whereNumber('id')->whereNumber('itemId')->middleware('capgate:/module/capability-intelligence/competency-framework@delete');
Route::get('/competency/frameworks/{id}/weights', [CompetencyFrameworkController::class, 'weights'])->whereNumber('id');
Route::put('/competency/frameworks/{id}/weights', [CompetencyFrameworkController::class, 'saveWeights'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
// FO9 (7 Dec): a role ADOPTS a framework. The preview is a GET and the route-sanity test cannot lock a GET, so the controller asks the same `competency-framework@add` lock itself (it answers 403 before it reads
// anything); the apply carries the lock here. Apply only ever ADDS requirement rows the person ticked, through the requirements writer's own code path, and never changes one that exists.
Route::get('/competency/frameworks/{id}/adopt-preview', [CompetencyFrameworkController::class, 'adoptPreview'])->whereNumber('id');
Route::post('/competency/frameworks/{id}/adopt', [CompetencyFrameworkController::class, 'adopt'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@add');

// Role mapping matrix (cells live on s_user_skill_jobrole).
Route::get('/competency/role-mapping/roles', [CompetencyRoleMappingController::class, 'roles']);
Route::get('/competency/role-mapping/matrix', [CompetencyRoleMappingController::class, 'matrix']);
Route::put('/competency/role-mapping/cell', [CompetencyRoleMappingController::class, 'upsertCell'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
Route::delete('/competency/role-mapping/cell', [CompetencyRoleMappingController::class, 'deleteCell'])->middleware('capgate:/module/capability-intelligence/competency-framework@delete');

// Mapping-change approval workflow.
Route::get('/competency/mapping-reviews', [CompetencyMappingReviewController::class, 'index']);
Route::post('/competency/mapping-reviews', [CompetencyMappingReviewController::class, 'store'])->middleware('capgate:/module/capability-intelligence/competency-framework@add');
Route::put('/competency/mapping-reviews/{id}', [CompetencyMappingReviewController::class, 'update'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-framework@edit');
Route::post('/competency/mapping-reviews/bulk-approve', [CompetencyMappingReviewController::class, 'bulkApprove'])->middleware('capgate:/module/capability-intelligence/competency-framework@edit');

/*
| Certification & Compliance Center (token authenticated, tenant scoped).
| Additive on top of the three certification routes above, which keep their
| paths and response envelope. Reads/writes s_competency_certifications, the
| new s_competency_certification_requirements policy table, the shared
| s_competency_evidence table for documents and s_competency_activity_log for
| history. Static segments are declared BEFORE the /{id} routes so the numeric
| show/update route cannot swallow metrics / filters / export / bulk.
*/
Route::get('/competency/certifications/metrics', [CompetencyCertificationController::class, 'metrics'])->middleware('subject:record_readers');
Route::get('/competency/certifications/filters', [CompetencyCertificationController::class, 'filters'])->middleware('subject:record_readers');
Route::get('/competency/certifications/export', [CompetencyCertificationController::class, 'export'])->middleware('subject:record_readers');
// PL4d (7 Dec): what the Learning module issued when people finished a course, read-only (no download: the Learning download answers only admin and HR).
Route::get('/competency/certifications/course-certificates', [CompetencyCertificationController::class, 'courseCertificates'])->middleware('subject:record_readers');
Route::post('/competency/certifications/bulk', [CompetencyCertificationController::class, 'bulk'])->middleware('subject:record_owners');

Route::get('/competency/certifications/{id}', [CompetencyCertificationController::class, 'show'])->whereNumber('id')->middleware('subject:record_readers');
Route::put('/competency/certifications/{id}', [CompetencyCertificationController::class, 'update'])->whereNumber('id')->middleware('subject:record_owners');
Route::post('/competency/certifications/{id}/notes', [CompetencyCertificationController::class, 'addNote'])->whereNumber('id')->middleware('subject:record_owners');
Route::get('/competency/certifications/{id}/compliance', [CompetencyCertificationController::class, 'compliance'])->whereNumber('id')->middleware('subject:record_readers');
Route::get('/competency/certifications/{id}/requirements', [CompetencyCertificationController::class, 'requirements'])->whereNumber('id')->middleware('subject:record_readers');
Route::get('/competency/certifications/{id}/history', [CompetencyCertificationController::class, 'history'])->whereNumber('id')->middleware('subject:record_readers');
// PL4c (7 Dec): the PDF certificate of a VERIFIED credential. HR's register: the people who own it (issuing a document is an act, not a read: record_owners, not record_readers).
Route::get('/competency/certifications/{id}/certificate', [CompetencyCertificationController::class, 'certificate'])->whereNumber('id')->middleware('subject:record_owners');
Route::get('/competency/certifications/{id}/documents', [CompetencyCertificationController::class, 'documents'])->whereNumber('id')->middleware('subject:record_readers');
Route::post('/competency/certifications/{id}/documents', [CompetencyCertificationController::class, 'storeDocument'])->whereNumber('id')->middleware('subject:record_owners');
Route::delete('/competency/certifications/{id}/documents/{documentId}', [CompetencyCertificationController::class, 'destroyDocument'])->whereNumber('id')->whereNumber('documentId')->middleware('subject:record_owners');

// Certification requirements - the "which role must hold what" policy master.
Route::get('/competency/certification-requirements', [CompetencyCertificationRequirementController::class, 'index']);
// QF23 (5 Dec 2026): certification-requirement writes carry the matrix lock on the Certifications screen (the only screen that calls them).
Route::post('/competency/certification-requirements', [CompetencyCertificationRequirementController::class, 'store'])->middleware('capgate:/module/talent-management/certifications@add');
Route::put('/competency/certification-requirements/{id}', [CompetencyCertificationRequirementController::class, 'update'])->whereNumber('id')->middleware('capgate:/module/talent-management/certifications@edit');
Route::delete('/competency/certification-requirements/{id}', [CompetencyCertificationRequirementController::class, 'destroy'])->whereNumber('id')->middleware('capgate:/module/talent-management/certifications@delete');

/*
| Audit & Activity Center (token authenticated, tenant scoped).
| Read-only over s_competency_activity_log - the feed every competency
| controller already writes to via ResolvesCompetencyContext - plus
| tbl_user_journey_logs for the User Actions Log tab's screen-access history.
| The only write is the export event the export endpoint logs about itself.
| Static segments are declared BEFORE /{id} so user-actions is not swallowed.
|
| GATED profile:admin,hr - ADDED 2026-08-31, AND IT WAS OVERDUE.
|
| These seven carried NO middleware whatsoever. The controller self-guards to the
| extent that ResolvesApiIdentity refuses a missing or expired token with a 401,
| so they were never anonymous - but any authenticated employee could read their
| whole organisation's competency activity log (2,038 rows dev / 1,987 live) and,
| via user-actions/{userId}, any named colleague's screen-by-screen history.
|
| That was latent only because the screen behind it has never been reachable:
| CmAudit is mapped on a menu id that exists on neither database. The same change
| that creates menu 208 turns this from a URL nobody visits into a live screen, so
| the gate has to land in the same release, not after it.
|
| admin,hr and not admin,hr,manager: an activity log naming every employee's
| actions is an administrative record. Managers are excluded for the same reason
| ResolvesCompetencyContext excludes them from COMPETENCY_ELEVATED - their honest
| scope is "my team", and that cannot be enforced today: tbluser.reporting_manager_id is populated on 8 of 2345
| rows on the application database (tenant 3 only) and 0 of 299 on live - so
| team scope is technically evaluable and resolves to almost nobody, which is
| not the same as unevaluable. Measured 2026-09-30; ResolvesLeaveAuthority:28-38
| carries the same correction.
| Granting org-wide reach in the meantime would be a wider grant than the one
| being closed. Note that SubjectAuthority::PEOPLE_MANAGERS deliberately DOES
| make that wider grant, for the performance and offboarding guards, because a
| manager who cannot rate their reports cannot do the job the module exists for.
*/
Route::middleware('profile:admin,hr')->group(function () {
    Route::get('/competency/audit/metrics', [CompetencyAuditController::class, 'metrics']);
    Route::get('/competency/audit/filters', [CompetencyAuditController::class, 'filters']);
    Route::get('/competency/audit/export', [CompetencyAuditController::class, 'export']);
    Route::get('/competency/audit/user-actions', [CompetencyAuditController::class, 'userActions']);
    Route::get('/competency/audit/user-actions/{userId}', [CompetencyAuditController::class, 'userActivity'])->whereNumber('userId');
    Route::get('/competency/audit', [CompetencyAuditController::class, 'index']);
    Route::get('/competency/audit/{id}', [CompetencyAuditController::class, 'show'])->whereNumber('id');
});

//HRIT dashboard
// weeklySummary and KPI carry no route gate, and that is survivable: both resolve
// the tenant with apiTenantId(), which reads the TOKEN, so a caller without one
// gets null and a 400 rather than another organisation's rows. They are dead
// (superseded by /api/attendance/*) but not dangerous, so they stay - deleting
// them would reverse a deliberate earlier decision recorded in
// AttendanceDashboardApiController and LeaveDistributionApiController, and could
// break a consumer outside this repo.
Route::get('/attendance-weekly', [AttendanceApiController::class, 'weeklySummary']);
Route::get('/KPI-HRITDashboard', [AttendanceApiController::class, 'KPI']);
// F-159. employeeMonthlyReport is NOT in that category. It takes user_id from the
// request and returns that person's punch times, lateness and leave *reasons*, so
// it needs an identity gate, not just a tenant one. Its own `if ($type === "API")`
// check is skipped entirely by a caller who omits `type`; api.token is not
// optional. The HR-or-self rule lives in the controller, because "or self" is
// about which row is asked for and middleware cannot see that.
Route::get('/employee-attendance-monthly-report', [AttendanceApiController::class, 'employeeMonthlyReport'])
    ->middleware('api.token');

Route::get('/jobroles-by-department', [JobroleApiController::class, 'getDepartmentWise'])->middleware('api.token');
Route::get('/leave-distribution', [LeaveDistribution::class, 'leaveDistribution']);

/*
|--------------------------------------------------------------------------
| Leave Management API
|--------------------------------------------------------------------------
| Token authenticated endpoints backing the Next.js Leave Management module
| (Dashboard, Leave Requests, Reports, Configuration). Every endpoint is
| scoped by sub_institute_id and the April-March leave year - see
| App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveContext.
*/
Route::prefix('leave')->group(function () {
    // Dashboard
    Route::get('/dashboard', [LeaveDashboardController::class, 'index']);
    Route::get('/trend', [LeaveDashboardController::class, 'trend']);
    Route::get('/department-summary', [LeaveDashboardController::class, 'departmentSummary']);
    Route::get('/type-distribution', [LeaveDashboardController::class, 'typeDistribution']);
    Route::get('/holidays/upcoming', [LeaveDashboardController::class, 'upcomingHolidays']);

    // Shared lookups
    Route::get('/options', [LeaveOptionsController::class, 'index']);
    Route::get('/balances', [LeaveOptionsController::class, 'balances']);

    // Leave requests
    Route::get('/requests', [LeaveRequestApiController::class, 'index']);
    Route::post('/requests', [LeaveRequestApiController::class, 'store']);
    Route::post('/requests/bulk-decision', [LeaveRequestApiController::class, 'bulkDecision']);
    Route::get('/requests/{id}', [LeaveRequestApiController::class, 'show'])->whereNumber('id');
    Route::post('/requests/{id}/decision', [LeaveRequestApiController::class, 'decision'])->whereNumber('id');
    /*
    | Cancel APPROVED leave that has not started. The status enum has had
    | `cancelled` since the table was created and no code path ever reached it -
    | "cancel after approval" is a FAIL in the audit's golden transactions.
    | Distinct from DELETE /requests/{id}, which withdraws a PENDING request.
    */
    Route::post('/requests/{id}/cancel', [LeaveRequestApiController::class, 'cancel'])->whereNumber('id');
    Route::delete('/requests/{id}', [LeaveRequestApiController::class, 'destroy'])->whereNumber('id');

    // Reports
    // What reports exist, and their category counts - so the screen stops
    // computing them from a frozen frontend constant.
    Route::get('/reports/catalog', [LeaveReportApiController::class, 'catalog']);
    Route::get('/reports/summary', [LeaveReportApiController::class, 'summary']);
    Route::get('/reports/register', [LeaveReportApiController::class, 'register']);
    Route::get('/reports/balance', [LeaveReportApiController::class, 'balance']);

    // Configuration - leave types
    Route::get('/leave-types', [LeaveTypeApiController::class, 'index']);
    Route::post('/leave-types', [LeaveTypeApiController::class, 'store']);
    Route::put('/leave-types/{id}', [LeaveTypeApiController::class, 'store'])->whereNumber('id');
    Route::patch('/leave-types/{id}/status', [LeaveTypeApiController::class, 'toggleStatus'])->whereNumber('id');
    Route::delete('/leave-types/{id}', [LeaveTypeApiController::class, 'destroy'])->whereNumber('id');

    // Configuration - holidays and weekly off pattern
    Route::get('/holidays', [HolidayApiController::class, 'index']);
    Route::post('/holidays', [HolidayApiController::class, 'store']);
    Route::put('/holidays/{id}', [HolidayApiController::class, 'update'])->whereNumber('id');
    Route::delete('/holidays/{id}', [HolidayApiController::class, 'destroy']);
    Route::get('/weekdays', [HolidayApiController::class, 'weekdays']);
    Route::post('/weekdays', [HolidayApiController::class, 'storeWeekdays']);

    /*
    | Configuration - leave entitlement. F-96, the module's missing front door.
    |
    | hrms_leave_allocation is what every balance is computed from, it holds one
    | row for the entire platform, and nothing but a private side effect of
    | saving a leave type has ever written to it. These two give it a screen.
    */
    Route::get('/allocations', [LeaveAllocationApiController::class, 'index']);
    Route::put('/allocations', [LeaveAllocationApiController::class, 'save']);

    // Configuration - approval workflow and role access
    Route::get('/workflow', [LeaveWorkflowApiController::class, 'workflow']);
    Route::put('/workflow', [LeaveWorkflowApiController::class, 'saveWorkflow']);
    Route::get('/roles', [LeaveWorkflowApiController::class, 'roles']);
    Route::put('/roles', [LeaveWorkflowApiController::class, 'saveRoles']);

    // Distribution - new controller, GET /api/leave-distribution above is
    // untouched and still serves its existing consumers.
    Route::get('/distribution', [LeaveDistributionApiController::class, 'index']);
});

/*
|--------------------------------------------------------------------------
| Attendance Management API
|--------------------------------------------------------------------------
| Token authenticated, session free endpoints backing the Next.js Attendance
| Management module (Attendance Tracking + Attendance Reports).
|
| These are additive: the legacy web routes hrms-attendance,
| hrms-attendance-in-time/store, hrms-attendance-out-time/store,
| hrms-attendance-report and get-employees-list still point at
| App\Http\Controllers\HRMS\HrmsController, and /api/attendance-weekly plus
| /api/KPI-HRITDashboard still point at
| App\Http\Controllers\Api\HRITDashboard\AttendanceApiController.
*/
Route::prefix('attendance')->group(function () {
    // Self service - my attendance calendar and punches
    Route::get('/my-attendance', [AttendanceTrackingApiController::class, 'myAttendance']);
    Route::post('/punch-in', [AttendanceTrackingApiController::class, 'punchIn']);
    Route::post('/punch-out', [AttendanceTrackingApiController::class, 'punchOut']);

    /*
    | Self summary - the caller's roster for today, their real alerts, and the
    | count of their own outstanding requests. HRIT Sprint 2, closing F-98 and
    | F-113: those three widgets rendered hardcoded arrays and a fixed date.
    |
    | Leave balance and upcoming holidays are deliberately NOT here. They have
    | correct endpoints already (/api/leave/balances, /api/leave/holidays/
    | upcoming) and the dashboard calls those - a second implementation of a
    | number the product must agree with itself about is how they drift.
    */
    Route::get('/self-summary', [AttendanceTrackingApiController::class, 'selfSummary']);

    /*
    | Attendance regularisation - request, review, apply. F-107.
    |
    | The correction itself already existed (POST update_user_att) with no
    | caller; what was missing was the ask, the queue and the record. Approval
    | reuses the leave permission matrix - see the controller's docblock for
    | why that is a deliberate reuse rather than a new column no screen sets.
    */
    Route::get('/regularisations', [AttendanceRegularisationApiController::class, 'index']);
    Route::post('/regularisations', [AttendanceRegularisationApiController::class, 'store']);
    Route::post('/regularisations/{id}/decision', [AttendanceRegularisationApiController::class, 'decision'])->whereNumber('id');
    Route::delete('/regularisations/{id}', [AttendanceRegularisationApiController::class, 'destroy'])->whereNumber('id');

    /*
    | Reporting. F-120, and it is gated here as well as on the legacy routes -
    | closing it on one surface only would move the hole rather than shut it.
    | These four are what the Attendance Reports screen reads; an `employee`
    | token used to get 200 from all of them, including the full employee list
    | and the organisation's attendance totals.
    |
    | The role list matches REPORTING in the frontend's gtg-nav-visibility.ts,
    | so the menu and the API agree. `profile:` rather than `hrit.role:` because
    | these are /api routes and always carry a token; there is no Blade surface
    | to keep working.
    |
    | Everything above this - my-attendance, punch-in, punch-out, self-summary
    | and the regularisation endpoints - stays open. It is the caller's own
    | data, and the controllers resolve the subject as the caller.
    */
    Route::middleware('profile:admin,hr,executive,auditor')->group(function () {
        // Report lookups
        Route::get('/report-filters', [AttendanceReportApiController::class, 'filters']);
        Route::get('/employees', [AttendanceReportApiController::class, 'employees']);

        // Dashboard analytics (department + employee scoped)
        Route::get('/weekly-summary', [AttendanceDashboardApiController::class, 'weeklySummary']);
        Route::get('/kpi', [AttendanceDashboardApiController::class, 'kpi']);
    });

    /*
    | The HR attendance desk. Phase 18.
    |
    | admin,hr ONLY - deliberately narrower than the reporting group above.
    | executive and auditor may READ the organisation's attendance; changing
    | somebody's recorded hours changes their pay, and that is an HR act.
    |
    | The role gate here says WHO may ask. It does NOT say whom they may ask
    | ABOUT: an HR manager is HR for one organisation, not for all twelve, and
    | the route cannot know which employee id belongs to whose. The controller
    | carries that check, and the probe asserts it with a cross-tenant admin
    | token - an assertion with a plain employee would pass with the check
    | deleted, because this gate stops them first.
    */
    Route::middleware('profile:admin,hr')->group(function () {
        Route::get('/admin/grid', [AttendanceAdminController::class, 'grid']);
        Route::post('/admin/corrections', [AttendanceAdminController::class, 'correct']);
        Route::get('/admin/edits', [AttendanceAdminController::class, 'edits']);

        /*
        | Office hours, per department. Phase 18 step 5.
        |
        | Four endpoints and not two, because the apply is the dangerous one.
        | `preview` computes exactly what `apply` computes and writes nothing;
        | `apply` requires an explicit list of weekdays - there is no "all" on
        | the server, so Saturday and Sunday have to be named.
        |
        | The previous version of this feature was REMOVED because a bulk shift
        | write silently flattened Saturday across a department; 100 employees
        | in one tenant have a Saturday that ends at 14:00. The preview, the
        | explicit weekday list and the before-image event are the three things
        | that version did not have.
        */
        Route::get('/admin/schedules', [DepartmentScheduleController::class, 'index']);
        Route::post('/admin/schedules', [DepartmentScheduleController::class, 'store']);
        Route::post('/admin/schedules/preview', [DepartmentScheduleController::class, 'preview']);
        Route::post('/admin/schedules/apply', [DepartmentScheduleController::class, 'apply']);

        // Shift / attendance / schedule merge (22 Dec 2026): the Schedules tab - who is on which week, history, the shift/hours mismatch choice, department default shifts, switches.
        Route::get('/admin/schedule-overview', [\App\Http\Controllers\Api\Attendance\ShiftScheduleController::class, 'overview']);
        Route::get('/admin/schedule-history', [\App\Http\Controllers\Api\Attendance\ShiftScheduleController::class, 'history']);
        Route::post('/admin/schedule-drift/resolve', [\App\Http\Controllers\Api\Attendance\ShiftScheduleController::class, 'resolveDrift']);
        Route::get('/admin/department-defaults', [\App\Http\Controllers\Api\Attendance\ShiftScheduleController::class, 'departmentDefaults']);
        Route::put('/admin/department-defaults', [\App\Http\Controllers\Api\Attendance\ShiftScheduleController::class, 'saveDepartmentDefault']);
        Route::get('/admin/schedule-settings', [\App\Http\Controllers\Api\Attendance\ShiftScheduleController::class, 'settings']);
        Route::put('/admin/schedule-settings', [\App\Http\Controllers\Api\Attendance\ShiftScheduleController::class, 'saveSettings']);
    });

    /*
    | Employee office hours - propose, withdraw, decide. Phase 19.
    |
    | NO ROLE GATE ON THE FIRST THREE, ON PURPOSE.
    |
    | What makes them safe is not a role - it is that the SUBJECT is always the
    | caller. `my-office-hours` and `store` take no employee id at all, and
    | `destroy` is scoped to the caller's own pending row, so an id belonging to
    | somebody else simply does not match. This is the same shape as `my-hr`,
    | whose route comment says the same thing, and the My Leave Requests half of
    | the leave split.
    |
    | `index` serves both halves: ?scope=mine is the caller's own and open to
    | everybody, ?scope=team is the approver queue and the CONTROLLER refuses it
    | for anybody who may not decide. Gating the route would have forced the
    | queue onto a separate path, and a component that asks and renders nothing
    | on 403 is better than one that guesses at a role.
    |
    | `decision` is the only thing in this feature that writes tbluser - and
    | those columns are a payroll input, since PayrollController reads
    | saturday_in_date to count 2nd-Saturday lateness. It needs BOTH admin/hr
    | (authority) and approve_leave (scope); see the controller's docblock for
    | why approve_leave alone is too wide.
    */
    Route::get('/my-office-hours', [EmployeeScheduleRequestController::class, 'mine']);
    Route::get('/office-hours-requests', [EmployeeScheduleRequestController::class, 'index']);
    Route::post('/office-hours-requests', [EmployeeScheduleRequestController::class, 'store']);
    Route::delete('/office-hours-requests/{id}', [EmployeeScheduleRequestController::class, 'destroy'])->whereNumber('id');
    Route::post('/office-hours-requests/{id}/decision', [EmployeeScheduleRequestController::class, 'decision'])->whereNumber('id');
});






Route::get('/enroll', [LmsCourseEnrollController::class, 'index']);
Route::get('/enrolled_courses', [LmsCourseEnrollController::class, 'index']);
Route::get('/available_courses', [LmsCourseEnrollController::class, 'available']);

/*
| LMS Assignments â€“ token-authenticated assignment management.
| These sit in api.php (not lms.php) so they resolve under the /api prefix
| that the Next.js frontend expects.
*/
Route::get('/lmsAssignment/stats', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'stats']);
Route::post('/lmsAssignment/bulkUpdateStatus', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'bulkUpdateStatus']);
Route::post('/lmsAssignment/updateStatus/{id}', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'updateStatus']);
Route::post('/lmsAssignment/import', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'import']);
Route::get('/lmsAssignment/learners', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'learners']);
Route::get('/lmsAssignment/enrollments', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'enrollments']);
Route::post('/lmsAssignment/request', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'requestEnrollment']);
Route::post('/lmsAssignment/review/{id}', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'review']);
Route::post('/lmsAssignment/bulkReview', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'bulkReview']);
Route::get('/lmsAssignment', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'index']);
// Assigning a course to OTHER people. It needed only a token, so an Employee could enrol anyone by
// calling it. Gated on the Assignments page's own rights row: the `add` right (administrator, HR,
// HR executive, department head and reporting manager hold it) - or the administrator/HR role,
// which is what `/lmsAssignment/review` already requires. Assignments is the only screen that calls it.
Route::post('/lmsAssignment', [\App\Http\Controllers\lms\assignment\assignmentController::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/lms/training-and-records/assignments@add');

/*
| Learning Catalog - token-authenticated course management. The equivalent
| school_setup/sub_std_map web routes stay untouched for the Blade admin UI.
| Static segments are declared before /{id} so they are not captured by it.
*/
/*
| Administration & Governance.
|
| Users, roles and the permission matrix all have controllers already, but
| those live in routes/user.php behind ['auth','session','menu'] - session
| authenticated and CSRF protected, so unusable cross-origin for writes.
| Trainers, vendors and integrations are new entities with no prior model.
| routes/user.php is untouched, so the old frontend keeps working.
*/
Route::get('/lms/governance/kpis', [LmsGovernanceController::class, 'kpis']);
Route::get('/lms/governance/system-health', [LmsGovernanceController::class, 'systemHealth']);
Route::get('/lms/governance/audit-logs', [LmsGovernanceController::class, 'auditLogs']);

Route::get('/lms/governance/users', [LmsGovernanceController::class, 'users']);
Route::post('/lms/governance/users', [LmsGovernanceController::class, 'storeUser']);
// Stays ahead of /users/{id} so the wildcard does not swallow it.
Route::post('/lms/governance/users/import', [LmsGovernanceController::class, 'importUsers']);
Route::put('/lms/governance/users/{id}', [LmsGovernanceController::class, 'updateUser']);
Route::delete('/lms/governance/users/{id}', [LmsGovernanceController::class, 'destroyUser']);

Route::get('/lms/governance/roles', [LmsGovernanceController::class, 'roles']);
Route::post('/lms/governance/roles', [LmsGovernanceController::class, 'storeRole']);
Route::put('/lms/governance/roles/{id}', [LmsGovernanceController::class, 'updateRole']);
Route::delete('/lms/governance/roles/{id}', [LmsGovernanceController::class, 'destroyRole']);

Route::get('/lms/governance/permissions', [LmsGovernanceController::class, 'permissions']);
Route::post('/lms/governance/permissions', [LmsGovernanceController::class, 'savePermissions']);

Route::get('/lms/governance/trainers', [LmsPartnerController::class, 'trainers']);
Route::post('/lms/governance/trainers', [LmsPartnerController::class, 'storeTrainer']);
Route::put('/lms/governance/trainers/{id}', [LmsPartnerController::class, 'updateTrainer']);
Route::delete('/lms/governance/trainers/{id}', [LmsPartnerController::class, 'destroyTrainer']);

Route::get('/lms/governance/vendors', [LmsPartnerController::class, 'vendors']);
Route::post('/lms/governance/vendors', [LmsPartnerController::class, 'storeVendor']);
Route::put('/lms/governance/vendors/{id}', [LmsPartnerController::class, 'updateVendor']);
Route::delete('/lms/governance/vendors/{id}', [LmsPartnerController::class, 'destroyVendor']);

Route::get('/lms/governance/integrations', [LmsPartnerController::class, 'integrations']);
Route::post('/lms/governance/integrations', [LmsPartnerController::class, 'storeIntegration']);
Route::put('/lms/governance/integrations/{id}', [LmsPartnerController::class, 'updateIntegration']);
Route::delete('/lms/governance/integrations/{id}', [LmsPartnerController::class, 'destroyIntegration']);

/*
| Course Builder assessments. An additive /api surface over question_paper -
| that table's own routes live in routes/lms.php as CSRF-protected web routes,
| which a cross-origin call cannot use. routes/lms.php is left untouched, so the
| old frontend's Assessment Library is unaffected.
| The static /questions segment stays ahead of the /{id} wildcard.
*/
Route::get('/lms/assessments/questions', [LmsAssessmentController::class, 'questions']);
Route::get('/lms/assessments', [LmsAssessmentController::class, 'index']);
Route::post('/lms/assessments', [LmsAssessmentController::class, 'store']);
/*
 * Question authoring â€” the half of the quiz builder that did not exist.
 *
 * Declared BEFORE /lms/assessments/{id} so the static `questions` segment is
 * never swallowed by the id parameter, and constrained with whereNumber for the
 * same reason.
 */
/*
 * LMS reports.
 *
 * Three menu rows have pointed at these since tblmenumaster_g2g was written,
 * under a disabled parent with no screen. Two of the three had no data to
 * report on until lms_quiz_attempt and quiz authoring existed.
 */
Route::get('/lms/reports/employee-analysis', [App\Http\Controllers\Api\LmsReportController::class, 'employeeAnalysis']);
Route::get('/lms/reports/quiz-progress', [App\Http\Controllers\Api\LmsReportController::class, 'quizProgress']);
Route::get('/lms/reports/question-wise', [App\Http\Controllers\Api\LmsReportController::class, 'questionWise']);

Route::get('/lms/assessments/{id}/questions', [LmsAssessmentController::class, 'paperQuestions'])->whereNumber('id');
/*
 * Declared BEFORE the plain POST .../questions route so the static `generate`
 * segment is matched first â€” Laravel takes the first match, and the two paths
 * differ only by that trailing segment.
 */
Route::post('/lms/assessments/{id}/questions/generate', [LmsAssessmentController::class, 'generateQuestions'])->whereNumber('id');
Route::post('/lms/assessments/{id}/questions', [LmsAssessmentController::class, 'storeQuestion'])->whereNumber('id');
Route::put('/lms/assessments/{id}/questions/{questionId}', [LmsAssessmentController::class, 'updateQuestion'])->whereNumber('id')->whereNumber('questionId');
Route::delete('/lms/assessments/{id}/questions/{questionId}', [LmsAssessmentController::class, 'destroyQuestion'])->whereNumber('id')->whereNumber('questionId');

Route::put('/lms/assessments/{id}', [LmsAssessmentController::class, 'update']);
Route::delete('/lms/assessments/{id}', [LmsAssessmentController::class, 'destroy']);

/*
| Simulation Learning - the simulations of the caller's own organisation, as data (g2g_simulation*). Each route is gated on the rights of the
| `Simulation Learning` menu row (the same matrix as every other screen, managed in Role & Permissions) or on the administrator / HR role,
| exactly as Assignments is: view to browse and play, add to add (or switch a platform simulation on), edit for a new version or a card
| change, delete to remove, restore or switch off. The static `catalogue` and `limits` segments are declared before /{id}.
*/
Route::get('/lms/simulations/catalogue', [LmsSimulationController::class, 'catalogue'])
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@add');
// What an author is held to, as data (the specification's caps, a model's and an image's, the organisation's quota and what it uses).
// Whoever may create (add) or save a new version (edit) may read it.
Route::get('/lms/simulations/limits', [LmsSimulationController::class, 'limits'])
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@add,/module/lms/simulation-learning@edit');
// An author uploads one 3D model or image of their organisation's (multipart). Throttled FIRST, 30 a minute for each person (the limiter
// `simulation-assets`, in AppServiceProvider, is keyed by the token's user, not by address), because this is the one route here that
// hashes, inspects and stores a file of up to 25 MB. Same gate as `limits`: whoever may add or edit.
Route::post('/lms/simulations/assets', [LmsSimulationController::class, 'uploadAsset'])
    ->middleware(['throttle:simulation-assets', 'anyaccess:admin+hr,/module/lms/simulation-learning@add,/module/lms/simulation-learning@edit']);
Route::get('/lms/simulations', [LmsSimulationController::class, 'index'])
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@view');
Route::get('/lms/simulations/{id}', [LmsSimulationController::class, 'show'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@view');
// A 3D model of the simulation, streamed from the private bucket; only for a hash its current specification names.
Route::get('/lms/simulations/{id}/assets/{sha256}', [LmsSimulationController::class, 'asset'])->whereNumber('id')->where('sha256', '[a-f0-9]{64}')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@view');
Route::get('/lms/simulations/{id}/versions', [LmsSimulationController::class, 'versions'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@edit');
Route::post('/lms/simulations', [LmsSimulationController::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@add');
Route::put('/lms/simulations/{id}', [LmsSimulationController::class, 'update'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@edit');
Route::delete('/lms/simulations/{id}', [LmsSimulationController::class, 'destroy'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@delete');
Route::post('/lms/simulations/{id}/restore', [LmsSimulationController::class, 'restore'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@delete');
Route::post('/lms/simulations/{id}/enable', [LmsSimulationController::class, 'enable'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@add');
Route::post('/lms/simulations/{id}/disable', [LmsSimulationController::class, 'disable'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@delete');
Route::post('/lms/simulations/{id}/progress', [LmsSimulationController::class, 'progress'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/simulation-learning@view');

Route::get('/lms/courses/kpis', [LmsCourseController::class, 'kpis']);
Route::get('/lms/courses/filters', [LmsCourseController::class, 'filters']);
// The interactive lesson player for agent-written lessons. Public on purpose (it opens inside an iframe, which cannot send a bearer token); the signature ties each link to ONE lesson, read-only.
Route::get('/lms/interactive/lesson/{id}', [\App\Http\Controllers\Api\InteractiveLessonController::class, 'show'])->whereNumber('id')->name('lms.interactive.lesson')->middleware('signed');
// Bulk activate / deactivate / DELETE from the catalogue's selection bar, which the UI shows only to
// course authors (isHrAdmin). Gated to the same people: leaving it open would make the single-course
// delete gate below pointless.
Route::post('/lms/courses/bulk', [LmsCourseController::class, 'bulk'])
    ->middleware('anyaccess:admin+hr');
// Who a course is for. Declared BEFORE /lms/courses/{id} so "audience" is not
// captured as an id.
Route::get('/lms/courses/{id}/audience/preview', [LmsCourseController::class, 'audiencePreview'])->whereNumber('id');
/*
 * Which modules this organisation uses.
 *
 * Gated profile:admin - it writes the rights rows that decide what every role
 * can see. The tenant comes from the token; the request cannot name another.
 */
/*
 * ORGANISATION SETTINGS and the AUDIT TRAIL.
 *
 * The settings are `profile:admin` - they change how the product behaves for
 * everybody in the organisation, and raising the password minimum is a security
 * decision, not an HR one.
 *
 * The audit reader is deliberately OUTSIDE that group. An auditor must be able
 * to read the trail and must not be able to change a setting, and that is two
 * different answers to two different questions - so the method carries its own
 * role check rather than borrowing this one.
 */
Route::middleware(['api.token', 'profile:admin'])->group(function () {
    Route::get('/organization/settings', [\App\Http\Controllers\Api\Organization\OrganizationSettingsController::class, 'show']);
    Route::put('/organization/settings', [\App\Http\Controllers\Api\Organization\OrganizationSettingsController::class, 'update']);
});

/*
 * ROLES & ACCESS. `profile:admin` - a role's data scope and landing page are
 * organisation-wide decisions, and one of them is nominally about who can see
 * whose records.
 *
 * WHICH SCREENS a role reaches is NOT here. That is the rights matrix, edited in
 * Role & Permissions, and two screens writing the same rows with no rule about
 * which wins is how permissions drift.
 */
Route::middleware(['api.token', 'profile:admin'])->group(function () {
    Route::get('/organization/roles', [\App\Http\Controllers\Api\Organization\RoleSettingsController::class, 'index']);
    Route::put('/organization/roles/{id}', [\App\Http\Controllers\Api\Organization\RoleSettingsController::class, 'update'])
        ->whereNumber('id');
});

Route::get('/organization/audit', [\App\Http\Controllers\Api\Organization\OrganizationSettingsController::class, 'audit'])
    ->middleware(['api.token', 'platformright:/settings?s=audit,view']);

/*
 * DELIVERY â€” how this organisation sends email.
 *
 * `profile:admin,hr`, matching the Settings rail: HR is who chases people who
 * have not signed in, so HR is who needs to be able to make the invite actually
 * arrive rather than hand out a link.
 *
 * The test send is throttled. It is the one endpoint here that causes an
 * outbound message, and an unlimited "send me a test" button is a way to have
 * the organisation's own mailbox rate-limited by its provider.
 */
Route::middleware(['api.token', 'profile:admin,hr'])->group(function () {
    $delivery = \App\Http\Controllers\Api\Organization\DeliveryController::class;
    Route::get('/organization/delivery/options', [$delivery, 'options']);
    Route::get('/organization/delivery/profiles', [$delivery, 'index']);
    Route::post('/organization/delivery/profiles', [$delivery, 'store']);
    Route::put('/organization/delivery/profiles/{id}', [$delivery, 'update'])->whereNumber('id');
    Route::delete('/organization/delivery/profiles/{id}', [$delivery, 'destroy'])->whereNumber('id');
    Route::post('/organization/delivery/profiles/{id}/test', [$delivery, 'test'])
        ->whereNumber('id')
        ->middleware('throttle:4,1');

    // SMS Gateway routes
    Route::post('/organization/delivery/sms', [$delivery, 'storeSms']);
    Route::put('/organization/delivery/sms/status', [$delivery, 'toggleSmsStatus']);
    Route::delete('/organization/delivery/sms', [$delivery, 'destroySms']);
    Route::post('/organization/delivery/sms/test', [$delivery, 'testSms'])
        ->middleware('throttle:4,1');

    // WhatsApp Business API routes
    Route::post('/organization/delivery/whatsapp', [$delivery, 'storeWhatsapp']);
    Route::put('/organization/delivery/whatsapp/status', [$delivery, 'toggleWhatsappStatus']);
    Route::delete('/organization/delivery/whatsapp', [$delivery, 'destroyWhatsapp']);
    Route::post('/organization/delivery/whatsapp/test', [$delivery, 'testWhatsapp'])
        ->middleware('throttle:4,1');
});

Route::get('/organization/modules', [\App\Http\Controllers\Api\Organization\ModuleEnablementController::class, 'index'])->middleware('profile:admin');
Route::post('/organization/modules', [\App\Http\Controllers\Api\Organization\ModuleEnablementController::class, 'store'])->middleware('profile:admin');

/*
 * THE ORGANISATION'S OWN DETAILS, on the API stack.
 *
 * settings\organizationDetailsController serves the same data from
 * routes/settings.php under ['auth','session','menu'] - the WEB stack - and then
 * reads a Sanctum token out of the body. It therefore needs a browser session
 * AND a token, and the Next.js frontend has only the token. That is why
 * Organization Profile is a finished screen nobody can save from, and why
 * org_details holds 4 rows for 12 live organisations.
 *
 * Reading is open to any authenticated member (an employee may see who they
 * work for); writing is admin and HR, matching the rights the menu grants.
 */
Route::get('/organization/profile', [\App\Http\Controllers\Api\Organization\OrganizationProfileController::class, 'show'])->middleware('api.token');
// Organization -> institutes -> centers -> departments with head counts. A group admin sees every branch of the group; anybody else sees their own institute.
Route::get('/organization/structure', [\App\Http\Controllers\Api\Organization\OrgStructureController::class, 'index'])->middleware('profile:admin,hr');
Route::get('/organization/structure/departments/{department}/employees', [\App\Http\Controllers\Api\Organization\OrgStructureController::class, 'employees'])
    ->whereNumber('department')
    ->middleware('profile:admin,hr');
Route::post('/organization/profile', [\App\Http\Controllers\Api\Organization\OrganizationProfileController::class, 'save'])->middleware('profile:admin,hr');

/*
 * FIRST-RUN GUIDANCE - what THIS person should do next.
 *
 * `api.token` and no profile guard, unlike everything above it. That is the
 * point: an employee's next step is as real as an administrator's, and all nine
 * roles get an answer. The role is read from the TOKEN'S OWNER and decides the
 * content, so there is nothing a caller can send to see somebody else's list -
 * and the per-step permission check (does this profile have can_view on the
 * screen the step links to?) is finer than any route guard could be.
 */
Route::get('/onboarding/next-steps', [\App\Http\Controllers\Api\Onboarding\NextStepsController::class, 'index'])->middleware('api.token');
Route::post('/onboarding/next-steps/dismiss', [\App\Http\Controllers\Api\Onboarding\NextStepsController::class, 'dismiss'])->middleware('api.token');
Route::post('/onboarding/next-steps/restore', [\App\Http\Controllers\Api\Onboarding\NextStepsController::class, 'restore'])->middleware('api.token');

Route::get('/lms/courses/{id}/audience/suggested', [LmsCourseController::class, 'suggestedAudience'])->whereNumber('id');
Route::post('/lms/courses/{id}/audience', [LmsCourseController::class, 'assignAudience'])->whereNumber('id');

// S2 (9 Dec 2026), owner decision D1: course versions and the publish gate. Same gate as PUT /lms/courses/{id}: administrator, HR, or the EDIT right on the Course Builder page.
Route::post('/lms/courses/{id}/publish', [\App\Http\Controllers\Api\LmsCourseVersionController::class, 'publish'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/administration/course-builder@edit');
Route::get('/lms/courses/{id}/versions', [\App\Http\Controllers\Api\LmsCourseVersionController::class, 'versions'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/administration/course-builder@edit');
// any signed-in learner, own data only (the controller reads the token's user)
Route::get('/lms/learning/course-versions', [\App\Http\Controllers\Api\LmsCourseVersionController::class, 'learnerVersions']);
Route::post('/lms/learning/courses/{courseId}/refresher', [\App\Http\Controllers\Api\LmsCourseVersionController::class, 'refresher'])->whereNumber('courseId');
Route::get('/lms/courses', [LmsCourseController::class, 'index']);
// Course authoring. The Learning Catalogue offers it only to administrator/HR (`canAuthor = isHrAdmin`).
// The Course Builder page creates and saves drafts and has no role check of its own, so the door is the
// menu right: administrator/HR, or a profile that holds the ADD right (create) or the EDIT right (save) on
// the Course Builder menu. It used to ask for VIEW, so every profile that could merely open the page - 8
// Employee profiles, 194 active people on live - could create and edit courses (LMS-034, proved 9 Dec 2026).
// Delete exists only in the catalogue, so it is administrator/HR alone.
Route::post('/lms/courses', [LmsCourseController::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/lms/administration/course-builder@add');
Route::get('/lms/courses/{id}', [LmsCourseController::class, 'show']);
Route::put('/lms/courses/{id}', [LmsCourseController::class, 'update'])
    ->middleware('anyaccess:admin+hr,/module/lms/administration/course-builder@edit');
Route::delete('/lms/courses/{id}', [LmsCourseController::class, 'destroy'])
    ->middleware('anyaccess:admin+hr');

/*
| Build with AI - outline generation (DeepSeek) and presentation rendering
| (Gamma). Both previously lived in the old frontend's Next.js API routes.
*/
/*
| My Learning - the course player. Progress and notes are new entities; the
| chapter/content writes exist as web routes but are CSRF-blocked cross-origin.
*/
Route::get('/lms/learning/courses', [LmsLearningController::class, 'courses']);
Route::get('/lms/learning/assessments', [LmsLearningController::class, 'assessments']);
Route::post('/lms/learning/progress', [LmsLearningController::class, 'saveProgress']);
// The learner declaring themselves finished. Separate from the certificate,
// which still requires every lesson.
Route::post('/lms/learning/courses/{courseId}/complete', [LmsLearningController::class, 'completeCourse'])->whereNumber('courseId');

/*
 * The course quiz â€” the gate between finishing the lessons and earning the
 * certificate. `/quiz/{attemptId}` is declared with whereNumber so it can never
 * shadow a future static segment under the same prefix.
 */
Route::get('/lms/learning/courses/{courseId}/quiz', [App\Http\Controllers\Api\LmsQuizController::class, 'show'])->whereNumber('courseId');
Route::post('/lms/learning/courses/{courseId}/quiz/start', [App\Http\Controllers\Api\LmsQuizController::class, 'start'])->whereNumber('courseId');
Route::post('/lms/learning/quiz/{attemptId}/submit', [App\Http\Controllers\Api\LmsQuizController::class, 'submit'])->whereNumber('attemptId');
Route::get('/lms/learning/quiz/{attemptId}', [App\Http\Controllers\Api\LmsQuizController::class, 'result'])->whereNumber('attemptId');
Route::get('/lms/learning/notes', [LmsLearningController::class, 'notes']);
Route::post('/lms/learning/notes', [LmsLearningController::class, 'storeNote']);
Route::put('/lms/learning/notes/{id}', [LmsLearningController::class, 'updateNote']);
Route::delete('/lms/learning/notes/{id}', [LmsLearningController::class, 'destroyNote']);
Route::post('/lms/learning/chapters', [LmsLearningController::class, 'storeChapter']);
Route::put('/lms/learning/chapters/{id}', [LmsLearningController::class, 'updateChapter']);
Route::delete('/lms/learning/chapters/{id}', [LmsLearningController::class, 'destroyChapter']);
// Upload a lesson file. Until this existed a lesson could only ever be a
// public URL, so an author with a PDF on their laptop could not make one.
Route::post('/lms/learning/content/upload', [LmsLearningController::class, 'uploadContent']);
Route::post('/lms/learning/content', [LmsLearningController::class, 'storeContent']);
Route::put('/lms/learning/content/{id}', [LmsLearningController::class, 'updateContent']);
Route::delete('/lms/learning/content/{id}', [LmsLearningController::class, 'destroyContent']);
Route::get('/lms/learning/certificates', [LmsLearningController::class, 'certificates']);
Route::post('/lms/learning/certificates', [LmsLearningController::class, 'issueCertificate']);
// Public by design: checking whether a credential is genuine must not require
// the checker to hold an account. Returns only the fields printed on the
// certificate itself, never the wider learner record.
Route::get('/lms/learning/certificates/verify/{code}', [LmsLearningController::class, 'verifyCertificate']);
Route::get('/lms/learning/certificates/{id}/download', [LmsLearningController::class, 'downloadCertificate']);
Route::post('/lms/learning/certificates/{id}/reissue', [LmsLearningController::class, 'reissueCertificate']);
// Public: a credential nobody outside the org can check is worth nothing.
Route::get('/verify/certificate/{code}', [LmsLearningController::class, 'verifyCertificate']);
Route::get('/lms/learning/discussions', [LmsLearningController::class, 'discussions']);
Route::post('/lms/learning/discussions', [LmsLearningController::class, 'storeDiscussion']);
Route::post('/lms/learning/discussions/{id}/replies', [LmsLearningController::class, 'replyToDiscussion']);
Route::delete('/lms/learning/discussions/{id}', [LmsLearningController::class, 'destroyDiscussion']);
Route::get('/lms/learning/courses/{courseId}', [LmsLearningController::class, 'course']);

/*
| Sessions & Calendar. Sessions live in lms_virtual_classroom; attendees in
| lms_session_registrations. Static segments precede /{id}.
*/
// Both static segments stay ahead of /lms/sessions/{id} so they are not
// swallowed by the wildcard.
Route::get('/lms/sessions/stats', [LmsSessionController::class, 'stats']);
Route::get('/lms/sessions/deadlines', [LmsSessionController::class, 'deadlines']);
// S5: the sessions the caller teaches (an internal trainer = a live lms_trainers row with user_id = the caller). Placed with the other fixed GET routes, before any {id} route.
Route::get('/lms/sessions/teaching', [LmsSessionController::class, 'teaching']);
Route::get('/lms/sessions', [LmsSessionController::class, 'index']);
Route::post('/lms/sessions', [LmsSessionController::class, 'store']);
Route::get('/lms/sessions/{id}/attendees', [LmsSessionController::class, 'attendees']);
Route::post('/lms/sessions/{id}/register', [LmsSessionController::class, 'register']);
Route::post('/lms/sessions/{id}/attendance', [LmsSessionController::class, 'markAttendance']);
Route::delete('/lms/sessions/{id}/register', [LmsSessionController::class, 'cancelRegistration']);
Route::put('/lms/sessions/{id}', [LmsSessionController::class, 'update']);
Route::delete('/lms/sessions/{id}', [LmsSessionController::class, 'destroy']);

// S5 Team Learning (B1). Token only; the role and the scope are decided in LmsTeamLearningController (403 for anybody who manages nobody).
Route::get('/lms/team/summary', [LmsTeamLearningController::class, 'summary']);
Route::get('/lms/team/people', [LmsTeamLearningController::class, 'people']);
Route::get('/lms/team/people/{userId}', [LmsTeamLearningController::class, 'person'])->whereNumber('userId');
Route::post('/lms/team/people/{userId}/remind', [LmsTeamLearningController::class, 'remind'])->whereNumber('userId');
Route::post('/lms/team/request-course', [LmsTeamLearningController::class, 'requestCourse']);

// Everything the Build-with-AI form needs to be dropdowns rather than free text.
Route::get('/lms/ai/scope-options', [App\Http\Controllers\Api\AiCourseController::class, 'scopeOptions']);
Route::get('/lms/ai/status', [AiCourseController::class, 'status']);
Route::post('/lms/ai/outline', [AiCourseController::class, 'generateOutline']);
Route::get('/lms/ai/outlines', [AiCourseController::class, 'outlines']);
Route::post('/lms/ai/outlines/{id}/publish', [AiCourseController::class, 'publish']);
Route::post('/lms/ai/presentation', [AiCourseController::class, 'generatePresentation']);
Route::get('/lms/ai/presentation/{generationId}', [AiCourseController::class, 'generationStatus']);
Route::post('/enroll', [LmsCourseEnrollController::class, 'store']);
Route::put('/enroll/{id}', [LmsCourseEnrollController::class, 'update']);
Route::delete('/enroll/{id}', [LmsCourseEnrollController::class, 'destroy']);


/*
 * Department Management.
 *
 * ORDER MATTERS. The literal paths are declared BEFORE the resource, because
 * Route::resource registers `departments-management/{id}` for show() and the
 * router takes the first match: registered after the resource,
 * `/departments-management/export` would be dispatched to show() with
 * $id = "export".
 *
 * The resource itself is limited to the five methods that exist. It previously
 * registered create() and edit() too, which this controller has never had.
 */
// The structure writes below (reorder, head, parent, employee moves, merge) and the resource's
// update / destroy were open to any token holder: the only gate was the UI hiding the button.
// They now need the SAME right the sidebar and `store` use - `view` on the Department Management
// page - so a profile that cannot open the page cannot do them by calling the endpoint. `view`
// rather than `add`/`edit`/`delete` because the page's own UI has no per-action check
// (department-list: canManage = access !== 'none'), so a stricter flag would silently remove what
// profiles can do there today. Employee moves are also made from the Employee Directory's bulk bar,
// so that page's `view` right is accepted too.
$departmentPage = '/module/organizational-management/organization-setup/department-management';
$employeeDirectoryPage = '/module/organizational-management/user-management/employee-directory';

Route::prefix('departments-management')->group(function () use ($departmentPage, $employeeDirectoryPage) {
    Route::get('/export', [DepartmentManagementController::class, 'export']);
    Route::get('/employees', [DepartmentManagementController::class, 'employees']);
    Route::post('/reorder', [DepartmentManagementController::class, 'reorder'])
        ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view');
    Route::patch('/{id}/head', [DepartmentManagementController::class, 'setHead'])
        ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view');
    Route::patch('/{id}/parent', [DepartmentManagementController::class, 'setParent'])
        ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view');
    // Move employees in / out. Both log an s_mobility_transfers row per
    // employee, so a headcount never changes without a record of who moved.
    Route::post('/{id}/employees', [DepartmentManagementController::class, 'assignEmployees'])
        ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view,' . $employeeDirectoryPage . '@view');
    Route::delete('/{id}/employees', [DepartmentManagementController::class, 'unassignEmployees'])
        ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view,' . $employeeDirectoryPage . '@view');
    // What is attached, before anything is done to it. ?mode=delete counts the
    // subtree (delete cascades); ?mode=merge counts only this department.
    Route::get('/{id}/impact', [DepartmentManagementController::class, 'impact']);
    // The alternative to deleting: everything becomes the target's.
    Route::post('/{id}/merge', [DepartmentManagementController::class, 'merge'])
        ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view');
    // Copy a department (and, on request, its job roles, SOPs, policies and rules) into other centers. One department ROW per center.
    Route::post('/{id}/duplicate', [DepartmentManagementController::class, 'duplicate'])
        ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view')
        ->whereNumber('id');
    Route::post('/{id}/merge', [DepartmentManagementController::class, 'merge']);

    /*
     * A DEPARTMENT'S OWN DOCUMENTS - admin/HR curating ON BEHALF OF a
     * department, which may not be the caller's own. Gated twice, same
     * reasoning as employees-management's own document routes just below in
     * this file: profile:admin,hr says WHO may ask, the controller's own
     * inline HR_ELEVATED + tenant/existence check says WHICH departments.
     * This is what lets an upload tag correctly to the department being
     * VIEWED rather than silently landing under the uploader's own -
     * storeForDepartment()'s own docblock explains why that distinction
     * matters.
     */
    Route::middleware('profile:admin,hr')->group(function () {
        Route::post('/{id}/documents', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'storeForDepartment'])->whereNumber('id');
        Route::post('/{id}/documents/folders', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'storeForDepartment'])->whereNumber('id');
        Route::post('/{id}/documents/folders/resolve-path', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'resolvePathForDepartment'])->whereNumber('id');
    });
});

// Creating a department is gated on the SAME right the sidebar uses for the Department
// Management page (tblgroupwise_rights_g2g, action `add`). It had no permission check at all:
// an Employee could create one by calling the endpoint. Only `store` is gated here; the other
// writes on this resource are unchanged. URL and route name are unchanged.
Route::post('departments-management', [DepartmentManagementController::class, 'store'])
    ->middleware('anyaccess:admin+hr,/module/organizational-management/organization-setup/department-management@view')
    ->name('departments-management.store');
Route::resource('departments-management', DepartmentManagementController::class)
    ->only(['index', 'show']);
// update (PUT/PATCH) and destroy: gated like `store` above. Declared separately so the URLs and the
// route names (departments-management.update / .destroy) stay exactly what the resource gave them.
Route::match(['put', 'patch'], 'departments-management/{departments_management}', [DepartmentManagementController::class, 'update'])
    ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view')
    ->name('departments-management.update');
Route::delete('departments-management/{departments_management}', [DepartmentManagementController::class, 'destroy'])
    ->middleware('anyaccess:admin+hr,' . $departmentPage . '@view')
    ->name('departments-management.destroy');

/*
 * Employee Directory.
 *
 * The sibling of departments-management, and the same ORDER MATTERS rule
 * applies: /reference-data is declared before the resource, or the router
 * dispatches it to show() with $id = "reference-data".
 *
 * Reads need only a valid token. Writes are gated on profile, because
 * creating an employee mints a login and suspending one revokes access -
 * neither is something an ordinary employee should be able to do by calling
 * the endpoint directly. Hiding the button is not a control.
 */
/*
 * Shift Master. Anyone with a token may read (the employee profile and the
 * directory show the shift); creating, editing and deleting are HR/admin only,
 * the same gate as employee writes just below.
 */
Route::prefix('shifts')->middleware('api.token')->group(function () {
    Route::get('/', [\App\Http\Controllers\HRMS\ShiftController::class, 'index']);

    Route::middleware('profile:admin,hr')->group(function () {
        Route::post('/', [\App\Http\Controllers\HRMS\ShiftController::class, 'store']);
        Route::post('/assign', [\App\Http\Controllers\HRMS\ShiftController::class, 'assign']);
        Route::post('/check', [\App\Http\Controllers\HRMS\ShiftController::class, 'check']);
        Route::put('/{id}', [\App\Http\Controllers\HRMS\ShiftController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}', [\App\Http\Controllers\HRMS\ShiftController::class, 'destroy'])->whereNumber('id');
    });
});

/*
 * Centers (org_locations): a place inside ONE institute. Anyone with a token may read (the employee and department forms list them); creating, editing and
 * deleting are HR/admin only, the same gate as Shift Master. See docs/organization-structure/PLAN.md.
 */
Route::prefix('org-locations')->middleware('api.token')->group(function () {
    Route::get('/', [\App\Http\Controllers\HRMS\OrgLocationController::class, 'index']);
    Route::get('/{id}', [\App\Http\Controllers\HRMS\OrgLocationController::class, 'show'])->whereNumber('id');

    Route::middleware('profile:admin,hr')->group(function () {
        Route::post('/', [\App\Http\Controllers\HRMS\OrgLocationController::class, 'store']);
        Route::put('/{id}', [\App\Http\Controllers\HRMS\OrgLocationController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}', [\App\Http\Controllers\HRMS\OrgLocationController::class, 'destroy'])->whereNumber('id');
    });
});

/*
 * Expense Management (HRIT).
 *
 * Categories: anyone with a token reads (the claim form lists them); HR/admin
 * write. Claims: the controller decides who may read or change which claim
 * (owner / routed manager / HR) and returns `can` flags with every claim, so
 * the only route-level gate needed is marking a claim paid, which is HR/admin.
 */
Route::prefix('expenses')->middleware('api.token')->group(function () {
    Route::get('/categories', [\App\Http\Controllers\HRMS\ExpenseCategoryController::class, 'index']);

    Route::middleware('profile:admin,hr')->group(function () {
        Route::post('/categories', [\App\Http\Controllers\HRMS\ExpenseCategoryController::class, 'store']);
        Route::put('/categories/{id}', [\App\Http\Controllers\HRMS\ExpenseCategoryController::class, 'update'])->whereNumber('id');
        Route::delete('/categories/{id}', [\App\Http\Controllers\HRMS\ExpenseCategoryController::class, 'destroy'])->whereNumber('id');
        Route::post('/claims/{id}/pay', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'pay'])->whereNumber('id');
        Route::post('/advances/{id}/pay', [\App\Http\Controllers\HRMS\ExpenseAdvanceController::class, 'pay'])->whereNumber('id');
    });

    Route::get('/dashboard', [\App\Http\Controllers\HRMS\ExpenseDashboardController::class, 'dashboard']);
    Route::get('/reports/unpaid-claims', [\App\Http\Controllers\HRMS\ExpenseDashboardController::class, 'unpaidClaims']);
    Route::get('/reports/advance-summary', [\App\Http\Controllers\HRMS\ExpenseDashboardController::class, 'advanceSummary']);

    // Advances. `open` is declared before `{id}` so it is never read as an id
    // (whereNumber already stops that; relying on order alone is how it comes back).
    Route::get('/advances', [\App\Http\Controllers\HRMS\ExpenseAdvanceController::class, 'index']);
    Route::get('/advances/open', [\App\Http\Controllers\HRMS\ExpenseAdvanceController::class, 'open']);
    Route::post('/advances', [\App\Http\Controllers\HRMS\ExpenseAdvanceController::class, 'store']);
    Route::get('/advances/{id}', [\App\Http\Controllers\HRMS\ExpenseAdvanceController::class, 'show'])->whereNumber('id');
    Route::post('/advances/{id}/cancel', [\App\Http\Controllers\HRMS\ExpenseAdvanceController::class, 'cancel'])->whereNumber('id');
    Route::post('/advances/{id}/approve', [\App\Http\Controllers\HRMS\ExpenseAdvanceController::class, 'approve'])->whereNumber('id');
    Route::post('/advances/{id}/reject', [\App\Http\Controllers\HRMS\ExpenseAdvanceController::class, 'reject'])->whereNumber('id');

    Route::get('/claims', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'index']);
    Route::post('/claims', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'store']);
    Route::get('/claims/{id}', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'show'])->whereNumber('id');
    Route::put('/claims/{id}', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'update'])->whereNumber('id');
    Route::delete('/claims/{id}', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'destroy'])->whereNumber('id');
    Route::post('/claims/{id}/submit', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'submit'])->whereNumber('id');
    Route::post('/claims/{id}/cancel', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'cancel'])->whereNumber('id');
    Route::post('/claims/{id}/approve', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'approve'])->whereNumber('id');
    Route::post('/claims/{id}/reject', [\App\Http\Controllers\HRMS\ExpenseClaimController::class, 'reject'])->whereNumber('id');
});

/*
 * Employee Ledger: one account per employee (salary, advances, expenses).
 *
 * Reads are for anyone with a token, but the controller shows an employee ONLY
 * their own row and statement - salary is not browsable by anyone below
 * HR/admin. Recording or reversing a salary payment is HR/admin here and checked
 * again in the controller, and is refused on one's own salary.
 */
Route::prefix('ledger')->middleware('api.token')->group(function () {
    Route::get('/', [\App\Http\Controllers\HRMS\EmployeeLedgerController::class, 'summary']);

    Route::middleware('profile:admin,hr')->group(function () {
        Route::post('/salary-payments', [\App\Http\Controllers\HRMS\EmployeeLedgerController::class, 'recordSalaryPayment']);
        Route::delete('/salary-payments/{id}', [\App\Http\Controllers\HRMS\EmployeeLedgerController::class, 'reverseSalaryPayment'])->whereNumber('id');
    });

    Route::get('/{employeeId}', [\App\Http\Controllers\HRMS\EmployeeLedgerController::class, 'statement'])->whereNumber('employeeId');
});

/*
 * Travel Visit. The mobile app starts a trip, streams position fixes and ends
 * it; the web lists trips and draws the route. The controller scopes everything:
 * start/points/end are the caller's OWN trip only, reads are own / team / all by
 * role, so a token is the only route-level gate needed.
 */
Route::prefix('travel-visits')->middleware('api.token')->group(function () {
    Route::get('/reference-data', [\App\Http\Controllers\HRMS\TravelVisitController::class, 'referenceData']);
    Route::get('/active', [\App\Http\Controllers\HRMS\TravelVisitController::class, 'active']);
    Route::post('/start', [\App\Http\Controllers\HRMS\TravelVisitController::class, 'start']);
    Route::get('/', [\App\Http\Controllers\HRMS\TravelVisitController::class, 'index']);
    Route::get('/{id}', [\App\Http\Controllers\HRMS\TravelVisitController::class, 'show'])->whereNumber('id');
    Route::get('/{id}/selfie', [\App\Http\Controllers\HRMS\TravelVisitController::class, 'selfie'])->whereNumber('id');
    Route::post('/{id}/points', [\App\Http\Controllers\HRMS\TravelVisitController::class, 'addPoints'])->whereNumber('id');
    Route::post('/{id}/end', [\App\Http\Controllers\HRMS\TravelVisitController::class, 'end'])->whereNumber('id');
});

Route::prefix('employees-management')->middleware('api.token')->group(function () {
    Route::get('/reference-data', [EmployeeDirectoryController::class, 'referenceData']);

    Route::middleware('profile:admin,hr')->group(function () {
        /*
         * SOMEBODY ELSE'S DOCUMENTS - and gated twice, deliberately.
         *
         * `profile:admin,hr` (administrator, hr_manager, hr_executive) says WHO may
         * ask. The controller re-checks the target employee against the caller's
         * OWN tenant, which says WHOM they may ask about. Neither is sufficient: an
         * HR manager is HR for one organisation, not for all twelve, and a route
         * gate alone cannot know that.
         *
         * The download is NOT here - it is on /account/documents/{id}/download,
         * which resolves the same two permissions from the row itself. One reader,
         * one rule.
         */
        Route::get('/{id}/documents', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'forEmployee'])->whereNumber('id');

        /*
         * HR files and removes an employee's document.
         *
         * These replace the legacy `POST /user/user_document/{id}`
         * (tbluserController::addUserDocument), which wrote the object PUBLIC
         * into the same folder this controller writes PRIVATE, recorded no
         * file_path, and trusted sub_institute_id from the request body. Two
         * writers with opposite visibility is why a download worked or failed
         * depending on which screen had filed the document.
         *
         * The delete is separate from /account/documents/{id} on purpose: that
         * one is owner-only by design, and widening it would have let any
         * employee delete by guessing an id. This one is gated by role AND by
         * the employee-in-my-tenant check inside the controller.
         */
        Route::post('/{id}/documents', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'storeForEmployee'])->whereNumber('id');
        Route::delete('/{employee}/documents/{document}', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'destroyForEmployee'])
            ->whereNumber('employee')->whereNumber('document');
        Route::post('/{employee}/documents/{document}/restore', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'restoreForEmployee'])
            ->whereNumber('employee')->whereNumber('document');
        Route::post('/', [EmployeeDirectoryController::class, 'store']);
        Route::put('/{id}', [EmployeeDirectoryController::class, 'update'])->whereNumber('id');
        // Centers (docs/organization-structure/PLAN.md R10): move one person between centers/departments of THIS institute, read their movement history,
        // and give many people a center at once.
        Route::post('/{id}/transfer', [EmployeeDirectoryController::class, 'transfer'])->whereNumber('id');
        Route::get('/{id}/transfers', [EmployeeDirectoryController::class, 'transfers'])->whereNumber('id');
        Route::post('/bulk-center', [EmployeeDirectoryController::class, 'bulkCenter']);
        Route::patch('/{id}/status', [EmployeeDirectoryController::class, 'setStatus'])->whereNumber('id');
        Route::post('/{id}/invite', [EmployeeDirectoryController::class, 'invite'])->whereNumber('id');

        /*
         * Who holds an account they have never been able to open. Declared
         * BEFORE `/{id}` so a literal path is never read as an id - `whereNumber`
         * already prevents that collision, but relying on the order of two
         * separate route groups to keep it that way is how it comes back.
         */
        Route::get('/pending-access', [EmployeeDirectoryController::class, 'pendingAccess']);
    });

    /*
     * Task Calendar: an administrator recolours a DIFFERENT employee's task
     * cards. Deliberately its own `profile:admin` group, narrower than the
     * `profile:admin,hr` block above - this was asked for administrators
     * specifically, and the frontend's own admin check (Task Calendar's
     * "Added Calendars" sidebar) matches this exactly, so there is no
     * endpoint here the UI doesn't also offer.
     */
    Route::middleware('profile:admin')->group(function () {
        Route::put('/{id}/task-card-color', [EmployeeDirectoryController::class, 'updateTaskCardColor'])->whereNumber('id');
    });

    Route::get('/', [EmployeeDirectoryController::class, 'index']);
    Route::get('/{id}', [EmployeeDirectoryController::class, 'show'])->whereNumber('id');
});

// Per-department content: SOPs, Policies and Rules.
// These three tabs previously had no backend at all - they rendered hardcoded
// arrays and discarded every edit. See DepartmentContentController.
Route::prefix('department-sops')->group(function () {
    Route::get('/', [DepartmentSopController::class, 'index']);
    Route::post('/', [DepartmentSopController::class, 'store']);
    Route::get('/{id}/download', [DepartmentSopController::class, 'download']);
    Route::delete('/{id}/document', [DepartmentSopController::class, 'removeDocument']);
    // POST rather than PUT: the edit form can carry a file, and PHP does not
    // populate $_FILES for PUT bodies. The client sends _method=PUT when it
    // has no upload; this accepts both.
    Route::post('/{id}', [DepartmentSopController::class, 'update']);
    Route::put('/{id}', [DepartmentSopController::class, 'update']);
    Route::delete('/{id}', [DepartmentSopController::class, 'destroy']);
});

Route::prefix('department-policies')->group(function () {
    Route::get('/', [DepartmentPolicyController::class, 'index']);
    Route::post('/', [DepartmentPolicyController::class, 'store']);
    Route::put('/{id}', [DepartmentPolicyController::class, 'update']);
    Route::delete('/{id}', [DepartmentPolicyController::class, 'destroy']);
});

Route::prefix('department-rules')->group(function () {
    Route::get('/categories', [DepartmentRuleController::class, 'categories']);
    Route::get('/', [DepartmentRuleController::class, 'index']);
    Route::post('/', [DepartmentRuleController::class, 'store']);
    Route::put('/{id}', [DepartmentRuleController::class, 'update']);
    Route::delete('/{id}', [DepartmentRuleController::class, 'destroy']);
});

// Department Process Builder: a department's own visual, versioned
// processes (steps + branching edges). SOPs/Policies/Rules above are
// referenced from a step by id rather than duplicated - see
// DepartmentProcessController and department_process_steps.linked_*_id.
// /templates is declared before /{id} for the same ORDER MATTERS reason as
// elsewhere in this file - otherwise the router reads "templates" as an id.
Route::prefix('department-processes')->group(function () {
    // One right per verb (finding PB-35): a person passes with the Process builder's own row OR the Department Management row, for THAT verb, so a view-only holder never writes.
    // Starting a run (`POST /{id}/runs`) has no gate on purpose: the people who do the work are not the people who build, so it asks for a token and then for
    // `ProcessScopeAuthority::startRefusal` inside the controller. Every route is declared exactly where it was: the order matters (`/templates` before `/{id}`).
    $gate = fn (string $verb) => \App\Domain\Process\Authority\OldDoors::gate($verb);
    Route::get('/templates', [DepartmentProcessController::class, 'templates'])->middleware($gate('view'));
    Route::post('/convert-source', [DepartmentProcessController::class, 'convertSource'])->middleware($gate('edit'));
    Route::get('/', [DepartmentProcessController::class, 'index'])->middleware($gate('view'));
    Route::post('/', [DepartmentProcessController::class, 'store'])->middleware($gate('add'));
    Route::get('/{id}', [DepartmentProcessController::class, 'show'])->middleware($gate('view'));
    Route::put('/{id}', [DepartmentProcessController::class, 'update'])->middleware($gate('edit'));
    Route::delete('/{id}', [DepartmentProcessController::class, 'destroy'])->middleware($gate('delete'));
    Route::post('/{id}/duplicate', [DepartmentProcessController::class, 'duplicate'])->middleware($gate('add'));
    Route::put('/{id}/canvas', [DepartmentProcessController::class, 'updateCanvas'])->middleware($gate('edit'));
    Route::post('/{id}/publish', [DepartmentProcessController::class, 'publish'])->middleware($gate('edit'));
    Route::get('/{id}/history', [DepartmentProcessController::class, 'history'])->middleware($gate('view'));
    Route::post('/{id}/history/{version}/restore', [DepartmentProcessController::class, 'restoreVersion'])->middleware($gate('edit'));
    Route::post('/{id}/tasks/publish', [DepartmentProcessController::class, 'publishTasks'])->middleware($gate('edit'));
    Route::get('/{id}/runs', [DepartmentProcessRunController::class, 'index'])->middleware($gate('view'));
    Route::post('/{id}/runs', [DepartmentProcessRunController::class, 'start']);
});

// Department Process execution engine: a launched run of a published
// process, walked forward one step action at a time. See
// DepartmentProcessRunController for why every transition is recorded twice
// (this run's own timeline, plus the org-wide g2g_event history).
Route::prefix('department-process-runs')->group(function () {
    // No menu right here, on purpose: the people who work a run hold no Platform Services row at all. What a person may see and do is decided inside the controller by
    // `ProcessScopeAuthority` (see OldDoors): a run they may not see is "Run not found", cancel is for the people who manage the run, skip for the step's own person.
    Route::get('/', [DepartmentProcessRunController::class, 'index']);
    Route::get('/{id}', [DepartmentProcessRunController::class, 'show']);
    Route::post('/{id}/cancel', [DepartmentProcessRunController::class, 'cancel']);
    Route::post('/{id}/steps/{nodeKey}/claim', [DepartmentProcessRunController::class, 'claimStep']);
    Route::post('/{id}/steps/{nodeKey}/complete', [DepartmentProcessRunController::class, 'completeStep']);
    Route::post('/{id}/steps/{nodeKey}/skip', [DepartmentProcessRunController::class, 'skipStep']);
});

// Department Skills API Routes
Route::get('/department-skills', [DepartmentSkillController::class, 'index']);

Route::post('/save-generated-course', [buildwithAIController::class, 'store']);
Route::get('/index', [buildwithAIController::class, 'index']);

Route::resource('gamma-api', GammaApiController::class);
Route::get('gamma-api/sub-institute/{subInstituteId}', [GammaApiController::class, 'getBySubInstituteId']);

// Competency Library JSON API (additive; a competency == an approved skill on
// s_users_skills). Registered BEFORE the skill_library resource so these paths
// are not swallowed by the resource's /skill_library/{id} show route.
Route::get('skill_library/competency-list', [skillLibraryController::class, 'competencyLibraryIndex']);
Route::get('skill_library/competency-export', [skillLibraryController::class, 'competencyLibraryExport']);
Route::post('skill_library/competency-import', [skillLibraryController::class, 'competencyLibraryImport'])->middleware('capgate:/module/capability-intelligence/competency-library@add');
Route::get('skill_library/competency/{id}/detail', [skillLibraryController::class, 'competencyLibraryDetail'])->whereNumber('id');
Route::post('skill_library/competency/{id}/clone', [skillLibraryController::class, 'competencyLibraryClone'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-library@add');
Route::put('skill_library/competency/{id}/archive', [skillLibraryController::class, 'competencyLibraryArchive'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-library@edit');
Route::get('skill_library/competency/{id}', [skillLibraryController::class, 'competencyLibraryShow'])->whereNumber('id');
Route::post('skill_library/competency', [skillLibraryController::class, 'competencyLibraryStore'])->middleware('capgate:/module/capability-intelligence/competency-library@add');
Route::put('skill_library/competency/{id}', [skillLibraryController::class, 'competencyLibraryUpdate'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-library@edit');
Route::delete('skill_library/competency/{id}', [skillLibraryController::class, 'competencyLibraryDestroy'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-library@delete');

// Removed duplicate route declaration - unnamed duplicate; the ->names('api.skill_library') declaration below is the one to keep, and this one collided with web.php's holiday/skill_library names.
/*
| Named api.skill_library, not skill_library.
|
| routes/web.php registers a resource on the same name, so both generated
| skill_library.index / .store / ... and `php artisan route:cache` aborted with
| "Another route has already been assigned name [skill_library.index]" - which
| breaks any deploy that caches routes.
|
| Renaming the API copy also fixes the blade views under
| resources/views/lms/library/skill_library/, whose {{ route('skill_library.store') }}
| form actions were resolving to whichever registration happened to win. URLs
| are unchanged; only the generated route name differs.
*/
Route::resource('skill_library', skillLibraryController::class)->names('api.skill_library');
Route::get('/positions', [InterviewController::class, 'getPositions']);
// Despite the name this lists SHORTLISTED CANDIDATES (name, e-mail, mobile). It had no role gate, so any signed-in employee token could read them (runtime-confirmed
// 21 Dec 2026 with an Employee login). The Talent screens never call it - panel members come from /interview-panel/users below.
Route::get('/interviewers', [InterviewController::class, 'getInterviewers'])->middleware('profile:admin,hr,recruiter');
Route::get('/get-employee-tasks', [AJAXController::class, 'getUsersMappings'])->middleware('api.token');

Route::get('/interview-panel/users', [talent_interviewpanelController::class, 'getInterviewers'])
    ->middleware('profile:admin,hr,recruiter');
Route::post('/interview-panel/store', [talent_interviewpanelController::class, 'storeinterviewer'])
    ->middleware('profile:admin,hr,recruiter');
Route::put('/interview-panel/update/{id}', [talent_interviewpanelController::class, 'update'])
    ->middleware('profile:admin,hr,recruiter');
Route::delete('/interview-panel/delete/{id}', [talent_interviewpanelController::class, 'destroy'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('/interview-panel/list', [talent_interviewpanelController::class, 'getInterviewPanel'])
    ->middleware('profile:admin,hr,recruiter');
// Candidate PII, same class as /job-applications above - see the note there.
Route::get('/candidate', [candidateController::class,'getCandidate'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('/feedback', [feedbackController::class, 'getAllFeedback'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('/feedback/{id}', [feedbackController::class, 'getFeedback'])
    ->middleware('profile:admin,hr,recruiter');

/*
| DELIBERATELY NOT role-gated: an interview panel member submits their own
| feedback, and a panellist is an ordinary employee - talent_interview_panel
| stores available_interviewers as a list of user ids, not a role. Gating this
| on admin,hr,recruiter would stop interviewers doing the one thing they are
| there to do.
|
| The route now requires a valid API token and the controller checks that the
| ordinary caller is assigned to the matching interview schedule. Recruiting
| operators keep their existing operational path; the controller still owns
| the tenant and relationship checks.
*/
Route::post('/evaluation', [feedbackController::class, 'storeFeedback'])
    ->middleware('api.token');

Route::get('/pending-feedback', [feedbackController::class, 'getPendingFeedback'])
    ->middleware('profile:admin,hr,recruiter');
Route::get('/interview-details', [talent_interviewschedulescontroller::class, 'index'])
    ->middleware('profile:admin,hr,recruiter');
Route::put('/feedback/{id}', [feedbackController::class, 'updateFeedback'])
    ->middleware('profile:admin,hr,recruiter');
// The interview drawer has had a confirmed Delete button pointed at this route
// since it was built; the route did not exist, so the confirmation led to a 405.
Route::delete('/feedback/{id}', [feedbackController::class, 'deleteFeedback'])
    ->whereNumber('id')
    ->middleware('profile:admin,hr,recruiter');
Route::post('/interviews/{id}/decision', [InterviewController::class, 'recordDecision'])
    ->middleware('profile:admin,hr,recruiter');

Route::get('/kpis', [EmployeeSkillCoverageMatrixController::class, 'getKpiMetrics']);
Route::get('/skill-gaps', [EmployeeSkillCoverageMatrixController::class, 'skillGaps']);

// Workforce reporting: headcount, growth, attrition, lifecycle, skill coverage.
// Every endpoint in here reads organisation-wide employee data, so all of them
// need a token. Without one the controllers already resolved a null tenant and
// returned an empty set - safe, but a 200 with `data: []` reads as "your
// organisation has no employees" rather than "you are not signed in", which
// hides authentication failures from callers.
Route::group(['prefix' => 'reports', 'middleware' => 'api.token'], function () {
    Route::get('/kpi', [KpiController::class, 'index']);
    Route::get('/hiring-analytics', [HiringAnalyticsController::class, 'getHiringTrends']);
    Route::get('/departments/distribution', [DepartmentDistributionController::class, 'index']);
    Route::get('/departments/summary', [DepartmentDistributionController::class, 'getDepartmentSummary']);
    Route::get('/departments/sizes', [DepartmentSizeController::class, 'getDepartmentSizes']);
    Route::get('/employees/lifecycle', [EmployeeLifecycleController::class, 'getEmployeeLifecycle']);
    Route::get('/organization/growth', [OrganizationGrowthController::class, 'index']);
    Route::get('/skill-coverage/matrix', [EmployeeSkillCoverageMatrixController::class, 'index']);
    Route::get('/skill-trends', [EmployeeSkillCoverageMatrixController::class, 'skillTrends']);
    Route::get('/employee-directory-analytics', [EmployeeDirectoryAnalyticsController::class, 'getKPIs']);
    Route::get('/employee-directory/growth', [EmployeeDirectoryAnalyticsController::class, 'getGrowthData']);
    Route::get('/employee-directory/growth/stacked', [EmployeeDirectoryAnalyticsController::class, 'getStackedGrowth']);
    Route::get('/employee-directory/departments/distribution', [EmployeeDirectoryAnalyticsController::class, 'getDepartmentDistribution']);
    Route::get('/employee-directory/job-roles/distribution', [EmployeeDirectoryAnalyticsController::class, 'getJobRoleDistribution']);
    Route::get('/employee-directory/lifecycle', [EmployeeDirectoryAnalyticsController::class, 'getLifecycle']);
    Route::get('/employee-directory/attrition', [EmployeeDirectoryAnalyticsController::class, 'getAttritionBreakdown']);
    Route::get('/employee-directory/skills/matrix', [EmployeeDirectoryAnalyticsController::class, 'getSkillMatrix']);
});

Route::post('/gemini/analyze-jd', [AnalyzeJDController::class, 'analyze'])->middleware('api.token');
Route::post('/gemini/save-jd', [SaveJDController::class, 'save'])->middleware([\App\Http\Middleware\LegacyRouteHitCounter::class . ':save-jd', 'api.token']);
Route::post('/gemini/generate-questions', [GenerateQuestionsController::class, 'generate'])->middleware('api.token');

Route::get('/user-rejected-tasks', [SkillMatchingController::class, 'getUserRejectedTasks'])->middleware('api.token');
Route::get('/user-rejected-tasks-courses', [SkillMatchingController::class, 'getCoursesForUserRejectedTasksSkills'])->middleware('api.token');
// Phase 7.4 - graph-grounded explanation of why a person matches (or does
// not match) a job role's competency requirements. GET, read-only, no write.
Route::get('/skill-matching/explain', [SkillMatchingController::class, 'explainMatch'])->middleware('api.token');

Route::post('/employee/course-suggestions', [SuggestedCourseController::class, 'store'])->middleware('api.token');
// Phase 7.4 - graph-grounded "skill gap -> course -> competency" explanation
// of an existing suggestion. GET, read-only, no write.
Route::get('/employee/course-suggestions/{id}/explain', [SuggestedCourseController::class, 'explain'])->whereNumber('id')->middleware('api.token');

// Task API Routes
Route::get('/tasks/counts', [TaskController::class, 'getTaskCounts']);
Route::get('/tasks/daily', [TaskController::class, 'getDailyTasks']);
Route::get('/tasks/weekly', [TaskController::class, 'getWeeklyTasks']);
Route::get('/tasks/monthly', [TaskController::class, 'getMonthlyTasks']);
Route::prefix('task-management')->middleware('task.sanitize')->group(function () {
    Route::get('/session', [SessionController::class, 'show']);
    // Module metadata for the Administration screens: the permission matrix
    // as enforced, and which integrations are configured (never their keys).
    Route::get('/permissions', [SessionController::class, 'permissions'])->middleware('task.permission:report.view');
    // Tenant status/priority vocabularies. System entries are constants; the
    // CRUD below manages the tenant's custom additions.
    Route::get('/statuses', [TaskOptionController::class, 'statuses']);
    Route::post('/statuses', [TaskOptionController::class, 'storeStatus'])->middleware('task.permission:notification.manage');
    Route::put('/statuses/{id}', [TaskOptionController::class, 'updateStatus'])->middleware('task.permission:notification.manage')->whereNumber('id');
    Route::delete('/statuses/{id}', [TaskOptionController::class, 'destroyStatus'])->middleware('task.permission:notification.manage')->whereNumber('id');
    Route::get('/priorities', [TaskOptionController::class, 'priorities']);
    Route::post('/priorities', [TaskOptionController::class, 'storePriority'])->middleware('task.permission:notification.manage');
    Route::put('/priorities/{id}', [TaskOptionController::class, 'updatePriority'])->middleware('task.permission:notification.manage')->whereNumber('id');
    Route::delete('/priorities/{id}', [TaskOptionController::class, 'destroyPriority'])->middleware('task.permission:notification.manage')->whereNumber('id');
    Route::get('/integrations', [SessionController::class, 'integrations'])->middleware('task.permission:report.view');
    Route::delete('/session', [SessionController::class, 'destroy'])->middleware('task.permission:notification.manage');
    Route::post('/bulk-tasks/import', [BulkTaskController::class, 'import'])->middleware('task.permission:task.create');
    Route::post('/assignment-capacity', [CapacityController::class, 'check'])->middleware('task.permission:task.create');
    Route::post('/legacy-tasks', [LegacyTaskController::class, 'store'])->middleware('task.permission:task.create');
    Route::post('/legacy-tasks/idempotent', [IdempotentTaskController::class, 'store'])->middleware('task.permission:task.create');
    Route::put('/legacy-tasks/{id}', [LegacyTaskController::class, 'update'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::put('/legacy-tasks/{id}/versioned', [VersionedLegacyTaskController::class, 'update'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::delete('/legacy-tasks/{id}', [LegacyTaskController::class, 'destroy'])->middleware('task.permission:task.delete')->whereNumber('id');
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead'])->middleware('task.permission:notification.manage');
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead'])->middleware('task.permission:notification.manage')->whereNumber('id');
    Route::get('/tasks', [TaskListController::class, 'index']);
    Route::get('/search', [GlobalSearchController::class, 'index']);
    Route::get('/templates', [TaskTemplateController::class, 'index']);
    Route::post('/templates', [TaskTemplateController::class, 'store'])->middleware('task.permission:task.create');
    Route::delete('/templates/{id}', [TaskTemplateController::class, 'destroy'])->middleware('task.permission:task.create')->whereNumber('id');
    // GATED: these read EVERY employee's numbers, org-wide. They were open to
    // any token holder, so an employee could pull the whole productivity table.
    // /workspace, /my-tasks and /dependencies are deliberately NOT gated -
    // those are a person's own work and gating them would 403 employees out of
    // their own task list.
    Route::get('/reports/productivity', [ReportController::class, 'productivity'])->middleware('task.permission:report.view');
    Route::get('/reports/delays', [ReportController::class, 'delays'])->middleware('task.permission:report.view');
    // Admin-only: the audit trail is org-wide and the export is the whole
    // thing as a file. Gated with the same privileged ability the other
    // Administration routes use.
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('task.permission:notification.manage');
    Route::get('/audit-logs/export', [AuditLogController::class, 'export'])->middleware('task.permission:notification.manage');
    Route::get('/workspace', [WorkspaceController::class, 'index']);
    Route::get('/workspace/workload', [WorkspaceController::class, 'workload']);
    // Bulk actions â€” static segments, declared before {id} so they match
    // first. reassign is per-row-authorized inside the controller (task.update
    // is not a privileged ability); bulkDelete is unconditionally privileged,
    // matching the single-task DELETE below.
    Route::post('/workspace/bulk/reassign', [TaskBulkActionController::class, 'reassign'])->middleware('task.permission:task.update');
    // Approve only (a send-back needs its own reason, one task at a time); per-row results, the chain's own gate holds for each row.
    Route::post('/workspace/bulk/approve', [WorkspaceController::class, 'bulkApprove'])->middleware('task.permission:task.approve');
    Route::delete('/workspace/bulk', [TaskBulkActionController::class, 'bulkDelete'])->middleware('task.permission:task.delete');
    Route::get('/workspace/{id}', [WorkspaceController::class, 'show'])->whereNumber('id');
    Route::get('/workspace/{id}/activity', [ActivityController::class, 'index'])->whereNumber('id');
    Route::put('/workspace/{id}', [WorkspaceController::class, 'update'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::delete('/workspace/{id}', [WorkspaceController::class, 'destroy'])->middleware('task.permission:task.delete')->whereNumber('id');
    Route::post('/workspace/{id}/follow-up', [WorkspaceController::class, 'followUp'])->whereNumber('id');
    Route::patch('/workspace/{id}/approval', [WorkspaceController::class, 'approve'])->middleware('task.permission:task.approve')->whereNumber('id');
    Route::post('/workspace/{id}/comments', [WorkspaceController::class, 'comment'])->middleware('task.permission:task.comment')->whereNumber('id');
    Route::get('/workspace/{id}/time-entries', [TaskTimeTrackingController::class, 'index'])->whereNumber('id');
    Route::post('/workspace/{id}/time-entries/start', [TaskTimeTrackingController::class, 'start'])->middleware('task.permission:task.status')->whereNumber('id');
    Route::post('/workspace/{id}/time-entries/stop', [TaskTimeTrackingController::class, 'stop'])->middleware('task.permission:task.status')->whereNumber('id');
    // EV-C (7 Dec 2026): which competencies a task is evidence of (the link decides what counts); the role rule is inside the controller
    Route::get('/workspace/{id}/competencies', [TaskCompetencyLinkController::class, 'index'])->whereNumber('id');
    Route::put('/workspace/{id}/competencies', [TaskCompetencyLinkController::class, 'save'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::post('/workspace/{id}/competencies/from-duty', [TaskCompetencyLinkController::class, 'fromDuty'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::get('/workspace/{id}/subtasks', [TaskSubtaskController::class, 'index'])->whereNumber('id');
    Route::post('/workspace/{id}/subtasks', [TaskSubtaskController::class, 'store'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::patch('/workspace/{id}/subtasks/{subtask}', [TaskSubtaskController::class, 'toggle'])->middleware('task.permission:task.status')->whereNumber(['id','subtask']);
    Route::delete('/workspace/{id}/subtasks/{subtask}', [TaskSubtaskController::class, 'destroy'])->middleware('task.permission:task.update')->whereNumber(['id','subtask']);
    Route::get('/workspace/{id}/recurrence', [TaskRecurrenceController::class, 'show'])->whereNumber('id');
    Route::put('/workspace/{id}/recurrence', [TaskRecurrenceController::class, 'upsert'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::delete('/workspace/{id}/recurrence', [TaskRecurrenceController::class, 'destroy'])->middleware('task.permission:task.update')->whereNumber('id');
    // One reminder per user per task - your own, so no privileged ability,
    // same reasoning as /recurrence above.
    Route::get('/workspace/{id}/reminder', [CalendarReminderController::class, 'taskShow'])->whereNumber('id');
    Route::put('/workspace/{id}/reminder', [CalendarReminderController::class, 'taskUpsert'])->whereNumber('id');
    Route::delete('/workspace/{id}/reminder', [CalendarReminderController::class, 'taskDestroy'])->whereNumber('id');
    Route::get('/workspace/{id}/schedule', [TaskScheduleController::class, 'show'])->whereNumber('id');
    Route::put('/workspace/{id}/schedule', [TaskScheduleController::class, 'update'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::patch('/workspace/{id}/visibility', [WorkspaceController::class, 'updateVisibility'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::get('/workspace/{id}/attachments', [TaskAttachmentVersionController::class, 'index'])->whereNumber('id');
    Route::post('/workspace/{id}/attachments', [TaskAttachmentVersionController::class, 'store'])->middleware('task.permission:task.update')->whereNumber('id');
    Route::get('/workspace/{id}/attachments/{version}', [TaskAttachmentVersionController::class, 'download'])->whereNumber(['id', 'version']);
    Route::post('/workspace/{id}/attachments/{version}/restore', [TaskAttachmentVersionController::class, 'restore'])->middleware('task.permission:task.update')->whereNumber(['id', 'version']);
    // Deadline extensions: the executor requests more time, the observer
    // decides. The old frontend had this whole flow pointed at an endpoint
    // that never existed; these are its backend.
    //
    // WHO MAY DECIDE is checked in DeadlineExtensionService (an administrator or
    // the task's own owner), not by `task.permission:task.approve`: that
    // middleware is administrator-only, so an owner on the Employee profile was
    // shown Approve and Reject and answered 403. Each handler resolves the
    // caller from the token and checks its own rule.
    Route::get('/deadline-extensions', [DeadlineExtensionController::class, 'index']);
    Route::get('/deadline-extensions/queue', [DeadlineExtensionController::class, 'queue']);
    Route::get('/deadline-extensions/queue/export', [DeadlineExtensionController::class, 'export']);
    Route::post('/deadline-extensions', [DeadlineExtensionController::class, 'store']);
    Route::post('/deadline-extensions/bulk-decision', [DeadlineExtensionController::class, 'bulkDecide']);
    Route::patch('/deadline-extensions/{id}/decision', [DeadlineExtensionController::class, 'decide'])->whereNumber('id');
    Route::patch('/deadline-extensions/{id}/withdraw', [DeadlineExtensionController::class, 'withdraw'])->whereNumber('id');

    Route::get('/dependencies', [DependencyController::class, 'index']);
    Route::post('/dependencies', [DependencyController::class, 'store'])->middleware('task.permission:dependency.manage');
    Route::put('/dependencies/{id}', [DependencyController::class, 'update'])->middleware('task.permission:dependency.manage')->whereNumber('id');
    Route::delete('/dependencies/{id}', [DependencyController::class, 'destroy'])->middleware('task.permission:dependency.manage')->whereNumber('id');
    // Reading milestones is not a privileged act - anyone who can see the
    // dependency graph can already see them inside it. Only the writes below
    // carry milestone.manage.
    Route::get('/milestones', [DependencyController::class, 'indexMilestones']);
    Route::post('/milestones', [DependencyController::class, 'storeMilestone'])->middleware('task.permission:milestone.manage');
    Route::put('/milestones/{id}', [DependencyController::class, 'updateMilestone'])->middleware('task.permission:milestone.manage')->whereNumber('id');
    Route::delete('/milestones/{id}', [DependencyController::class, 'destroyMilestone'])->middleware('task.permission:milestone.manage')->whereNumber('id');
    Route::get('/my-tasks', [MyTasksController::class, 'index']);
    // Static segment BEFORE {id}, same reason the workstream block documents:
    // declared after, '/quick' would be swallowed as an {id}.
    Route::post('/my-tasks/quick', [MyTasksController::class, 'quickAdd']);
    Route::get('/my-tasks/{id}', [MyTasksController::class, 'show'])->whereNumber('id');
    Route::patch('/my-tasks/{id}/status', [MyTasksController::class, 'updateStatus'])->middleware('task.permission:task.status')->whereNumber('id');
    // Put the caller's OWN task in a project they take part in. (POST /projects/{id}/tasks stays for linking other people's tasks.)
    Route::put('/my-tasks/{id}/project', [MyTasksController::class, 'linkProject'])->whereNumber('id');
    // Pick up an unassigned support ticket as a task. Self-service: no person parameter, so it can only ever assign the caller.
    Route::get('/support-queue', [SupportQueueController::class, 'index']);
    Route::post('/support-queue/{id}/claim', [SupportQueueController::class, 'claim'])->whereNumber('id');

    /*
    |--------------------------------------------------------------------------
    | Calendar â€” tasks + events + milestones + checkpoints, merged for display
    |--------------------------------------------------------------------------
    |
    | Reads are ungated (visibility is enforced inside CalendarFeedService,
    | not here). Creating/editing your own event needs no privileged ability
    | either â€” the same "your own work" rule /workspace, /my-tasks and
    | /dependencies already follow. Deleting is privileged-only even for your
    | own event, matching the one rule this module has never carved an
    | exception into: no employee route anywhere deletes a task outright.
    |
    | Static segments ('/events') are declared before the dynamic routes
    | below them read the same way the workstream block above does.
    */
    Route::get('/calendar', [CalendarController::class, 'index']);
    Route::post('/calendar/events', [CalendarController::class, 'storeEvent']);
    Route::get('/calendar/events/{id}', [CalendarController::class, 'show'])->whereNumber('id');
    Route::put('/calendar/events/{id}', [CalendarController::class, 'update'])->whereNumber('id');
    Route::patch('/calendar/events/{id}/reschedule', [CalendarController::class, 'reschedule'])->whereNumber('id');
    Route::delete('/calendar/events/{id}', [CalendarController::class, 'destroy'])->middleware('task.permission:task.delete')->whereNumber('id');
    // Recurrence (Phase 2) â€” mirrors the task-side /workspace/{id}/recurrence
    // routes below exactly, for the same entity type Calendar actually owns.
    Route::get('/calendar/events/{id}/recurrence', [CalendarController::class, 'recurrenceShow'])->whereNumber('id');
    Route::put('/calendar/events/{id}/recurrence', [CalendarController::class, 'recurrenceUpsert'])->whereNumber('id');
    Route::delete('/calendar/events/{id}/recurrence', [CalendarController::class, 'recurrenceDestroy'])->whereNumber('id');
    // iCalendar + attendees (Phase 5). Static segments ('/export.ics',
    // '/import') declared before any dynamic {id} pattern, same reason the
    // workstream block further down documents.
    Route::get('/calendar/export.ics', [CalendarController::class, 'exportRangeIcs']);
    Route::post('/calendar/import', [CalendarController::class, 'importIcs']);
    Route::get('/calendar/events/{id}/ics', [CalendarController::class, 'exportEventIcs'])->whereNumber('id');
    Route::get('/calendar/events/{id}/attendees', [CalendarController::class, 'listAttendees'])->whereNumber('id');
    Route::post('/calendar/events/{id}/attendees', [CalendarController::class, 'inviteAttendee'])->whereNumber('id');
    Route::delete('/calendar/events/{id}/attendees/{attendeeId}', [CalendarController::class, 'removeAttendee'])->whereNumber('id')->whereNumber('attendeeId');

    // CRM Schedule tab feed (Activities/Calendar gap) â€” events linked to one
    // Lead/Contact/Organization/Opportunity/Ticket record, listed without
    // pulling the whole range-based calendar feed. Static 'linked' segment,
    // so it can never collide with the {id} dynamic route above it.
    Route::get('/calendar/events/linked/{linkedType}/{linkedId}', [CalendarController::class, 'linkedEvents'])->whereNumber('linkedId');
    // PUBLIC â€” no token, matching CRM's own accept-only short-link. Still
    // sits inside this prefix group (only `task.sanitize` applies there,
    // which merely trims input) rather than needing a separate declaration.
    Route::get('/calendar/invite/{token}/accept', [CalendarController::class, 'acceptInvite']);
    // Reminders (Phase 3) â€” one per user per event, mirroring /workspace/{id}/reminder.
    Route::get('/calendar/events/{id}/reminder', [CalendarReminderController::class, 'eventShow'])->whereNumber('id');
    Route::put('/calendar/events/{id}/reminder', [CalendarReminderController::class, 'eventUpsert'])->whereNumber('id');
    Route::delete('/calendar/events/{id}/reminder', [CalendarReminderController::class, 'eventDestroy'])->whereNumber('id');
    // Polling surface: entity-agnostic, since a user asking "what's due right
    // now" does not know or care which task/event each delivery is for until
    // this tells them. Static segment ('/due') declared before any dynamic
    // {id} pattern this group might grow later.
    Route::get('/calendar/reminders/due', [CalendarReminderController::class, 'due']);
    Route::patch('/calendar/reminders/{id}/seen', [CalendarReminderController::class, 'seen'])->whereNumber('id');
    Route::patch('/calendar/reminders/{id}/snooze', [CalendarReminderController::class, 'snooze'])->whereNumber('id');
    // Sharing (Phase 4): outgoing grants are self-service (no id to tamper
    // with - you can only ever share YOUR OWN calendar). /feeds is the
    // incoming read the toggle panel asks for.
    Route::get('/calendar/shares', [CalendarShareController::class, 'index']);
    Route::post('/calendar/shares', [CalendarShareController::class, 'store']);
    Route::delete('/calendar/shares/{id}', [CalendarShareController::class, 'destroy'])->whereNumber('id');
    Route::get('/calendar/feeds', [CalendarShareController::class, 'feeds']);
    Route::get('/projects/options', [ProjectController::class, 'options']);
    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store'])->middleware('task.permission:project.create');
    Route::get('/projects/{id}', [ProjectController::class, 'show'])->whereNumber('id');
    Route::put('/projects/{id}', [ProjectController::class, 'update'])->middleware('task.permission:project.manage')->whereNumber('id');
    Route::patch('/projects/{id}/archive', [ProjectController::class, 'archive'])->middleware('task.permission:project.manage')->whereNumber('id');
    // PERMANENT delete of a project and what belongs to it alone; its tasks stay (without a project). See ProjectController::destroy.
    Route::delete('/projects/{id}', [ProjectController::class, 'destroy'])->middleware('task.permission:project.manage')->whereNumber('id');
    Route::put('/projects/{id}/members', [ProjectController::class, 'syncProjectMembers'])->middleware('task.permission:project.manage')->whereNumber('id');
    // Candidates for the Link task picker, with whether each is already on
    // another project. Read-only, so ungated like the other project reads.
    Route::get('/projects/{id}/linkable-tasks', [ProjectController::class, 'linkableTasks'])->whereNumber('id');
    // DEPRECATED â€” replaces the project's whole task list. See the docblock on
    // ProjectController::syncTasks; attachTask/detachTask are the safe pair.
    Route::put('/projects/{id}/tasks', [ProjectController::class, 'syncTasks'])->middleware('task.permission:project.manage')->whereNumber('id');
    // Attach a single task without disturbing the project's other tasks.
    Route::post('/projects/{id}/tasks', [ProjectController::class, 'attachTask'])->middleware('task.permission:project.manage')->whereNumber('id');
    // Unlink ONE task. syncTasks replaces a project's whole list, so detaching
    // one task through it means resending every other - and losing whatever a
    // concurrent editor just linked. See ProjectController::detachTask.
    Route::delete('/projects/{id}/tasks/{taskId}', [ProjectController::class, 'detachTask'])->middleware('task.permission:project.manage')->whereNumber(['id', 'taskId']);
    /*
    |------------------------------------------------------------------------
    | WORKSTREAMS â€” the 360 lifecycle
    |------------------------------------------------------------------------
    |
    | THE THREE WRITE URLS BELOW ARE UNCHANGED. They have moved off
    | ProjectController onto WorkstreamController, whose workstream methods were
    | deleted, so no client needs editing for them.
    |
    | READS ARE UNGATED, WRITES ARE NOT. Reading a plan is not a privileged act â€”
    | the same call the milestone routes above make. Tenancy still binds
    | absolutely: every one of these resolves through
    | ResolvesWorkstreamScope::workstreamScope(), which is the only thing between
    | a guessed id and another organisation's plan, because none of the eight
    | workstream child tables carries a tenant column of its own.
    |
    | Static segments are declared BEFORE /workstreams/{id} so `options` is not
    | swallowed by the show route.
    */
    /*
    |--------------------------------------------------------------------------
    | Backlog â€” work written down before it has an owner
    |--------------------------------------------------------------------------
    |
    | Reads are open to the tenant, the same as projects. Writes gate on
    | `task.create` rather than `project.manage`: capturing an idea is a
    | lighter act than assigning one, and an item with no project cannot be
    | scoped against a project's permissions anyway.
    |
    | Every route resolves the row by id AND tenant, returning 404 on a miss â€”
    | never 403, which would confirm the row exists. The table carries its own
    | `sub_institute_id` because `project_id` is nullable, so an unfiled item
    | has no parent to inherit tenancy from.
    */
    Route::get('/backlog', [BacklogController::class, 'index']);
    Route::post('/backlog', [BacklogController::class, 'store'])->middleware('task.permission:task.create');
    Route::put('/backlog/{id}', [BacklogController::class, 'update'])->middleware('task.permission:task.create')->whereNumber('id');
    Route::delete('/backlog/{id}', [BacklogController::class, 'destroy'])->middleware('task.permission:task.create')->whereNumber('id');
    Route::patch('/backlog/{id}/rank', [BacklogController::class, 'rank'])->middleware('task.permission:task.create')->whereNumber('id');
    Route::patch('/backlog/{id}/assign', [BacklogController::class, 'assign'])->middleware('task.permission:task.create')->whereNumber('id');

    Route::get('/workstreams/options', [WorkstreamController::class, 'options']);
    Route::get('/projects/{id}/workstreams', [WorkstreamController::class, 'index'])->whereNumber('id');
    Route::get('/workstreams/{id}', [WorkstreamController::class, 'show'])->whereNumber('id');

    Route::post('/projects/{id}/workstreams', [WorkstreamController::class, 'store'])->middleware('task.permission:workstream.manage')->whereNumber('id');
    Route::put('/projects/{projectId}/workstreams/{workstreamId}', [WorkstreamController::class, 'update'])->middleware('task.permission:workstream.manage')->whereNumber('projectId')->whereNumber('workstreamId');
    Route::delete('/projects/{projectId}/workstreams/{workstreamId}', [WorkstreamController::class, 'destroy'])->middleware('task.permission:workstream.manage')->whereNumber('projectId')->whereNumber('workstreamId');

    // The workstream graph â€” what makes the lifecycle diagram data rather than
    // a picture drawn in JSX.
    Route::post('/projects/{id}/workstream-links', [WorkstreamController::class, 'storeLink'])->middleware('task.permission:workstream.manage')->whereNumber('id');
    Route::delete('/workstream-links/{id}', [WorkstreamController::class, 'destroyLink'])->middleware('task.permission:workstream.manage')->whereNumber('id');

    /*
    | The nine fields' child records. `members` and `statements` are whole-list
    | replaces because they are authored as lists; everything else is per-record
    | because each carries its own status, owner and dates.
    */
    Route::put('/workstreams/{id}/members', [WorkstreamRecordController::class, 'saveMembers'])->middleware('task.permission:workstream.manage')->whereNumber('id');
    Route::put('/workstreams/{id}/statements', [WorkstreamRecordController::class, 'saveStatements'])->middleware('task.permission:workstream.manage')->whereNumber('id');

    Route::post('/workstreams/{id}/deliverables', [WorkstreamRecordController::class, 'storeDeliverable'])->middleware('task.permission:workstream.manage')->whereNumber('id');
    Route::put('/workstreams/{id}/deliverables/{recordId}', [WorkstreamRecordController::class, 'updateDeliverable'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);
    Route::delete('/workstreams/{id}/deliverables/{recordId}', [WorkstreamRecordController::class, 'destroyDeliverable'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);

    Route::post('/workstreams/{id}/checkpoints', [WorkstreamRecordController::class, 'storeCheckpoint'])->middleware('task.permission:workstream.manage')->whereNumber('id');
    Route::put('/workstreams/{id}/checkpoints/{recordId}', [WorkstreamRecordController::class, 'updateCheckpoint'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);
    Route::delete('/workstreams/{id}/checkpoints/{recordId}', [WorkstreamRecordController::class, 'destroyCheckpoint'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);

    // `measurement` is declared BEFORE the generic {recordId} PUT: recording a
    // reading and redefining what is measured are different acts.
    Route::patch('/workstreams/{id}/kpis/{recordId}/measurement', [WorkstreamRecordController::class, 'recordMeasurement'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);
    Route::post('/workstreams/{id}/kpis', [WorkstreamRecordController::class, 'storeKpi'])->middleware('task.permission:workstream.manage')->whereNumber('id');
    Route::put('/workstreams/{id}/kpis/{recordId}', [WorkstreamRecordController::class, 'updateKpi'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);
    Route::delete('/workstreams/{id}/kpis/{recordId}', [WorkstreamRecordController::class, 'destroyKpi'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);

    Route::post('/workstreams/{id}/risks', [WorkstreamRecordController::class, 'storeRisk'])->middleware('task.permission:workstream.manage')->whereNumber('id');
    Route::put('/workstreams/{id}/risks/{recordId}', [WorkstreamRecordController::class, 'updateRisk'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);
    Route::delete('/workstreams/{id}/risks/{recordId}', [WorkstreamRecordController::class, 'destroyRisk'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);

    Route::post('/workstreams/{id}/dependencies', [WorkstreamRecordController::class, 'storeDependency'])->middleware('task.permission:workstream.manage')->whereNumber('id');
    Route::put('/workstreams/{id}/dependencies/{recordId}', [WorkstreamRecordController::class, 'updateDependency'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);
    Route::delete('/workstreams/{id}/dependencies/{recordId}', [WorkstreamRecordController::class, 'destroyDependency'])->middleware('task.permission:workstream.manage')->whereNumber(['id', 'recordId']);
});
Route::get('/user-skills/{user_id}', [UserSkillController::class, 'getUserSkills']);

// User Journey Log API Routes
Route::post('/user-journey-logs', [UserJourneyLogController::class, 'store']);
Route::post('/user-journey-logs/bulk', [UserJourneyLogController::class, 'storeBulk']);

/*
 * YOUR OWN ACCOUNT.
 *
 * `api.token` and no role guard, deliberately: the subject is always the
 * token's owner, so there is nothing a caller can send to reach somebody else's
 * record. Every one of these was missing - the only self-service write in the
 * whole product was POST /update-fcm-token.
 *
 * Not attached to tbluserController, whose route chain (`auth` + `menu`) has no
 * role check at all for a `type=API` caller and can write most of the table.
 */
Route::middleware('api.token')->group(function () {
    Route::get('/account/me', [\App\Http\Controllers\Api\Account\AccountController::class, 'me']);
    Route::put('/account/profile', [\App\Http\Controllers\Api\Account\AccountController::class, 'updateProfile']);
    Route::post('/account/profile', [\App\Http\Controllers\Api\Account\AccountController::class, 'updateProfile']);
    Route::put('/account/preferences', [\App\Http\Controllers\Api\Account\AccountController::class, 'updatePreferences']);
    /*
     * PER-DEVICE APPEARANCE. Both take the device id from the request body and
     * the person from the token, so neither can reach another account.
     */
    Route::post('/account/preferences/promote', [\App\Http\Controllers\Api\Account\AccountController::class, 'promotePreferences']);
    Route::delete('/account/preferences/device', [\App\Http\Controllers\Api\Account\AccountController::class, 'forgetDevicePreferences']);
    /*
     * THROTTLED, unlike the rest of the group.
     *
     * The only secret this endpoint checks is the plaintext current password,
     * and this application never calls `$middleware->throttleApi()` in
     * bootstrap/app.php - so without an explicit limiter there is nothing at all
     * between a stolen session and an unlimited guessing loop against the one
     * credential that would let it be made permanent.
     *
     * 6 a minute matches the limiter already used on the auth routes.
     */
    Route::post('/account/password', [\App\Http\Controllers\Api\Account\AccountController::class, 'changePassword'])
        ->middleware('throttle:6,1');
    /*
     * A person's OWN security history. No id parameter: the subject is the
     * token's owner, so there is nothing for a caller to point at somebody else.
     * Alongside `sessions` because the two answer one question together - where am
     * I signed in, and what has happened to this account.
     */
    /*
     * TWO-STEP VERIFICATION.
     *
     * `start` and `confirm` need only a session: asking for a password to ADD
     * protection discourages people from adding it. `recovery-codes` and the
     * DELETE both take the current password, because each hands somebody who has
     * borrowed a session a way PAST the second factor - which is the one thing it
     * exists to prevent.
     */
    Route::post('/account/2fa/start', [\App\Http\Controllers\Api\Account\TwoFactorController::class, 'start']);
    Route::post('/account/2fa/confirm', [\App\Http\Controllers\Api\Account\TwoFactorController::class, 'confirm']);
    Route::post('/account/2fa/recovery-codes', [\App\Http\Controllers\Api\Account\TwoFactorController::class, 'recoveryCodes']);
    /*
     * POST, NOT DELETE, and the reason is the password.
     *
     * `apiClient.delete()` puts its parameters in the QUERY STRING - it has no
     * body. This codebase already documents why that is unacceptable for a
     * credential, in `api-client.ts`: "A URL is not a private place: it is written
     * to web server access logs, browser history, proxy and CDN logs, and leaks
     * through the Referer header." A password there is worse than the token that
     * note was written about.
     *
     * A DELETE route is not offered at all, so there is no path a future caller
     * could reach with the password in the URL.
     */
    Route::post('/account/2fa/disable', [\App\Http\Controllers\Api\Account\TwoFactorController::class, 'destroy']);

    /*
     * â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     * YOUR OWN DOCUMENTS. NO ID PARAMETER, BY CONSTRUCTION.
     * â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
     *
     * The subject is the token's owner, the same way `/account/me` works. There
     * is no id to tamper with, so this cannot be an IDOR however it is called.
     *
     * That matters because the route it replaces - POST /user/user_document/{id}
     * on the web stack - took an arbitrary id AND its tenant from the request,
     * with no role gate: any authenticated employee could file a document against
     * any user in any organisation.
     *
     * Reads and writes are both open to any token holder here, because the only
     * thing reachable is the caller's own record.
     */
    Route::get('/account/documents', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'mine']);
    Route::post('/account/documents', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'store']);
    // Static segment BEFORE /account/documents/{id} - same ordering rule as
    // /documents/activity below. whereNumber('id') already makes "trash"
    // un-matchable there regardless of order, but the convention stays one
    // convention everywhere in this file, not "usually, except here."
    Route::get('/account/documents/trash', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'trash']);
    Route::get('/account/documents/{id}/download', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'download'])->whereNumber('id');
    Route::match(['put', 'patch'], '/account/documents/{id}', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'update'])->whereNumber('id');
    Route::delete('/account/documents/{id}', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'destroy'])->whereNumber('id');
    Route::post('/account/documents/{id}/restore', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'restore'])->whereNumber('id');
    Route::post('/account/documents/{id}/versions', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'uploadVersion'])->whereNumber('id');
    Route::post('/account/documents/{id}/versions/{historyId}/restore', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'restoreVersion'])->whereNumber(['id', 'historyId']);
    Route::post('/account/documents/{id}/duplicate', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'duplicate'])->whereNumber('id');
    Route::get('/account/documents/{id}/shares', [\App\Http\Controllers\Documents\DocumentShareController::class, 'index'])->whereNumber('id');
    Route::post('/account/documents/{id}/shares', [\App\Http\Controllers\Documents\DocumentShareController::class, 'store'])->whereNumber('id');
    Route::delete('/account/documents/{id}/shares/{shareId}', [\App\Http\Controllers\Documents\DocumentShareController::class, 'destroy'])->whereNumber(['id', 'shareId']);

    Route::get('/account/documents/folders/{id}/shares', [\App\Http\Controllers\Documents\DocumentFolderShareController::class, 'index'])->whereNumber('id');
    Route::post('/account/documents/folders/{id}/shares', [\App\Http\Controllers\Documents\DocumentFolderShareController::class, 'store'])->whereNumber('id');
    Route::delete('/account/documents/folders/{id}/shares/{shareId}', [\App\Http\Controllers\Documents\DocumentFolderShareController::class, 'destroy'])->whereNumber(['id', 'shareId']);

    /*
     * "MY DEPARTMENT DOCUMENTS" â€” same no-id-parameter shape as
     * /account/documents above, one level narrower: not "mine", but "my
     * department's". MyDepartmentDocumentsController never reads a
     * department_id from the request - it is always derived from the
     * caller's own tbluser.department_id, so this cannot be pointed at a
     * colleague's department by tampering with any id. Writes reuse
     * /account/documents and /documents/folders above unchanged - no new
     * write routes needed here, see that controller's own docblock.
     */
    Route::get('/account/department-documents', [\App\Http\Controllers\Documents\MyDepartmentDocumentsController::class, 'index']);
    Route::get('/account/department-documents/folders', [\App\Http\Controllers\Documents\MyDepartmentDocumentsController::class, 'folderIndex']);
    Route::get('/account/department-documents/folders/tree', [\App\Http\Controllers\Documents\MyDepartmentDocumentsController::class, 'folderTree']);

    /*
     * One search box over the whole Document Library, self-service and admin
     * alike. `DocumentAccess` (inside the controller) decides what a given
     * caller may see - a non-elevated caller gets their own + organisation-
     * visible documents, HR/admin additionally sees the whole tenant - so
     * this needs no separate admin route or role gate of its own.
     */
    Route::get('/documents', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'search']);

    /*
     * Static segment BEFORE the /documents/{id} family below - the exact
     * ordering gotcha this codebase has already been bitten by elsewhere
     * (see the g2g-platform-services-rights history): a route for
     * `/documents/{id}` registered first would swallow `/documents/activity`
     * with id = "activity".
     */
    Route::get('/documents/activity', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'activity']);
    Route::get('/documents/recent', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'recent']);
    Route::get('/documents/starred', [\App\Http\Controllers\Documents\DocumentStarController::class, 'starred']);

    /*
     * Folders - DocumentAccess's folder-aware methods decide what a caller
     * may see/manage internally (same reasoning as /documents search just
     * above: no separate admin route needed). Static segments
     * (tree/resolve-path) registered before any numeric {id} route in this
     * prefix, same convention as /documents/activity above.
     */
    Route::get('/documents/folders/tree', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'tree']);
    Route::post('/documents/folders/resolve-path', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'resolvePath']);
    Route::get('/documents/folders', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'index']);
    Route::post('/documents/folders', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'store']);
    Route::patch('/documents/folders/{id}', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'update'])->whereNumber('id');
    Route::post('/documents/folders/{id}/move', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'move'])->whereNumber('id');
    Route::post('/documents/folders/{id}/duplicate', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'duplicate'])->whereNumber('id');
    Route::delete('/documents/folders/{id}', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'destroy'])->whereNumber('id');
    Route::get('/documents/folders/{id}/delete-preview', [\App\Http\Controllers\Documents\DocumentFolderController::class, 'deletePreview'])->whereNumber('id');

    /*
     * Tenant-wide trash, for HR/admin - unlike `/documents` (search) above,
     * this genuinely needs its own gate: a non-elevated caller's trash view
     * is `/account/documents/trash` (their own rows only), and nothing about
     * a deleted-but-not-yet-purged row should be reachable through the
     * ordinary visibility rules `DocumentAccess` applies to live documents.
     */
    Route::middleware('profile:admin,hr')->group(function () {
        Route::get('/documents/trash', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'trashVisible']);
    });

    Route::get('/documents/{id}', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'show'])->whereNumber('id');
    Route::get('/documents/{id}/history', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'history'])->whereNumber('id');
    Route::get('/documents/{id}/related', [\App\Http\Controllers\Documents\DocumentLibraryController::class, 'related'])->whereNumber('id');
    Route::post('/documents/{id}/star', [\App\Http\Controllers\Documents\DocumentStarController::class, 'star'])->whereNumber('id');
    Route::delete('/documents/{id}/star', [\App\Http\Controllers\Documents\DocumentStarController::class, 'unstar'])->whereNumber('id');

    Route::get('/account/activity', [\App\Http\Controllers\Api\Account\AccountController::class, 'activity']);

    /*
     * END THIS SESSION ON THE SERVER, not just in the browser.
     *
     * There was no logout endpoint in this application at all. "Sign out" cleared
     * localStorage and the token stayed valid for its full 30-day window - so
     * anybody who recovered it from a shared machine was still authenticated.
     *
     * POST because it changes state. It revokes only the CALLING token, so signing
     * out of a laptop does not sign the same person out of their phone;
     * `/account/sessions` is the separate, deliberate "everywhere else" action.
     *
     * `RequireTwoFactorEnrolment` already allow-lists this path, so somebody who
     * has not yet enrolled under an organisation policy can still leave.
     */
    Route::post('/account/logout', [\App\Http\Controllers\Api\Account\AccountController::class, 'logout']);

    Route::get('/account/sessions', [\App\Http\Controllers\Api\Account\AccountController::class, 'sessions']);
    Route::delete('/account/sessions/{id}', [\App\Http\Controllers\Api\Account\AccountController::class, 'endSessions'])->whereNumber('id');
    Route::delete('/account/sessions', [\App\Http\Controllers\Api\Account\AccountController::class, 'endSessions']);
});

/*
 * SETTING A PASSWORD - deliberately unauthenticated.
 *
 * Somebody who cannot log in is the whole audience, so a token guard here would
 * defeat the purpose. The credential is the one-time token in the URL.
 *
 * The equivalents on routes/web.php stay for the Blade screens; they sit behind
 * session + CSRF middleware, which is why the Next.js frontend could never
 * reach them and why "Forgot password?" has been a dead link.
 *
 * Rate limiting matters more than usual on these three: `throttle` caps how fast
 * an address list can be walked or a token guessed. 6 a minute is generous for a
 * person and useless for a script.
 */
Route::middleware('throttle:6,1')->group(function () {
    Route::get('/auth/invite/{token}', [\App\Http\Controllers\Api\Auth\PasswordController::class, 'check'])
        ->where('token', '[A-Za-z0-9]{16,128}');
    Route::post('/auth/set-password', [\App\Http\Controllers\Api\Auth\PasswordController::class, 'setPassword']);
    Route::post('/auth/forgot-password', [\App\Http\Controllers\Api\Auth\PasswordController::class, 'forgot']);
});

/*
 * THE INTERNAL OPERATOR'S SURFACE â€” creating an organisation.
 *
 * One transactional call that does what /school-setup and /user-signup did in
 * two uncorrelated ones, plus the four things neither did: all nine roles, an
 * org_details row, an academic year, and an administrator who can actually sign
 * in. `platform.owner` because this is an act above the tenants, and no
 * tenant-scoped role_key can authorise it.
 */
// Answers "may I create organisations?" for anybody signed in, so the avatar
// menu can decide whether to show the entry. Not a guard - the guard is on the
// routes below, which still refuse everyone else with a 404.
Route::get('/platform/me', [\App\Http\Controllers\Api\Platform\PlatformOrganizationController::class, 'me'])
    ->middleware('api.token');

Route::get('/platform/organizations', [\App\Http\Controllers\Api\Platform\PlatformOrganizationController::class, 'index'])
    ->middleware(['api.token', 'platform.owner']);

Route::post('/platform/organizations', [\App\Http\Controllers\Api\Platform\PlatformOrganizationController::class, 'store'])
    ->middleware(['api.token', 'platform.owner']);

Route::patch('/platform/organizations/{id}/outbound-email', [\App\Http\Controllers\Api\Platform\PlatformOrganizationController::class, 'setOutboundEmail'])
    ->whereNumber('id')
    ->middleware(['api.token', 'platform.owner']);

// INDUSTRY PACKS (26 Dec 2026): what each industry offers, what an organisation has received, and adding or previewing components of its pack. Docs/industry-packs/API-CONTRACT.md.
Route::get('/platform/industry-packs', [\App\Http\Controllers\Api\Platform\IndustryPackController::class, 'index'])
    ->middleware(['api.token', 'platform.owner']);

Route::get('/platform/organizations/{id}/industry-pack', [\App\Http\Controllers\Api\Platform\IndustryPackController::class, 'show'])
    ->whereNumber('id')
    ->middleware(['api.token', 'platform.owner']);

Route::post('/platform/organizations/{id}/industry-pack/apply', [\App\Http\Controllers\Api\Platform\IndustryPackController::class, 'apply'])
    ->whereNumber('id')
    ->middleware(['api.token', 'platform.owner']);

/*
 * CREATING AN ORGANISATION, AND ITS FIRST USER.
 *
 * â”€â”€ BOTH OF THESE WERE ANONYMOUS â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
 *
 * `/school-setup` creates a tenant, a client, three role profiles and 24 rights
 * rows. `/user-signup` creates a user with a hashed password - and reads
 * `is_admin` STRAIGHT OFF THE REQUEST BODY, so the caller decided whether the
 * account they were creating was an administrator.
 *
 * Neither carried any middleware at all. Anybody who could reach the host could
 * create organisations in this database indefinitely, and hand themselves the
 * admin flag while doing it.
 *
 * They are now `platform.owner` - membership in `platform_owners`, which is
 * deliberately not any tenant role, because creating an organisation is not an
 * act inside one. `api.token` first so an unauthenticated caller gets 401 rather
 * than the deliberately vague 404 the owner gate returns.
 *
 * Nothing breaks: a sweep of g2gv0 finds no caller for either. The real client
 * of tenant creation is POST /api/platform/organizations, which does in one
 * transaction what these two do in two uncorrelated calls.
 */
Route::post('/school-setup', [SchoolSetupController::class, 'store'])
    ->middleware(['api.token', 'platform.owner']);

Route::post('/user-signup', [UserSignupController::class, 'store'])
    ->middleware(['api.token', 'platform.owner']);
/*
 * RP-001 (Roles and Permissions review, 14 Dec 2026). THE OTHER THREE VERBS OF /user-signup WERE LEFT OPEN.
 *
 * The create above was closed to platform owners, and these three were left behind with `api.token` alone. `update` finds the user by id with no organisation and no role
 * check and writes `user_profile_id`, `is_admin`, `sub_institute_id`, `status`, e-mail and password straight from the request, so any signed-in employee could make
 * themselves an administrator, move a person into another organisation, or reset the administrator's password and sign in as them; `destroy` deleted any user by id and
 * then deleted the whole organisation's `academic_year` rows. Nothing in g2gv0 calls any of them. They are now the same `platform.owner` act as the create: the screens that
 * change a person are /api/employees-management (profile:admin,hr, with the rank rules) and the account screen.
 */
Route::get('/user-signup/{id}', [UserSignupController::class, 'show'])->middleware(['api.token', 'platform.owner']);
Route::put('/user-signup/{id}', [UserSignupController::class, 'update'])->middleware(['api.token', 'platform.owner']);
Route::delete('/user-signup/{id}', [UserSignupController::class, 'destroy'])->middleware(['api.token', 'platform.owner']);

Route::post('/update-fcm-token', [tbluserController::class, 'updateFcmToken'])->middleware('api.token');

// Skill Heatmap API Routes
Route::prefix('skill-heatmap')->middleware('api.token')->group(function () {
    // Main heatmap data â€” departments Ã— skills matrix
    Route::get('/', [SkillHeatmapController::class, 'heatmap']);

    // Drill-down detail for a heatmap cell
    Route::get('/drill', [SkillHeatmapController::class, 'drill']);

    // Phase 9, item 4 - the SAME cell, grounded in the projected
    // role-competency graph instead of the legacy skill_ids JSON blob.
    // Additive: the aggregate heatmap() above and the SQL drill() above are
    // both untouched.
    Route::get('/drill-graph', [SkillHeatmapController::class, 'drillGraph']);

});

// RP-018: who may import people is decided inside the controller, after it has authenticated the caller itself: a route-level gate would have changed the answer a bad token
// gets (pinned by tests/Security/DirectCallers/GroupYSitesTest).
Route::post('/import-users', [UserImportController::class, 'importUsers']);
// These 5 carried no route-level login check at all â€” tokenUser() only read the
// token from the request body/query, never the standard Authorization header.
// api.token adds the same check every other guarded route uses; tokenUser()
// itself is also fixed to accept the header first (see its own comment).
Route::middleware('api.token')->group(function () {
    Route::get('/excel-agent/credentials', [ExcelAutomationAgentController::class, 'credentialStatus']);
    Route::post('/excel-agent/credentials', [ExcelAutomationAgentController::class, 'saveCredentials']);
    Route::post('/excel-agent/test-connection', [ExcelAutomationAgentController::class, 'testConnection']);
    Route::post('/excel-agent/upload', [ExcelAutomationAgentController::class, 'upload']);
    // Blank workbook using this organisation's own template headers, so the file
    // a user downloads is always the file upload() will accept.
    Route::get('/excel-agent/template', [ExcelAutomationAgentController::class, 'downloadTemplate']);
});
// Course Recommendation API - Get courses based on logged-in user's job role

// Department Job Role Export API - Export department and job role data to CSV
// The tenant is a path segment here and the controller has no token check of
// its own, so this exported any organisation's departments and job roles to
// anyone who could guess an id.
Route::get('/export-department-jobroles/{subInstituteId}', [DepartmentJobRoleExportController::class, 'exportToCsv'])->middleware('api.token');

// Template API Routes
Route::resource('templates', TemplateController::class)->middleware('api.token');
Route::get('templates/{id}/versions', [TemplateController::class, 'versions'])->middleware('api.token');
Route::post('templates/{id}/restore/{version}', [TemplateController::class, 'restore'])->middleware('api.token');

Route::get('/career-journey', [CareerJourneyController::class, 'getCareerJourney'])->middleware('api.token');

// Bulk Task Import API
Route::post('bulk-task/import', [BulkTaskController::class, 'import'])->middleware('api.token');
// Path the legacy frontend posts deadline-extension requests to.
Route::post('/deadline-extension', [App\Http\Controllers\Api\TaskManagement\DeadlineExtensionController::class, 'store']);

// Nango Google Calendar OAuth API
Route::post('nango/google/check-connection', [App\Http\Controllers\NangoController::class, 'checkConnection']);
Route::post('nango/google/oauth-url', [App\Http\Controllers\NangoController::class, 'getOauthUrl']);

// Task Google Calendar Re-sync API
Route::post('task/resync-google-calendar', [App\Http\Controllers\front_desk\taskController::class, 'resyncTaskToGoogleCalendar']);

Route::post('/auth/google', [GoogleAuthController::class, 'login']);

/*
|--------------------------------------------------------------------------
| Talent Management -> Performance & Rewards Center
|--------------------------------------------------------------------------
| Token authenticated (Sanctum token as the `token` query param) and tenant
| scoped by sub_institute_id, exactly like /api/competency/* and /api/leave/*.
|
| Entirely NEW surface: this module had no routes, controllers, models or tables
| before. Nothing below touches an existing endpoint, so no current consumer is
| affected. Backed by the 11 s_performance_* tables created in
| 2026_07_30_100000_create_performance_module_tables, plus READ-ONLY reuse of
| tbluser, hrms_departments, org_designation, s_competency_assessments (job-role
| derivation) and employee_salary_structures (current CTC).
|
| NOTE: `user_id` on every route here is the CONTEXT ACTOR. The subject employee
| travels as `user_id_target` on writes and `user_id_filter` on reads.
*/

// Header: KPI cards, shared filter options, team comparison, cycle timeline.
Route::get('/performance/overview', [PerformanceOverviewController::class, 'index']);
Route::get('/performance/filters', [PerformanceOverviewController::class, 'filters']);
Route::get('/performance/team-comparison', [PerformanceOverviewController::class, 'teamComparison']);
Route::get('/performance/timeline', [PerformanceOverviewController::class, 'timeline']);

// Review cycles - the cycle selector and the Create / Launch button.
Route::get('/performance/cycles', [PerformanceCycleController::class, 'index']);
Route::post('/performance/cycles', [PerformanceCycleController::class, 'store'])->middleware('profile:admin,hr');
Route::get('/performance/cycles/{id}', [PerformanceCycleController::class, 'show'])->whereNumber('id');
Route::put('/performance/cycles/{id}', [PerformanceCycleController::class, 'update'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/performance/cycles/{id}/launch', [PerformanceCycleController::class, 'launch'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/performance/cycles/{id}/close', [PerformanceCycleController::class, 'close'])->whereNumber('id')->middleware('profile:admin,hr');
// ---- T3b begin (25 Dec 2026): the way back from `close`. A closed cycle refuses every content write (App\Services\Performance\CycleLock), so closing must be reversible: HR and administrators reopen it here.
Route::post('/performance/cycles/{id}/reopen', [PerformanceCycleController::class, 'reopen'])->whereNumber('id')->middleware('profile:admin,hr');
// ---- T3b end
Route::delete('/performance/cycles/{id}', [PerformanceCycleController::class, 'destroy'])->whereNumber('id')->middleware('profile:admin,hr');

// Employee reviews - the main table, the Review Board and the sidebar.
// Static segments are registered BEFORE /{id} so the wildcard cannot swallow them.
Route::get('/performance/reviews/board', [PerformanceReviewController::class, 'board']);
Route::post('/performance/reviews/bulk', [PerformanceReviewController::class, 'bulk'])->middleware('profile:admin,hr');
Route::get('/performance/reviews', [PerformanceReviewController::class, 'index']);
Route::get('/performance/reviews/{id}', [PerformanceReviewController::class, 'show'])->whereNumber('id');
Route::get('/performance/reviews/{id}/narrative', [PerformanceReviewController::class, 'narrative'])->whereNumber('id');
// Phase 7.4 - graph-grounded competency evidence behind the review (separate
// from narrative() above, which is ratings/goals only). GET, read-only.
Route::get('/performance/reviews/{id}/explain', [PerformanceReviewController::class, 'explain'])->whereNumber('id');
Route::put('/performance/reviews/{id}', [PerformanceReviewController::class, 'update'])->whereNumber('id');
// Moving a review to its next stage is a manager act, on the same tier as the reminder below (24 Dec 2026): `profile:admin,hr,manager` has no word for a department head and so refused one
// while the reminder and the goals admitted them (the owner decided department heads advance the reviews of THEIR team; the controller asks the team question, and a person's own review is refused there).
Route::post('/performance/reviews/{id}/advance', [PerformanceReviewController::class, 'advance'])->whereNumber('id')->middleware('subject:people_managers');
// The person a review is about sends their saved self-review to their manager (23 Dec 2026). No profile gate on purpose: the method itself answers 403 to everybody else.
Route::post('/performance/reviews/{id}/send-to-manager', [PerformanceReviewController::class, 'sendToManager'])->whereNumber('id');
// Nudging somebody is a manager act - nobody reminds themselves. Matches the
// tier on `advance` directly above.
Route::post('/performance/reviews/{id}/reminder', [PerformanceReviewController::class, 'sendReminder'])->whereNumber('id')->middleware('subject:people_managers');
Route::delete('/performance/reviews/{id}', [PerformanceReviewController::class, 'destroy'])->whereNumber('id')->middleware('profile:admin,hr');

// Comments / Notes and Attachments, both scoped to a review.
Route::get('/performance/reviews/{reviewId}/notes', [PerformanceActivityController::class, 'notes'])->whereNumber('reviewId');
Route::post('/performance/reviews/{reviewId}/notes', [PerformanceActivityController::class, 'storeNote'])->whereNumber('reviewId');
Route::put('/performance/notes/{id}', [PerformanceActivityController::class, 'updateNote'])->whereNumber('id');
Route::delete('/performance/notes/{id}', [PerformanceActivityController::class, 'destroyNote'])->whereNumber('id');

Route::get('/performance/reviews/{reviewId}/attachments', [PerformanceActivityController::class, 'attachments'])->whereNumber('reviewId');
Route::post('/performance/reviews/{reviewId}/attachments', [PerformanceActivityController::class, 'storeAttachment'])->whereNumber('reviewId');
Route::delete('/performance/attachments/{id}', [PerformanceActivityController::class, 'destroyAttachment'])->whereNumber('id');

// Goals tab (KRA / KPI / OKR).
//
// S7: store() took `user_id_target` free-form and none of the three writes had
// a gate, so any employee could create, retarget or delete a colleague's goals.
// There is no employee goals surface in the frontend, so the writes are a
// manager act; the read stays open and is scoped to the caller in the
// controller, because an employee has a legitimate view of their own goals.
Route::get('/performance/goals', [PerformanceGoalController::class, 'index']);
Route::middleware('subject:people_managers')->group(function () {
    Route::post('/performance/goals', [PerformanceGoalController::class, 'store']);
    Route::put('/performance/goals/{id}', [PerformanceGoalController::class, 'update'])->whereNumber('id');
    Route::delete('/performance/goals/{id}', [PerformanceGoalController::class, 'destroy'])->whereNumber('id');
});

// Appraisals tab.
//
// S6: `decision` with action=approve stamped approver_id with the caller's
// own id and had no gate - self-approval of a colleague's record, and of
// one's own. Every write here is HR's act; there is no legitimate employee
// write anywhere in this tab. The read stays open and is scoped to the
// caller in the controller.
Route::get('/performance/appraisals', [PerformanceAppraisalController::class, 'index']);
Route::middleware('subject:record_owners')->group(function () {
    Route::post('/performance/appraisals/bulk', [PerformanceAppraisalController::class, 'bulk']);
    Route::post('/performance/appraisals', [PerformanceAppraisalController::class, 'store']);
    Route::put('/performance/appraisals/{id}', [PerformanceAppraisalController::class, 'update'])->whereNumber('id');
    Route::put('/performance/appraisals/{id}/decision', [PerformanceAppraisalController::class, 'decision'])->whereNumber('id');
    Route::delete('/performance/appraisals/{id}', [PerformanceAppraisalController::class, 'destroy'])->whereNumber('id');
});

// Compensation tab.
//
// S6: `decision` with action=approve stamped approver_id with the caller's
// own id and had no gate - self-approval of a colleague's record, and of
// one's own. Every write here is HR's act; there is no legitimate employee
// write anywhere in this tab. The read stays open and is scoped to the
// caller in the controller.
Route::get('/performance/compensation', [PerformanceCompensationController::class, 'index']);
Route::middleware('subject:record_owners')->group(function () {
    Route::post('/performance/compensation/bulk', [PerformanceCompensationController::class, 'bulk']);
    Route::post('/performance/compensation', [PerformanceCompensationController::class, 'store']);
    Route::put('/performance/compensation/{id}', [PerformanceCompensationController::class, 'update'])->whereNumber('id');
    Route::put('/performance/compensation/{id}/decision', [PerformanceCompensationController::class, 'decision'])->whereNumber('id');
    Route::delete('/performance/compensation/{id}', [PerformanceCompensationController::class, 'destroy'])->whereNumber('id');
});

// Bonus tab.
//
// S6: `decision` with action=approve stamped approver_id with the caller's
// own id and had no gate - self-approval of a colleague's record, and of
// one's own. Every write here is HR's act; there is no legitimate employee
// write anywhere in this tab. The read stays open and is scoped to the
// caller in the controller.
Route::get('/performance/bonus', [PerformanceBonusController::class, 'index']);
Route::middleware('subject:record_owners')->group(function () {
    Route::post('/performance/bonus/bulk', [PerformanceBonusController::class, 'bulk']);
    Route::post('/performance/bonus', [PerformanceBonusController::class, 'store']);
    Route::put('/performance/bonus/{id}', [PerformanceBonusController::class, 'update'])->whereNumber('id');
    Route::put('/performance/bonus/{id}/decision', [PerformanceBonusController::class, 'decision'])->whereNumber('id');
    Route::delete('/performance/bonus/{id}', [PerformanceBonusController::class, 'destroy'])->whereNumber('id');
});

// Calibration tab.
//
// S2: `calibrate` overwrote overall_rating across an arbitrary set of reviews
// through `ratings[]`, scoped only by session and tenant - then `lock` made the
// result immutable, so a tampered grid could be sealed. Bulk, irreversible and
// ungated. A calibration meeting is HR-run end to end, including the grid read,
// which shows every participant's rating side by side.
// READS at the wider tier: a calibration grid is exactly what an auditor is
// for. WRITES at the narrower one - overwriting a set of ratings and then
// sealing them is HR's act, and S2 was that it was nobody's.
Route::middleware('subject:hr_elevated')->group(function () {
    Route::get('/performance/calibration-sessions', [PerformanceCalibrationController::class, 'index']);
    Route::get('/performance/calibration-sessions/{id}/grid', [PerformanceCalibrationController::class, 'grid'])->whereNumber('id');
});

Route::middleware('subject:record_owners')->group(function () {
    Route::post('/performance/calibration-sessions', [PerformanceCalibrationController::class, 'store']);
    Route::put('/performance/calibration-sessions/{id}/calibrate', [PerformanceCalibrationController::class, 'calibrate'])->whereNumber('id');
    Route::post('/performance/calibration-sessions/{id}/lock', [PerformanceCalibrationController::class, 'lock'])->whereNumber('id');
    Route::put('/performance/calibration-sessions/{id}', [PerformanceCalibrationController::class, 'update'])->whereNumber('id');
    Route::delete('/performance/calibration-sessions/{id}', [PerformanceCalibrationController::class, 'destroy'])->whereNumber('id');
});

// Activity Feed / Audit Trail.
Route::get('/performance/activity/filters', [PerformanceActivityController::class, 'filters']);
Route::get('/performance/activity', [PerformanceActivityController::class, 'index']);

// Saved Views (named filter presets per tab).
Route::get('/performance/saved-views', [PerformanceSavedViewController::class, 'index']);
Route::post('/performance/saved-views', [PerformanceSavedViewController::class, 'store']);
Route::put('/performance/saved-views/{id}', [PerformanceSavedViewController::class, 'update'])->whereNumber('id');
Route::delete('/performance/saved-views/{id}', [PerformanceSavedViewController::class, 'destroy'])->whereNumber('id');

/*
|--------------------------------------------------------------------------
| Talent Management -> Lifecycle (Dashboard, Onboarding, Mobility, Offboarding)
|--------------------------------------------------------------------------
| Token authenticated (Sanctum token as the `token` query param) and tenant
| scoped by sub_institute_id, exactly like /api/performance/*, /api/competency/*
| and /api/leave/*.
|
| Entirely NEW surface. None of these modules had routes, controllers, models or
| tables before: grepping the backend for onboarding-journey, mobility,
| succession, resignation or clearance returned only menu labels. Nothing below
| touches an existing endpoint, so no current consumer is affected - in
| particular /api/talent-acquisition/{kpis,funnel,dropoff,requisitions},
| /api/job-postings, /api/job-applications, /api/interview-schedules and
| /api/talent-offers are all left exactly as they were.
|
| Backed by the 9 tables created in:
|   2026_07_30_120000_create_talent_onboarding_tables
|   2026_07_30_130000_create_talent_mobility_tables
|   2026_07_30_140000_create_talent_offboarding_tables
| plus READ-ONLY reuse of talent_job_postings, talent_job_applications,
| talent_offers, talent_interview_schedules, talent_evaluation_form,
| s_performance_*, tbluser, hrms_departments and org_designation.
|
| NOTE: `user_id` on every route here is the CONTEXT ACTOR. The subject employee
| always travels as an explicit field (employee_id, owner_id, incumbent_id).
*/

// Executive dashboard - one aggregate across all five talent modules.
// The Talent Dashboard is the organisation's hiring, onboarding and exit picture (pipeline, acceptance rate, offer approvals, new hires' names): people who run recruiting and
// people who oversee it. It had no gate at all, so an Employee login got every number and the HR quick links (seen with the real Employee login, 21 Dec 2026). An employee's own
// view of their onboarding, reviews and internal jobs belongs on their own screens, not here.
Route::middleware('profile:admin,hr,recruiter,executive,auditor')->group(function () {
    Route::get('/talent/dashboard', [TalentDashboardController::class, 'index']);
    Route::get('/talent/dashboard/filters', [TalentDashboardController::class, 'filters']);
});

// "My Talent": an employee's OWN onboarding, exit and summary (owner decision of 21 Dec 2026: an Employee needs proper screens of their own, not the HR centers).
// api.token only, and deliberately NO role gate: every row is looked up by the token owner's own user id and tenant, nothing a caller sends can name another person.
Route::middleware('api.token')->prefix('me/talent')->group(function () {
    Route::get('/summary', [\App\Http\Controllers\Api\Me\MyTalentController::class, 'summary']);
    Route::get('/onboarding', [\App\Http\Controllers\Api\Me\MyTalentController::class, 'onboarding']);
    Route::post('/onboarding/tasks/{id}/complete', [\App\Http\Controllers\Api\Me\MyTalentController::class, 'completeTask'])->whereNumber('id');
    Route::get('/exit', [\App\Http\Controllers\Api\Me\MyTalentController::class, 'exit']);
    // A resignation and its withdrawal write a case and tell HR each time: five of each an hour per person is far more than anybody needs and ends a resign-and-withdraw loop
    // (cold review, 23 Dec 2026). The key is the owner of the token and the name of the limit, never the office address.
    Route::post('/exit/resign', [\App\Http\Controllers\Api\Me\MyTalentController::class, 'resign'])->middleware(\App\Http\Middleware\ThrottleByTokenOwner::class . ':exit-resign,5,60');
    Route::post('/exit/withdraw', [\App\Http\Controllers\Api\Me\MyTalentController::class, 'withdraw'])->middleware(\App\Http\Middleware\ThrottleByTokenOwner::class . ':exit-withdraw,5,60');
});

/*
 * The v1 Talent routes that stood here - onboarding journeys/tasks/documents,
 * mobility internal-jobs/requests, succession, and offboarding
 * cases/clearances/exit-interviews - were deleted in Sprint 6.
 *
 * They were a superseded generation. Every screen reads the v2 modules
 * (/api/onboarding/*, /api/mobility/*, /api/offboarding/*) instead, and the v1
 * OffboardingCaseController could not execute at all: it wrote five columns
 * that do not exist on talent_offboarding_cases.
 *
 * The block above is LIVE and deliberately kept: /talent/dashboard* (the Talent
 * Dashboard). The /talent/admin/workflows* and /talent/admin/audit-logs routes
 * that used to follow this note were removed on 25 Dec 2026: Administration keeps
 * only the Hiring team and the offer letter Templates (below), and workflows and
 * the audit trail are read in Platform Services > Workflows and the central Audit Log.
 */

// Administration > Templates: the offer letter templates of the organisation (build order item 2, 22 Dec 2026). Reading is HR_ELEVATED (administrator, HR, executive, auditor:
// auditors and executives may look); changing a template changes what candidates receive, so writing is the record owners' (administrator, HR) only.
Route::middleware('subject:hr_elevated')->group(function () {
    Route::get('/talent/admin/offer-templates', [\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'index']);
    Route::get('/talent/admin/offer-templates/placeholders', [\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'placeholders']);
    Route::get('/talent/admin/offer-templates/{id}', [\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'show'])->whereNumber('id');
});
Route::middleware('subject:record_owners')->group(function () {
    Route::post('/talent/admin/offer-templates/preview', [\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'preview']);
    Route::post('/talent/admin/offer-templates', [\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'store']);
    Route::put('/talent/admin/offer-templates/{id}', [\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'update'])->whereNumber('id');
    Route::post('/talent/admin/offer-templates/{id}/archive', [\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'archive'])->whereNumber('id');
    Route::post('/talent/admin/offer-templates/{id}/restore', [\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'restore'])->whereNumber('id');
});
/*
|--------------------------------------------------------------------------
| Talent Management -> Onboarding & Employee Lifecycle Center
|--------------------------------------------------------------------------
| Token authenticated (Sanctum token as the `token` query param) and tenant
| scoped by sub_institute_id, exactly like /api/performance/* and
| /api/competency/*.
|
| Entirely NEW surface: this module had no routes, controllers or models before.
| Nothing below touches an existing endpoint, so no current consumer is affected.
| Backed by 2026_07_31_100000_create_onboarding_module_tables, which ADOPTS the
| two orphan tables talent_onboarding_journeys / talent_onboarding_tasks (present
| in the database with 0 rows, no migration and zero code references) and adds
| talent_onboarding_journey_stages / _documents / _notes / _activity_log.
| Read-only reuse of tbluser, hrms_departments, org_designation, document_type,
| talent_offers and talent_job_applications; the ONLY write outside this module's
| own tables is tbluser.probation_period_from/to, set on an explicit probation
| decision by OnboardingProbationController.
|
| NOTE: `user_id` on every route here is the CONTEXT ACTOR, never the subject.
| The subject employee is `employee_id` on a journey and `owner_id` on a task.
*/

// This whole block had no role check at all - any logged-in user of any role
// could manage any employee's onboarding. Wrapped in the same profile:admin,hr
// gate every comparable HR-management block in this file already uses (see
// talent/hiring-team above). This is HR's own management screen (the journey
// list sheet + profile sidebar, per the comment below) - not an employee's
// self-service view, so this does not affect a regular employee's own access.
Route::middleware('profile:admin,hr')->group(function () {
    // Header: the 5 KPI cards and every dropdown on the screen.
    Route::get('/onboarding/overview', [OnboardingOverviewController::class, 'index']);
    Route::get('/onboarding/filters', [OnboardingOverviewController::class, 'filters']);

    // Journeys - the journey list sheet, the profile sidebar and "Start onboarding".
    Route::get('/onboarding/journeys', [V2OnboardingJourneyController::class, 'index']);
    Route::post('/onboarding/journeys', [V2OnboardingJourneyController::class, 'store']);
    Route::post('/onboarding/journeys/from-offer/{offerId}', [V2OnboardingJourneyController::class, 'storeFromOffer'])->whereNumber('offerId');
    Route::get('/onboarding/journeys/{id}', [V2OnboardingJourneyController::class, 'show'])->whereNumber('id');
    Route::put('/onboarding/journeys/{id}', [V2OnboardingJourneyController::class, 'update'])->whereNumber('id');
    Route::delete('/onboarding/journeys/{id}', [V2OnboardingJourneyController::class, 'destroy'])->whereNumber('id');

    // Journey stages - the "Onboarding Journey Progress" timeline.
    Route::get('/onboarding/journeys/{journeyId}/stages', [V2OnboardingJourneyController::class, 'stages'])->whereNumber('journeyId');
    Route::put('/onboarding/stages/{id}', [V2OnboardingJourneyController::class, 'updateStage'])->whereNumber('id');
    Route::post('/onboarding/stages/{id}/complete', [V2OnboardingJourneyController::class, 'completeStage'])->whereNumber('id');

    // Key Contacts card and the Lifecycle Timeline tab.
    Route::get('/onboarding/journeys/{journeyId}/contacts', [V2OnboardingJourneyController::class, 'contacts'])->whereNumber('journeyId');
    Route::get('/onboarding/journeys/{journeyId}/timeline', [V2OnboardingJourneyController::class, 'timeline'])->whereNumber('journeyId');

    // Preboarding tasks - the main table, its row actions and the Add Task sheet.
    // Static segments are registered BEFORE /{id} so the wildcard cannot swallow them.
    Route::get('/onboarding/workstreams', [V2OnboardingTaskController::class, 'workstreams']);

    /*
    | The DATA behind the five workstream cards.
    |
    | The cards above are a rollup of task counts; these carry what was actually
    | recorded - which laptop, which policy version, whose UAN. Three of the five
    | write to tables created for them; payroll writes the tbluser columns that
    | already existed, and learning only READS what LearningAssigner assigned.
    */
    Route::get('/onboarding/journeys/{journeyId}/workstream-data', [OnboardingWorkstreamController::class, 'show'])
        ->whereNumber('journeyId');
    Route::post('/onboarding/journeys/{journeyId}/assets', [OnboardingWorkstreamController::class, 'storeAsset'])
        ->whereNumber('journeyId');
    Route::post('/onboarding/assets/{assetId}/return', [OnboardingWorkstreamController::class, 'returnAsset'])
        ->whereNumber('assetId');
    Route::post('/onboarding/journeys/{journeyId}/benefits', [OnboardingWorkstreamController::class, 'storeBenefit'])
        ->whereNumber('journeyId');
    Route::post('/onboarding/journeys/{journeyId}/acknowledge-policy', [OnboardingWorkstreamController::class, 'acknowledgePolicy'])
        ->whereNumber('journeyId');
    Route::put('/onboarding/journeys/{journeyId}/payroll', [OnboardingWorkstreamController::class, 'savePayroll'])
        ->whereNumber('journeyId');
    Route::post('/onboarding/tasks/bulk', [V2OnboardingTaskController::class, 'bulk']);
    Route::get('/onboarding/tasks', [V2OnboardingTaskController::class, 'index']);
    Route::post('/onboarding/tasks', [V2OnboardingTaskController::class, 'store']);
    Route::put('/onboarding/tasks/{id}', [V2OnboardingTaskController::class, 'update'])->whereNumber('id');
    Route::post('/onboarding/tasks/{id}/complete', [V2OnboardingTaskController::class, 'complete'])->whereNumber('id');
    Route::delete('/onboarding/tasks/{id}', [V2OnboardingTaskController::class, 'destroy'])->whereNumber('id');

    // Documents card. POST accepts multipart; PUT doubles as the upload endpoint for
    // an existing request (browsers cannot send multipart PUT, so the frontend posts
    // with _method=PUT, which Laravel's method spoofing resolves).
    Route::get('/onboarding/journeys/{journeyId}/documents', [V2OnboardingDocumentController::class, 'index'])->whereNumber('journeyId');
    Route::post('/onboarding/journeys/{journeyId}/documents', [V2OnboardingDocumentController::class, 'store'])->whereNumber('journeyId');
    Route::match(['put', 'post'], '/onboarding/documents/{id}', [V2OnboardingDocumentController::class, 'update'])->whereNumber('id');
    Route::delete('/onboarding/documents/{id}', [V2OnboardingDocumentController::class, 'destroy'])->whereNumber('id');

    // Notes card.
    Route::get('/onboarding/journeys/{journeyId}/notes', [OnboardingNoteController::class, 'index'])->whereNumber('journeyId');
    Route::post('/onboarding/journeys/{journeyId}/notes', [OnboardingNoteController::class, 'store'])->whereNumber('journeyId');
    Route::put('/onboarding/notes/{id}', [OnboardingNoteController::class, 'update'])->whereNumber('id');
    Route::delete('/onboarding/notes/{id}', [OnboardingNoteController::class, 'destroy'])->whereNumber('id');

    // Probation & Confirmation tab.
    Route::get('/onboarding/probation', [OnboardingProbationController::class, 'index']);
    Route::put('/onboarding/probation/{journeyId}', [OnboardingProbationController::class, 'update'])->whereNumber('journeyId');
    Route::post('/onboarding/probation/{journeyId}/confirm', [OnboardingProbationController::class, 'confirm'])->whereNumber('journeyId');
    Route::post('/onboarding/probation/{journeyId}/extend', [OnboardingProbationController::class, 'extend'])->whereNumber('journeyId');
    Route::post('/onboarding/probation/{journeyId}/terminate', [OnboardingProbationController::class, 'terminate'])->whereNumber('journeyId');
});

/*
|--------------------------------------------------------------------------
| Talent Management -> Internal Mobility & Succession Center
|--------------------------------------------------------------------------
| Sanctum token query param authenticated and tenant scoped by sub_institute_id.
*/
/*
|--------------------------------------------------------------------------
| Internal Mobility & Succession
|--------------------------------------------------------------------------
|
| Reads are open to any authenticated member of the tenant: an internal job
| board is meant to be browsed by the people who might apply to it.
|
| WRITES ARE NOT. Until Sprint 1b this whole group carried no role gate at all,
| and two of these endpoints write the HR master:
|
|   MobilityPromotionController::completePromotionInProfile()  -> tbluser + org_designation
|   MobilityTransferController::completeTransferInProfile()    -> tbluser
|
| Both fire when a promotion or transfer is saved with status "Completed", which
| is one click on the Mobility screen. So any authenticated employee could
| rewrite a colleague's job role, designation and department. The
| recruitment block above was gated in Sprint 1; this group was missed.
*/
Route::prefix('mobility')->group(function () {
    // â”€â”€ Reads: any authenticated member of the tenant â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    Route::get('/overview', [App\Http\Controllers\Api\Mobility\MobilityOverviewController::class, 'index']);
    Route::get('/filters', [App\Http\Controllers\Api\Mobility\MobilityOverviewController::class, 'filters']);

    Route::get('/jobs', [App\Http\Controllers\Api\Mobility\MobilityJobController::class, 'index']);
    Route::get('/jobs/{id}', [App\Http\Controllers\Api\Mobility\MobilityJobController::class, 'show'])->whereNumber('id');
    /*
     * Phase 7.4 - graph-grounded "job -> required skills -> matching
     * candidates" explanation. NOT in the open-read tier above: unlike
     * browsing the job board itself, this reveals named candidates' own
     * competency gaps against the role, which is the same class of
     * per-person sensitivity /successions and /pools are gated for (S9) -
     * gated here at the SAME tier an on-behalf application needs (record
     * owners; /applications POST checks it in the controller).
     */
    Route::middleware('profile:admin,hr')->group(function () {
        Route::get('/jobs/{id}/explain', [App\Http\Controllers\Api\Mobility\MobilityJobController::class, 'explain'])->whereNumber('id');
    });
    /*
     * S10 - these three DO have a "mine" view, so they are scoped in their
     * controllers rather than gated here: an employee has a real interest in
     * their own internal application, transfer and promotion history, and
     * refusing it outright would remove a legitimate view in order to close an
     * illegitimate one. An elevated caller is not narrowed at all.
     */
    Route::get('/applications', [App\Http\Controllers\Api\Mobility\MobilityApplicationController::class, 'index']);
    // Applying to an open internal role is self-service. The controller forces
    // every caller who is not a record owner (administrator, hr_manager,
    // hr_executive) to apply as themselves; those three may still file an
    // application for a selected employee from the management view.
    Route::post('/applications', [App\Http\Controllers\Api\Mobility\MobilityApplicationController::class, 'store']);
    Route::get('/transfers', [App\Http\Controllers\Api\Mobility\MobilityTransferController::class, 'index']);
    /*
     * T2 (Talent UI rework, 25 Dec 2026): ONE transfer in full, for the drawer a row of the Transfers tab opens. The same self-scoped read tier as the list above: an elevated caller reads
     * every transfer of the organisation, everybody else only their own move, and anything else is one 404. The approval chain in the answer is for the elevated callers only.
     */
    Route::get('/transfers/{id}', [App\Http\Controllers\Api\Mobility\MobilityTransferController::class, 'show'])->whereNumber('id');
    // Phase 9, item 6 - "transfer impact on department skill coverage".
    // Doc-flagged: deterministic graph traversal only, no LLM layer. Same
    // tier as /transfers above - this reads one completed transfer's own
    // department move, not a cross-employee slate.
    Route::get('/transfers/{id}/department-skill-impact', [App\Http\Controllers\Api\Mobility\MobilityTransferController::class, 'departmentSkillImpact'])->whereNumber('id');
    Route::get('/promotions', [App\Http\Controllers\Api\Mobility\MobilityPromotionController::class, 'index']);
    // Phase 9, item 6 - "promotion readiness". Doc-flagged: deterministic
    // traversal only (the same SQL gap comparison every other readiness
    // endpoint uses), no LLM layer.
    Route::get('/promotions/{id}/readiness', [App\Http\Controllers\Api\Mobility\MobilityPromotionController::class, 'readiness'])->whereNumber('id');
    /*
     * S9 - SUCCESSION AND TALENT POOLS ARE NOT THE JOB BOARD.
     *
     * The comment opening this block is right that an internal job board is
     * meant to be browsed, and /jobs stays open for exactly that reason. It
     * never claimed to cover these three.
     *
     * A succession slate is the most sensitive list HR keeps: it says who is
     * being groomed to replace whom. Talent-pool membership is the same kind of
     * fact. Neither has a "mine" view that would make scoping the right answer
     * instead - being on a slate is information about you that you are
     * specifically not meant to have, and there is no caller column to narrow
     * by. So these are gated, not scoped.
     */
    Route::middleware('subject:hr_elevated')->group(function () {
        Route::get('/successions', [App\Http\Controllers\Api\Mobility\MobilitySuccessionController::class, 'index']);
        // Phase 7.4 - graph-grounded "who is the best successor" explanation
        // of the EXISTING nomination slate (narrated only, never re-ranked).
        // Same gate as /successions above: a succession slate is information
        // about named people that they are not meant to have (S9).
        Route::get('/successions/{criticalJobroleId}/explain', [App\Http\Controllers\Api\Mobility\MobilitySuccessionController::class, 'explain'])->whereNumber('criticalJobroleId');
        Route::get('/pools', [App\Http\Controllers\Api\Mobility\MobilityTalentPoolController::class, 'index']);
        Route::get('/pools/{id}/members', [App\Http\Controllers\Api\Mobility\MobilityTalentPoolController::class, 'members'])->whereNumber('id');
    });

    // â”€â”€ Writes: HR and administrators only â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
    // Management writes remain HR/admin-only. The self-service application
    // write is registered above and scopes a non-elevated caller to themselves.
    Route::middleware('profile:admin,hr')->group(function () {
        Route::post('/jobs', [App\Http\Controllers\Api\Mobility\MobilityJobController::class, 'store']);
        Route::put('/jobs/{id}', [App\Http\Controllers\Api\Mobility\MobilityJobController::class, 'update'])->whereNumber('id');
        Route::delete('/jobs/{id}', [App\Http\Controllers\Api\Mobility\MobilityJobController::class, 'destroy'])->whereNumber('id');

        Route::put('/applications/{id}', [App\Http\Controllers\Api\Mobility\MobilityApplicationController::class, 'update'])->whereNumber('id');

        Route::post('/transfers', [App\Http\Controllers\Api\Mobility\MobilityTransferController::class, 'store']);
        Route::put('/transfers/{id}', [App\Http\Controllers\Api\Mobility\MobilityTransferController::class, 'update'])->whereNumber('id');
        // ROUND 4. The internal sign-off talent.mobility.transfer declares,
        // for completing a transfer a platform chain has gated.
        Route::post('/transfers/{id}/completion-decision', [App\Http\Controllers\Api\Mobility\MobilityTransferController::class, 'decideTransfer'])->whereNumber('id');

        Route::post('/promotions', [App\Http\Controllers\Api\Mobility\MobilityPromotionController::class, 'store']);
        Route::put('/promotions/{id}', [App\Http\Controllers\Api\Mobility\MobilityPromotionController::class, 'update'])->whereNumber('id');

        Route::post('/successions', [App\Http\Controllers\Api\Mobility\MobilitySuccessionController::class, 'store']);
        Route::put('/successions/{id}', [App\Http\Controllers\Api\Mobility\MobilitySuccessionController::class, 'update'])->whereNumber('id');
        Route::delete('/successions/{id}', [App\Http\Controllers\Api\Mobility\MobilitySuccessionController::class, 'destroy'])->whereNumber('id');

        Route::post('/pools', [App\Http\Controllers\Api\Mobility\MobilityTalentPoolController::class, 'store']);
        Route::post('/pools/{id}/members', [App\Http\Controllers\Api\Mobility\MobilityTalentPoolController::class, 'addMember'])->whereNumber('id');
        Route::delete('/pools/{id}/members/{userId}', [App\Http\Controllers\Api\Mobility\MobilityTalentPoolController::class, 'removeMember'])->whereNumber('id')->whereNumber('userId');
    });
});

/*
 * BE-8a (talent finish run, 24 Dec 2026), D5: HR marks ONE job role of its own organisation as critical for succession, or takes the mark away. The same gate as every other write of the
 * Mobility group above (profile:admin,hr); the controller looks the role up inside the caller's organisation only.
 */
Route::middleware('profile:admin,hr')->put('/mobility/jobroles/{id}/critical', [App\Http\Controllers\Api\Mobility\MobilitySuccessionController::class, 'setCritical'])->whereNumber('id');

/*
 * BE-8b (talent finish run, 24 Dec 2026), D6: what a person was HIRED on (employment type and the CTC the offer carried), for HR only. READ ONLY. The same people who open
 * Payroll > Salary Structure (`hrit.role:admin,hr` there, `profile:admin,hr` here: administrator, hr_manager, hr_executive); the controller looks the person up inside the caller's organisation only.
 */
Route::middleware('profile:admin,hr')->get('/employees-management/{id}/hire-terms', [\App\Http\Controllers\HRMS\EmployeeHireTermsController::class, 'show'])->whereNumber('id');

/*
 * Talent round 2 (25 Dec 2026), H-B2: what ONE employee is on the hiring team, for the employee's drawer in Organization > Employee Directory. READ ONLY. The same tier as the hire terms above (`profile:admin,hr`:
 * administrator, hr_manager, hr_executive); the controller finds the person the way the directory does (this organisation, not deleted, not a group delegate) and reads the membership through
 * App\Services\Talent\HiringTeamReader, the one reader the roster on Talent > Administration uses too.
 */
Route::middleware('profile:admin,hr')->get('/employees-management/{id}/hiring-team', [\App\Http\Controllers\HRMS\EmployeeHiringTeamController::class, 'show'])->whereNumber('id');


/*
|--------------------------------------------------------------------------
| Talent Management -> Offboarding Center
|--------------------------------------------------------------------------
*/
/*
 * S4 - THIS GROUP HAD NO ROLE GATE AT ALL.
 *
 * Fourteen routes, ten of them writes: POST /cases takes a client-supplied
 * employee_id, and updateExitInterview, uploadDocument and destroy all take an
 * id straight from the route. So any authenticated employee could open an
 * involuntary-exit case against a colleague with a reason and a last working
 * day, write their exit-interview record, attach a document to their exit
 * file, or delete a live case. ResolvesOffboardingContext enforced the tenant
 * and nothing else.
 *
 * The sibling Onboarding block above was explicitly wrapped for exactly this
 * reason ("any logged-in user of any role could manage any employee's
 * onboarding"). Offboarding was missed in that pass. This is that fix.
 *
 * `subject:hr_elevated` rather than `profile:admin,hr` so that auditor and
 * executive keep READ access - an auditor exists to read the organisation and
 * change nothing, and gating them out of exit records is a different bug, not
 * this fix. The tier matches offboardingSubject()'s, so the gate and the guard
 * cannot disagree.
 *
 * Verified before gating: offboarding-center.tsx is the only consumer of
 * services/talent/offboarding.ts, and there is no self-service resignation
 * route, so no employee surface depends on these.
 */
Route::prefix('offboarding')->middleware('subject:hr_elevated')->group(function () {
    /*
     * READS at the wider tier so an auditor and an executive can see exit
     * records without being able to touch one. An auditor who cannot read
     * is not an auditor; the Onboarding precedent used profile:admin,hr and
     * would have excluded them from both.
     */
    Route::get('/overview', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'overview']);
    Route::get('/filters', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'filters']);
    Route::get('/cases', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'index']);
    Route::get('/cases/{id}', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'show'])->whereNumber('id');

    /*
     * WRITES at the narrower tier. Opening an involuntary-exit case, writing
     * somebody's exit interview, attaching a document to their exit file or
     * deleting a live case are HR's acts - not a read-only oversight role's.
     *
     * offboardingSubject() uses RECORD_OWNERS too, so the gate and the guard
     * agree: a guard narrower than its gate 403s the people the gate let in.
     */
    Route::middleware('subject:record_owners')->group(function () {
        Route::post('/cases', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'store']);
        Route::put('/cases/{id}', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'update'])->whereNumber('id');
        Route::post('/cases/{id}/status', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'updateStatus'])->whereNumber('id');
        // ROUND 4. The internal sign-off talent.offboarding.clearance declares,
        // for closing a case a platform chain has gated. Only does anything when
        // a real approval step is open for this case.
        Route::post('/cases/{id}/closure-decision', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'decideClearance'])->whereNumber('id');
        Route::post('/cases/{id}/clearance', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'updateClearance'])->whereNumber('id');
        Route::post('/cases/{id}/documents', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'updateDocuments'])->whereNumber('id');
        // The real file. The screen's upload dialog had no file input at all, so a
        // document reached 'Submitted' on a typed string - see uploadDocument().
        Route::post('/cases/{id}/documents/{docId}/upload', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'uploadDocument'])
            ->whereNumber('id')->where('docId', '[A-Za-z0-9_-]{1,40}');
        Route::post('/cases/{id}/comments', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'addComment'])->whereNumber('id');
        Route::post('/cases/{id}/exit-interview', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'updateExitInterview'])->whereNumber('id');
        Route::delete('/cases/{id}', [App\Http\Controllers\Api\Offboarding\OffboardingController::class, 'destroy'])->whereNumber('id');
    });
});



/*
|--------------------------------------------------------------------------
| Agentic AI (module m7)
|--------------------------------------------------------------------------
| Agent registry, runs and traces, tool invocations, multi-agent workflows,
| analytics and the reflection system.
|
| Token authenticated + tenant scoped through
| App\Http\Controllers\Api\Agentic\Concerns\ResolvesAgenticContext. The screens
| this serves previously talked to two public HuggingFace Spaces with neither,
| so any browser could read or delete any organisation's agents.
|
| Fixed segments are declared before the {id} routes so they are never read as
| an id, and every {id} is whereNumber.
*/
Route::prefix('agentic')->group(function () {
    // Agents
    Route::get('/agents/meta', [AgenticAgentController::class, 'meta']);
    Route::get('/agents', [AgenticAgentController::class, 'index']);
    Route::post('/agents', [AgenticAgentController::class, 'store']);
    Route::post('/agents/{id}/clone', [AgenticAgentController::class, 'clone'])->whereNumber('id');
    Route::patch('/agents/{id}/status', [AgenticAgentController::class, 'setStatus'])->whereNumber('id');
    Route::post('/agents/{id}/run', [AgenticRunController::class, 'start'])->whereNumber('id');

    // Per-tenant setup. A shared catalogue agent is connected to each
    // organisation's own sheet / workspace / key here rather than by cloning it.
    Route::get('/agents/{id}/config', [AgenticConfigController::class, 'show'])->whereNumber('id');
    Route::post('/agents/{id}/config', [AgenticConfigController::class, 'update'])->whereNumber('id');
    Route::put('/agents/{id}/config', [AgenticConfigController::class, 'update'])->whereNumber('id');
    Route::delete('/agents/{id}/config', [AgenticConfigController::class, 'destroy'])->whereNumber('id');

    Route::get('/agents/{id}', [AgenticAgentController::class, 'show'])->whereNumber('id');
    Route::put('/agents/{id}', [AgenticAgentController::class, 'update'])->whereNumber('id');
    Route::delete('/agents/{id}', [AgenticAgentController::class, 'destroy'])->whereNumber('id');

    // Runs + traces
    Route::get('/runs', [AgenticRunController::class, 'index']);
    Route::get('/runs/{id}/trace', [AgenticRunController::class, 'trace'])->whereNumber('id');
    Route::post('/runs/{id}/tasks', [AgenticRunController::class, 'addTask'])->whereNumber('id');
    Route::post('/runs/{id}/cancel', [AgenticRunController::class, 'cancel'])->whereNumber('id');
    Route::get('/runs/{id}', [AgenticRunController::class, 'show'])->whereNumber('id');
    Route::put('/runs/{id}', [AgenticRunController::class, 'update'])->whereNumber('id');
    Route::delete('/runs/{id}', [AgenticRunController::class, 'destroy'])->whereNumber('id');

    // Tools
    Route::get('/tools', [AgenticToolController::class, 'catalogue']);
    Route::get('/tools/invocations', [AgenticToolController::class, 'invocations']);
    Route::get('/tools/invocations/{id}', [AgenticToolController::class, 'showInvocation'])->whereNumber('id');
    Route::post('/tools/{tool}/invoke', [AgenticToolController::class, 'invoke']);

    // Analytics
    Route::get('/analytics/dashboard', [AgenticAnalyticsController::class, 'dashboard']);
    Route::get('/analytics/overview', [AgenticAnalyticsController::class, 'overview']);

    // Multi-agent workflows
    Route::get('/workflows', [AgenticWorkflowController::class, 'index']);
    Route::post('/workflows', [AgenticWorkflowController::class, 'store']);
    Route::post('/workflows/{id}/steps', [AgenticWorkflowController::class, 'addStep'])->whereNumber('id');
    Route::put('/workflows/{id}/steps/{stepId}', [AgenticWorkflowController::class, 'updateStep'])->whereNumber('id')->whereNumber('stepId');
    Route::delete('/workflows/{id}/steps/{stepId}', [AgenticWorkflowController::class, 'deleteStep'])->whereNumber('id')->whereNumber('stepId');
    Route::post('/workflows/{id}/run', [AgenticWorkflowController::class, 'run'])->whereNumber('id');
    Route::get('/workflows/{id}', [AgenticWorkflowController::class, 'show'])->whereNumber('id');
    Route::put('/workflows/{id}', [AgenticWorkflowController::class, 'update'])->whereNumber('id');
    Route::delete('/workflows/{id}', [AgenticWorkflowController::class, 'destroy'])->whereNumber('id');

    Route::get('/workflow-runs/{id}', [AgenticWorkflowController::class, 'showRun'])->whereNumber('id');
    Route::put('/workflow-runs/{id}/steps/{stepRunId}', [AgenticWorkflowController::class, 'updateStepRun'])->whereNumber('id')->whereNumber('stepRunId');

    // Inter-agent messages
    Route::get('/messages', [AgenticWorkflowController::class, 'messages']);
    Route::post('/messages', [AgenticWorkflowController::class, 'storeMessage']);

    // Reflection
    Route::get('/reflection', [AgenticReflectionController::class, 'index']);
    Route::post('/reflection/analyse', [AgenticReflectionController::class, 'analyse']);
    Route::put('/reflection/optimizations/{id}', [AgenticReflectionController::class, 'updateOptimization'])->whereNumber('id');
});

/*
|--------------------------------------------------------------------------
| X-06 â€” notifications and terminology
|--------------------------------------------------------------------------
| NO MIDDLEWARE GROUP, DELIBERATELY. Every method resolves the caller from
| their own token and scopes to that person's inbox, so there is no "who may
| call this" question separate from "whose rows come back" - the two are the
| same question here, and the controller is the only place that can answer it.
|
| /api/terminology is read by screen labels and report headings, not only by
| notifications. It is placed here because X-06 built it; the contract is the
| path, not the namespace behind it.
*/
Route::get('/notifications', [App\Http\Controllers\Api\Notifications\NotificationController::class, 'index']);
Route::get('/notifications/unread-count', [App\Http\Controllers\Api\Notifications\NotificationController::class, 'unreadCount']);
Route::patch('/notifications/read-all', [App\Http\Controllers\Api\Notifications\NotificationController::class, 'markAllRead']);
Route::patch('/notifications/{id}/read', [App\Http\Controllers\Api\Notifications\NotificationController::class, 'markRead'])->whereNumber('id');

Route::get('/terminology', [App\Http\Controllers\Api\Notifications\TerminologyController::class, 'index']);
Route::put('/terminology', [App\Http\Controllers\Api\Notifications\TerminologyController::class, 'update'])->middleware('profile:admin,hr');

/*
|--------------------------------------------------------------------------
| X-16 â€” reporting-line assignment
|--------------------------------------------------------------------------
| THE WRITE PATH ReportingLineValidator NEVER HAD. F-05a asked for the
| validator to be called from every write path that sets reporting_manager_id;
| there were none, which is why it sat NOT STARTED from Gate B (G-ORG-01/02).
|
| Coverage is readable by anyone authenticated - it is a health figure, not a
| secret. Writes need admin/hr: a reporting line decides whose data a manager
| can see, so assigning one is a permission change in effect.
*/
Route::get('/reporting-line/coverage', [App\Http\Controllers\Api\Org\ReportingLineController::class, 'coverage']);
// Read-only, same reasoning as coverage above - no profile restriction, the
// resolved caller's own tenant bounds what graph() can return regardless.
Route::get('/reporting-line/graph/{userId}', [App\Http\Controllers\Api\Org\ReportingLineController::class, 'graph']);
Route::post('/reporting-line/assign', [App\Http\Controllers\Api\Org\ReportingLineController::class, 'assign'])->middleware('profile:admin,hr');
Route::post('/reporting-line/bulk', [App\Http\Controllers\Api\Org\ReportingLineController::class, 'bulkAssign'])->middleware('profile:admin,hr');
Route::post('/reporting-line/department-head', [App\Http\Controllers\Api\Org\ReportingLineController::class, 'setDepartmentHead'])->middleware('profile:admin,hr');

// L-06 â€” what depends on a library row, counted BY KEY (G-LIB-09). Read-only and
// authenticated; the controller scopes the subject to the caller's organisation.
Route::get('/competency/library/dependants', [\App\Http\Controllers\Api\Competency\LibraryDependantsController::class, 'index']);

// The 9-box's second axis (G-FLOW-26). Read-only; the controller scopes to the
// caller's organisation. Elevated roles only - it shows every employee's rating.
Route::get('/competency/nine-box', [\App\Http\Controllers\Api\Competency\NineBoxController::class, 'index'])->middleware('profile:admin,hr');

// X-08(a) â€” what a seed-library import would give you, before you run it.
// Reports only; imports nothing (G-SEED-01 R5).
Route::get('/competency/seed-library/preview', [\App\Http\Controllers\Api\Competency\SeedLibraryPreviewController::class, 'index'])->middleware('profile:admin,hr');

// X-08(b) part 1 â€” bring-your-own framework, DRY RUN ONLY. Writes nothing.
// Not skillLibraryController::competencyLibraryImport, which writes flat skill
// rows; this one is KASBA-aware across all five dimensions.
Route::post('/competency/framework-import/dry-run', [\App\Http\Controllers\Api\Competency\FrameworkImportController::class, 'dryRun'])->middleware('profile:admin,hr');
Route::post('/competency/framework-import/commit', [\App\Http\Controllers\Api\Competency\FrameworkImportController::class, 'commitImport'])->middleware('profile:admin,hr');

// ADOPT â€” the write half that seed-library/preview above never had.
//
// Signup used to copy the whole catalogue into every new organisation: 98-99%
// of everything a new tenant received on live, none of it asked for. That copy
// is gone from SchoolSetupController, and this is what replaces it - the
// customer names the roles and skills they want, and only those move.
//
// Each adopted row records the catalogue id it came from, so adopting the same
// rows twice does nothing instead of duplicating them. Role-skill mappings,
// tasks and departments are NOT copied.
// BROWSE is what makes the two below reachable from the product. Both take
// catalogue ids, and nothing else in the API hands a client one: the seed-library
// preview returns counts with no rows, and jobrolecontroller selects the name
// without the id. Paged and searched - the catalogue is 3,347 roles and 5,640 skills.
Route::get('/competency/catalogue-adopt/browse', [\App\Http\Controllers\Api\Competency\CatalogueAdoptController::class, 'browse'])->middleware('profile:admin,hr');
Route::post('/competency/catalogue-adopt/preview', [\App\Http\Controllers\Api\Competency\CatalogueAdoptController::class, 'preview'])->middleware('profile:admin,hr');
Route::post('/competency/catalogue-adopt/commit', [\App\Http\Controllers\Api\Competency\CatalogueAdoptController::class, 'adopt'])->middleware('profile:admin,hr');

// â”€â”€ AI-generated capability assessment â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// GENERATE is admin/hr: it creates content for a whole job role.
// MINE and SUBMIT are api.token only - any authenticated employee may take their
// own test, and NEITHER ENDPOINT ACCEPTS A user_id, so there is no subject to
// authorise and nothing to tamper with.
Route::post('/competency/ai-assessment/generate', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'generate'])->middleware('profile:admin,hr');
// AUTHOR is the same coarse guard as GENERATE: a person writes the questions instead of the AI, nothing else about who may create a test changes.
Route::post('/competency/ai-assessment/author', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'author'])->middleware('profile:admin,hr');
Route::get('/competency/ai-assessment/mine', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'mine'])->middleware('api.token');
Route::post('/competency/ai-assessment/submit', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'submit'])->middleware('api.token');
// PUBLISH is admin/hr and deliberately separate from generate(): an LLM wrote the
// questions and a person should read them before an employee is assessed on them.
Route::post('/competency/ai-assessment/publish', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'publish'])->middleware('profile:admin,hr');
// The tenant's job roles with ids, and how many competencies each has â€” the list
// generate() needs and nothing on the frontend could previously produce.
Route::get('/competency/ai-assessment/jobroles', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'jobroles'])->middleware('profile:admin,hr');
// What one role CONTAINS - its competencies and their KASBA items - so the
// generator can offer a scope narrower than the whole role.
Route::get('/competency/ai-assessment/scope-options', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'scopeOptions'])->middleware('profile:admin,hr');

/*
 * TAKING one: START anchors the clock server-side, MY-RESULT is what the person
 * scored. Both are api.token and NEITHER TAKES A user_id, so like mine() and
 * submit() there is no subject to point at somebody else.
 */
Route::post('/competency/ai-assessment/start', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'start'])->middleware('api.token');
Route::get('/competency/ai-assessment/my-result', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'myResult'])->middleware('api.token');
// Marking is its own request so a slow model delays a SCORE, never a SUBMISSION.
Route::post('/competency/ai-assessment/attempts/{id}/mark', [\App\Http\Controllers\Api\Competency\AiAssessmentController::class, 'markMine'])->whereNumber('id')->middleware('api.token');

/*
 * REVIEWING one - every route below is about SOMEBODY ELSE, so every route
 * below is profile:admin,hr.
 *
 * `tests/{id}` is the only endpoint in the system that returns correct answers
 * and model answers. That is deliberate and it is why it is gated here: the
 * draft/publish split exists so a person reads what the model wrote, and that
 * cannot be done without seeing what it marks against.
 */
Route::get('/competency/ai-assessment/tests', [\App\Http\Controllers\Api\Competency\AssessmentReviewController::class, 'index'])->middleware('profile:admin,hr');
Route::get('/competency/ai-assessment/tests/{id}', [\App\Http\Controllers\Api\Competency\AssessmentReviewController::class, 'show'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/competency/ai-assessment/tests/{id}/assign', [\App\Http\Controllers\Api\Competency\AssessmentReviewController::class, 'assign'])->whereNumber('id')->middleware('profile:admin,hr');
Route::get('/competency/ai-assessment/attempts', [\App\Http\Controllers\Api\Competency\AssessmentReviewController::class, 'attempts'])->middleware('profile:admin,hr');
Route::get('/competency/ai-assessment/attempts/{id}/answers', [\App\Http\Controllers\Api\Competency\AssessmentReviewController::class, 'answers'])->whereNumber('id')->middleware('profile:admin,hr');
Route::post('/competency/ai-assessment/responses/{id}/score', [\App\Http\Controllers\Api\Competency\AssessmentReviewController::class, 'scoreAnswer'])->whereNumber('id')->middleware('profile:admin,hr');
Route::get('/competency/ai-assessment/proposals', [\App\Http\Controllers\Api\Competency\AssessmentReviewController::class, 'proposals'])->middleware('profile:admin,hr');
Route::post('/competency/ai-assessment/proposals/{id}/decide', [\App\Http\Controllers\Api\Competency\AssessmentReviewController::class, 'decide'])->whereNumber('id')->middleware('profile:admin,hr');

/*
 * ESO â€” HOW A JOB ROLE'S WORK IS EXECUTED.
 *
 * A job role task has been a sentence and nothing else. These five endpoints
 * add the execution model behind it: which tasks a person must do, which a
 * machine could, at what risk, and what a role's work is actually composed of.
 *
 * ALL FIVE ARE admin/hr. The composition map states what share of a role could
 * be automated - that is a workforce-planning statement about people's jobs and
 * it does not belong to every token holder. `profile:admin,hr` is the same gate
 * the Capability Library that hosts these screens already sits behind.
 *
 * `classify` calls DeepSeek and writes proposals. It NEVER writes 'Approved';
 * `review` is the only path to that, and it is the one a person walks.
 */
Route::post('/competency/task-execution/classify', [\App\Http\Controllers\Api\Competency\TaskExecutionController::class, 'classify'])->middleware('profile:admin,hr');
Route::get('/competency/task-execution', [\App\Http\Controllers\Api\Competency\TaskExecutionController::class, 'index'])->middleware('profile:admin,hr');
Route::get('/competency/task-execution/roles', [\App\Http\Controllers\Api\Competency\TaskExecutionController::class, 'roles'])->middleware('profile:admin,hr');
Route::get('/competency/task-execution/composition', [\App\Http\Controllers\Api\Competency\TaskExecutionController::class, 'composition'])->middleware('profile:admin,hr');
Route::post('/competency/task-execution/review', [\App\Http\Controllers\Api\Competency\TaskExecutionController::class, 'review'])->middleware('profile:admin,hr');

/*
 * ESO â€” the execution model itself (Â§5 of the ESO v1 document).
 *
 * task-execution above answers HOW MUCH of a role could be automated. These
 * answer HOW a task is actually done: steps, controls, inputs, evidence.
 *
 * `generate` drafts one with AI and always lands it as `Draft` / `ai-generated`.
 * Templates are shared across every tenant and are READ-ONLY through this API â€”
 * see EsoController::refuseIfNotWritable, which is the cross-tenant boundary.
 */
Route::get('/competency/eso', [\App\Http\Controllers\Api\Competency\EsoController::class, 'index'])->middleware('profile:admin,hr');
Route::post('/competency/eso', [\App\Http\Controllers\Api\Competency\EsoController::class, 'store'])->middleware('profile:admin,hr');
Route::post('/competency/eso/generate', [\App\Http\Controllers\Api\Competency\EsoController::class, 'generate'])->middleware('profile:admin,hr');
// Read-only: which model this server actually resolves to. `deepseek-chat` is an
// alias and can move without this repo changing, and live cannot be shelled into
// â€” so the configuration has to be answerable over HTTP. Never echoes the key.
// MUST stay above /competency/eso/{id}: that route is whereNumber-constrained, so
// it would not capture 'diagnostics' today, but the ordering is not left to luck.
Route::get('/competency/eso/diagnostics', [\App\Http\Controllers\Api\Competency\EsoController::class, 'diagnostics'])->middleware('profile:admin,hr');
Route::get('/competency/eso/{id}', [\App\Http\Controllers\Api\Competency\EsoController::class, 'show'])->whereNumber('id')->middleware('profile:admin,hr');
// Two formats, two readers: md carries YAML front matter for an agent to parse,
// pdf is a printable SOP for a person. Both state status and source inside the
// file, because an exported document loses the UI that would otherwise warn you.
Route::get('/competency/eso/{id}/export', [\App\Http\Controllers\Api\Competency\EsoController::class, 'export'])->whereNumber('id')->middleware('profile:admin,hr');
Route::put('/competency/eso/{id}', [\App\Http\Controllers\Api\Competency\EsoController::class, 'update'])->whereNumber('id')->middleware('profile:admin,hr');

/*
 * THE EMPLOYEE'S VIEW OF THE PROCEDURE.
 *
 * Every other ESO route is profile:admin,hr. This pair is api.token, because
 * the person who most needs the instructions is the one doing the work and they
 * are not an administrator. Access is scoped by OWNERSHIP inside the controller
 * - assignee, assigner, or admin/hr - which is the whole security story there.
 *
 * It returns the procedure WITHOUT the executability score or risk class: an
 * employee opening their own task should not be told in passing that a machine
 * could do it.
 */
Route::get('/competency/task-instructions/{taskId}', [\App\Http\Controllers\Api\Competency\TaskInstructionController::class, 'show'])->whereNumber('taskId')->middleware('api.token');
Route::get('/competency/task-instructions/{taskId}/download', [\App\Http\Controllers\Api\Competency\TaskInstructionController::class, 'download'])->whereNumber('taskId')->middleware('api.token');

/*
 * REFERENCE DOCUMENTS ON A TASK.
 *
 * Distinct from the task ATTACHMENT (task.task_attachment and its versions):
 * the attachment is the work, these are the material you need to do the work.
 *
 * api.token, not profile:admin,hr â€” the person who needs a checklist is the one
 * performing the task. Ownership is enforced inside the controller (assignee,
 * assigner, or admin/hr), and upload/delete are additionally gated to admin/hr
 * there: an employee who could attach a document to their own task could put
 * anything in front of whoever reviews it.
 */
Route::get('/task-management/tasks/{taskId}/documents', [\App\Http\Controllers\Api\TaskManagement\TaskDocumentController::class, 'index'])->whereNumber('taskId')->middleware('api.token');
Route::post('/task-management/tasks/{taskId}/documents', [\App\Http\Controllers\Api\TaskManagement\TaskDocumentController::class, 'store'])->whereNumber('taskId')->middleware('api.token');
Route::get('/task-management/tasks/{taskId}/documents/{id}/download', [\App\Http\Controllers\Api\TaskManagement\TaskDocumentController::class, 'download'])->whereNumber(['taskId', 'id'])->middleware('api.token');
Route::delete('/task-management/tasks/{taskId}/documents/{id}', [\App\Http\Controllers\Api\TaskManagement\TaskDocumentController::class, 'destroy'])->whereNumber(['taskId', 'id'])->middleware('api.token');
Route::post('/competency/eso/{id}/status', [\App\Http\Controllers\Api\Competency\EsoController::class, 'setStatus'])->whereNumber('id')->middleware('profile:admin,hr');
Route::delete('/competency/eso/{id}', [\App\Http\Controllers\Api\Competency\EsoController::class, 'destroy'])->whereNumber('id')->middleware('profile:admin,hr');

/*
 * THE COMPETENCY LIBRARY â€” real competencies behind the rich library screen.
 *
 * Same six endpoints and the same response shape the screen already consumes,
 * served from `competency` instead of `s_users_skills`. The 1,799-line screen
 * needs no change: only its service BASE moves from /skill_library to here.
 *
 * The /skill_library routes are LEFT IN PLACE. Skill management has no other
 * home, and re-pointing the menu without a replacement would orphan creation,
 * editing, import and the taxonomy editor with no error to say so.
 */
Route::prefix('competency-library')->group(function () {
    Route::get('/competency-list', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'index'])->middleware('api.token');
    /*
     * THE FIVE THE SERVICE ALREADY CALLED AND NOBODY REGISTERED.
     *
     * When library.ts moved its BASE here, six routes came with it and five did
     * not â€” so the detail drawer, Export Library, Import Competencies, Clone and
     * Archive/Restore have been 404ing on menu 34 ever since.
     *
     * Static and sub-resource paths are declared BEFORE /competency/{id} so the
     * show route does not swallow `/competency/{id}/detail`, exactly as the
     * /skill_library block above documents for the same reason.
     */
    Route::get('/competency-export', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'export'])->middleware('api.token');
    Route::post('/competency-import', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'import'])->middleware('profile:admin,hr');
    Route::get('/competency/{id}/detail', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'detail'])->whereNumber('id')->middleware('api.token');
    Route::post('/competency/{id}/clone', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'clone'])->whereNumber('id')->middleware('profile:admin,hr');
    Route::put('/competency/{id}/archive', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'archive'])->whereNumber('id')->middleware('profile:admin,hr');
    Route::get('/competency/{id}', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'show'])->whereNumber('id')->middleware('api.token');
    Route::post('/competency', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'store'])->middleware('profile:admin,hr');
    Route::put('/competency/{id}', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'update'])->whereNumber('id')->middleware('profile:admin,hr');
    Route::delete('/competency/{id}', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'destroy'])->whereNumber('id')->middleware('profile:admin,hr');

    // What L1 vs L4 means FOR THIS COMPETENCY. Sparse: a level with no row
    // inherits the organisation's generic descriptor, which the read returns
    // alongside so an editor can show what it would be overriding.
    Route::get('/competency/{id}/levels', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'levels'])->whereNumber('id')->middleware('api.token');
    // FO7 (7 Dec): writing the descriptions is the library's own edit right in Role & Permissions (constraint C1, like the skill-taxonomy writes beside it), not a fixed profile list.
    Route::put('/competency/{id}/levels', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'saveLevels'])->whereNumber('id')->middleware('capgate:/module/capability-intelligence/competency-library@edit');
    // FO7: the batched read the rating screens use ("what level N looks like" for the competencies on screen, in one call; the controller scopes it to the caller's organisation and caps the ids).
    Route::get('/level-descriptions', [\App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController::class, 'levelDescriptions'])->middleware('api.token');
});

/*
|--------------------------------------------------------------------------
| Home dashboard - HR / Admin
|--------------------------------------------------------------------------
| Sectioned rather than one aggregate: /summary is cheap and paints first,
| /workforce carries the six-month attendance scan, /signals carries the feeds.
| A slow or failing section then degrades only itself instead of blanking the
| whole page.
|
| profile:admin,hr matches EXACTLY on tbluserprofilemaster.role_key
| (administrator, hr_manager, hr_executive). The profile_id the frontend sends
| on every request comes from localStorage; it is a UI hint and is NEVER
| consulted for authorisation.
|
| The prefix is /hr from the first line so the employee dashboard can land at
| /api/dashboard/me/* beside it with no rename and no client churn.
*/
Route::prefix('dashboard')->group(function () {
    Route::prefix('hr')->middleware('profile:admin,hr')->group(function () {
        Route::get('/filters',   [\App\Http\Controllers\Api\Dashboard\HrDashboardController::class, 'filters']);
        Route::get('/summary',   [\App\Http\Controllers\Api\Dashboard\HrDashboardController::class, 'summary']);
        Route::get('/workforce', [\App\Http\Controllers\Api\Dashboard\HrDashboardController::class, 'workforce']);
        Route::get('/signals',   [\App\Http\Controllers\Api\Dashboard\HrDashboardController::class, 'signals']);
    });

    /*
    | Home dashboard - the employee's own
    |
    | GUARDED ONLY BY api.token, and that is deliberate rather than an omission.
    | These routes accept NO user_id, no employee_id and no subject of any kind:
    | the caller is resolved from the token and every query is bound to them. An
    | endpoint with no subject to name cannot be pointed at somebody else, so
    | there is nothing for a profile guard to protect. Adding one would only stop
    | employees seeing their own figures.
    |
    | The section split mirrors /hr for the same reason - /summary is cheap and
    | paints first, /signals carries the six-month attendance scan - so a slow or
    | failing section degrades only itself.
    */
    Route::prefix('me')->middleware('api.token')->group(function () {
        Route::get('/summary', [\App\Http\Controllers\Api\Dashboard\MeDashboardController::class, 'summary']);
        Route::get('/growth',  [\App\Http\Controllers\Api\Dashboard\MeDashboardController::class, 'growth']);
        Route::get('/signals', [\App\Http\Controllers\Api\Dashboard\MeDashboardController::class, 'signals']);
    });
});

/*
|--------------------------------------------------------------------------
| My HR â€” employee self-service. F-130.
|--------------------------------------------------------------------------
|
| The audit's Part D gap: an employee could not see their own payslip. Not
| "it was hard to find" â€” `monthlyPayrollPdf` lives inside routes/hrms.php's
| `hrit.role:admin,hr` group, so the only path to a payslip was through the HR
| console and an employee asking about last month's pay had to ask a person.
|
| NO ROLE GATE HERE, ON PURPOSE. These endpoints serve every authenticated
| employee, and what makes them safe is not a role â€” it is that the SUBJECT is
| always the caller. There is no `employee_id` parameter on any of them; the id
| comes from the token. A gate would be the wrong tool: the point is not that
| some roles may read a payslip, it is that everyone may read exactly one.
*/
Route::middleware('auth:sanctum')->prefix('my-hr')->group(function () {
    Route::get('/summary', [App\Http\Controllers\Api\MyHrController::class, 'summary']);
    Route::get('/payslips', [App\Http\Controllers\Api\MyHrController::class, 'payslips']);
    Route::get('/payslips/{month}/{year}/pdf', [App\Http\Controllers\Api\MyHrController::class, 'payslipPdf'])
        ->whereNumber('year');

    /*
     * F-209. The three things an employee could not get for themselves.
     *
     * Each existed only inside routes/hrms.php's `hrit.role:admin,hr` group, so
     * the only route to your own pay breakdown, your own salary certificate or
     * your own Form 16 was to ask HR to operate a screen on your behalf - and
     * in the case of Form 16 that screen threw a 500 for them too (F-210).
     *
     * They are added HERE rather than by widening that group, and the
     * difference is the whole point: widening it would let any employee read
     * any colleague's pay, because those endpoints take an employee_id. These
     * do not have one. The subject is the token's owner and there is no
     * parameter with which to name anybody else.
     */
    Route::get('/pay-breakdown', [App\Http\Controllers\Api\MyHrController::class, 'payBreakdown']);

    Route::get('/salary-certificate/{year}', [App\Http\Controllers\Api\MyHrController::class, 'salaryCertificate'])
        ->whereNumber('year');

    Route::get('/form-16/{year}', [App\Http\Controllers\Api\MyHrController::class, 'form16'])
        ->whereNumber('year');

    /*
     * Renders the figures above to a PDF and files it into the Document
     * Library, so a previous year's Form 16 is something to download rather
     * than something to regenerate on screen every time. POST because it
     * writes a document_library row, not just computes a response.
     */
    Route::post('/form-16/{year}/generate', [App\Http\Controllers\Api\MyHrController::class, 'generateForm16'])
        ->whereNumber('year');
});

/*
 * ScholarClone Signals: schools showing a reason to buy, found from tenders, LinkedIn, job boards, news and the
 * documents / links a person adds. One feed, one engine. The tenant always comes from the token.
 *
 *  - Reading the feed and marking a signal: admin, hr, manager.
 *  - Starting research and adding documents / links spend search and AI budget and handle private files: admin, hr.
 * All literal paths; none can collide with `/signals/opportunities/{id}` (whereNumber).
 */
Route::get('/signals/ingestion/connectors/oauth/{provider}/callback', [\App\Http\Controllers\Api\Signals\DataConnectorOAuthController::class, 'callback'])
    ->whereIn('provider', ['youtube', 'linkedin', 'meta', 'x', 'reddit', 'pinterest'])
    ->middleware('throttle:20,1');
// WhatsApp Business (Meta Cloud API) webhook, one address per connector. PUBLIC: no session or token; authenticated inside the controller only by the
// connector's verify token (GET) and the HMAC signature of the body made with its Meta app secret (POST). Throttled.
Route::get('/signals/webhooks/whatsapp/{id}', [\App\Http\Controllers\Api\Signals\WhatsAppWebhookController::class, 'verify'])
    ->whereNumber('id')->middleware('throttle:60,1')->name('signals.whatsapp-webhook.verify');
Route::post('/signals/webhooks/whatsapp/{id}', [\App\Http\Controllers\Api\Signals\WhatsAppWebhookController::class, 'receive'])
    ->whereNumber('id')->middleware('throttle:600,1')->name('signals.whatsapp-webhook.receive');
// Newsletter inbound (signed forwarded email), one address per connector. PUBLIC: authenticated inside the controller by the connector's token and HMAC signature.
Route::post('/signals/webhooks/newsletter/{id}/{token}', [\App\Http\Controllers\Api\Signals\NewsletterWebhookController::class, 'receive'])
    ->whereNumber('id')->where('token', '[A-Za-z0-9]{20,100}')->middleware('throttle:120,1')->name('signals.newsletter-webhook.receive');
// A scheduled AI task (Claude, GPT, DeepSeek, Gemini) delivers its finished signals here. PUBLIC: authenticated only by the connector's secret token, inside the
// controller (an unknown connector and a wrong token answer the same 401). It stores the delivery and queues the import; it never runs a model.
Route::post('/signals/ai-delivery', [\App\Http\Controllers\Api\Signals\AiDeliveryController::class, 'receive'])
    ->middleware('throttle:60,1')->name('signals.ai-delivery');
/*
 * Social publishing (Sales & Marketing > Social Posts). Screen rights come from the menu row; approving, scheduling, publishing and enabling
 * the publish permission are for administrators only.
 */
Route::prefix('social')->middleware('api.token')->group(function () {
    $social = \App\Http\Controllers\Api\Social\SocialPostController::class;
    $link = '/module/crm/marketing/social-posts';
    Route::get('accounts', [$social, 'accounts'])->middleware("platformright:{$link},view");
    Route::get('posts', [$social, 'index'])->middleware("platformright:{$link},view");
    Route::get('calendar', [$social, 'calendar'])->middleware("platformright:{$link},view");
    Route::get('posts/{id}', [$social, 'show'])->whereNumber('id')->middleware("platformright:{$link},view");
    Route::post('posts', [$social, 'store'])->middleware(["platformright:{$link},add", 'throttle:30,1,social-write']);
    Route::post('posts/{id}', [$social, 'update'])->whereNumber('id')->middleware(["platformright:{$link},edit", 'throttle:60,1,social-write']);
    Route::delete('posts/{id}', [$social, 'destroy'])->whereNumber('id')->middleware("platformright:{$link},delete");
    Route::post('posts/{id}/submit', [$social, 'submit'])->whereNumber('id')->middleware("platformright:{$link},add");
    Route::post('posts/{id}/plan', [$social, 'plan'])->whereNumber('id')->middleware(["platformright:{$link},edit", 'throttle:60,1,social-write']);
    Route::post('posts/{id}/duplicate', [$social, 'duplicate'])->whereNumber('id')->middleware(["platformright:{$link},add", 'throttle:30,1,social-write']);
    // The social agent (docs/agentic-crm/briefs/SOCIAL-AGENT-CONTRACT.md): it writes the post and makes the picture; who may publish without review is decided in code (AgentRunner::accept).
    $agent = \App\Http\Controllers\Api\Social\SocialAgentController::class;
    $agentRate = \App\Http\Middleware\ThrottleByTokenOwner::class . ':social-agent-run,5,1';
    Route::get('agent/options', [$agent, 'options'])->middleware("platformright:{$link},view");
    Route::get('agent/runs', [$agent, 'runs'])->middleware("platformright:{$link},view");
    Route::post('agent/runs', [$agent, 'createRun'])->middleware(["platformright:{$link},add", $agentRate]);
    Route::get('agent/runs/{id}', [$agent, 'showRun'])->whereNumber('id')->middleware("platformright:{$link},view");
    Route::post('agent/runs/{id}/picture', [$agent, 'redoPicture'])->whereNumber('id')->middleware(["platformright:{$link},add", $agentRate]);
    Route::post('agent/runs/{id}/accept', [$agent, 'acceptRun'])->whereNumber('id')->middleware("platformright:{$link},add");
    Route::get('agent/agents', [$agent, 'agents'])->middleware("platformright:{$link},view");
    Route::post('agent/agents', [$agent, 'createAgent'])->middleware("platformright:{$link},add");
    Route::post('agent/agents/{id}/run-now', [$agent, 'runNow'])->whereNumber('id')->middleware(["platformright:{$link},edit", $agentRate]);
    Route::post('agent/agents/{id}/status', [$agent, 'setStatus'])->whereNumber('id')->middleware("platformright:{$link},edit");
    Route::delete('agent/agents/{id}', [$agent, 'deleteAgent'])->whereNumber('id')->middleware("platformright:{$link},delete");
    Route::middleware(["platformright:{$link},view", 'profile:admin', 'throttle:30,1,social-decide'])->group(function () use ($social) {
        Route::post('posts/{id}/approve', [$social, 'approve'])->whereNumber('id');
        Route::post('posts/{id}/approve-schedule', [$social, 'approveSchedule'])->whereNumber('id');
        Route::post('posts/{id}/reject', [$social, 'reject'])->whereNumber('id');
        Route::post('posts/{id}/schedule', [$social, 'schedule'])->whereNumber('id');
        Route::post('posts/{id}/unschedule', [$social, 'unschedule'])->whereNumber('id');
        Route::post('posts/{id}/publish', [$social, 'publishNow'])->whereNumber('id');
        Route::post('posts/{id}/release', [$social, 'release'])->whereNumber('id');
        Route::post('posts/{id}/targets/{targetId}/retry', [$social, 'retry'])->whereNumber(['id', 'targetId']);
        Route::post('posts/{id}/targets/{targetId}/resolve', [$social, 'resolve'])->whereNumber(['id', 'targetId']);
    });
    // Delete, or change the words of, a post that is already on the network (docs/agentic-crm/briefs/SOCIAL-REMOTE-CONTRACT.md): an administrator who also holds the screen's own delete / edit right.
    Route::post('posts/{id}/targets/{targetId}/remove', [$social, 'removeTarget'])->whereNumber(['id', 'targetId'])
        ->middleware(["platformright:{$link},delete", 'profile:admin', 'throttle:30,1,social-decide']);
    Route::post('posts/{id}/edit-published', [$social, 'editPublished'])->whereNumber('id')
        ->middleware(["platformright:{$link},edit", 'profile:admin', 'throttle:30,1,social-decide']);
});
Route::post('/signals/ingestion/connectors/{id}/publish-oauth', [\App\Http\Controllers\Api\Signals\DataConnectorOAuthController::class, 'startPublishing'])
    ->whereNumber('id')->middleware(['api.token', 'profile:admin', 'throttle:10,1']);
Route::prefix('signals')->middleware('api.token')->group(function () {
    $opp = \App\Http\Controllers\Api\Signals\OpportunityController::class;
    $ing = \App\Http\Controllers\Api\Signals\IngestionController::class;

    // Sales & Marketing unification, Phase 2: 'view'/'edit' on /signals (Company Opportunities)
    // exactly reproduce today's admin,hr,manager tier - that tier's grant on the Phase 1 Signals
    // menu rows was built to match it precisely (see Docs/sales-marketing-merge/DECISIONS.md).
    Route::middleware(ModuleGate::signals('/signals', 'view', 'read'))->group(function () use ($opp) {
        Route::get('/product-profile', [$opp, 'showProfile']);
        Route::get('/research/status', [$opp, 'status']);
        Route::get('/providers', [\App\Http\Controllers\Api\Signals\ProviderController::class, 'show']);
        Route::get('/research/runs', [$opp, 'runs']);
        Route::get('/research/dates', [$opp, 'runDates']);
        Route::get('/research/runs/{id}', [$opp, 'showRun'])->whereNumber('id');
        Route::get('/research/runs/{id}/sources', [$opp, 'runSources'])->whereNumber('id');
        Route::get('/opportunities', [$opp, 'index']);
        Route::get('/opportunities/{id}', [$opp, 'show'])->whereNumber('id');
        Route::get('/opportunities/{id}/icp-comparison', [\App\Http\Controllers\Api\Signals\OpportunityIcpComparisonController::class, 'show'])->whereNumber('id');
        Route::get('/locations', [\App\Http\Controllers\Api\Signals\LocationController::class, 'index']);
        // The searchable Country > State / Province > City lists (full location data; cities are searched on the server). Literal paths: no clash with /locations.
        Route::get('/locations/countries', [\App\Http\Controllers\Api\Signals\LocationController::class, 'countries']);
        Route::get('/locations/states', [\App\Http\Controllers\Api\Signals\LocationController::class, 'states']);
        Route::get('/locations/cities', [\App\Http\Controllers\Api\Signals\LocationController::class, 'cities']);
        // The decisions made on a signal, newest first (the Signal Review screen's History).
        Route::get('/opportunities/{id}/reviews', [$opp, 'reviews'])->whereNumber('id');
    });
    Route::patch('/opportunities/{id}/{action}', [$opp, 'act'])->whereNumber('id')->whereIn('action', ['review', 'dismiss', 'follow-up'])
        ->middleware(ModuleGate::signals('/signals', 'edit', 'read'));
    // The Signal Review screen's strict decision (a dismissal needs a reason). Same tier as the original buttons above: nobody gains the power to decide.
    Route::post('/opportunities/{id}/decisions', [$opp, 'decide'])->whereNumber('id')
        ->middleware(ModuleGate::signals('/signals', 'edit', 'read'));
    // Assign a Market Context to a signal that has none (Unassigned / Needs Classification). Same tier as the decisions: nobody gains a new power.
    Route::post('/opportunities/{id}/context', [$opp, 'classifyContext'])->whereNumber('id')
        ->middleware(ModuleGate::signals('/signals', 'edit', 'read'));
    // Look for public contacts for a signal's organisation now (queued). Information only; same tier as the decisions above.
    Route::post('/opportunities/{id}/contacts/research', [$opp, 'researchContacts'])->whereNumber('id')->middleware('throttle:20,1')
        ->middleware(ModuleGate::signals('/signals', 'edit', 'read'));
    // A signal has two ways onward. promote-to-crm is "Convert to lead" (the Signals tier); convert-to-opportunity (S20) writes CRM records, so it needs the Signals tier AND
    // CRM Opportunities add (a NEW organization also needs Organizations add: checked in the controller).
    Route::post('/opportunities/{id}/promote-to-crm', [$opp, 'promoteToCrm'])->whereNumber('id')
        ->middleware(ModuleGate::signals('/signals', 'edit', 'read'));
    Route::get('/opportunities/{id}/convert-people', [$opp, 'convertPeople'])->whereNumber('id')
        ->middleware([ModuleGate::signals('/signals', 'edit', 'read'), 'platformright:/module/crm/sales/opportunities,add']);
    Route::post('/opportunities/{id}/convert-to-opportunity', [$opp, 'convertToOpportunity'])->whereNumber('id')
        ->middleware([ModuleGate::signals('/signals', 'edit', 'read'), 'platformright:/module/crm/sales/opportunities,add']);

    // The Outreach tab (27 Nov 2026): the companies signals found, the people found (or added by hand) at them, and DRAFTS written to them. The tab's rights row is the existing
    // `/gtm/outreach` menu row, so everyone who had Outreach keeps it; the tier is the Signals one (admin, hr, manager) unless menu rights are switched on. Nothing here sends: drafts
    // go on to the GTM Outreach endpoints, which keep their own gates (submit, approve, send). Literal paths; none can clash with /opportunities/{id}.
    Route::prefix('outreach')->group(function () {
        $out = \App\Http\Controllers\Api\Signals\SignalOutreachController::class;
        Route::middleware(ModuleGate::signals('/gtm/outreach', 'view', 'read'))->group(function () use ($out) {
            Route::get('/companies', [$out, 'companies']);
            Route::get('/companies/{id}', [$out, 'company'])->whereNumber('id');
            Route::get('/people', [$out, 'people']);
            Route::get('/people/{id}', [$out, 'person'])->whereNumber('id');
            Route::get('/people/{id}/messages', [$out, 'personMessages'])->whereNumber('id');
            // The Calls view (31 Dec 2026): the calls people booked from the e-mail button.
            Route::get('/calls', [\App\Http\Controllers\Api\Signals\SignalOutreachCallsController::class, 'index']);
        });
        Route::middleware(ModuleGate::signals('/gtm/outreach', 'add', 'read'))->group(function () use ($out) {
            Route::post('/companies', [$out, 'storeCompany'])->middleware('throttle:30,1');
            Route::post('/people', [$out, 'storePerson'])->middleware('throttle:60,1');
            // Its own counter: a big file arrives in parts (checked, then imported), and must not share a limit with every other throttled call.
            Route::post('/import', [$out, 'import'])->middleware('throttle:60,1,outreach-import');
        });
        Route::middleware(ModuleGate::signals('/gtm/outreach', 'edit', 'read'))->group(function () use ($out) {
            Route::patch('/companies/{id}', [$out, 'updateCompany'])->whereNumber('id');
            Route::patch('/people/{id}', [$out, 'updatePerson'])->whereNumber('id');
            Route::post('/people/{id}/consent', [$out, 'consent'])->whereNumber('id');
            Route::post('/assign', [$out, 'assign']);
            Route::post('/calls/{id}/cancel', [\App\Http\Controllers\Api\Signals\SignalOutreachCallsController::class, 'cancel'])->whereNumber('id')->middleware('throttle:30,1');
            Route::post('/companies/find-contacts', [$out, 'findContactsBulk'])->middleware('throttle:20,1,outreach-find-bulk');
            Route::post('/companies/{id}/find-contacts', [$out, 'findContacts'])->whereNumber('id')->middleware('throttle:20,1');
            Route::post('/companies/{id}/convert-to-lead', [$out, 'convertToLead'])->whereNumber('id')->middleware('throttle:30,1');
        });
        Route::middleware(ModuleGate::signals('/gtm/outreach', 'delete', 'read'))->group(function () use ($out) {
            Route::delete('/companies/{id}', [$out, 'destroyCompany'])->whereNumber('id');
            Route::delete('/people/{id}', [$out, 'destroyPerson'])->whereNumber('id');
        });
        // Writing a message saves a draft in the send engine, so it needs the signals tier AND the GTM Outreach add right (the same one the Outreach screen asks for).
        Route::post('/message-drafts', [$out, 'messageDrafts'])->middleware(['throttle:30,1', ModuleGate::signals('/gtm/outreach', 'add', 'read'), ModuleGate::gtm('/gtm/outreach', 'add')]);
        // The send box's E-mail (30 Dec 2026, docs/agentic-crm/briefs/OUTREACH-EMAIL-CONTRACT.md): makes or takes the outreach message, records the sender's approval of exactly that text and hands it to the
        // gated mailer, so every safeguard of the GTM engine stays in force. Needs the signals tier AND the GTM Outreach edit right (the one approving and sending use).
        Route::post('/send-email', [\App\Http\Controllers\Api\Signals\SignalOutreachSendController::class, 'email'])->middleware(['throttle:20,1', ModuleGate::signals('/gtm/outreach', 'edit', 'read'), ModuleGate::gtm('/gtm/outreach', 'edit')]);
    });

    Route::middleware(ModuleGate::signals('/signals', 'add', 'write'))->group(function () use ($opp) {
        Route::put('/product-profile', [$opp, 'saveProfile']);
        Route::post('/research/run', [$opp, 'run'])->middleware('throttle:6,1');
        // A person adds an opportunity they found themselves (no research run, no search credits). Literal path: no clash with /opportunities/{id}.
        Route::post('/opportunities/manual', [$opp, 'storeManual'])->middleware('throttle:20,1');
        Route::post('/providers/ai/test', [\App\Http\Controllers\Api\Signals\ProviderController::class, 'testAi'])->middleware('throttle:6,1');
        Route::post('/providers/search/test', [\App\Http\Controllers\Api\Signals\ProviderController::class, 'testSearch'])->middleware('throttle:6,1');
        Route::post('/locations', [\App\Http\Controllers\Api\Signals\LocationController::class, 'store']);
        // Checks one place (state belongs to country, city to state) and returns it with the catalogue's codes. Saves nothing.
        Route::post('/locations/validate', [\App\Http\Controllers\Api\Signals\LocationController::class, 'validatePlace'])->middleware('throttle:60,1');

        // Structured demand-side import (daily scan). Literal paths: no clash with /signals/{id}.
        $market = \App\Http\Controllers\Api\Signals\MarketImportController::class;
        Route::post('/market/import', [$market, 'import'])->middleware('throttle:10,1');
    });
    // scan-log/rejections sat inside the admin,hr group too (today reporting_manager cannot see
    // them). Gating by 'view' here is a deliberate, documented WIDENING once the flag is on -
    // reporting_manager already holds can_view=1 on this same /signals row for opportunities, and
    // allowed per the plan's "same or wider, never narrower" rule - not a fidelity bug.
    Route::middleware(ModuleGate::signals('/signals', 'view', 'write'))->group(function () {
        $market = \App\Http\Controllers\Api\Signals\MarketImportController::class;
        Route::get('/market/scan-log', [$market, 'scanLog']);
        Route::get('/market/rejections', [$market, 'rejections']);
    });

    // Ingestion Engine has its own Phase 1 menu row (/ingestion); today's profile:admin,hr gate
    // excludes reporting_manager entirely, but reporting_manager already holds can_view=1 (and,
    // after 2026_11_29_080400_fix_ingestion_delete_rights.php, hr_manager/hr_executive hold
    // can_delete=1) on this row from Phase 1 - so 'view'/'edit' below are the same documented,
    // deliberate widening as above, while 'add'/'delete' remain exact-fidelity with today.
    Route::middleware(ModuleGate::signals('/ingestion', 'view', 'write'))->group(function () use ($ing) {
        Route::get('/ingestion/sources', [$ing, 'index']);
        Route::get('/ingestion/findings', [$ing, 'findings']);
        Route::get('/ingestion/sources/{id}', [$ing, 'show'])->whereNumber('id');
        $connectors = \App\Http\Controllers\Api\Signals\DataConnectorController::class;
        Route::get('/ingestion/connectors', [$connectors, 'index']);
        Route::get('/ingestion/connectors/{id}/syncs/{syncId}/report', [$connectors, 'report'])->whereNumber('id')->whereNumber('syncId');
        // AI signal sources (Claude, GPT, DeepSeek, Gemini) in the same Connectors tab.
        $aiSignals = \App\Http\Controllers\Api\Signals\AiSignalConnectorController::class;
        Route::get('/ingestion/ai-signals', [$aiSignals, 'index']);
        Route::get('/ingestion/ai-signals/{provider}/deliveries', [$aiSignals, 'deliveries'])->whereIn('provider', \App\Domain\Signals\AiSignals\AiSignalProviders::keys());
        Route::get('/ingestion/ai-signals/{provider}/deliveries/{deliveryId}', [$aiSignals, 'delivery'])->whereIn('provider', \App\Domain\Signals\AiSignals\AiSignalProviders::keys())->whereNumber('deliveryId');
        Route::get('/ingestion/ai-signals/{provider}/files/{deliveryId}/preview', [$aiSignals, 'showPreview'])->whereIn('provider', \App\Domain\Signals\AiSignals\AiSignalProviders::keys())->whereNumber('deliveryId');
        // Signals Received: the common list for the LLM sources and for the social / web connectors (filters and pages on the server).
        Route::get('/ingestion/received/{workspace}', [\App\Http\Controllers\Api\Signals\SignalsReceivedController::class, 'index'])->whereIn('workspace', ['llm', 'social']);
    });
    Route::middleware(ModuleGate::signals('/ingestion', 'add', 'write'))->group(function () use ($ing) {
        Route::post('/ingestion/upload', [$ing, 'upload'])->middleware('throttle:20,1');
        Route::post('/ingestion/url', [$ing, 'url'])->middleware('throttle:20,1');
        Route::post('/ingestion/sources/{id}/analyze', [$ing, 'analyze'])->whereNumber('id')->middleware('throttle:10,1');
        $connectors = \App\Http\Controllers\Api\Signals\DataConnectorController::class;
        Route::post('/ingestion/connectors', [$connectors, 'store'])->middleware('throttle:20,1');
        Route::post('/ingestion/connectors/{id}/connect', [$connectors, 'connect'])->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/ingestion/connectors/{id}/oauth', [\App\Http\Controllers\Api\Signals\DataConnectorOAuthController::class, 'start'])->whereNumber('id')->middleware('throttle:10,1');
        Route::post('/ingestion/connectors/{id}/accounts', [\App\Http\Controllers\Api\Signals\DataConnectorOAuthController::class, 'selectAccount'])->whereNumber('id');
        Route::post('/ingestion/connectors/{id}/sync', [$connectors, 'sync'])->whereNumber('id')->middleware('throttle:10,1');
    });
    // Connector Settings: the provider application credentials, entered in the app by an administrator (encrypted per organisation; the server
    // environment keeps working as the fallback). Admin only. No response ever carries a secret.
    Route::middleware('profile:admin')->group(function () {
        // Which web search provider the organisation uses (and its SearXNG address): admin only, like the connector credentials.
        Route::put('/providers/search', [\App\Http\Controllers\Api\Signals\ProviderController::class, 'updateSearch'])->middleware('throttle:20,1,search-provider');
        $settings = \App\Http\Controllers\Api\Signals\ConnectorSettingsController::class;
        Route::get('/ingestion/connector-settings', [$settings, 'index']);
        Route::put('/ingestion/connector-settings/{provider}', [$settings, 'update'])->whereIn('provider', ['youtube', 'linkedin', 'meta', 'x', 'reddit', 'pinterest'])->middleware('throttle:20,1');
        Route::delete('/ingestion/connector-settings/{provider}', [$settings, 'destroy'])->whereIn('provider', ['youtube', 'linkedin', 'meta', 'x', 'reddit', 'pinterest'])->middleware('throttle:20,1');
        Route::post('/ingestion/connector-settings/{provider}/test', [$settings, 'test'])->whereIn('provider', ['youtube', 'linkedin', 'meta', 'x', 'reddit', 'pinterest'])->middleware('throttle:10,1');
    });
    Route::put('/ingestion/connectors/{id}', [\App\Http\Controllers\Api\Signals\DataConnectorController::class, 'update'])
        ->whereNumber('id')->middleware(ModuleGate::signals('/ingestion', 'edit', 'write'));
    Route::post('/ingestion/connectors/{id}/disconnect', [\App\Http\Controllers\Api\Signals\DataConnectorController::class, 'disconnect'])
        ->whereNumber('id')->middleware(ModuleGate::signals('/ingestion', 'edit', 'write'));
    Route::put('/ingestion/connectors/{id}/monitoring', [\App\Http\Controllers\Api\Signals\DataConnectorController::class, 'monitoring'])
        ->whereNumber('id')->middleware(ModuleGate::signals('/ingestion', 'edit', 'write'));
    Route::post('/ingestion/connectors/{id}/schedule', [\App\Http\Controllers\Api\Signals\DataConnectorController::class, 'schedule'])
        ->whereNumber('id')->middleware(ModuleGate::signals('/ingestion', 'edit', 'write'));
    Route::put('/ingestion/connectors/{id}/account', [\App\Http\Controllers\Api\Signals\DataConnectorController::class, 'configureAccount'])
        ->whereNumber('id')->middleware(ModuleGate::signals('/ingestion', 'edit', 'write'));
    Route::delete('/ingestion/connectors/{id}', [\App\Http\Controllers\Api\Signals\DataConnectorController::class, 'destroy'])
        ->whereNumber('id')->middleware(ModuleGate::signals('/ingestion', 'delete', 'write'));
    // AI signal sources: set up, rotate the secret, switch on/off, Sync, Sync All, and paste an output. Same edit gate as the other connectors.
    $aiSignalsEdit = \App\Http\Controllers\Api\Signals\AiSignalConnectorController::class;
    $aiKeys = \App\Domain\Signals\AiSignals\AiSignalProviders::keys();
    Route::middleware(ModuleGate::signals('/ingestion', 'edit', 'write'))->group(function () use ($aiSignalsEdit, $aiKeys) {
        Route::post('/ingestion/ai-signals/{provider}/files/preview', [$aiSignalsEdit, 'previewFile'])->whereIn('provider', $aiKeys)->middleware('throttle:20,1');
        Route::post('/ingestion/ai-signals/{provider}/files/{deliveryId}/import', [$aiSignalsEdit, 'confirmPreview'])->whereIn('provider', $aiKeys)->whereNumber('deliveryId')->middleware('throttle:10,1');
        Route::post('/ingestion/ai-signals/{provider}/files/{deliveryId}/cancel', [$aiSignalsEdit, 'cancelPreview'])->whereIn('provider', $aiKeys)->whereNumber('deliveryId')->middleware('throttle:20,1');
        Route::post('/ingestion/ai-signals/sync-all', [$aiSignalsEdit, 'syncAll'])->middleware('throttle:10,1');
        Route::post('/ingestion/ai-signals/{provider}/enable', [$aiSignalsEdit, 'enable'])->whereIn('provider', $aiKeys)->middleware('throttle:20,1');
        Route::post('/ingestion/ai-signals/{provider}/token', [$aiSignalsEdit, 'rotate'])->whereIn('provider', $aiKeys)->middleware('throttle:10,1');
        Route::put('/ingestion/ai-signals/{provider}', [$aiSignalsEdit, 'toggle'])->whereIn('provider', $aiKeys)->middleware('throttle:20,1');
        Route::post('/ingestion/ai-signals/{provider}/sync', [$aiSignalsEdit, 'sync'])->whereIn('provider', $aiKeys)->middleware('throttle:10,1');
        Route::post('/ingestion/ai-signals/{provider}/deliveries', [$aiSignalsEdit, 'submit'])->whereIn('provider', $aiKeys)->middleware('throttle:10,1');
        Route::post('/ingestion/ai-signals/{provider}/deliveries/{deliveryId}/retry', [$aiSignalsEdit, 'retryDelivery'])->whereIn('provider', $aiKeys)->whereNumber('deliveryId')->middleware('throttle:10,1');
    });
    Route::delete('/ingestion/sources/{id}', [$ing, 'destroy'])->whereNumber('id')->middleware(ModuleGate::signals('/ingestion', 'delete', 'write'));
    Route::patch('/ingestion/findings/{id}/{action}', [$ing, 'actOnFinding'])->whereNumber('id')->whereIn('action', ['review', 'dismiss'])
        ->middleware(ModuleGate::signals('/ingestion', 'edit', 'write'));
});

/*
 * ICP profiles: each organisation defines its own ideal customer profiles as data (templates, create, edit with
 * versioning, validate, preview, activate). ADMINISTRATORS ONLY; the tenant always comes from the token.
 * A product's discovery (Company Opportunities / Ingestion Engine) reads the ACTIVE profile whose product_line is that product's.
 */
Route::prefix('signals/icp')->middleware(['api.token', 'profile:admin'])->group(function () {
    $icp = \App\Http\Controllers\Api\Signals\IcpProfileController::class;

    // Creating a PRODUCT (an organisation's own, with a name and key). A product has no ICP of its own to create, read, save, activate or delete:
    // ICPs belong to its sub-products (an offer's Individual ICP, saved with the offer under /portfolio/offers), and a product's readiness and
    // whole-product runs are derived from them. The routes that read, saved, activated or compared a product-level ICP were removed.
    $productIcp = \App\Http\Controllers\Api\Signals\ProductIcpController::class;
    Route::post('/products', [$productIcp, 'create'])->middleware('throttle:10,1');
    Route::put('/products/{product}', [$productIcp, 'update'])->middleware('throttle:20,1');
    Route::get('/products/{product}/dependencies', [$productIcp, 'dependencies']);
    // Deleting one of the organisation's products (with safe archiving and foreign key nulling).
    Route::delete('/products/{product}', [$productIcp, 'destroy'])->middleware('throttle:10,1');

    Route::get('/templates', [$icp, 'templates']);
    Route::get('/profiles', [$icp, 'index']);
    Route::post('/profiles', [$icp, 'store'])->middleware('throttle:20,1');
    Route::post('/validate', [$icp, 'validateConfig'])->middleware('throttle:30,1');
    Route::get('/profiles/{id}', [$icp, 'show'])->whereNumber('id');
    Route::put('/profiles/{id}', [$icp, 'update'])->whereNumber('id')->middleware('throttle:30,1');
    Route::get('/profiles/{id}/preview', [$icp, 'preview'])->whereNumber('id');
    Route::patch('/profiles/{id}/status', [$icp, 'setStatus'])->whereNumber('id')->middleware('throttle:30,1');
    Route::get('/profiles/{id}/accounts', [$icp, 'accounts'])->whereNumber('id');
});

/*
 * Product Portfolio API.
 * Foundation data for Phase 1: Business Opportunity Intelligence.
 */
Route::prefix('portfolio')->middleware('api.token')->group(function () {
    $port = \App\Http\Controllers\Api\Portfolio\PortfolioController::class;

    // The products (ScholarClone, Enterprise Brain, G2G) with what is stored for each and what is missing. Read-only.
    Route::get('/products', [\App\Http\Controllers\Api\Portfolio\ProductController::class, 'index']);
    Route::get('/products/{key}', [\App\Http\Controllers\Api\Portfolio\ProductController::class, 'show']);
    Route::get('/products/{key}/dependencies', [\App\Http\Controllers\Api\Signals\ProductIcpController::class, 'dependencies']);

    // The products (ScholarClone, Enterprise Brain, G2G) with what is stored for each and what is missing. Read-only.
    Route::get('/products', [\App\Http\Controllers\Api\Portfolio\ProductController::class, 'index']);
    Route::get('/products/{key}', [\App\Http\Controllers\Api\Portfolio\ProductController::class, 'show']);
    Route::get('/products/{key}/dependencies', [\App\Http\Controllers\Api\Signals\ProductIcpController::class, 'dependencies']);

    Route::get('/taxonomy', [$port, 'taxonomy']);
    Route::get('/stats', [$port, 'stats']);
    Route::get('/offers', [$port, 'index']);
    Route::get('/offers/{id}', [$port, 'show']);

    // Readiness confirmation: administrators only (not HR), audited, never automatic. Sales &
    // Marketing unification, Phase 2's ONE deliberate PERMANENT exception (see
    // Docs/sales-marketing-merge/00-PROGRESS.md) - profile:admin stays stacked alongside the
    // new gate forever, even once the flag is on, because this rule was never meant to be
    // admin-configurable in the first place; ModuleGate's own fallback would otherwise make it
    // one once use_menu_rights flips true.
    Route::middleware(['profile:admin', ModuleGate::signals('/portfolio', 'edit', 'write')])->post('/offers/{id}/readiness', [$port, 'confirmReadiness']);
    Route::middleware(ModuleGate::signals('/portfolio', 'view', 'write'))->get('/offers/{id}/readiness-log', [$port, 'readinessLog']);

    Route::middleware(ModuleGate::signals('/portfolio', 'add', 'write'))->group(function () use ($port) {
        Route::post('/offers', [$port, 'store']);
        Route::post('/import', [$port, 'import']);
    });
    Route::put('/offers/{id}', [$port, 'update'])->middleware(ModuleGate::signals('/portfolio', 'edit', 'write'));
    Route::delete('/offers/{id}', [$port, 'destroy'])->middleware(ModuleGate::signals('/portfolio', 'delete', 'write'));
});

/*
 * Business Opportunity Intelligence & Signal Matching API.
 */
Route::prefix('signals')->middleware('api.token')->group(function () {
    $intel = \App\Http\Controllers\Api\Portfolio\OpportunityIntelligenceController::class;

    Route::get('/{id}/opportunity-matches', [$intel, 'matchSignal'])->whereNumber('id');
    Route::get('/opportunities/{id}/opportunity-matches', [$intel, 'matchOpportunity'])->whereNumber('id');
    Route::get('/ingestion/findings/{id}/opportunity-matches', [$intel, 'matchFinding'])->whereNumber('id');
    Route::get('/opportunity-matches', [$intel, 'listMatches']);
    Route::post('/matches/action', [$intel, 'actOnMatch']);
});

/*
 * GTM & Revenue workspace - /api/gtm.
 *
 * Reads: administrator + executive. Writes: administrator only. The tenant always comes
 * from the token (ResolvesApiIdentity); another organisation's record answers 404.
 * Literal paths are declared before `/{id}` and every `{id}` is whereNumber.
 */
// Reply/bounce intake: PUBLIC, authenticated only by an HMAC signature (App\Domain\Gtm\Outreach\InboundSignature).
Route::post('gtm/inbound', [\App\Http\Controllers\Api\Gtm\InboundController::class, 'webhook'])->middleware('throttle:120,1')->name('gtm.inbound');

// CRM lead reply/bounce intake: PUBLIC, HMAC-signed (X-CRM-Signature). See App\Http\Controllers\Api\Crm\InboundController.
Route::post('crm/inbound', [\App\Http\Controllers\Api\Crm\InboundController::class, 'webhook'])->middleware('throttle:120,1')->name('crm.inbound');

Route::get('gtm/unsubscribe/{contact}', \App\Http\Controllers\Api\Gtm\UnsubscribeController::class)->whereNumber('contact')->middleware(['signed', 'throttle:30,1'])->name('gtm.unsubscribe');

// "Book a call" (31 Dec 2026, docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md): PUBLIC, the token in the address is the only key (App\Domain\Gtm\Booking\BookingLinks); one answer for every bad link.
Route::prefix('gtm/booking')->middleware('throttle:booking-read')->group(function () {
    $booking = \App\Http\Controllers\Api\Gtm\BookingPublicController::class;
    Route::get('{token}', [$booking, 'show'])->where('token', '[A-Za-z0-9._-]+');
    Route::get('{token}/calendar.ics', [$booking, 'calendar'])->where('token', '[A-Za-z0-9._-]+');
    Route::post('{token}/book', [$booking, 'book'])->where('token', '[A-Za-z0-9._-]+')->middleware('throttle:booking-write');
    Route::post('{token}/cancel', [$booking, 'cancel'])->where('token', '[A-Za-z0-9._-]+')->middleware('throttle:booking-write');
});

Route::get('crm/email-unsubscribe/{type}/{id}', [\App\Http\Controllers\Api\Crm\CrmEmailController::class, 'unsubscribe'])->whereNumber('id')->middleware(['signed', 'throttle:30,1'])->name('crm.email.unsubscribe');

// Sales & Marketing gap-closure, Wave 3: public web-to-lead capture. Genuinely unauthenticated -
// the tenant comes only from `publicKey` (an unguessable per-tenant token), never from the
// request body. See App\Http\Controllers\Api\Crm\PublicLeadCaptureController's own docblock.
Route::get('public/lead-capture/{publicKey}', [\App\Http\Controllers\Api\Crm\PublicLeadCaptureController::class, 'form'])->middleware('throttle:30,1')->name('public.lead-capture.form');
Route::post('public/lead-capture/{publicKey}', [\App\Http\Controllers\Api\Crm\PublicLeadCaptureController::class, 'submit'])->middleware('throttle:10,1')->name('public.lead-capture.submit');

Route::prefix('gtm')->middleware('api.token')->group(function () {
    $acc = \App\Http\Controllers\Api\Gtm\AccountController::class;
    $ovr = \App\Http\Controllers\Api\Gtm\OverviewController::class;
    $pb = \App\Http\Controllers\Api\Gtm\PlaybookController::class;
    $ag = \App\Http\Controllers\Api\Gtm\AgentController::class;
    $dl = \App\Http\Controllers\Api\Gtm\DealController::class;
    $ou = \App\Http\Controllers\Api\Gtm\OutreachController::class;
    $dr = \App\Http\Controllers\Api\Gtm\DirectoryController::class;

    // Sales & Marketing unification, Phase 2: grouped by the Phase 1 menu row each route
    // logically belongs to, via App\Support\ModuleGate::gtm(). See routes/gtm.php's header
    // comment for why the fallback (flag off) is behaviourally identical to the original
    // two blanket profile: groups this replaced.
    Route::middleware(ModuleGate::gtm('/gtm/campaigns', 'view'))->group(function () use ($dr) {
        Route::get('/directory', [$dr, 'show']);
    });

    Route::middleware(ModuleGate::gtm('/gtm/outreach', 'view'))->group(function () use ($ou) {
        Route::get('/outreach', [$ou, 'index']);
        Route::get('/outreach/readiness', [$ou, 'readiness']);
    });
    Route::middleware(ModuleGate::gtm('/gtm/outreach', 'add'))->group(function () use ($ou) {
        Route::post('/outreach', [$ou, 'store']);
        Route::post('/outreach/from-analysis', [$ou, 'fromAnalysis']);
    });
    Route::middleware(ModuleGate::gtm('/gtm/outreach', 'edit'))->group(function () use ($ou) {
        Route::patch('/outreach/{id}', [$ou, 'update'])->whereNumber('id');
        Route::post('/outreach/{id}/submit', [$ou, 'submit'])->whereNumber('id');
        Route::post('/outreach/{id}/approve', [$ou, 'approve'])->whereNumber('id');
        Route::post('/outreach/{id}/reject', [$ou, 'reject'])->whereNumber('id');
        Route::post('/outreach/{id}/cancel', [$ou, 'cancel'])->whereNumber('id');
        Route::post('/outreach/{id}/send', [$ou, 'send'])->whereNumber('id')->middleware('throttle:30,1');
        // Direct send from the Outreach send box (Email, SMS or WhatsApp): claim the message and save its text, then record how the channel answered. Sends nothing itself.
        Route::post('/outreach/{id}/direct-start', [$ou, 'directStart'])->whereNumber('id')->middleware('throttle:60,1');
        Route::post('/outreach/{id}/direct-finish', [$ou, 'directFinish'])->whereNumber('id')->middleware('throttle:60,1');
    });

    Route::middleware(ModuleGate::gtm('/gtm/deals', 'view'))->group(function () use ($dl) {
        Route::get('/deals', [$dl, 'index']);
        Route::get('/deals/pipeline', [$dl, 'pipeline']);
        Route::get('/deals/health', [$dl, 'health']);
        Route::get('/deals/{id}', [$dl, 'show'])->whereNumber('id');
    });
    Route::post('/deals', [$dl, 'store'])->middleware(ModuleGate::gtm('/gtm/deals', 'add'));
    Route::middleware(ModuleGate::gtm('/gtm/deals', 'edit'))->group(function () use ($dl) {
        Route::patch('/deals/{id}', [$dl, 'update'])->whereNumber('id');
        Route::post('/deals/{id}/stage', [$dl, 'stage'])->whereNumber('id');
        Route::post('/deals/{id}/activities', [$dl, 'logActivity'])->whereNumber('id');
        Route::post('/deals/{id}/score', [$dl, 'score'])->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/deals/{id}/discovery', [$dl, 'discovery'])->whereNumber('id')->middleware('throttle:20,1');
    });
    Route::delete('/deals/{id}', [$dl, 'destroy'])->whereNumber('id')->middleware(ModuleGate::gtm('/gtm/deals', 'delete'));
    // Sales & Marketing unification, Phase 3: writes into CRM data (a new Organization +
    // Opportunity), so it needs edit rights on BOTH the GTM Deals screen and CRM's Sales
    // branch - stacked, not OR'd, since either side missing the right should refuse it.
    Route::post('/deals/{id}/convert-to-crm', [$dl, 'convertToCrm'])->whereNumber('id')
        ->middleware([ModuleGate::gtm('/gtm/deals', 'edit'), 'platformright:/module/crm/sales,edit']);

    Route::middleware(ModuleGate::gtm('/gtm/agents', 'view'))->group(function () use ($ag) {
        Route::get('/agents', [$ag, 'index']);
        Route::get('/agents/runs', [$ag, 'runs']);
        Route::get('/agents/runs/{id}', [$ag, 'runDetail'])->whereNumber('id');
    });
    Route::post('/agents/{slug}/run', [$ag, 'run'])->where('slug', 'gtm-[a-z-]+')->middleware([ModuleGate::gtm('/gtm/agents', 'edit'), 'throttle:10,1']);

    Route::middleware(ModuleGate::gtm('/gtm/playbooks', 'view'))->group(function () use ($pb) {
        Route::get('/playbooks', [$pb, 'index']);
        Route::get('/playbooks/{id}', [$pb, 'show'])->whereNumber('id');
    });
    Route::post('/playbooks', [$pb, 'store'])->middleware(ModuleGate::gtm('/gtm/playbooks', 'add'));
    Route::middleware(ModuleGate::gtm('/gtm/playbooks', 'edit'))->group(function () use ($pb) {
        Route::post('/playbooks/{id}/customise', [$pb, 'customise'])->whereNumber('id');
        Route::patch('/playbooks/{id}', [$pb, 'update'])->whereNumber('id');
        Route::post('/playbooks/{id}/versions/{version}/restore', [$pb, 'restore'])->whereNumber('id')->whereNumber('version');
    });
    Route::delete('/playbooks/{id}', [$pb, 'destroy'])->whereNumber('id')->middleware(ModuleGate::gtm('/gtm/playbooks', 'delete'));

    Route::middleware(ModuleGate::gtm('/gtm/command-center', 'view'))->group(function () use ($ovr) {
        Route::get('/overview', [$ovr, 'show']);
    });

    // Accounts are read-only over the API: the GTM screens that need one (Deals, Outreach, Campaigns, Agents) pick it from this list. Accounts and contacts are
    // made from CRM opportunities (OpportunityGtmSyncBridge), never from a GTM screen. The middleware ORs the `|`-separated links, so a person who holds view on any one of
    // the screens that picks from the list may read it.
    Route::middleware(ModuleGate::gtm('/gtm/deals|/gtm/outreach|/gtm/campaigns|/gtm/agents', 'view'))->group(function () use ($acc) {
        Route::get('/accounts', [$acc, 'index']);
        Route::get('/accounts/{id}', [$acc, 'show'])->whereNumber('id');
    });

    // Phase 5+ GTM routes (segments, campaigns, workflows, reports, monitoring, inbound ...).
    require __DIR__.'/gtm.php';
});

/*
 * IDMS (Intelligent Document Management System) - /api/v1.
 * Separate from the HR Document Library ('/documents', '/account/documents').
 * `trash/documents` is its own prefix so it can never collide with `documents/{id}`.
 * Identity and tenant come from the verified token inside the controller.
 */
Route::prefix('v1')->middleware(['api.token', 'throttle:120,1'])->group(function () {
    $idms = \App\Http\Controllers\Idms\IdmsDocumentController::class;

    Route::get('documents', [$idms, 'index']);
    Route::post('documents', [$idms, 'store'])->middleware('throttle:30,1');
    Route::get('documents/{id}', [$idms, 'show'])->whereNumber('id');
    Route::patch('documents/{id}', [$idms, 'update'])->whereNumber('id');
    Route::delete('documents/{id}', [$idms, 'destroy'])->whereNumber('id');
    Route::post('documents/{id}/confirm', [$idms, 'confirm'])->whereNumber('id');
    Route::post('documents/{id}/tags', [$idms, 'updateTags'])->whereNumber('id');
    Route::get('documents/{id}/preview', [$idms, 'preview'])->whereNumber('id');
    Route::get('documents/{id}/download', [$idms, 'download'])->whereNumber('id');
    Route::get('documents/{id}/versions', [$idms, 'getVersions'])->whereNumber('id');
    Route::post('documents/{id}/versions', [$idms, 'addVersion'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('documents/{id}/versions/{versionNumber}/restore', [$idms, 'restoreVersion'])->whereNumber(['id', 'versionNumber']);
    Route::get('documents/{id}/related', [$idms, 'related'])->whereNumber('id');

    Route::get('trash/documents', [$idms, 'trash']);
    Route::post('trash/documents/{id}/restore', [$idms, 'restore'])->whereNumber('id');
    Route::delete('trash/documents/{id}', [$idms, 'purge'])->whereNumber('id');

    Route::post('search/parse', [$idms, 'parseSearch']);
    Route::get('browse/tree', [$idms, 'tree']);
    Route::get('tags', [$idms, 'tags']);
    Route::get('audit', [$idms, 'audit']);
});

/*
 * CRM Marketing â€” Leads, Contacts, Organizations, Campaigns.
 *
 * Leads' menu id (201) was reactivated, not newly created
 * (database/migrations/2026_11_20_085000_*) â€” confirmed identical on both
 * the local and live connections, so `menuright:201,...` (id-based) is safe
 * below. The 3 NEW leaf rows that same migration created (Contacts,
 * Organizations, Campaigns) got their ids via plain insertGetId() and are
 * confirmed to differ per host (e.g. Contacts is 451 locally, 435 on live) â€”
 * their own routes (Phase 2/3) must use the access-link-resolving
 * `platformright:<access_link>,<action>` middleware instead of
 * `menuright:<id>,...`, never a hardcoded id.
 *
 * Tenant-scoped by sub_institute_id only (no syear) via ResolvesApiIdentity
 * inside each controller â€” token owner's own tenant wins, never the request.
 */
Route::prefix('crm')->group(function () {
    $crmLead = \App\Http\Controllers\Api\Crm\CrmLeadController::class;
    $crmLeadRouting = \App\Http\Controllers\Api\Crm\CrmLeadRoutingController::class;
    $crmLeadCapture = \App\Http\Controllers\Api\Crm\CrmLeadCaptureController::class;
    $crmPicklist = \App\Http\Controllers\Api\Crm\CrmPicklistController::class;
    $crmOrg = \App\Http\Controllers\Api\Crm\CrmOrganizationController::class;
    $crmContact = \App\Http\Controllers\Api\Crm\CrmContactController::class;

    Route::get('picklist-values', [$crmPicklist, 'index']);
    Route::get('picklist-values/admin', [$crmPicklist, 'adminIndex']);
    Route::post('picklist-values', [$crmPicklist, 'store']);
    Route::put('picklist-values/{id}', [$crmPicklist, 'update'])->whereNumber('id');

    Route::get('leads', [$crmLead, 'index'])->middleware('menuright:201,view');
    Route::get('leads/{id}', [$crmLead, 'show'])->whereNumber('id')->middleware('menuright:201,view');
    Route::post('leads', [$crmLead, 'store'])->middleware('menuright:201,add');
    Route::put('leads/{id}', [$crmLead, 'update'])->whereNumber('id')->middleware('menuright:201,edit');
    Route::delete('leads/{id}', [$crmLead, 'destroy'])->whereNumber('id')->middleware('menuright:201,delete');
    Route::post('leads/{id}/convert', [$crmLead, 'convert'])->whereNumber('id')->middleware('menuright:201,edit');
    Route::post('leads/bulk/delete', [$crmLead, 'bulkDelete'])->middleware('menuright:201,delete');
    Route::post('leads/bulk/assign', [$crmLead, 'bulkAssign'])->middleware('menuright:201,edit');
    Route::get('leads/duplicates', [$crmLead, 'duplicates'])->middleware('menuright:201,view');
    Route::post('leads/merge', [$crmLead, 'merge'])->middleware('menuright:201,delete');
    Route::get('leads/export', [$crmLead, 'export'])->middleware('menuright:201,view');
    Route::post('leads/import', [$crmLead, 'import'])->middleware('menuright:201,add');
    Route::get('leads/{id}/comments', [$crmLead, 'getComments'])->whereNumber('id')->middleware('menuright:201,view');
    Route::post('leads/{id}/comments', [$crmLead, 'addComment'])->whereNumber('id')->middleware('menuright:201,edit');
    Route::get('leads/{id}/documents', [$crmLead, 'getDocuments'])->whereNumber('id')->middleware('menuright:201,view');
    Route::post('leads/{id}/documents', [$crmLead, 'attachDocument'])->whereNumber('id')->middleware('menuright:201,edit');
    Route::get('leads/{id}/emails', [$crmLead, 'getEmails'])->whereNumber('id')->middleware('menuright:201,view');
    Route::get('leads/{id}/history', [$crmLead, 'history'])->whereNumber('id')->middleware('menuright:201,view');

    // Sales & Marketing gap-closure, Wave 2: lead scoring + round-robin assignment admin config.
    Route::get('leads/scoring-rules', [$crmLeadRouting, 'scoringRules'])->middleware('menuright:201,view');
    Route::post('leads/scoring-rules', [$crmLeadRouting, 'storeScoringRule'])->middleware('menuright:201,edit');
    Route::put('leads/scoring-rules/{id}', [$crmLeadRouting, 'updateScoringRule'])->whereNumber('id')->middleware('menuright:201,edit');
    Route::delete('leads/scoring-rules/{id}', [$crmLeadRouting, 'destroyScoringRule'])->whereNumber('id')->middleware('menuright:201,edit');
    Route::get('leads/assignment-settings', [$crmLeadRouting, 'assignmentSettings'])->middleware('menuright:201,view');
    Route::put('leads/assignment-settings', [$crmLeadRouting, 'updateAssignmentSettings'])->middleware('menuright:201,edit');
    Route::post('leads/assignment-settings/members', [$crmLeadRouting, 'addRotationMember'])->middleware('menuright:201,edit');
    Route::delete('leads/assignment-settings/members/{id}', [$crmLeadRouting, 'removeRotationMember'])->whereNumber('id')->middleware('menuright:201,edit');

    // Sales & Marketing gap-closure, Wave 3: public web-to-lead capture, admin settings side.
    Route::get('leads/capture-settings', [$crmLeadCapture, 'settings'])->middleware('menuright:201,view');
    Route::put('leads/capture-settings', [$crmLeadCapture, 'updateSettings'])->middleware('menuright:201,edit');
    Route::post('leads/capture-settings/regenerate-key', [$crmLeadCapture, 'regenerateKey'])->middleware('menuright:201,edit');

    // Organizations + Contacts: their menu ids differ per database (confirmed
    // above), so every route here uses the access-link-resolving
    // `platformright:` middleware, never `menuright:<id>`.
    $orgLink = '/module/crm/marketing/organizations';
    // Cross-linked under Support too (vtiger's own "one module, several parent
    // tabs" mechanism) - a role granted rights on EITHER menu entry can use
    // these routes, via RequirePlatformRight's real `|`-token-OR support
    // (already used elsewhere in this app, e.g. /ai/providers|/ai/models).
    $orgLinkSupport = '/module/crm/support/organizations';
    Route::get('organizations', [$crmOrg, 'index'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::get('organizations/{id}', [$crmOrg, 'show'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::get('organizations/{id}/hierarchy', [$crmOrg, 'hierarchy'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::post('organizations', [$crmOrg, 'store'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},add");
    Route::put('organizations/{id}', [$crmOrg, 'update'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},edit");
    Route::delete('organizations/{id}', [$crmOrg, 'destroy'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},delete");
    Route::post('organizations/{id}/transfer-ownership', [$crmOrg, 'transferOwnership'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},edit");
    Route::post('organizations/bulk/delete', [$crmOrg, 'bulkDelete'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},delete");
    Route::post('organizations/bulk/assign', [$crmOrg, 'bulkAssign'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},edit");
    Route::get('organizations/duplicates', [$crmOrg, 'duplicates'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::post('organizations/merge', [$crmOrg, 'merge'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},delete");
    Route::get('organizations/export', [$crmOrg, 'export'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::post('organizations/import', [$crmOrg, 'import'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},add");
    Route::get('organizations/{id}/comments', [$crmOrg, 'getComments'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::post('organizations/{id}/comments', [$crmOrg, 'addComment'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},edit");
    Route::get('organizations/{id}/documents', [$crmOrg, 'getDocuments'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::post('organizations/{id}/documents', [$crmOrg, 'attachDocument'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},edit");
    Route::get('organizations/{id}/emails', [$crmOrg, 'getEmails'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::get('organizations/{id}/history', [$crmOrg, 'history'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::get('organizations/{id}/projects', [$crmOrg, 'projects'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    // Connect / disconnect a Task Management project from the Organization's Projects tab. `options` (the picker) is declared before the write routes that carry a second id; connecting and
    // disconnecting are edits of the Organization, gated like every other write of it.
    Route::get('organizations/{id}/projects/options', [$crmOrg, 'projectOptions'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");
    Route::post('organizations/{id}/projects', [$crmOrg, 'linkProject'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},edit");
    Route::delete('organizations/{id}/projects/{projectId}', [$crmOrg, 'unlinkProject'])->whereNumber(['id', 'projectId'])->middleware("platformright:{$orgLink}|{$orgLinkSupport},edit");
    // Sales & Marketing unification, Phase 7.
    Route::get('organizations/{id}/cross-module-links', [$crmOrg, 'crossModuleLinks'])->whereNumber('id')->middleware("platformright:{$orgLink}|{$orgLinkSupport},view");

    $contactLink = '/module/crm/marketing/contacts';
    // Cross-linked under Support too - see the identical $orgLinkSupport note above.
    $contactLinkSupport = '/module/crm/support/contacts';
    Route::get('contacts', [$crmContact, 'index'])->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");
    Route::get('contacts/{id}', [$crmContact, 'show'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");
    Route::post('contacts', [$crmContact, 'store'])->middleware("platformright:{$contactLink}|{$contactLinkSupport},add");
    Route::put('contacts/{id}', [$crmContact, 'update'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},edit");
    Route::delete('contacts/{id}', [$crmContact, 'destroy'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},delete");
    Route::post('contacts/{id}/transfer-ownership', [$crmContact, 'transferOwnership'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},edit");
    Route::post('contacts/bulk/delete', [$crmContact, 'bulkDelete'])->middleware("platformright:{$contactLink}|{$contactLinkSupport},delete");
    Route::post('contacts/bulk/assign', [$crmContact, 'bulkAssign'])->middleware("platformright:{$contactLink}|{$contactLinkSupport},edit");
    Route::get('contacts/duplicates', [$crmContact, 'duplicates'])->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");
    Route::post('contacts/merge', [$crmContact, 'merge'])->middleware("platformright:{$contactLink}|{$contactLinkSupport},delete");
    Route::get('contacts/export', [$crmContact, 'export'])->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");
    Route::post('contacts/import', [$crmContact, 'import'])->middleware("platformright:{$contactLink}|{$contactLinkSupport},add");
    Route::get('contacts/{id}/comments', [$crmContact, 'getComments'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");
    Route::post('contacts/{id}/comments', [$crmContact, 'addComment'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},edit");
    Route::get('contacts/{id}/documents', [$crmContact, 'getDocuments'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");
    Route::post('contacts/{id}/documents', [$crmContact, 'attachDocument'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},edit");
    Route::get('contacts/{id}/emails', [$crmContact, 'getEmails'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");
    Route::get('contacts/{id}/history', [$crmContact, 'history'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");
    // S18: a company's primary contact (the star), and everything a person is on.
    Route::post('contacts/{id}/primary', [$crmContact, 'setPrimary'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},edit");
    Route::delete('contacts/{id}/primary', [$crmContact, 'clearPrimary'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},edit");
    Route::get('contacts/{id}/deals', [$crmContact, 'deals'])->whereNumber('id')->middleware("platformright:{$contactLink}|{$contactLinkSupport},view");

    $crmCampaign = \App\Http\Controllers\Api\Crm\CrmCampaignController::class;
    $campaignLink = '/module/crm/marketing/campaigns';
    Route::get('campaigns', [$crmCampaign, 'index'])->middleware("platformright:{$campaignLink},view");
    Route::get('campaigns/{id}', [$crmCampaign, 'show'])->whereNumber('id')->middleware("platformright:{$campaignLink},view");
    Route::post('campaigns', [$crmCampaign, 'store'])->middleware("platformright:{$campaignLink},add");
    Route::put('campaigns/{id}', [$crmCampaign, 'update'])->whereNumber('id')->middleware("platformright:{$campaignLink},edit");
    Route::delete('campaigns/{id}', [$crmCampaign, 'destroy'])->whereNumber('id')->middleware("platformright:{$campaignLink},delete");
    Route::get('campaigns/{id}/targets', [$crmCampaign, 'getTargets'])->whereNumber('id')->middleware("platformright:{$campaignLink},view");
    Route::post('campaigns/{id}/targets', [$crmCampaign, 'addTarget'])->whereNumber('id')->middleware("platformright:{$campaignLink},edit");
    Route::post('campaigns/{id}/targets/bulk', [$crmCampaign, 'bulkAddFromSearch'])->whereNumber('id')->middleware("platformright:{$campaignLink},edit");
    Route::delete('campaigns/{id}/targets/{targetRowId}', [$crmCampaign, 'removeTarget'])->whereNumber(['id', 'targetRowId'])->middleware("platformright:{$campaignLink},edit");
    Route::put('campaigns/{id}/targets/{targetRowId}', [$crmCampaign, 'updateTargetStatus'])->whereNumber(['id', 'targetRowId'])->middleware("platformright:{$campaignLink},edit");
    // Sales & Marketing gap-closure, Wave 5: list-based/campaign email sending.
    Route::get('campaigns/{id}/send-summary', [$crmCampaign, 'sendSummary'])->whereNumber('id')->middleware("platformright:{$campaignLink},view");
    Route::post('campaigns/{id}/send', [$crmCampaign, 'send'])->whereNumber('id')->middleware("platformright:{$campaignLink},edit");
    Route::post('campaigns/bulk/delete', [$crmCampaign, 'bulkDelete'])->middleware("platformright:{$campaignLink},delete");
    Route::post('campaigns/bulk/assign', [$crmCampaign, 'bulkAssign'])->middleware("platformright:{$campaignLink},edit");
    Route::get('campaigns/export', [$crmCampaign, 'export'])->middleware("platformright:{$campaignLink},view");
    Route::post('campaigns/import', [$crmCampaign, 'import'])->middleware("platformright:{$campaignLink},add");
    Route::get('campaigns/{id}/history', [$crmCampaign, 'history'])->whereNumber('id')->middleware("platformright:{$campaignLink},view");
    // Phase 1 CRM Automation: per-target touchpoint event recording.
    Route::post('campaigns/{id}/targets/{targetRowId}/events', [$crmCampaign, 'recordTargetEvent'])->whereNumber(['id', 'targetRowId'])->middleware("platformright:{$campaignLink},edit");

    // The outreach approval queue (a ledger nothing sent from, with no screen that created a row) was retired on 27 Nov 2026 with the Outreach merge into Market Signals:
    // approving and sending live on the GTM Outreach endpoints (gtm/outreach/*), behind the gate. The table stays (the merge registries and the contact merge read it).

    // Phase 2 CRM Automation: signal inbox + topics.
    $crmSignal = \App\Http\Controllers\Api\Crm\CrmSignalInboxController::class;
    $signalLink = '/module/crm/signals';
    Route::get('signal-inbox', [$crmSignal, 'index'])->middleware("platformright:{$signalLink},view");
    Route::post('signal-inbox/ingest', [$crmSignal, 'ingest'])->middleware("platformright:{$signalLink},add");
    Route::get('signal-inbox/{id}', [$crmSignal, 'show'])->whereNumber('id')->middleware("platformright:{$signalLink},view");
    Route::post('signal-inbox/{id}/review', [$crmSignal, 'review'])->whereNumber('id')->middleware("platformright:{$signalLink},edit");
    Route::post('signal-inbox/{id}/assign', [$crmSignal, 'assign'])->whereNumber('id')->middleware("platformright:{$signalLink},edit");
    Route::post('signal-inbox/{id}/promote', [$crmSignal, 'promote'])->whereNumber('id')->middleware("platformright:{$signalLink},edit");
    Route::get('signal-topics', [$crmSignal, 'topics'])->middleware("platformright:{$signalLink},view");
    Route::post('signal-topics', [$crmSignal, 'storeTopic'])->middleware("platformright:{$signalLink},add");

    // Phase 3 CRM Automation: Knowledge Graph â€” entity relationships, knowledge sources, Account 360.
    $crmKg = \App\Http\Controllers\Api\Crm\CrmKnowledgeGraphController::class;
    $kgLink = '/module/crm/signals';
    Route::get('account360/{id}', [$crmKg, 'account360'])->whereNumber('id')->middleware("platformright:{$kgLink},view");
    Route::get('entity-relationships', [$crmKg, 'relationships'])->middleware("platformright:{$kgLink},view");
    Route::post('entity-relationships', [$crmKg, 'storeRelationship'])->middleware("platformright:{$kgLink},add");
    Route::delete('entity-relationships/{id}', [$crmKg, 'deleteRelationship'])->whereNumber('id')->middleware("platformright:{$kgLink},delete");
    Route::get('knowledge-sources', [$crmKg, 'knowledgeSources'])->middleware("platformright:{$kgLink},view");
    Route::post('knowledge-sources', [$crmKg, 'storeKnowledgeSource'])->middleware("platformright:{$kgLink},add");

    // Phase 4 CRM Automation: AI agent runs. (The "automation rules" screen that used to sit here saved rows nothing ever executed; it was
    // merged into Platform Services -> Workflows, which runs on the GTM workflow engine: /api/gtm/workflows.)
    $crmAgent  = \App\Http\Controllers\Api\Crm\CrmAgentController::class;
    $agentLink = '/module/crm/marketing/campaigns';
    Route::post('crm-agents/prospecting', [$crmAgent, 'runProspecting'])->middleware("platformright:{$agentLink},edit");
    Route::post('crm-agents/outreach', [$crmAgent, 'runOutreach'])->middleware("platformright:{$agentLink},edit");
    Route::post('crm-agents/deal-coach', [$crmAgent, 'runDealCoach'])->middleware("platformright:{$agentLink},edit");
    Route::get('crm-agents/runs', [$crmAgent, 'getRuns'])->middleware("platformright:{$agentLink},view");
    Route::get('crm-agents/runs/{id}', [$crmAgent, 'getRun'])->whereNumber('id')->middleware("platformright:{$agentLink},view");
    Route::post('crm-agents/runs/{id}/cancel', [$crmAgent, 'cancelRun'])->whereNumber('id')->middleware("platformright:{$agentLink},edit");
        // CRM AI Chat
        Route::post('ai-chat', [$crmAgent, 'aiChat'])->middleware("platformright:{$agentLink},view");

    // Tax Rates: index() is intentionally ungated (same precedent as
    // picklist-values' own index()) - any authenticated caller can read the
    // active list to populate a dropdown; only admin-managed writes check
    // the Quotes right internally (see CrmTaxRateController::canEdit()).
    $crmTaxRate = \App\Http\Controllers\Api\Crm\CrmTaxRateController::class;
    Route::get('tax-rates', [$crmTaxRate, 'index']);
    Route::get('tax-rates/admin', [$crmTaxRate, 'adminIndex']);
    Route::post('tax-rates', [$crmTaxRate, 'store']);
    Route::put('tax-rates/{id}', [$crmTaxRate, 'update'])->whereNumber('id');

    $crmOpportunity = \App\Http\Controllers\Api\Crm\CrmOpportunityController::class;
    $oppLink = '/module/crm/sales/opportunities';
    Route::get('opportunities', [$crmOpportunity, 'index'])->middleware("platformright:{$oppLink},view");
    Route::get('opportunities/pipeline', [$crmOpportunity, 'pipeline'])->middleware("platformright:{$oppLink},view");
    Route::get('opportunities/export', [$crmOpportunity, 'export'])->middleware("platformright:{$oppLink},view");
    // Slice 11: the daily record of the pipeline per owner, read only. A literal path, so it can never be taken for an opportunity id.
    Route::get('opportunities/forecast-snapshots', [\App\Http\Controllers\Api\Crm\CrmForecastSnapshotController::class, 'index'])->middleware("platformright:{$oppLink},view");
    Route::get('opportunities/{id}', [$crmOpportunity, 'show'])->whereNumber('id')->middleware("platformright:{$oppLink},view");
    Route::post('opportunities', [$crmOpportunity, 'store'])->middleware("platformright:{$oppLink},add");
    Route::put('opportunities/{id}', [$crmOpportunity, 'update'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");
    Route::put('opportunities/{id}/stage', [$crmOpportunity, 'changeStage'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");
    Route::get('opportunities/{id}/stage-history', [$crmOpportunity, 'stageHistory'])->whereNumber('id')->middleware("platformright:{$oppLink},view");
    Route::delete('opportunities/{id}', [$crmOpportunity, 'destroy'])->whereNumber('id')->middleware("platformright:{$oppLink},delete");
    Route::get('opportunities/{id}/contacts', [$crmOpportunity, 'contacts'])->whereNumber('id')->middleware("platformright:{$oppLink},view");
    Route::post('opportunities/{id}/contacts', [$crmOpportunity, 'addContact'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");
    Route::delete('opportunities/{id}/contacts/{rowId}', [$crmOpportunity, 'removeContact'])->whereNumber(['id', 'rowId'])->middleware("platformright:{$oppLink},edit");
    Route::get('opportunities/{id}/products', [$crmOpportunity, 'products'])->whereNumber('id')->middleware("platformright:{$oppLink},view");
    Route::post('opportunities/{id}/products', [$crmOpportunity, 'addProduct'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");
    Route::delete('opportunities/{id}/products/{rowId}', [$crmOpportunity, 'removeProduct'])->whereNumber(['id', 'rowId'])->middleware("platformright:{$oppLink},edit");
    Route::post('opportunities/bulk/delete', [$crmOpportunity, 'bulkDelete'])->middleware("platformright:{$oppLink},delete");
    Route::post('opportunities/bulk/assign', [$crmOpportunity, 'bulkAssign'])->middleware("platformright:{$oppLink},edit");
    Route::post('opportunities/import', [$crmOpportunity, 'import'])->middleware("platformright:{$oppLink},add");
    Route::get('opportunities/{id}/comments', [$crmOpportunity, 'getComments'])->whereNumber('id')->middleware("platformright:{$oppLink},view");
    Route::post('opportunities/{id}/comments', [$crmOpportunity, 'addComment'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");
    Route::get('opportunities/{id}/documents', [$crmOpportunity, 'getDocuments'])->whereNumber('id')->middleware("platformright:{$oppLink},view");
    Route::post('opportunities/{id}/documents', [$crmOpportunity, 'attachDocument'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");
    Route::get('opportunities/{id}/emails', [$crmOpportunity, 'getEmails'])->whereNumber('id')->middleware("platformright:{$oppLink},view");
    Route::get('opportunities/{id}/projects', [$crmOpportunity, 'projects'])->whereNumber('id')->middleware("platformright:{$oppLink},view");

    // Connect / disconnect a Task Management project from the Opportunity's Products & Projects tab (the mirror of the Organization's three routes). `options` (the picker) is declared before the
    // write routes that carry a second id; connecting and disconnecting are edits of the Opportunity, gated like every other write of it.
    Route::get('opportunities/{id}/projects/options', [$crmOpportunity, 'projectOptions'])->whereNumber('id')->middleware("platformright:{$oppLink},view");
    Route::post('opportunities/{id}/projects', [$crmOpportunity, 'linkProject'])->whereNumber('id')->middleware("platformright:{$oppLink},edit");
    Route::delete('opportunities/{id}/projects/{projectId}', [$crmOpportunity, 'unlinkProject'])->whereNumber(['id', 'projectId'])->middleware("platformright:{$oppLink},edit");

    $crmQuote = \App\Http\Controllers\Api\Crm\CrmQuoteController::class;
    $quoteLink = '/module/crm/sales/quotes';
    Route::get('quotes', [$crmQuote, 'index'])->middleware("platformright:{$quoteLink},view");
    Route::get('quotes/export', [$crmQuote, 'export'])->middleware("platformright:{$quoteLink},view");
    Route::get('quotes/{id}', [$crmQuote, 'show'])->whereNumber('id')->middleware("platformright:{$quoteLink},view");
    Route::post('quotes', [$crmQuote, 'store'])->middleware("platformright:{$quoteLink},add");
    Route::put('quotes/{id}', [$crmQuote, 'update'])->whereNumber('id')->middleware("platformright:{$quoteLink},edit");
    Route::delete('quotes/{id}', [$crmQuote, 'destroy'])->whereNumber('id')->middleware("platformright:{$quoteLink},delete");
    Route::get('quotes/{id}/line-items', [$crmQuote, 'getLineItems'])->whereNumber('id')->middleware("platformright:{$quoteLink},view");
    Route::put('quotes/{id}/line-items', [$crmQuote, 'saveLineItems'])->whereNumber('id')->middleware("platformright:{$quoteLink},edit");
    Route::get('quotes/{id}/pdf', [$crmQuote, 'pdf'])->whereNumber('id')->middleware("platformright:{$quoteLink},view");
    Route::get('quotes/{id}/stage-history', [$crmQuote, 'stageHistory'])->whereNumber('id')->middleware("platformright:{$quoteLink},view");
    Route::post('quotes/bulk/delete', [$crmQuote, 'bulkDelete'])->middleware("platformright:{$quoteLink},delete");
    Route::post('quotes/bulk/assign', [$crmQuote, 'bulkAssign'])->middleware("platformright:{$quoteLink},edit");
    Route::post('quotes/import', [$crmQuote, 'import'])->middleware("platformright:{$quoteLink},add");
    Route::get('quotes/{id}/history', [$crmQuote, 'history'])->whereNumber('id')->middleware("platformright:{$quoteLink},view");

    $crmSalesOrder = \App\Http\Controllers\Api\Crm\CrmSalesOrderController::class;
    $soLink = '/module/crm/sales/sales-orders';
    Route::get('sales-orders', [$crmSalesOrder, 'index'])->middleware("platformright:{$soLink},view");
    Route::get('sales-orders/export', [$crmSalesOrder, 'export'])->middleware("platformright:{$soLink},view");
    Route::get('sales-orders/{id}', [$crmSalesOrder, 'show'])->whereNumber('id')->middleware("platformright:{$soLink},view");
    Route::post('sales-orders', [$crmSalesOrder, 'store'])->middleware("platformright:{$soLink},add");
    Route::post('sales-orders/from-quote/{quoteId}', [$crmSalesOrder, 'fromQuote'])->whereNumber('quoteId')->middleware("platformright:{$soLink},add");
    Route::put('sales-orders/{id}', [$crmSalesOrder, 'update'])->whereNumber('id')->middleware("platformright:{$soLink},edit");
    Route::put('sales-orders/{id}/stage', [$crmSalesOrder, 'changeStage'])->whereNumber('id')->middleware("platformright:{$soLink},edit");
    Route::get('sales-orders/{id}/stage-history', [$crmSalesOrder, 'stageHistory'])->whereNumber('id')->middleware("platformright:{$soLink},view");
    Route::get('sales-orders/{id}/line-items', [$crmSalesOrder, 'getLineItems'])->whereNumber('id')->middleware("platformright:{$soLink},view");
    Route::put('sales-orders/{id}/line-items', [$crmSalesOrder, 'saveLineItems'])->whereNumber('id')->middleware("platformright:{$soLink},edit");
    Route::delete('sales-orders/{id}', [$crmSalesOrder, 'destroy'])->whereNumber('id')->middleware("platformright:{$soLink},delete");
    Route::post('sales-orders/bulk/delete', [$crmSalesOrder, 'bulkDelete'])->middleware("platformright:{$soLink},delete");
    Route::post('sales-orders/bulk/assign', [$crmSalesOrder, 'bulkAssign'])->middleware("platformright:{$soLink},edit");
    Route::post('sales-orders/import', [$crmSalesOrder, 'import'])->middleware("platformright:{$soLink},add");
    Route::get('sales-orders/{id}/history', [$crmSalesOrder, 'history'])->whereNumber('id')->middleware("platformright:{$soLink},view");

    $crmInvoice = \App\Http\Controllers\Api\Crm\CrmInvoiceController::class;
    $invoiceLink = '/module/crm/sales/invoices';
    Route::get('invoices', [$crmInvoice, 'index'])->middleware("platformright:{$invoiceLink},view");
    Route::get('invoices/export', [$crmInvoice, 'export'])->middleware("platformright:{$invoiceLink},view");
    Route::get('invoices/{id}', [$crmInvoice, 'show'])->whereNumber('id')->middleware("platformright:{$invoiceLink},view");
    Route::post('invoices', [$crmInvoice, 'store'])->middleware("platformright:{$invoiceLink},add");
    Route::post('invoices/from-sales-order/{salesOrderId}', [$crmInvoice, 'fromSalesOrder'])->whereNumber('salesOrderId')->middleware("platformright:{$invoiceLink},add");
    Route::put('invoices/{id}', [$crmInvoice, 'update'])->whereNumber('id')->middleware("platformright:{$invoiceLink},edit");
    Route::put('invoices/{id}/stage', [$crmInvoice, 'changeStage'])->whereNumber('id')->middleware("platformright:{$invoiceLink},edit");
    Route::get('invoices/{id}/stage-history', [$crmInvoice, 'stageHistory'])->whereNumber('id')->middleware("platformright:{$invoiceLink},view");
    Route::get('invoices/{id}/line-items', [$crmInvoice, 'getLineItems'])->whereNumber('id')->middleware("platformright:{$invoiceLink},view");
    Route::put('invoices/{id}/line-items', [$crmInvoice, 'saveLineItems'])->whereNumber('id')->middleware("platformright:{$invoiceLink},edit");
    Route::delete('invoices/{id}', [$crmInvoice, 'destroy'])->whereNumber('id')->middleware("platformright:{$invoiceLink},delete");
    Route::post('invoices/bulk/delete', [$crmInvoice, 'bulkDelete'])->middleware("platformright:{$invoiceLink},delete");
    Route::post('invoices/bulk/assign', [$crmInvoice, 'bulkAssign'])->middleware("platformright:{$invoiceLink},edit");
    Route::post('invoices/import', [$crmInvoice, 'import'])->middleware("platformright:{$invoiceLink},add");
    Route::get('invoices/{id}/history', [$crmInvoice, 'history'])->whereNumber('id')->middleware("platformright:{$invoiceLink},view");
    Route::get('invoices/{id}/pdf', [$crmInvoice, 'pdf'])->whereNumber('id')->middleware("platformright:{$invoiceLink},view");
    Route::get('invoices/{id}/emails', [$crmInvoice, 'getEmails'])->whereNumber('id')->middleware("platformright:{$invoiceLink},view");
    Route::get('invoices/{id}/payments', [$crmInvoice, 'getPayments'])->whereNumber('id')->middleware("platformright:{$invoiceLink},view");
    Route::post('invoices/{id}/payments', [$crmInvoice, 'recordPayment'])->whereNumber('id')->middleware("platformright:{$invoiceLink},edit");

    $crmTicket = \App\Http\Controllers\Api\Crm\CrmTicketController::class;
    $ticketLink = '/module/crm/support/tickets';
    Route::get('tickets', [$crmTicket, 'index'])->middleware("platformright:{$ticketLink},view");
    Route::get('tickets/export', [$crmTicket, 'export'])->middleware("platformright:{$ticketLink},view");
    Route::get('tickets/{id}', [$crmTicket, 'show'])->whereNumber('id')->middleware("platformright:{$ticketLink},view");
    Route::post('tickets', [$crmTicket, 'store'])->middleware("platformright:{$ticketLink},add");
    Route::put('tickets/{id}', [$crmTicket, 'update'])->whereNumber('id')->middleware("platformright:{$ticketLink},edit");
    Route::put('tickets/{id}/status', [$crmTicket, 'changeStatus'])->whereNumber('id')->middleware("platformright:{$ticketLink},edit");
    Route::get('tickets/{id}/status-history', [$crmTicket, 'statusHistory'])->whereNumber('id')->middleware("platformright:{$ticketLink},view");
    Route::get('tickets/{id}/comments', [$crmTicket, 'getComments'])->whereNumber('id')->middleware("platformright:{$ticketLink},view");
    Route::post('tickets/{id}/comments', [$crmTicket, 'addComment'])->whereNumber('id')->middleware("platformright:{$ticketLink},edit");
    Route::delete('tickets/{id}', [$crmTicket, 'destroy'])->whereNumber('id')->middleware("platformright:{$ticketLink},delete");
    Route::post('tickets/bulk/delete', [$crmTicket, 'bulkDelete'])->middleware("platformright:{$ticketLink},delete");
    Route::post('tickets/bulk/assign', [$crmTicket, 'bulkAssign'])->middleware("platformright:{$ticketLink},edit");
    Route::post('tickets/import', [$crmTicket, 'import'])->middleware("platformright:{$ticketLink},add");
    Route::get('tickets/{id}/documents', [$crmTicket, 'getDocuments'])->whereNumber('id')->middleware("platformright:{$ticketLink},view");
    Route::post('tickets/{id}/documents', [$crmTicket, 'attachDocument'])->whereNumber('id')->middleware("platformright:{$ticketLink},edit");
    Route::get('tickets/{id}/emails', [$crmTicket, 'getEmails'])->whereNumber('id')->middleware("platformright:{$ticketLink},view");
    Route::get('tickets/{id}/history', [$crmTicket, 'history'])->whereNumber('id')->middleware("platformright:{$ticketLink},view");
    // The task that stands for the ticket (the card on the ticket page); read only.
    Route::get('tickets/{id}/task', [$crmTicket, 'task'])->whereNumber('id')->middleware("platformright:{$ticketLink},view");

    // Sales & Marketing gap-closure, Wave 4: support SLA timers, admin policy config.
    $crmSlaPolicy = \App\Http\Controllers\Api\Crm\CrmSlaPolicyController::class;
    Route::get('sla-policies', [$crmSlaPolicy, 'index'])->middleware("platformright:{$ticketLink},view");
    Route::post('sla-policies', [$crmSlaPolicy, 'store'])->middleware("platformright:{$ticketLink},edit");
    Route::delete('sla-policies/{id}', [$crmSlaPolicy, 'destroy'])->whereNumber('id')->middleware("platformright:{$ticketLink},edit");
    // Wave 6: who to escalate to, and whether a breach reassigns the ticket.
    Route::patch('sla-policies/{id}/escalation', [$crmSlaPolicy, 'updateEscalation'])->whereNumber('id')->middleware("platformright:{$ticketLink},edit");

    $crmFaq = \App\Http\Controllers\Api\Crm\CrmFaqController::class;
    $faqLink = '/module/crm/support/faq';
    Route::get('faqs', [$crmFaq, 'index'])->middleware("platformright:{$faqLink},view");
    Route::get('faqs/export', [$crmFaq, 'export'])->middleware("platformright:{$faqLink},view");
    Route::get('faqs/{id}', [$crmFaq, 'show'])->whereNumber('id')->middleware("platformright:{$faqLink},view");
    Route::post('faqs', [$crmFaq, 'store'])->middleware("platformright:{$faqLink},add");
    Route::put('faqs/{id}', [$crmFaq, 'update'])->whereNumber('id')->middleware("platformright:{$faqLink},edit");
    Route::delete('faqs/{id}', [$crmFaq, 'destroy'])->whereNumber('id')->middleware("platformright:{$faqLink},delete");
    Route::post('faqs/bulk/delete', [$crmFaq, 'bulkDelete'])->middleware("platformright:{$faqLink},delete");
    Route::post('faqs/bulk/assign', [$crmFaq, 'bulkAssign'])->middleware("platformright:{$faqLink},edit");
    Route::post('faqs/import', [$crmFaq, 'import'])->middleware("platformright:{$faqLink},add");
    Route::get('faqs/{id}/history', [$crmFaq, 'history'])->whereNumber('id')->middleware("platformright:{$faqLink},view");

    $crmServiceContract = \App\Http\Controllers\Api\Crm\CrmServiceContractController::class;
    $contractLink = '/module/crm/support/service-contracts';
    Route::get('service-contracts', [$crmServiceContract, 'index'])->middleware("platformright:{$contractLink},view");
    Route::get('service-contracts/export', [$crmServiceContract, 'export'])->middleware("platformright:{$contractLink},view");
    Route::get('service-contracts/{id}', [$crmServiceContract, 'show'])->whereNumber('id')->middleware("platformright:{$contractLink},view");
    Route::post('service-contracts', [$crmServiceContract, 'store'])->middleware("platformright:{$contractLink},add");
    Route::put('service-contracts/{id}', [$crmServiceContract, 'update'])->whereNumber('id')->middleware("platformright:{$contractLink},edit");
    Route::delete('service-contracts/{id}', [$crmServiceContract, 'destroy'])->whereNumber('id')->middleware("platformright:{$contractLink},delete");
    Route::post('service-contracts/bulk/delete', [$crmServiceContract, 'bulkDelete'])->middleware("platformright:{$contractLink},delete");
    Route::post('service-contracts/bulk/assign', [$crmServiceContract, 'bulkAssign'])->middleware("platformright:{$contractLink},edit");
    Route::post('service-contracts/import', [$crmServiceContract, 'import'])->middleware("platformright:{$contractLink},add");
    Route::get('service-contracts/{id}/history', [$crmServiceContract, 'history'])->whereNumber('id')->middleware("platformright:{$contractLink},view");

    $crmAsset = \App\Http\Controllers\Api\Crm\CrmAssetController::class;
    $assetLink = '/module/crm/support/assets';
    Route::get('assets', [$crmAsset, 'index'])->middleware("platformright:{$assetLink},view");
    Route::get('assets/export', [$crmAsset, 'export'])->middleware("platformright:{$assetLink},view");
    Route::get('assets/duplicates', [$crmAsset, 'duplicates'])->middleware("platformright:{$assetLink},view");
    Route::get('assets/{id}', [$crmAsset, 'show'])->whereNumber('id')->middleware("platformright:{$assetLink},view");
    Route::post('assets', [$crmAsset, 'store'])->middleware("platformright:{$assetLink},add");
    Route::put('assets/{id}', [$crmAsset, 'update'])->whereNumber('id')->middleware("platformright:{$assetLink},edit");
    Route::delete('assets/{id}', [$crmAsset, 'destroy'])->whereNumber('id')->middleware("platformright:{$assetLink},delete");
    Route::post('assets/merge', [$crmAsset, 'merge'])->middleware("platformright:{$assetLink},delete");
    Route::post('assets/bulk/delete', [$crmAsset, 'bulkDelete'])->middleware("platformright:{$assetLink},delete");
    Route::post('assets/bulk/assign', [$crmAsset, 'bulkAssign'])->middleware("platformright:{$assetLink},edit");
    Route::post('assets/import', [$crmAsset, 'import'])->middleware("platformright:{$assetLink},add");
    Route::get('assets/{id}/history', [$crmAsset, 'history'])->whereNumber('id')->middleware("platformright:{$assetLink},view");

    $crmSms = \App\Http\Controllers\Api\Crm\CrmSmsController::class;
    $smsLink = '/module/crm/sales/sms-notifier';
    // Cross-linked under Support too - see the identical $orgLinkSupport note above.
    $smsLinkSupport = '/module/crm/support/sms-notifier';
    Route::get('sms-log', [$crmSms, 'index'])->middleware("platformright:{$smsLink}|{$smsLinkSupport},view");
    Route::get('sms-log/export', [$crmSms, 'export'])->middleware("platformright:{$smsLink}|{$smsLinkSupport},view");
    Route::post('sms-log/send', [$crmSms, 'send'])->middleware("platformright:{$smsLink}|{$smsLinkSupport},edit");
    Route::post('sms-log/bulk-send', [$crmSms, 'bulkSend'])->middleware("platformright:{$smsLink}|{$smsLinkSupport},edit");

    $crmWhatsapp = \App\Http\Controllers\Api\Crm\CrmWhatsappController::class;
    // S18: WhatsApp sends carry the same right as the SMS ones just above (they share the SMS log and the phone sources): Edit on the SMS Notifier, under Sales or Support.
    Route::post('whatsapp/send', [$crmWhatsapp, 'send'])->middleware("platformright:{$smsLink}|{$smsLinkSupport},edit");
    Route::post('whatsapp/bulk-send', [$crmWhatsapp, 'bulkSend'])->middleware("platformright:{$smsLink}|{$smsLinkSupport},edit");

    // Products & Services: one controller, one table, two menu rights - no
    // static middleware here either, for the same reason as Recycle Bin/
    // Saved Views below, except the "which right" question here is answered
    // by the request's own itemType field rather than a {module}/row type.
    // CrmProductController checks internally on every action.
    $crmProduct = \App\Http\Controllers\Api\Crm\CrmProductController::class;
    Route::get('products', [$crmProduct, 'index']);
    Route::get('products/duplicates', [$crmProduct, 'duplicates']);
    Route::get('products/export', [$crmProduct, 'export']);
    Route::get('products/{id}', [$crmProduct, 'show'])->whereNumber('id');
    Route::post('products', [$crmProduct, 'store']);
    Route::put('products/{id}', [$crmProduct, 'update'])->whereNumber('id');
    Route::delete('products/{id}', [$crmProduct, 'destroy'])->whereNumber('id');
    Route::post('products/bulk/delete', [$crmProduct, 'bulkDelete']);
    Route::post('products/bulk/assign', [$crmProduct, 'bulkAssign']);
    Route::post('products/merge', [$crmProduct, 'merge']);
    Route::post('products/import', [$crmProduct, 'import']);
    Route::get('products/{id}/bundle-items', [$crmProduct, 'bundleItems'])->whereNumber('id');
    Route::post('products/{id}/bundle-items', [$crmProduct, 'addBundleItem'])->whereNumber('id');
    Route::delete('products/{id}/bundle-items/{rowId}', [$crmProduct, 'removeBundleItem'])->whereNumber('id')->whereNumber('rowId');
    Route::post('products/{id}/image', [$crmProduct, 'uploadImage'])->whereNumber('id');
    Route::get('products/{id}/history', [$crmProduct, 'history'])->whereNumber('id');

    $crmEmailTemplate = \App\Http\Controllers\Api\Crm\CrmEmailTemplateController::class;
    $emailTemplateLink = '/module/crm/support/email-templates';
    Route::get('email-templates', [$crmEmailTemplate, 'index'])->middleware("platformright:{$emailTemplateLink},view");
    Route::get('email-templates/export', [$crmEmailTemplate, 'export'])->middleware("platformright:{$emailTemplateLink},view");
    Route::get('email-templates/{id}', [$crmEmailTemplate, 'show'])->whereNumber('id')->middleware("platformright:{$emailTemplateLink},view");
    Route::post('email-templates', [$crmEmailTemplate, 'store'])->middleware("platformright:{$emailTemplateLink},add");
    Route::put('email-templates/{id}', [$crmEmailTemplate, 'update'])->whereNumber('id')->middleware("platformright:{$emailTemplateLink},edit");
    Route::delete('email-templates/{id}', [$crmEmailTemplate, 'destroy'])->whereNumber('id')->middleware("platformright:{$emailTemplateLink},delete");
    Route::post('email-templates/bulk/delete', [$crmEmailTemplate, 'bulkDelete'])->middleware("platformright:{$emailTemplateLink},delete");
    Route::post('email-templates/bulk/assign', [$crmEmailTemplate, 'bulkAssign'])->middleware("platformright:{$emailTemplateLink},edit");

    $crmEmail = \App\Http\Controllers\Api\Crm\CrmEmailController::class;
    Route::get('emails', [$crmEmail, 'index'])->middleware("platformright:{$emailTemplateLink},view");
    Route::get('emails/{id}', [$crmEmail, 'show'])->whereNumber('id')->middleware("platformright:{$emailTemplateLink},view");
    Route::post('emails/compose', [$crmEmail, 'compose'])->middleware("platformright:{$emailTemplateLink},add");
    Route::post('emails/bulk-send', [$crmEmail, 'bulkSend'])->middleware("platformright:{$emailTemplateLink},add");

    // Recycle Bin: one shared screen across all 4 modules. No single static
    // middleware here - CrmRecycleBinController checks each row's own type
    // against that type's existing menu/platform right internally, since no
    // "list trashed across modules" permission exists (or should exist) as
    // its own menu row.
    $crmRecycleBin = \App\Http\Controllers\Api\Crm\CrmRecycleBinController::class;
    Route::get('recycle-bin', [$crmRecycleBin, 'index']);
    Route::post('recycle-bin/{type}/{id}/restore', [$crmRecycleBin, 'restore'])->whereNumber('id');
    Route::delete('recycle-bin/{type}/{id}', [$crmRecycleBin, 'forceDelete'])->whereNumber('id');

    // Saved Views: same "no static middleware, check the right per-request"
    // shape as the Recycle Bin above - the module name lives in the request
    // body/query, not the URL, so one dedicated menu permission can't gate it.
    $crmSavedView = \App\Http\Controllers\Api\Crm\CrmSavedViewController::class;
    Route::get('saved-views', [$crmSavedView, 'index']);
    Route::post('saved-views', [$crmSavedView, 'store']);
    Route::delete('saved-views/{id}', [$crmSavedView, 'destroy'])->whereNumber('id');
});

/*
 * THE GENERIC REPORT BUILDER ENGINE â€” Docs/reports-engine/PLAN.md.
 *
 * Deliberately NOT inside the `crm` prefix group above: `scope` (task_
 * management|crm) lives in the request, the same "no static per-module
 * middleware" shape as CRM's own Saved Views/Recycle Bin just above - one
 * engine serves every registered module, so there is no single menu-right
 * to gate it by. Tenant-scoped by sub_institute_id via ResolvesApiIdentity
 * inside each controller, same as every CRM controller in this file.
 *
 * Prefix is `report-builder`, NOT `reports` - `/api/reports/*` already
 * belongs to an unrelated, pre-existing HR/Talent analytics namespace
 * (App\Http\Controllers\Reports\*: kpi, hiring-analytics, employee
 * lifecycle, department distribution, ...). No route actually conflicts
 * (theirs are literal segments, this engine's {id} is whereNumber-
 * constrained), but sharing one URL prefix between two unrelated "Reports"
 * systems is exactly the kind of thing that confuses the next person
 * reading `route:list` - a different prefix removes the ambiguity outright.
 */
Route::prefix('report-builder')->group(function () {
    $reportFolder = \App\Http\Controllers\Api\Reports\ReportFolderController::class;
    Route::get('folders', [$reportFolder, 'index']);
    Route::post('folders', [$reportFolder, 'store']);
    Route::put('folders/{id}', [$reportFolder, 'update'])->whereNumber('id');
    Route::delete('folders/{id}', [$reportFolder, 'destroy'])->whereNumber('id');

    $reportModule = \App\Http\Controllers\Api\Reports\ReportModuleController::class;
    Route::get('modules', [$reportModule, 'index']);
    // No custom regex needed: Laravel's default parameter pattern ([^/]+)
    // already matches a dotted module key like "crm.leads" without spanning
    // into the next path segment.
    Route::get('modules/{moduleKey}/fields', [$reportModule, 'fields']);

    $report = \App\Http\Controllers\Api\Reports\ReportController::class;
    Route::post('preview', [$report, 'preview']);
    Route::get('/', [$report, 'index']);
    Route::post('/', [$report, 'store']);
    Route::get('{id}', [$report, 'show'])->whereNumber('id');
    Route::put('{id}', [$report, 'update'])->whereNumber('id');
    Route::delete('{id}', [$report, 'destroy'])->whereNumber('id');
    Route::get('{id}/run', [$report, 'run'])->whereNumber('id');
    Route::get('{id}/export', [$report, 'export'])->whereNumber('id');
    Route::post('{id}/drilldown', [$report, 'drilldown'])->whereNumber('id');

    $reportShare = \App\Http\Controllers\Api\Reports\ReportShareController::class;
    Route::get('{id}/shares', [$reportShare, 'index'])->whereNumber('id');
    Route::post('{id}/shares', [$reportShare, 'store'])->whereNumber('id');
    Route::delete('{id}/shares/{shareId}', [$reportShare, 'destroy'])->whereNumber('id')->whereNumber('shareId');

    $reportSchedule = \App\Http\Controllers\Api\Reports\ReportScheduleController::class;
    Route::get('{id}/schedules', [$reportSchedule, 'index'])->whereNumber('id');
    Route::post('{id}/schedules', [$reportSchedule, 'store'])->whereNumber('id');
    Route::put('{id}/schedules/{scheduleId}', [$reportSchedule, 'update'])->whereNumber('id')->whereNumber('scheduleId');
    Route::delete('{id}/schedules/{scheduleId}', [$reportSchedule, 'destroy'])->whereNumber('id')->whereNumber('scheduleId');

    // Ad hoc "send by email right now" - distinct from the {id}/schedules
    // group above, which is only ever a recurring cadence.
    $reportEmail = \App\Http\Controllers\Api\Reports\ReportEmailController::class;
    Route::post('{id}/send-email', [$reportEmail, 'send'])->whereNumber('id');
    // Same ad hoc send by SMS / WhatsApp / both, to people of the organisation (numbers are read server-side).
    Route::get('{id}/mobile-recipients', [$reportEmail, 'mobileRecipients'])->whereNumber('id');
    Route::post('{id}/send-mobile', [$reportEmail, 'sendMobile'])->whereNumber('id');
});

/*
| WhatsApp Cloud API webhook (Meta calls this; the subscription and every report are authenticated inside
| App\Services\Whatsapp\WhatsappWebhook - a verify token on GET, an HMAC signature on POST).
*/
Route::get('/whatsapp/webhook', [\App\Http\Controllers\Api\WhatsappWebhookController::class, 'verify']);
Route::post('/whatsapp/webhook', [\App\Http\Controllers\Api\WhatsappWebhookController::class, 'receive']);

/*
| GROUP OF INSTITUTES (a parent institute and its branches). See App\Services\Group\GroupAccess.
|
| `/group/me` answers "am I a group admin, and am I inside a branch?" for anybody signed in, so the navbar can decide whether to show the switcher (the
| same shape as /platform/me: a hint, not a guard). The guard is `group.admin`, which answers 404 to everybody else. Entering and leaving a branch are WEB
| routes (routes/web.php: POST /group/switch, POST /group/return) because they replace the server session as well as the token.
*/
Route::get('/group/me', [\App\Http\Controllers\Api\Group\GroupController::class, 'me'])
    ->middleware('api.token');

Route::get('/group/institutes', [\App\Http\Controllers\Api\Group\GroupController::class, 'institutes'])
    ->middleware(['api.token', 'group.admin']);

Route::get('/group/overview', [\App\Http\Controllers\Api\Group\GroupController::class, 'overview'])
    ->middleware(['api.token', 'group.admin']);

// The branch's own administrators see who from the group entered their institute (the transparency half of letting a group admin in). Scoped by the token
// owner's own institute and gated to administrators inside the controller (RoleKey), so it carries no `group.admin`: the people it is FOR are not group admins.
Route::get('/group/visits', [\App\Http\Controllers\Api\Group\GroupController::class, 'visits'])
    ->middleware('api.token');

// THE AUDIT LOG API (/api/audit/...): docs/platform-services/audit-log/CONTRACT.md. Its own file, so the routes of the audit log are read in one place.
require __DIR__.'/audit.php';

// THE PROJECT TIMELINE (/api/task-management/gantt and /schedule/batch).
// Its own file, so the routes of the Gantt are read in one place. Required last: it declares its own prefix, and the existing `/task-management/...` routes above it are untouched.
require __DIR__.'/project_timeline.php';
