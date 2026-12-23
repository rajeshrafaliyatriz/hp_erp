<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\TalentOfferController;
use App\Models\auth\tbluserModel;
use App\Models\settings\organizationDetails;
use App\Models\talent\talent_jobapplication;
use App\Services\HRMS\EmployeeFactory;
use App\Services\Talent\OfferAcceptanceService;
use App\Services\Talent\OfferLetterMarkup;
use App\Services\Talent\OfferLinkService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOfferTemplateWorld;
use Tests\TestCase;

/**
 * What an offer letter says about an organisation that has not filled its details in (23 Dec 2026, cold review).
 *
 * `TalentOfferController::sendOfferLetter()` used to hand the letter the words "Signer Name", "Address" and "CIN" whenever the organisation's record, or the job's author, had no
 * value: a real letter, going to a real candidate, with a stand-in word where a name, an address or a registration number belongs. A missing detail is now EMPTY, which is how the
 * renderer already writes a detail an organisation has not set (an empty merge field in a template; an empty line in the standard letter). It is handed over as an empty string,
 * not as null, because the letter's own view prints a sample word of its own ("Address", "Signer Name", "Signer") for a null: the tests read the whole page, not just the body.
 *
 * The real `sendOfferLetter()` runs, with dompdf, the link service and the log replaced; the HTML it gives dompdf is what is read. Nothing is written, stored or sent: the e-mail
 * gate of the organisation is closed and the PDF is never made.
 */
class OfferLetterMissingDetailsTest extends TestCase
{
    use BuildsOfferTemplateWorld;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    private int $hr;

    private int $job;

    private int $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOfferTemplateWorld();

        // the master e-mail switch is off whatever this machine's environment says (the organisation's own switch is closed below)
        $this->savedEnv['G2G_NOTIFY_EMAIL'] = getenv('G2G_NOTIFY_EMAIL');
        putenv('G2G_NOTIFY_EMAIL=false');
        $_ENV['G2G_NOTIFY_EMAIL'] = $_SERVER['G2G_NOTIFY_EMAIL'] = 'false';

        Schema::create('talent_job_postings', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('title')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('talent_job_applications', function ($t) {
            $t->id();
            $t->unsignedBigInteger('job_id');
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        // the columns the controller reads off the organisation; none of the three details is filled in
        Schema::create('org_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('legal_name')->nullable();
            $t->text('registered_address')->nullable();
            $t->string('cin')->nullable();
            $t->string('mobile_no')->nullable();
            $t->string('country_code')->nullable();
            $t->string('email')->nullable();
            $t->string('website')->nullable();
        });
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedTinyInteger('outbound_email_enabled')->default(0);
        });
        DB::table('school_setup')->insert(['id' => self::ORG, 'outbound_email_enabled' => 0]);
        DB::table('org_details')->insert(['sub_institute_id' => self::ORG, 'legal_name' => 'Acme Learning Pvt Ltd']);

        $this->hr = $this->otPerson('Hema', 19);
        $this->job = (int) DB::table('talent_job_postings')->insertGetId(['sub_institute_id' => self::ORG, 'title' => 'Accountant', 'created_by' => $this->hr]);
        $this->application = (int) DB::table('talent_job_applications')->insertGetId([
            'job_id' => $this->job, 'first_name' => 'Asha', 'last_name' => 'Verma', 'email' => 'asha@candidates.invalid', 'status' => 'Pending Review', 'sub_institute_id' => self::ORG,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $before) {
            if ($before === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv($name . '=' . $before);
                $_ENV[$name] = $_SERVER[$name] = $before;
            }
        }

        $this->tearDownOfferTemplateWorld();
        parent::tearDown();
    }

    /** Fills in details of the organisation. @param array<string, mixed> $details */
    private function organisation(array $details): void
    {
        DB::table('org_details')->where('sub_institute_id', self::ORG)->update($details);
    }

