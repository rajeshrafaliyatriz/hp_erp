<?php

namespace App\Http\Controllers\HRMS;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\People\EmployeeGrade;
use App\Services\Talent\HireTerms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a person was hired on, for HR: the employment type, the designation and grade, and the CTC the offer carried (talent finish run, 24 Dec 2026, decision D6).
 *
 *   GET /api/employees-management/{id}/hire-terms      administrator, hr_manager, hr_executive (`profile:admin,hr`: the same people who open Payroll > Salary Structure, `hrit.role:admin,hr`)
 *
 * READ ONLY. The values were written once, when the offer was accepted and the person created (`App\Services\Talent\HireTerms`); nothing here writes, and nothing here changes pay: the salary
 * structure of payroll is what payslips are worked out from and HR sets it on Payroll > Salary Structure. `salary_structure` says whether a structure exists yet, so HR can see at a glance what is
 * still to be done after a hire.
 *
 * The CTC is salary data: it is read here by HR and by nobody else, the person it is about included (an employee reads their own pay through MyHr). It is never put in a notice, an event
 * payload or an audit line, and the answer is marked `no-store` so no cache keeps it. The person is looked up inside the CALLER's organisation: another organisation's employee, a deleted one and a
 * number that is nobody are the same 404.
 *
 * A host that has not applied the two migrations of D6 answers with what it has (the missing parts read null): never an error.
 */
class EmployeeHireTermsController extends Controller
{
    use ResolvesApiIdentity;

    public function show(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenantId = (int) $identity['sub_institute_id'];

        $person = DB::table('tbluser')
            ->where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first();
        if (! $person) {
            return $this->answer(['status' => 0, 'message' => 'Employee not found'], 404);
        }

        $designation = self::tableExists('org_designation')
            ? DB::table('org_designation')->where('sub_institute_id', $tenantId)->where('user_id', $id)->whereNull('deleted_at')->orderBy('id')->first(['designation', 'level'])
            : null;

        return $this->answer([
            'status'  => 1,
            'message' => 'Success',
            'data'    => [
                'employee_id'      => $id,
                // `select *` carries the column only on a host that has it: an absent property is "not recorded"
                'employment_type'  => $this->orNull($person->employment_type ?? null),
                'designation'      => $designation ? $this->orNull($designation->designation) : null,
                // The grade as the Grade box and the lists say it (S1, 30 Dec 2026): the step's words, the text on the record when it names no step, nothing for the word NULL an import leaves in `level`.
                'grade'            => app(EmployeeGrade::class)->words($tenantId, $id),
                'ctc'              => $this->ctcOf($tenantId, $id),
                'salary_structure' => $this->structureOf($tenantId, $id),
            ],
        ]);
    }

    /** @return array{amount: ?float, text: ?string, currency: ?string, period: ?string, effective_from: ?string, offer_id: ?int}|null the hire's CTC, or null when the person was not hired through an offer */
    private function ctcOf(int $tenantId, int $employeeId): ?array
    {
        if (! self::tableExists(HireTerms::CTC_TABLE)) {
            return null;
        }

        $row = DB::table(HireTerms::CTC_TABLE)
            ->where('sub_institute_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->orderBy('id')
            ->first();
        if (! $row) {
            return null;
        }

        return [
            'amount'         => $row->ctc === null ? null : (float) $row->ctc,
            'text'           => $this->orNull($row->ctc_text),
            'currency'       => $this->orNull($row->currency),
            'period'         => $this->orNull($row->period),
            'effective_from' => $row->effective_from ? substr((string) $row->effective_from, 0, 10) : null,
            'offer_id'       => $row->source_offer_id === null ? null : (int) $row->source_offer_id,
        ];
    }

    /** @return array{exists: bool, latest_year: ?int} whether payroll holds a salary structure for the person (any year): what HR still has to set up when it does not */
    private function structureOf(int $tenantId, int $employeeId): array
    {
        if (! self::tableExists('employee_salary_structures')) {
            return ['exists' => false, 'latest_year' => null];
        }

        $year = DB::table('employee_salary_structures')
            ->where('sub_institute_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->whereNull('deleted_at')
            ->max('year');

        return ['exists' => $year !== null, 'latest_year' => $year === null ? null : (int) $year];
    }

    private function orNull(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /** @param array<string, mixed> $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store, private');
    }

    /** Schema::hasTable() is doubted on the live MariaDB 10.1 in this codebase; the catalogue is read directly there. */
    private static function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return (int) (DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )->c ?? 0) > 0;
        }

        return Schema::hasTable($table);
    }
}
