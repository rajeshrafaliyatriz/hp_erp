<?php

namespace App\Services\Talent;

use App\Services\People\DesignationGrades;
use App\Support\ColumnExists;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * What a hire carries from the requisition and the offer onto the NEW employee (talent finish run, 24 Dec 2026, decision D6).
 *
 * An accepted offer made a person, and then the facts stopped at the offer: the employment type of the requisition, the designation and grade it was for, and the CTC HR offered stayed on the
 * requisition and the offer while the Employee Directory and the HRMS salary screens knew nothing about them. This writes them, once, where each belongs:
 *
 *   employment type      `tbluser.employment_type` (a column of its own: the Directory had no field for it; migration 2027_01_29_140000)
 *   designation, grade   the person's `org_designation` row, the place the Employee Record, Mobility and Master Setup > Probation and notice already read them from. The posting keeps the CODES of
 *                        a step of the organisation's own ladder (`talent_job_postings.designation_id` / `grade_id`, see BE-8a); the row keeps the WORDS ("Manager", "G3"), as a promotion writes them
 *   CTC                  `hrms_employee_ctc` (migration 2027_01_29_140100), one row per accepted offer, effective from the joining date
 *
 * ── WHY THE CTC IS NOT A ROW OF `employee_salary_structures` ─────────────────────────────────────────────────────────────────────────────────────
 *
 * That table is payroll's: one row per employee and year holding `{pay head id: monthly amount}`, the heads being the organisation's own `payroll_types`. It has no column for a CTC, a draft, an
 * effective date or a source, and a CTC cannot be split into heads without a rule only the organisation can decide. Worse, ANY row there is a live pay instruction: payroll works payslips out of it,
 * the Onboarding checklist counts it as "salary structure set up", and MyHr issues a salary certificate from it. A guessed or empty row would pay somebody a made-up amount or tick a box nobody
 * ticked. So the CTC is recorded beside the structure, HR-only, and HR sets the pay heads on Payroll > Salary Structure exactly as before (`GET /api/employees-management/{id}/hire-terms` tells HR
 * whether a structure exists yet).
 *
 * ── RULES ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   - BEST EFFORT: a hire never fails and never waits on this. Each of the three parts runs in its own transaction inside its own try / catch, so one part failing leaves the other two (and the hire)
 *     as they were; a host that has not run a migration yet simply skips that part.
 *   - NEVER THE AMOUNT IN A LOG LINE: a QueryException's message carries the SQL with its bound values, so no message of any exception is ever logged here, only the class and the SQLSTATE codes.
 *     The amount is never put in an event payload, a notice or an audit line either: this class returns which parts were written, never what.
 *   - NOTHING IS INVENTED: an offer whose salary is not ONE plain number ("8-10 LPA", "negotiable") keeps its own words and no number; a missing joining date stays missing; a ladder step that
 *     no longer exists writes nothing (a code is never written as if it were words).
 *   - ONLY FOR A NEW EMPLOYEE: the caller calls this only when it CREATED the person. An existing employee that the offer adopted is never given a CTC, a type, a designation or a grade, whatever
 *     the offer says.
 *   - IDEMPOTENT: `hrms_employee_ctc.source_offer_id` is UNIQUE, an existing `org_designation` row is kept, and `employment_type` is written only while it is empty. Running it again changes nothing.
 */
final class HireTerms
{
    public const CTC_TABLE = 'hrms_employee_ctc';

    /** What a `tbluser.employment_type` may hold. */
    public const MAX_TYPE = 40;

    /** The most `ctc` DECIMAL(14,2) can keep. */
    private const MAX_CTC = 999999999999.99;

    /** @var array<string, string> part => the sentence the warning of a failed part opens with (no value ever goes into it) */
    private const PARTS = [
        'employment_type'   => 'Could not carry the employment type of a hire onto the new employee',
        'designation_grade' => 'Could not carry the designation and grade of a hire onto the new employee',
        'ctc'               => 'Could not record the CTC of a hire',
    ];

