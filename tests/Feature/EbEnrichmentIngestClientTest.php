<?php

namespace Tests\Feature;

use App\Services\Integrations\EbEnrichmentIngestClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * EbEnrichmentIngestClient: the new PHP -> Enterprise Brain (hpbrain_backend) ingest call.
 * Every request is faked (Http::preventStrayRequests); nothing real is contacted. Mirrors
 * BlogNewsletterConnectorsTest's Http::fake()/Http::assertSent() pattern.
 */
class EbEnrichmentIngestClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['cross_product.jwt_secret' => '', 'cross_product.eb_base_url' => '']);
    }

    private function document(): array
    {
        return [
            'document_id' => '42',
            'title' => 'Why schools are replacing their ERP',
            'content' => 'Many school groups are replacing their fee and attendance ERP this year.',
            'document_type' => 'blog_feed',
            'summary' => null,
            'tags' => [],
            'author' => 'Acme Blog Feed',
            'mentions' => [],
        ];
    }

    public function test_it_is_not_configured_until_both_the_secret_and_the_base_url_are_set(): void
    {
        $client = new EbEnrichmentIngestClient();
        $this->assertFalse($client->isConfigured());

        config(['cross_product.jwt_secret' => 'a-shared-secret']);
        $this->assertFalse($client->isConfigured());

        config(['cross_product.eb_base_url' => 'https://eb.example.test']);
        $this->assertTrue($client->isConfigured());
    }

    public function test_an_unconfigured_client_makes_no_request_and_reports_not_configured(): void
    {
        $client = new EbEnrichmentIngestClient();

        $result = $client->ingestDocument('41', 'g2g_ingestion_source:42:2025-12-05T07:00:00+00:00', $this->document());

        $this->assertFalse($result['ok']);
        $this->assertSame('not_configured', $result['error']);
        Http::assertNothingSent();
    }

    public function test_a_successful_call_sends_the_pinned_contract_shape_with_a_bearer_jwt_and_reports_processed(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::fake(['eb.example.test/*' => Http::response(['status' => 'processed', 'result' => ['entity_id' => 'ent_1']], 200)]);

        $dedupKey = 'g2g_ingestion_source:42:2025-12-05T07:00:00+00:00';
        $result = (new EbEnrichmentIngestClient())->ingestDocument('41', $dedupKey, $this->document());

        $this->assertTrue($result['ok']);
        $this->assertSame(200, $result['status']);
        $this->assertSame('processed', $result['data']['status']);

        Http::assertSent(function ($request) use ($dedupKey) {
            $this->assertSame('https://eb.example.test/api/v1/graph/41/ingest/document', $request->url());
            $this->assertSame('POST', $request->method());

            $auth = $request->header('Authorization')[0] ?? '';
            $this->assertStringStartsWith('Bearer ', $auth);
            $jwt = substr($auth, 7);
            [$headerB64, $payloadB64, $signatureB64] = explode('.', $jwt);
            $header = json_decode(base64_decode(strtr($headerB64, '-_', '+/')), true);
            $payload = json_decode(base64_decode(strtr($payloadB64, '-_', '+/')), true);
            $this->assertSame('HS256', $header['alg']);
            $this->assertSame('JWT', $header['typ']);
            $this->assertTrue($payload['is_service']);
            $this->assertSame('G2G', $payload['iss']);
            $this->assertSame('41', $payload['tenant_id']);
            $this->assertSame('system:ingest-command', $payload['on_behalf_of']);
            $this->assertLessThanOrEqual(61, $payload['exp'] - $payload['iat']);

            $expectedSignature = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$headerB64}.{$payloadB64}", 'a-shared-secret', true)), '+/', '-_'), '=');
            $this->assertSame($expectedSignature, $signatureB64, 'the signature must verify against the shared secret');

            $body = $request->data();
            $this->assertSame('G2G', $body['source_product']);
            $this->assertSame($dedupKey, $body['dedup_key']);
            $this->assertSame('42', $body['document']['document_id']);
            $this->assertSame('Why schools are replacing their ERP', $body['document']['title']);

            return true;
        });
    }

    public function test_a_4xx_response_is_reported_as_a_failure_not_a_fabricated_success(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::fake(['eb.example.test/*' => Http::response(['error' => 'empty_payload'], 422)]);

        $result = (new EbEnrichmentIngestClient())->ingestDocument('41', 'k', $this->document());

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertSame('empty_payload', $result['error']);
    }

    public function test_a_connection_failure_is_reported_as_a_failure_and_never_throws(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::fake(['eb.example.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('Connection refused')]);

        $result = (new EbEnrichmentIngestClient())->ingestDocument('41', 'k', $this->document());

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $result['status']);
        $this->assertStringContainsString('request_failed', $result['error']);
    }

    private function activity(): array
    {
        return [
            'activity_id' => '227',
            'event' => 'leave_pending',
            'occurred_at' => '2026-12-01T00:00:00+00:00',
            'events' => [
                [
                    'entity_type' => 'Person',
                    'entity_id' => '61',
                    'attributes' => [
                        'from_date' => '2026-12-01',
                        'to_date' => '2026-12-03',
                        'chargeable_days' => '3.00',
                        'status' => 'pending',
                    ],
                ],
            ],
        ];
    }

    public function test_ingest_activity_an_unconfigured_client_makes_no_request_and_reports_not_configured(): void
    {
        $client = new EbEnrichmentIngestClient();

        $result = $client->ingestActivity('41', 'hrms_emp_leaves:227', $this->activity());

        $this->assertFalse($result['ok']);
        $this->assertSame('not_configured', $result['error']);
        Http::assertNothingSent();
    }

    public function test_ingest_activity_a_successful_call_sends_the_pinned_contract_shape_with_a_bearer_jwt_and_reports_processed(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::fake(['eb.example.test/*' => Http::response(['status' => 'processed', 'result' => ['entity_id' => 'ent_1']], 200)]);

        $dedupKey = 'hrms_emp_leaves:227';
        $result = (new EbEnrichmentIngestClient())->ingestActivity('41', $dedupKey, $this->activity());

        $this->assertTrue($result['ok']);
        $this->assertSame(200, $result['status']);
        $this->assertSame('processed', $result['data']['status']);

        Http::assertSent(function ($request) use ($dedupKey) {
            $this->assertSame('https://eb.example.test/api/v1/graph/41/ingest/activity', $request->url());
            $this->assertSame('POST', $request->method());

            $auth = $request->header('Authorization')[0] ?? '';
            $this->assertStringStartsWith('Bearer ', $auth);
            $jwt = substr($auth, 7);
            [$headerB64, $payloadB64, $signatureB64] = explode('.', $jwt);
            $header = json_decode(base64_decode(strtr($headerB64, '-_', '+/')), true);
            $payload = json_decode(base64_decode(strtr($payloadB64, '-_', '+/')), true);
            $this->assertSame('HS256', $header['alg']);
            $this->assertTrue($payload['is_service']);
            $this->assertSame('G2G', $payload['iss']);
            $this->assertSame('41', $payload['tenant_id']);

            $body = $request->data();
            $this->assertSame('G2G', $body['source_product']);
            $this->assertSame($dedupKey, $body['dedup_key']);
            $this->assertSame('227', $body['activity']['activity_id']);
            $this->assertSame('leave_pending', $body['activity']['event']);
            $this->assertSame('Person', $body['activity']['events'][0]['entity_type']);
            $this->assertArrayNotHasKey('document', $body);

            return true;
        });
    }

    public function test_ingest_activity_a_4xx_response_is_reported_as_a_failure_not_a_fabricated_success(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::fake(['eb.example.test/*' => Http::response(['error' => 'source_product_mismatch'], 422)]);

        $result = (new EbEnrichmentIngestClient())->ingestActivity('41', 'k', $this->activity());

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertSame('source_product_mismatch', $result['error']);
    }

    public function test_ingest_activity_a_connection_failure_is_reported_as_a_failure_and_never_throws(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::fake(['eb.example.test/*' => fn () => throw new \Illuminate\Http\Client\ConnectionException('Connection refused')]);

        $result = (new EbEnrichmentIngestClient())->ingestActivity('41', 'k', $this->activity());

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $result['status']);
        $this->assertStringContainsString('request_failed', $result['error']);
    }
}
