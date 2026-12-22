<?php

namespace App\Services\Leave\Policy;

/**
 * THE WIRING MARKER of the leave engine (Master Setup, Track 1c).
 *
 * `LeavePolicyArea::requiredClasses()` asks for this class, so the Leave policy screen cannot appear while the real leave code still ignores a saved policy: it is made LAST, after every real
 * apply / approve / balance reader and writer listed below was patched, and `LeaveEngineWiringTest` reads each of those files and fails if the guard that makes it obey the engine has been edited out.
 *
 * `SITES`      every EXISTING file that was patched, with the exact source text that proves its guard is there. For the controllers and services that decide by organisation the text is
 *              `LeaveEngineSwitch::isOn` (an organisation whose engine is off takes the old path untouched); `LeaveCycle` asks the same switch for the month a leave year starts in; `LeaveDayCounter`
 *              gives the engine the weight of each charged day, which is how it puts a real date on the day a request stops being paid.
 * `LEFT_ALONE` every other file the readers-and-writers inventory (`docs/platform-services/master-setup/_evidence/p1-leave-readers-writers.md`, section 14, A to E) names that was NOT patched, and
 *              why. The gaps are written here in code so they cannot be forgotten.
 */
final class LeaveEngineWiring
{
    /** @var array<string, string> relative path => the source text that proves the guard is in the file */
    public const SITES = [
        // the number a person has, and the year it is for
        'app/Services/Leave/LeaveAnalyticsService.php' => 'LeaveEngineSwitch::isOn',
        'app/Services/Leave/Policy/LeaveCycle.php' => 'LeaveEngineSwitch::isOn',
        'app/Http/Controllers/Api/Leave/Concerns/ResolvesLeaveContext.php' => 'LeaveEngineSwitch::isOn',
        'app/Http/Controllers/Api/MyHrController.php' => 'LeaveEngineSwitch::isOn',
        // applying and deciding
        'app/Http/Controllers/Api/Leave/LeaveRequestApiController.php' => 'LeaveEngineSwitch::isOn',
        'app/Services/Leave/LeaveDayCounter.php' => 'function chargedWeights(',
        // the old writers of the allocation, and the screens that show the "managed in Leave policy" key
        'app/Http/Controllers/Api/Leave/LeaveAllocationApiController.php' => 'LeaveEngineSwitch::isOn',
        'app/Http/Controllers/Api/Leave/LeaveTypeApiController.php' => 'LeaveEngineSwitch::isOn',
        'app/Http/Controllers/HRMS/HrmsLeaveController.php' => 'LeaveEngineSwitch::isOn',
        // attendance overlays: unpaid leave is leave
        'app/Http/Controllers/Api/Attendance/AttendanceTrackingApiController.php' => 'LeaveEngineSwitch::isOn',
        'app/Http/Controllers/Api/HRITDashboard/AttendanceApiController.php' => 'LeaveEngineSwitch::isOn',
        'app/Http/Controllers/Api/Attendance/AttendanceDashboardApiController.php' => 'LeaveEngineSwitch::isOn',
        'app/Http/Controllers/HRMS/HrmsController.php' => 'LeaveEngineSwitch::isOn',
        // other readers of the balance
        'app/Services/Dashboard/MeDashboardService.php' => 'LeaveEngineSwitch::isOn',
        'app/Http/Controllers/leave/leave_summary_report/LeaveSummaryReportController.php' => 'LeaveEngineSwitch::isOn',
    ];

    /** @var array<string, string> relative path (or `g2gv0:` path in the other repository) => why it was left alone */
    public const LEFT_ALONE = [
        // follow the seam
        'app/Http/Controllers/Api/Leave/LeaveDashboardController.php' => 'Reads the balance only through LeaveAnalyticsService::balancesForEmployee, which now reads the engine: it shows the one number with no change of its own (LeaveEnginePatchesTest, the five token screens).',
        'app/Http/Controllers/Api/Leave/LeaveOptionsController.php' => 'Reads the balance only through LeaveAnalyticsService::balancesForEmployee, which now reads the engine: it shows the one number with no change of its own (LeaveEnginePatchesTest, the five token screens).',
        'app/Http/Controllers/Api/Leave/LeaveReportApiController.php' => 'Reads the balance only through LeaveAnalyticsService::entitlementByType and consumedByType, which now read the engine: it shows the one number with no change of its own (LeaveEnginePatchesTest, the five token screens).',
        // not a balance
        'app/Domain/AI/Reports/ModuleDataSourceCatalog.php' => 'Lists leave REQUESTS (chargeable_days and status as stored), not a balance. An unpaid part is a request of status approved_lwp and is listed as one.',
        'app/Http/Controllers/leave/LeaveTypeController.php' => 'The older leave type screen writes the name and the code only; it never writes carry_forward or an allocation, so there is nothing for the engine to refuse there.',
        // later work
        'app/Http/Controllers/leave/leaveEncashmentController.php' => 'Its own gross-over-31 encashment and a third balance. `adjust` and `encash` ledger rows are stored but nothing reads them yet: the encashment track reads them together with this screen.',
        'app/Domain/AI/Examples/Sources/HritSources.php' => 'An AI data source that is a query over hrms_leave_allocation (total days granted per year and leave type). The engine keeps its numbers in policy versions and the ledger, not in that table, so there is no row to point the query at; a source that reads LeaveBalance is a later track.',
        'app/Domain/Onboarding/Catalogue/Journeys/Hrms.php' => 'Another session\'s new, uncommitted file (the Getting Started journeys). Its "entitlements" proof still counts hrms_leave_allocation rows; an organisation on the engine sets its days in the leave policy, so that step should accept a saved policy as proof. Not edited here.',
        // not this track's files
        'app/Http/Controllers/leave/ApplyLeaveController.php' => 'Track 2\'s file (the legacy apply and cancel door); already committed.',
        'app/Http/Controllers/leave/LeaveAuthorisationController.php' => 'Track 2\'s file (the legacy approval door); already committed.',
        'app/Http/Controllers/Payroll/PayrollController.php' => 'Track 2\'s file. Payroll already reads approved_lwp rows by date, which is how the loss of pay reaches pay.',
        // the other repository
        'g2gv0:lib/mcp/server/sql' => 'The Next.js MCP server re-implements the balance in SQL with no organisation predicate. It is in the front-end repository, not here, and is not read through this code.',
        'g2gv0:app/api/mcp/queryBusinessData/route.ts' => 'The HTTP entry of the same MCP server (front-end repository).',
    ];

    /**
     * The files that were patched, and the text that proves each guard.
     *
     * @return array<string, string>
     */
    public static function sites(): array
    {
        return self::SITES;
    }
}