    /** The HTML the real sendOfferLetter() gives dompdf for an offer; $signer is the author of the job posting (null: nobody could be found). */
    private function letter(?int $templateId = null, ?int $signer = null): string
    {
        Log::spy();

        $links = \Mockery::mock(OfferLinkService::class);
        $links->shouldReceive('mint')->andReturn(['token' => 'test-token', 'expires_at' => now()->addDays(7)]);
        $controller = new TalentOfferController(\Mockery::mock(EmployeeFactory::class), \Mockery::mock(OfferAcceptanceService::class), $links);

        $offer = $this->otOffer(['application_id' => $this->application, 'job_id' => $this->job, 'template_id' => $templateId === null ? null : (string) $templateId]);

        $captured = null;
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('save')->once();
        Pdf::shouldReceive('loadHTML')->once()->andReturnUsing(function (string $html) use (&$captured, $pdf) {
            $captured = $html;

            return $pdf;
        });

        $request = Request::create('/api/talent-offers', 'POST', ['type' => 'API', 'token' => $this->otToken($this->hr)]);
        $method = new \ReflectionMethod($controller, 'sendOfferLetter');
        $result = $method->invoke(
            $controller, $offer, talent_jobapplication::find($this->application), organizationDetails::where('sub_institute_id', self::ORG)->first(),
            $signer === null ? null : tbluserModel::find($signer), self::ORG, $request
        );

        $this->assertSame(['mailed' => false, 'link_error' => null], $result, 'nothing was sent');
        $this->assertNotNull($captured, 'the letter went to dompdf');

        return $captured;
    }

    /** A template that uses the three details and nothing else, so what it prints is exactly what the organisation has. */
    private function templateOfTheThreeDetails(): int
    {
        return $this->otTemplate(['html_content' => OfferLetterMarkup::toHtml('Signed: {signer_name} | Office: {company_address} | Registration: {company_cin}')]);
    }

    /** The words the controller used to put where a detail was missing. */
    private function assertNoStandInWords(string $html): void
    {
        $this->assertStringNotContainsString('Signer Name', $html);
        $this->assertStringNotContainsString('Address', $html);
        $this->assertDoesNotMatchRegularExpression('/\bCIN\b/', $html);
    }

    // ── nothing filled in ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_standard_letter_of_an_organisation_with_no_address_registration_or_signer_has_no_stand_in_word(): void
    {
        $html = $this->letter();

        $this->assertStringContainsString('We are thrilled to offer you the position of', $html, 'the standard letter');
        $this->assertStringContainsString('at Acme Learning Pvt Ltd.', $html);
        $this->assertNoStandInWords($html);
    }

    public function test_a_template_letter_of_such_an_organisation_has_empty_details_and_no_stand_in_word(): void
    {
        $html = $this->letter($this->templateOfTheThreeDetails());

        $this->assertMatchesRegularExpression('#<div class="letter-body"><p>Signed: \| Office: \| Registration:\s*</p></div>#', $html, 'each missing detail is empty, as the renderer writes any detail the organisation has not set');
        $this->assertNoStandInWords($html);
    }

    public function test_a_blank_value_reads_like_a_missing_one(): void
    {
        $this->organisation(['registered_address' => '   ', 'cin' => '']);

        $this->assertNoStandInWords($this->letter(null, $this->hr));
        $this->assertNoStandInWords($this->letter($this->templateOfTheThreeDetails(), $this->hr));
    }

    // ── filled in ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_details_an_organisation_has_filled_in_are_still_printed(): void
    {
        $this->organisation(['registered_address' => '1 Main Road, Pune', 'cin' => 'U00000MH2020PTC000001']);

        $standard = $this->letter(null, $this->hr);
        $this->assertStringContainsString('1 Main Road, Pune', $standard);
        $this->assertStringContainsString('Hema Tester', $standard, 'the author of the posting signs the letter');
        $this->assertNoStandInWords($standard);

        $template = $this->letter($this->templateOfTheThreeDetails(), $this->hr);
        $this->assertStringContainsString('<p>Signed: Hema Tester | Office: 1 Main Road, Pune | Registration: U00000MH2020PTC000001</p>', $template);
    }

    public function test_the_standard_letter_of_an_organisation_with_no_website_prints_no_sample_website(): void
    {
        // BE-B's report, "seen, not fixed" 4: the view printed `www.example.com` under Website for an organisation that has none: a stand-in word of the same kind
        $html = $this->letter();

        $this->assertStringNotContainsString('example.com', $html);
        $this->assertStringNotContainsString('Website', $html, 'the sidebar has no Website block when there is nothing to put in it');
    }

    public function test_a_website_the_organisation_has_filled_in_is_printed_under_Website(): void
    {
        $this->organisation(['website' => 'www.acme-learning.test']);

        $html = $this->letter();

        $this->assertStringContainsString('www.acme-learning.test', $html);
        $this->assertStringContainsString('Website', $html);
        $this->assertStringNotContainsString('example.com', $html);
    }

    public function test_each_detail_is_judged_on_its_own(): void
    {
        $this->organisation(['cin' => 'U00000MH2020PTC000001']);

        $template = $this->letter($this->templateOfTheThreeDetails());

        $this->assertMatchesRegularExpression('#<p>Signed: \| Office: \| Registration: U00000MH2020PTC000001</p>#', $template, 'only the filled-in detail is printed');
    }
}
