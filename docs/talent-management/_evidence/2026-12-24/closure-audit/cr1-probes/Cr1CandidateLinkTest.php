<?php

namespace Cr1Probes;

use App\Domain\Audit\AuditContext;
use App\Http\Controllers\talent\OfferResponseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Talent\ClosureBe2OfferAnswerAuditTest;

/**
 * CR1-6 / CR1-7: what a CANDIDATE reads on the public link.
 *   a) the account with the candidate's address is disabled: the sentence written for HR reaches the candidate;
 *   b) (not provable on sqlite: the 1062 handler of OfferAcceptanceService reads MySQL's error code; described in the report from the source)
 *   c) the offer was expired by the requisition's delete: the page still shows the letter's facts, and Accept then answers with the word "expired".
 *
 * Re-uses BE-2's own world (setUp of the parent class). Run only these:
 *   php vendor/phpunit/phpunit/phpunit -c phpunit.xml <this file> --no-coverage --filter test_cr1
 */
class Cr1CandidateLinkTest extends ClosureBe2OfferAnswerAuditTest
{
    private function parentPrivate(string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(ClosureBe2OfferAnswerAuditTest::class, $method);
        $m->setAccessible(true);

        return $m->invoke($this, ...$args);
    }

    /** @return array{0:int, 1:array<string,mixed>} */
    private function answerAs(string $token, string $decision): array
    {
        AuditContext::beginRequest();
        $request = Request::create('/api/offer-response/' . $token, 'POST', ['decision' => $decision]);
        $request->headers->set('Accept', 'application/json');
        $this->app->instance('request', $request);
        $response = app(OfferResponseController::class)->respond($request, $token);

        return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), true)];
    }

    public function test_cr1_a_disabled_account_sentence_is_shown_to_the_candidate(): void
    {
        $sent = $this->parentPrivate('sentOffer');
        DB::table('tbluser')->insert(['sub_institute_id' => 6431, 'first_name' => 'Asha', 'email' => 'asha.patel@example.test', 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);

        [$status, $body] = $this->answerAs($sent['token'], 'accepted');

        fwrite(STDERR, "\n[CR1-6a] the candidate's page gets HTTP $status: " . json_encode($body) . "\n");
        $this->assertSame(422, $status);
        $this->assertStringNotContainsString('HR must', (string) ($body['message'] ?? ''), 'the candidate is told to wait for HR, in words written for HR');
    }

    public function test_cr1_an_offer_expired_by_the_requisition_delete_still_shows_its_facts_and_then_refuses(): void
    {
        Schema::create('institute_detail', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('organization_name')->nullable();
        });
        DB::table('institute_detail')->insert(['sub_institute_id' => 6431, 'organization_name' => 'Acme Learning']);
        Schema::table('talent_job_postings', function ($t) {
            $t->string('location')->nullable();
            $t->string('employment_type')->nullable();
        });
        $sent = $this->parentPrivate('sentOffer');
        DB::table('talent_offers')->where('id', $sent['offer'])->update(['status' => 'expired']);   // what BE-1's delete does to a sent offer

        $show = app(OfferResponseController::class)->show(Request::create('/api/offer-response/' . $sent['token'], 'GET'), $sent['token']);
        [$status, $body] = $this->answerAs($sent['token'], 'accepted');

        fwrite(STDERR, "\n[CR1-7] page shows (HTTP " . $show->getStatusCode() . '): ' . $show->getContent() . "\n[CR1-7] Accept then answers HTTP $status: " . json_encode($body) . "\n");
        $this->assertSame(410, $show->getStatusCode(), 'the page for a closed offer should say so before the candidate decides');
    }
}
