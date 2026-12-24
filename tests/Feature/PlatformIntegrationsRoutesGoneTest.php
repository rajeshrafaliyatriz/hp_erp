<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * The Platform Services "Integrations" page and its API are gone (owner decision, 21 Dec 2026; Docs/platform-services/onboarding/00-PROGRESS.md section 9): the route table holds
 * no `api/platform/integrations` route and no route of IntegrationController, the controller and the outbound-webhook tester are not in the tree, and the `webhook` provider is not
 * declared.
 *
 * What the page only fronted STAYS, and this test says so, so a clean-up that goes one step too far fails here: the Communication accounts API (the place an organisation now saves
 * and tests its mail, SMS and WhatsApp settings), the three testers it uses, the vault table's migration and the declared providers that are still read.
 */
class PlatformIntegrationsRoutesGoneTest extends TestCase
{
    /** @return list<array{method: string, uri: string, action: string}> */
    private function routes(): array
    {
        $this->assertSame(0, Artisan::call('route:list', ['--json' => true]));
        $routes = json_decode(Artisan::output(), true);
        $this->assertIsArray($routes);
        $this->assertNotSame([], $routes);

        return array_map(fn (array $r) => ['method' => (string) $r['method'], 'uri' => (string) $r['uri'], 'action' => (string) $r['action']], $routes);
    }

    public function test_the_route_table_has_no_platform_integrations_route(): void
    {
        $left = array_values(array_filter($this->routes(), fn (array $r) => preg_match('#^api/platform/integrations(/|$)#', $r['uri']) === 1));

        $this->assertSame([], array_map(fn (array $r) => $r['method'] . ' ' . $r['uri'], $left), 'no route is left under /api/platform/integrations');
    }

    public function test_no_route_points_at_the_removed_controller_and_the_files_are_gone(): void
    {
        $left = array_values(array_filter($this->routes(), fn (array $r) => str_contains($r['action'], 'IntegrationController')));

        $this->assertSame([], array_map(fn (array $r) => $r['method'] . ' ' . $r['uri'], $left));
        // The file, not class_exists(): a Composer classmap built before the removal still lists the class and would turn the check into a warning.
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Platform/IntegrationController.php'));
        $this->assertFileDoesNotExist(app_path('Services/Platform/Integrations/WebhookIntegrationTester.php'));
    }

    public function test_asking_for_the_removed_address_is_a_plain_not_found(): void
    {
        $this->getJson('/api/platform/integrations')->assertNotFound();
        $this->postJson('/api/platform/integrations/smtp', [])->assertNotFound();
        $this->postJson('/api/platform/integrations/smtp/test', [])->assertNotFound();
        $this->deleteJson('/api/platform/integrations/smtp')->assertNotFound();
    }

    public function test_the_outbound_webhook_provider_is_not_declared_and_the_ones_still_read_are(): void
    {
        $declared = array_keys((array) config('platform_services.integrations'));

        $this->assertNotContains('webhook', $declared);
        foreach (['smtp', 'sms', 'whatsapp', 'gemini', 'n8n', 'fcm', 'google_calendar', 'lms_partners'] as $stays) {
            $this->assertContains($stays, $declared, "{$stays} is still declared (Communication's other-connections line reads this list)");
        }
    }

    public function test_what_the_page_only_fronted_is_still_there(): void
    {
        $uris = array_column($this->routes(), 'uri');

        foreach (['api/platform/communication/accounts', 'api/platform/communication/accounts/{key}', 'api/platform/communication/accounts/{key}/test'] as $stays) {
            $this->assertContains($stays, $uris, "{$stays} stays: it is where the accounts are saved and tested now");
        }
        foreach (['SmtpIntegrationTester', 'SmsIntegrationTester', 'WhatsappIntegrationTester', 'IntegrationTester'] as $stays) {
            $this->assertFileExists(app_path("Services/Platform/Integrations/{$stays}.php"), "{$stays} is shared with the Communication accounts and the delivery screens");
        }
        $this->assertNotSame([], glob(database_path('migrations/*_create_g2g_integration_credentials_table.php')) ?: [], 'the vault table keeps its migration');
    }
}