    /**
     * Carry the terms of the hire onto the new employee. Never throws.
     *
     * @param  object       $offer     the accepted offer (`talent_offers` row): `id`, `salary`, `start_date`
     * @param  object|null  $posting   its requisition (`talent_job_postings` row), or null when it is gone
     * @return array{employment_type: bool, designation_grade: bool, ctc: bool}  which parts wrote something (true) or had nothing to write / failed (false): never a value
     */
    public function record(int $tenantId, int $employeeId, object $offer, ?object $posting, ?int $actorId = null): array
    {
        $written = array_fill_keys(array_keys(self::PARTS), false);

        // Only a person of THIS organisation, who is not deleted, is ever written onto (the caller has just created them, so this is a lock against a caller that is wrong, not a rule it can meet).
        try {
            if (! DB::table('tbluser')->where('id', $employeeId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->exists()) {
                return $written;
            }
        } catch (\Throwable $caught) {
            Log::warning('Could not look the new employee up to carry the terms of a hire onto them', ['employee_id' => $employeeId, 'offer_id' => $offer->id ?? null, 'reason' => self::reasonOf($caught)]);

            return $written;
        }

        $steps = [
            'employment_type'   => fn (): bool => $this->employmentType($tenantId, $employeeId, $posting),
            'designation_grade' => fn (): bool => $this->designationAndGrade($tenantId, $employeeId, $posting),
            'ctc'               => fn (): bool => $this->ctc($tenantId, $employeeId, $offer, $actorId),
        ];

        foreach ($steps as $part => $step) {
            try {
                $written[$part] = (bool) DB::transaction($step);
            } catch (\Throwable $caught) {
                // Ids and the kind of failure only. NEVER $caught->getMessage(): a QueryException's message holds the SQL with the amount in it.
                Log::warning(self::PARTS[$part], ['employee_id' => $employeeId, 'offer_id' => $offer->id ?? null, 'reason' => self::reasonOf($caught)]);
            }
        }

        return $written;
    }

    // ── employment type ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function employmentType(int $tenantId, int $employeeId, ?object $posting): bool
    {
        $type = trim((string) ($posting->employment_type ?? ''));
        if ($type === '' || ! ColumnExists::has('tbluser', 'employment_type')) {
            return false;
        }

        return DB::table('tbluser')
            ->where('id', $employeeId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('employment_type')
            ->update(['employment_type' => mb_substr($type, 0, self::MAX_TYPE)]) > 0;
    }

    // ── designation and grade ────────────────────────────────────────────────────────────────────────────────────────────────────

    private function designationAndGrade(int $tenantId, int $employeeId, ?object $posting): bool
    {
        $designationCode = trim((string) ($posting->designation_id ?? ''));
        $gradeCode = trim((string) ($posting->grade_id ?? ''));
        if ($designationCode === '' && $gradeCode === '') {
            return false;
        }

        // The words of the steps, from THIS organisation's ladder as it is today. A step that is gone, or an organisation with no ladder any more, gives no words, and a code is never written as words.
        $byCode = [];
        foreach (app(DesignationGrades::class)->steps($tenantId) as $step) {
            $byCode[$step['code']] = $step;
        }
        $designation = $designationCode !== '' ? ($byCode[$designationCode]['designation'] ?? null) : null;
        $grade = $gradeCode !== '' ? ($byCode[$gradeCode]['grade'] ?? null) : null;
        if ($designation === null && $grade === null) {
            return false;
        }

        if (! self::tableExists('org_designation')) {
            return false;
        }

        // A person who already has a row keeps it: the first row of a person is the one every reader takes.
        $has = DB::table('org_designation')->where('sub_institute_id', $tenantId)->where('user_id', $employeeId)->whereNull('deleted_at')->exists();
        if ($has) {
            return false;
        }

        // The columns are NOT NULL on the table: what the posting did not say is an empty string, as visibly missing as a NULL. `branch` is what a promotion writes.
        DB::table('org_designation')->insert([
            'user_id'          => $employeeId,
            'sub_institute_id' => $tenantId,
            'designation'      => $designation ?? '',
            'level'            => $grade ?? '',
            'branch'           => 'Main',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        return true;
    }

    // ── the CTC ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function ctc(int $tenantId, int $employeeId, object $offer, ?int $actorId): bool
    {
        $text = trim((string) ($offer->salary ?? ''));
        $offerId = (int) ($offer->id ?? 0);
        if ($text === '' || $offerId <= 0 || ! self::tableExists(self::CTC_TABLE)) {
            return false;
        }

        if (DB::table(self::CTC_TABLE)->where('source_offer_id', $offerId)->exists()) {
            return false;   // the second acceptance of an offer finds the first one's row
        }

        $amount = self::plainAmount($text);
        $start = $offer->start_date ?? null;

        try {
            DB::table(self::CTC_TABLE)->insert([
                'sub_institute_id' => $tenantId,
                'employee_id'      => $employeeId,
                'ctc'              => $amount,
                'ctc_text'         => mb_substr($text, 0, 100),
                'currency'         => $amount !== null ? 'INR' : null,
                'period'           => $amount !== null ? 'year' : null,
                'effective_from'   => $start ? substr((string) $start, 0, 10) : null,
                'source_offer_id'  => $offerId,
                'created_by'       => $actorId && $actorId > 0 ? $actorId : null,
                'created_at'       => now(),
                'updated_at'       => now(),
            ]);
        } catch (QueryException $e) {
            // Another request wrote the same offer's row between the check and the insert: the unique key did its job.
            if (($e->errorInfo[0] ?? '') === '23000') {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * The offer's salary as ONE number of rupees, or null when it is anything else.
     *
     * The offer form asks for "Salary / CTC (₹ per year)", digits only; older offers hold free text. Only a single plain number is read, with the usual dressing of an Indian amount around it (a rupee
     * sign, "Rs", "INR" in front; "/-" or "only" behind; commas as thousands separators, 8,00,000 or 800,000). A range ("6-8 LPA"), a unit ("12 LPA"), a month ("50000 per month") or a word
     * ("negotiable") is NOT guessed at: the same rule as the offer form's own seed (`seedSalary`), because a guessed salary is worse than an empty one. Zero, a negative and a number too big for
     * the column are not amounts either.
     */
    public static function plainAmount(string $text): ?float
    {
        $t = trim($text);
        $t = (string) preg_replace('/^(?:\x{20B9}|rs\.?|inr)\s*/iu', '', $t);
        $t = (string) preg_replace('/\s*(?:\/-|only)$/iu', '', $t);
        $t = trim($t);

        // digits, or digits grouped the Indian way (8,00,000) or the western way (800,000), then at most two decimals: "1,23" is neither grouping, so it is not read
        if (preg_match('/^(?:\d{1,2}(?:,\d{2})*,\d{3}|\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,2})?$/', $t) !== 1) {
            return null;
        }

        $number = (float) str_replace(',', '', $t);

        return $number > 0 && $number <= self::MAX_CTC ? $number : null;
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The kind of failure, safe for a log line: the class, and for a database error its SQLSTATE and driver code. Never a message (it can hold the SQL and its values). */
    public static function reasonOf(\Throwable $caught): string
    {
        $reason = class_basename($caught);
        if ($caught instanceof QueryException) {
            $reason .= ' SQLSTATE ' . ($caught->errorInfo[0] ?? '?') . ' code ' . ($caught->errorInfo[1] ?? '?');
        }

        return $reason;
    }

    /** Schema::hasTable() is doubted on the live MariaDB 10.1 in this codebase; the catalogue is read directly there. Never memoised: a test (or a migration run mid-request) changes the answer. */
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
