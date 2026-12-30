<?php

namespace Tests\Feature\Payroll;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * `PayrollController::monthlyPayrollPdf`, the payslip a browser downloads (26-28 Dec 2026: "Abhi Raval: Failed to fetch").
 *
 * THE BUG: the download ended in `return $dompdf->stream('salary.pdf')`. Dompdf's stream() writes its own headers and the PDF bytes straight to PHP's output and
 * returns nothing, so Laravel never held a Response for the payslip and its middleware could not add to it. The server logged 200 and the browser threw the answer
 * away: `No 'Access-Control-Allow-Origin' header is present`. The CORS configuration is right (every other payroll route answers the Vercel origin); this one answer
 * simply never passed through it. CrmQuoteController met the same thing and returns `response($bytes, 200, [...])`; so does this now.
 *
 * What the first group holds in place is exactly that: the method RETURNS a response carrying the PDF, and NOTHING reaches the output buffer behind its back. The rest
 * holds the refusals an API caller reads (JSON, with the server's own sentence, like getBlob expects) and the two callers that must not change (the Blade screen and
 * monthlyPayrollStore's `storeDoc`), which still get null and a redirect.
 *
 * The world is `BuildsPayrollDaysWorld` (August 2026, employee 10 of organisation 3) plus the five tables the payslip itself reads.
 */
class MonthlyPayrollPdfResponseTest extends TestCase
{
    use BuildsPayrollDaysWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPayrollDaysWorld();
        $this->seedAugust();

        // The payslip view carries a remote stamp image; with no network it must fail fast rather than hold the test.
        ini_set('default_socket_timeout', '2');

        Schema::table('tbluser', function (Blueprint $t) {
            $t->string('employee_no')->nullable();
            $t->string('occupation')->nullable();
            $t->date('joined_date')->nullable();
            $t->string('account_no')->nullable();
            $t->string('pf_no')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
        });
        Schema::create('school_setup', function (Blueprint $t) {
            $t->id();
            $t->string('ReceiptHeader')->nullable();
        });
        Schema::create('payroll_types', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('payroll_type')->nullable();
            $t->string('payroll_name')->nullable();
            $t->integer('amount_type')->nullable();
            $t->string('payroll_percentage')->nullable();
            $t->string('day_count')->nullable();
            $t->integer('status')->default(1);
            $t->integer('sort_order')->nullable();
            $t->timestamps();
        });
        Schema::create('employee_salary_structures', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->text('employee_salary_data')->nullable();
            $t->integer('year')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamps();
        });
        Schema::create('employee_monthly_salary_data', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('month')->nullable();
            $t->integer('year')->nullable();
            $t->decimal('total_deduction', 12, 2)->default(0);
            $t->decimal('total_payment', 12, 2)->default(0);
            $t->string('received_by')->nullable();
            $t->decimal('total_day', 6, 2)->default(0);
            $t->text('employee_salary_data')->nullable();
            $t->timestamps();
        });

        DB::table('tbluser')->where('id', self::EMP)->update([
            'employee_no' => 'E-010', 'occupation' => 'Teacher', 'joined_date' => '2024-01-01', 'account_no' => '123456', 'pf_no' => 'PF1', 'user_profile_id' => 1,
        ]);
        DB::table('tbluserprofilemaster')->insert(['id' => 1, 'sub_institute_id' => self::T, 'name' => 'Employee']);
        DB::table('school_setup')->insert(['id' => self::T, 'ReceiptHeader' => 'Future Varsity']);
        DB::table('payroll_types')->insert([
            ['id' => 1, 'sub_institute_id' => self::T, 'payroll_type' => 1, 'payroll_name' => 'Basic', 'amount_type' => 1, 'day_count' => '0', 'status' => 1, 'sort_order' => 1],
            ['id' => 2, 'sub_institute_id' => self::T, 'payroll_type' => 2, 'payroll_name' => 'PT', 'amount_type' => 1, 'day_count' => '1', 'status' => 1, 'sort_order' => 2],
        ]);
    }

    /** Employee 10 has a salary structure and a generated August payslip. */
    private function seedPayslip(): void
    {
        DB::table('employee_salary_structures')->insert([
            'employee_id' => self::EMP, 'sub_institute_id' => self::T, 'year' => 2026, 'employee_salary_data' => json_encode(['1' => 15000, '2' => 200]),
        ]);
        DB::table('employee_monthly_salary_data')->insert([
            'employee_id' => self::EMP, 'sub_institute_id' => self::T, 'month' => 'Aug', 'year' => 2026, 'total_day' => 26,
            'total_payment' => 14800, 'total_deduction' => 200, 'received_by' => 'Self', 'employee_salary_data' => json_encode(['1' => 12000, '2' => 200]),
        ]);
    }

    /** The request the route builds: month and year are route parameters there, so they are query values here; the tenant comes from the session, as it does for the Blade screens. */
    private function request(string $type = 'API'): Request
    {
        $request = Request::create('/monthly-payroll-report/pdf/' . self::EMP . '/Aug/2026', 'GET', array_filter(['type' => $type, 'syear' => 2026, 'month' => 'Aug', 'year' => 2026]));
        $request->setLaravelSession(app('session.store'));
        app('session.store')->put('sub_institute_id', self::T);

        return $request;
    }

    /**
     * Runs the method and reports what it returned AND what it wrote to the output behind the return value's back (the bug's signature).
     *
     * @return array{0: mixed, 1: string}
     */
    private function download(string $type = 'API', int $employee = self::EMP, string $pdfType = ''): array
    {
        ob_start();
        try {
            $result = $this->payroll()->monthlyPayrollPdf($this->request($type), $employee, 'Aug', 2026, $pdfType);
        } finally {
            $leaked = (string) ob_get_clean();
        }

        return [$result, $leaked];
    }

    // ─── the payslip itself ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_payslip_is_returned_as_a_response_so_the_middleware_can_add_cors_to_it(): void
    {
        $this->seedPayslip();

        [$result, $leaked] = $this->download();

        $this->assertInstanceOf(Response::class, $result, 'a Response goes through the middleware stack, where HandleCors adds Access-Control-Allow-Origin; a null return does not');
        $this->assertSame(200, $result->getStatusCode());
        $this->assertSame('application/pdf', $result->headers->get('Content-Type'));
    }

    public function test_the_response_carries_the_whole_pdf_and_nothing_is_written_to_the_output_behind_it(): void
    {
        $this->seedPayslip();

        [$result, $leaked] = $this->download();

        $this->assertSame('', $leaked, 'the old stream() echoed the PDF to the output and returned nothing');
        $this->assertInstanceOf(Response::class, $result);
        $this->assertStringStartsWith('%PDF-', $result->getContent());
        $this->assertSame((string) strlen($result->getContent()), $result->headers->get('Content-Length'));
    }

    public function test_it_is_still_a_download_not_an_inline_page(): void
    {
        $this->seedPayslip();

        [$result] = $this->download();

        $this->assertInstanceOf(Response::class, $result);
        $this->assertStringStartsWith('attachment', (string) $result->headers->get('Content-Disposition'));
        $this->assertStringContainsString('.pdf', (string) $result->headers->get('Content-Disposition'));
    }

    public function test_the_loss_of_pay_is_the_months_days_minus_the_days_saved_with_the_payslip_not_a_fresh_recount(): void
    {
        $this->seedPayslip();
        DB::table('employee_monthly_salary_data')->update(['total_day' => 20]);   // a recount of August gives 26, so only the saved figure can give 20

        $seen = null;
        View::composer('payroll.monthly_payroll_report.employeeSalaryPdf', function ($view) use (&$seen) {
            $seen = $view->getData()['employeeData'] ?? null;
        });

        $this->download();

        $this->assertNotNull($seen, 'the payslip view was rendered');
        $this->assertEquals(11, $seen['leave_without_pay'], 'August has 31 days and the payslip paid 20 of them');
        $this->assertSame('20.0', $seen['total_day']);
    }

    public function test_the_blade_screen_gets_the_same_pdf_response(): void
    {
        $this->seedPayslip();

        // No `type`: the session-authenticated screens. Same bytes, same response, nothing echoed.
        [$result, $leaked] = $this->download('');

        $this->assertSame('', $leaked);
        $this->assertInstanceOf(Response::class, $result);
        $this->assertStringStartsWith('%PDF-', $result->getContent());
    }

    // ─── what an API caller is told when there is nothing to download ─────────────────────────────────────────────────────────────

    public function test_an_api_caller_is_told_in_json_when_the_employee_has_no_salary_structure(): void
    {
        // A payslip row but no structure: the payslip cannot be drawn from nothing.
        DB::table('employee_monthly_salary_data')->insert([
            'employee_id' => self::EMP, 'sub_institute_id' => self::T, 'month' => 'Aug', 'year' => 2026, 'total_day' => 26, 'total_payment' => 14800, 'total_deduction' => 200,
        ]);

        [$result, $leaked] = $this->download();

        $this->assertSame('', $leaked);
        $this->assertSame(409, $result->getStatusCode());
        $this->assertStringContainsString('application/json', (string) $result->headers->get('Content-Type'));
        $body = json_decode($result->getContent(), true);
        $this->assertSame(0, $body['status_code']);
        $this->assertStringContainsString('no salary structure', $body['message']);
    }

    public function test_an_api_caller_is_told_in_json_when_no_payslip_was_generated_for_that_month(): void
    {
        // A structure, but nothing generated for August.
        DB::table('employee_salary_structures')->insert([
            'employee_id' => self::EMP, 'sub_institute_id' => self::T, 'year' => 2026, 'employee_salary_data' => json_encode(['1' => 15000]),
        ]);

        [$result] = $this->download();

        $this->assertSame(404, $result->getStatusCode());
        $body = json_decode($result->getContent(), true);
        $this->assertSame(0, $body['status_code']);
        $this->assertStringContainsString('Aug 2026', $body['message']);
    }

    public function test_another_organisations_employee_gets_no_payslip_and_nothing_about_them_is_disclosed(): void
    {
        $this->seedPayslip();
        // Employee 20 belongs to organisation 4 and has BOTH a structure and a generated August payslip there. The caller is organisation 3.
        DB::table('employee_salary_structures')->insert([
            'employee_id' => self::FOREIGN, 'sub_institute_id' => self::OTHER, 'year' => 2026, 'employee_salary_data' => json_encode(['1' => 99999]),
        ]);
        DB::table('employee_monthly_salary_data')->insert([
            'employee_id' => self::FOREIGN, 'sub_institute_id' => self::OTHER, 'month' => 'Aug', 'year' => 2026, 'total_day' => 26, 'total_payment' => 99999, 'total_deduction' => 0,
        ]);

        [$result, $leaked] = $this->download('API', self::FOREIGN);

        $this->assertSame('', $leaked);
        // The structure is looked up inside the caller's own organisation first, so the answer is "no structure on record": what it says for an id that does not exist at all.
        $this->assertSame(409, $result->getStatusCode());
        $this->assertStringNotContainsString('%PDF', (string) $result->getContent());
        $this->assertStringNotContainsString('99999', (string) $result->getContent());
    }

    // ─── the callers that must not change ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_blade_screen_still_gets_null_for_no_structure_and_a_redirect_for_no_payslip(): void
    {
        DB::table('employee_monthly_salary_data')->insert([
            'employee_id' => self::EMP, 'sub_institute_id' => self::T, 'month' => 'Aug', 'year' => 2026, 'total_day' => 26, 'total_payment' => 14800, 'total_deduction' => 200,
        ]);
        [$noStructure] = $this->download('');
        $this->assertNull($noStructure, 'F-125: no structure, no payslip, no JSON for a screen that never asked for it');

        DB::table('employee_monthly_salary_data')->truncate();
        DB::table('employee_salary_structures')->insert([
            'employee_id' => self::EMP, 'sub_institute_id' => self::T, 'year' => 2026, 'employee_salary_data' => json_encode(['1' => 15000]),
        ]);
        [$noPayslip] = $this->download('');
        $this->assertInstanceOf(RedirectResponse::class, $noPayslip);
    }

    public function test_monthly_payroll_store_still_gets_null_for_no_structure(): void
    {
        // monthlyPayrollStore calls this with 'storeDoc' and treats null as "skipped, tell the caller who": that contract is not an API caller's JSON.
        DB::table('employee_monthly_salary_data')->insert([
            'employee_id' => self::EMP, 'sub_institute_id' => self::T, 'month' => 'Aug', 'year' => 2026, 'total_day' => 26, 'total_payment' => 14800, 'total_deduction' => 200,
        ]);

        [$result] = $this->download('API', self::EMP, 'storeDoc');

        $this->assertNull($result);
    }
}
