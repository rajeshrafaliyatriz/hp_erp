<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\TalentOfferController;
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
 * The offer form's template_id (22 Dec 2026, Offer templates): TalentOfferController::store accepts an ACTIVE template of the caller's own organisation, or nothing (the
 * standard letter), and refuses everything else with 422 "Choose one of this organisation's letter templates." before anything is written.
 *
 * `store` is the real method, called with a real Sanctum token on in-memory sqlite. Its later steps (the PDF, the storage disk, the candidate's link, the e-mail) are not
 * part of this test and nothing here can send anything: every request either stops at the template check, stops at the rejected-candidate gate right after it (a request
 * that passes the template check lands there, which is how "accepted" is observed without side effects), or belongs to a candidate with no e-mail address, for whom
 * `sendOfferLetter` returns before it renders or sends.
 */
class OfferTemplateOfferStoreTest extends TestCase
{
    use BuildsOfferTemplateWorld;

    private const REFUSAL = "Choose one of this organisation's letter templates.";

    private const REJECTED = 'This candidate was rejected, so an offer cannot be made.';

    private int $hr;

    private int $job;

    private int $rejectedApplication;

    private int $application;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOfferTemplateWorld();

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
        // hand-built (its migration asks information_schema, which only MariaDB answers): the columns the offer form's checks read
        Schema::create('talent_offer_acceptances', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('offer_id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('decision', 20)->default('pending');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('org_details', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('legal_name')->nullable();
        });

        // the e-mail gate asks the organisation whether it may send e-mail; here it may not, which is also what keeps this test from sending anything
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedTinyInteger('outbound_email_enabled')->default(0);
        });
        DB::table('school_setup')->insert(['id' => self::ORG, 'outbound_email_enabled' => 0]);
        DB::table('org_details')->insert(['sub_institute_id' => self::ORG, 'legal_name' => 'Acme Learning Pvt Ltd']);
        $this->hr = $this->otPerson('Hema', 19);
        $this->job = (int) DB::table('talent_job_postings')->insertGetId(['sub_institute_id' => self::ORG, 'title' => 'Accountant', 'created_by' => $this->hr]);
        $this->rejectedApplication = (int) DB::table('talent_job_applications')->insertGetId([
            'job_id' => $this->job, 'first_name' => 'Rita', 'last_name' => 'Rejected', 'email' => 'rita@example.test', 'status' => 'Rejected', 'sub_institute_id' => self::ORG,
        ]);
        // a candidate with no e-mail address: the offer is saved and the letter step returns before it renders or sends
        $this->application = (int) DB::table('talent_job_applications')->insertGetId([
            'job_id' => $this->job, 'first_name' => 'Asha', 'last_name' => 'Verma', 'email' => null, 'status' => 'Pending Review', 'sub_institute_id' => self::ORG,
        ]);
    }

    protected function tearDown(): void
    {
        $this->tearDownOfferTemplateWorld();
        parent::tearDown();
    }

    /**
     * Posts an offer as the HR person. Returns [status, body].
     *
     * @param  array<string, mixed> $over
     * @return array{0:int, 1:array<string, mixed>}
     */
    private function postOffer(array $over = [], ?int $application = null): array
    {
        $request = Request::create('/api/talent-offers', 'POST', $over + [
            'type' => 'API', 'token' => $this->otToken($this->hr), 'application_id' => $application ?? $this->rejectedApplication, 'job_id' => $this->job,
            'position' => 'Senior Accountant', 'salary' => '90000', 'start_date' => '2027-02-01', 'sub_institute_id' => self::ORG, 'user_id' => $this->hr,
        ]);
        $request->headers->set('Accept', 'application/json');

        $response = app(TalentOfferController::class)->store($request);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    // ── refused ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_template_that_does_not_exist_is_refused(): void
    {
        [$status, $json] = $this->postOffer(['template_id' => 9999]);

        $this->assertSame(422, $status);
        $this->assertSame(self::REFUSAL, $json['message']);
        $this->assertSame(0, $json['status']);
    }

    public function test_another_organisations_template_is_refused_even_though_it_is_active(): void
    {
        $theirs = $this->otTemplate(['title' => 'THEIRS', 'status' => 1], self::OTHER_ORG);

        [$status, $json] = $this->postOffer(['template_id' => $theirs]);

        $this->assertSame(422, $status);
        $this->assertSame(self::REFUSAL, $json['message']);
        $this->assertSame(0, DB::table('talent_offers')->count());
    }

    public function test_an_archived_template_is_refused(): void
    {
        $archived = $this->otTemplate(['title' => 'Archived', 'status' => 0]);
        $unset = $this->otTemplate(['title' => 'No status', 'status' => null]);

        foreach ([$archived, $unset] as $template) {
            [$status, $json] = $this->postOffer(['template_id' => $template]);

            $this->assertSame(422, $status, (string) $template);
            $this->assertSame(self::REFUSAL, $json['message']);
        }
    }

    public function test_a_template_id_that_is_not_an_id_is_refused(): void
    {
        $this->otTemplate();

        foreach (['standard', '1abc', '-1', '1.5', '0', ['1']] as $junk) {
            [$status, $json] = $this->postOffer(['template_id' => $junk]);

            $this->assertSame(422, $status, json_encode($junk));
            $this->assertSame(self::REFUSAL, $json['message'], json_encode($junk));
        }
    }

    // ── accepted ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_empty_template_id_is_the_standard_letter_and_passes_the_check(): void
    {
        foreach ([[], ['template_id' => ''], ['template_id' => null], ['template_id' => '   ']] as $over) {
            [$status, $json] = $this->postOffer($over);

            $this->assertSame(422, $status, json_encode($over));
            $this->assertSame(self::REJECTED, $json['message'], 'it got as far as the rejected-candidate gate, so the template check passed: ' . json_encode($over));
        }
    }

    public function test_an_active_template_of_the_callers_organisation_passes_the_check(): void
    {
        $mine = $this->otTemplate(['title' => 'Mine', 'status' => 1]);

        foreach ([$mine, (string) $mine] as $value) {
            [$status, $json] = $this->postOffer(['template_id' => $value]);

            $this->assertSame(422, $status);
            $this->assertSame(self::REJECTED, $json['message'], 'past the template check');
        }
    }

    public function test_the_chosen_template_is_kept_on_the_offer(): void
    {
        $mine = $this->otTemplate(['title' => 'Mine', 'status' => 1]);

        [$status, $json] = $this->postOffer(['template_id' => (string) $mine], $this->application);

        $this->assertSame(200, $status, json_encode($json));
        $offer = DB::table('talent_offers')->first();
        $this->assertSame((string) $mine, $offer->template_id, 'a letter made later (after an approval chain) is made from the same template');
        $this->assertSame(self::ORG, (int) $offer->sub_institute_id);

        $another = (int) DB::table('talent_job_applications')->insertGetId([
            'job_id' => $this->job, 'first_name' => 'Bimal', 'last_name' => 'Rao', 'email' => null, 'status' => 'Pending Review', 'sub_institute_id' => self::ORG,
        ]);
        [$status, $json] = $this->postOffer([], $another);
        $this->assertSame(200, $status, json_encode($json));
        $this->assertNull(DB::table('talent_offers')->orderByDesc('id')->first()->template_id, 'no template: the standard letter');
    }

    public function test_the_other_fields_still_validate_as_before(): void
    {
        [$status, $json] = $this->postOffer(['position' => '']);
        $this->assertSame(422, $status);
        $this->assertSame('The position field is required.', $json['message']);

        [$status, $json] = $this->postOffer(['application_id' => 99999]);
        $this->assertSame(422, $status);
        $this->assertSame('The selected application id is invalid.', $json['message']);
    }

    // ── the letter the controller hands to dompdf ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Runs the real sendOfferLetter() for an offer, with dompdf, the link service and the log replaced, and returns the HTML it gave dompdf. Nothing is written to disk,
     * stored or sent: the e-mail gate of the organisation is closed (see setUp) and the PDF is never made.
     */
    private function htmlGivenToDompdf(?int $templateId): string
    {
        Log::spy();

        $links = \Mockery::mock(OfferLinkService::class);
        $links->shouldReceive('mint')->andReturn(['token' => 'test-token', 'expires_at' => now()->addDays(7)]);
        $controller = new TalentOfferController(\Mockery::mock(EmployeeFactory::class), \Mockery::mock(OfferAcceptanceService::class), $links);

        DB::table('talent_job_applications')->where('id', $this->application)->update(['email' => 'asha@example.test']);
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
            $controller, $offer, talent_jobapplication::find($this->application), organizationDetails::where('sub_institute_id', self::ORG)->first(), null, self::ORG, $request
        );

        $this->assertSame(['mailed' => false, 'link_error' => null], $result, 'nothing was sent');
        $this->assertNotNull($captured, 'the letter went to dompdf');

        return $captured;
    }

    public function test_the_letter_made_for_an_offer_with_a_template_is_the_templates(): void
    {
        $template = $this->otTemplate(['title' => 'Wording', 'html_content' => OfferLetterMarkup::toHtml("Dear {candidate_name},

Join **{company_name}** as {position}.")]);

        $html = $this->htmlGivenToDompdf($template);

        $this->assertStringContainsString('<div class="letter-body"><p>Dear Asha Verma,</p><p>Join <strong>Acme Learning Pvt Ltd</strong> as Senior Accountant.</p></div>', $html);
        $this->assertStringNotContainsString('We are thrilled', $html);
    }

    public function test_the_letter_made_for_an_offer_with_no_template_is_the_standard_one(): void
    {
        $html = $this->htmlGivenToDompdf(null);

        $this->assertStringContainsString('We are thrilled to offer you the position of', $html);
        $this->assertStringContainsString('at Acme Learning Pvt Ltd.', $html);
        $this->assertStringNotContainsString('class="letter-body"', $html);
    }
}
