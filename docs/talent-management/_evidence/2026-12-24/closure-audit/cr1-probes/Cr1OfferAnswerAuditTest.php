<?php

namespace Cr1Probes;

use App\Domain\Audit\AuditContext;
use App\Http\Controllers\talent\OfferResponseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Talent\ClosureBe2OfferAnswerAuditTest;

/**
 * CR1-5: what the PUBLIC offer answer stores. BE-2's tests look for the e-mail address, the phone, the salary and the typed note in the stored line and find none.
 * They never look at the request context the Audit module adds to every line: the candidate's IP address and browser string.
 *
 * Re-uses BE-2's own world (setUp of the parent class). Run only this test:
 *   php vendor/phpunit/phpunit/phpunit -c phpunit.xml <this file> --no-coverage --filter test_cr1
 */
class Cr1OfferAnswerAuditTest extends ClosureBe2OfferAnswerAuditTest
{
    private function parentPrivate(string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(ClosureBe2OfferAnswerAuditTest::class, $method);
        $m->setAccessible(true);

        return $m->invoke($this, ...$args);
    }

    public function test_cr1_the_candidates_ip_address_and_browser_are_stored_in_the_audit_line(): void
    {
        $sent = $this->parentPrivate('sentOffer');

        // PHPUnit runs in the console, where the Audit module records the command and not the request. In production this is a web request: say so.
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $console->setAccessible(true);
        $console->setValue($this->app, false);

        AuditContext::beginRequest();
        $request = Request::create('/api/offer-response/' . $sent['token'], 'POST', ['decision' => 'accepted', 'note' => 'PRIVATE-NOTE-CR1'], [], [], [
            'REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'CR1-Browser/1.0 (candidate laptop)',
        ]);
        $request->headers->set('Accept', 'application/json');
        $this->app->instance('request', $request);
        $response = app(OfferResponseController::class)->respond($request, $sent['token']);

        $row = DB::table('g2g_event')->where('type', 'recruitment.offer_accepted_by_candidate')->first();
        fwrite(STDERR, "\n[CR1-5] HTTP " . $response->getStatusCode() . "\n[CR1-5] stored line: summary=" . $row->summary . "\n[CR1-5] stored line: metadata=" . $row->metadata . "\n");

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('203.0.113.9', (string) json_encode($row), 'the candidate\'s IP address is not stored in the line');
    }
}
