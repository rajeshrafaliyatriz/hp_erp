<?php

namespace Tests\Feature\Communication\Api;

use App\Domain\Communication\Store\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Who may call the Communication API (CONTRACT.md 9 and 4 of the common rules): one READ endpoint and one WRITE endpoint, each asked by a person with the right, a person of another
 * organisation, a person without the right, and nobody; and the route table itself, so that a gate weakened by a later edit is seen here and not by a customer.
 * Through the real routes, middleware and rights matrix on the in-memory database.
 */
class RightsMatrixApiTest extends TestCase
{
    use BuildsCommunicationApiWorld;

    private const ALL = ['view', 'add', 'edit', 'delete'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCommunicationApiWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownCommunicationApiWorld();
        parent::tearDown();
    }

    public function test_the_read_endpoint_answers_the_right_person_own_organisation_only_and_refuses_the_rest(): void
    {
        $this->mailbox(self::T, 'default', 'Mine', 'mine@example.test');
        $this->mailbox(self::T2, 'default', 'Theirs', 'theirs@example.test');

        // with the right: their own organisation's accounts
        $own = $this->comm('GET', '/accounts', $this->person('hr_manager', ['organization' => ['view']]))->assertOk();
        $this->assertSame(['Mine'], array_column($own->json('data.accounts'), 'label'));

        // a person of another organisation, with the right THERE: the other organisation's own list, and never the first one's
        $theirs = $this->comm('GET', '/accounts', $this->person('hr_manager', ['organization' => ['view']], self::T2))->assertOk();
        $this->assertSame(['Theirs'], array_column($theirs->json('data.accounts'), 'label'));
        $this->assertStringNotContainsString('mine@example.test', $theirs->getContent());

        // a person who has a role but no right on any module row
        $none = $this->comm('GET', '/accounts', $this->person('hr_manager', []))->assertForbidden();
        $this->assertFalse($none->json('status'));

        // a person with a right on a different verb only
        $this->comm('GET', '/accounts', $this->person('hr_manager', ['hrms' => ['edit']]))->assertForbidden();

        // nobody (the client keeps the last person's header until it is flushed)
        $this->flushHeaders();
        $this->getJson('/api/platform/communication/accounts')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer not-a-token'])->getJson('/api/platform/communication/accounts')->assertStatus(401);
    }

    /** A person whose only right is on the row of Communication itself (D15), with the given verbs. */
    private function holderOfTheCommunicationRow(array $verbs, int $tenant = self::T): array
    {
        $menu = DB::table('tblmenumaster_g2g')->where('access_link', '/platform-services/communication')->value('id')
            ?? DB::table('tblmenumaster_g2g')->insertGetId(['menu_name' => 'Communication', 'access_link' => '/platform-services/communication', 'status' => 0]);
        $person = $this->person('administrator', [], $tenant);

        DB::table('tblgroupwise_rights_g2g')->insert(
            ['sub_institute_id' => $tenant, 'menu_id' => (int) $menu, 'profile_id' => $person['profile']]
            + array_combine(array_map(fn (string $verb) => "can_{$verb}", $verbs), array_fill(0, count($verbs), 1)),
        );

        return $person;
    }

    public function test_the_row_of_communication_itself_gives_an_administrator_every_verb_and_nobody_else_anything(): void
    {
        $this->mailbox(self::T);
        $admin = $this->holderOfTheCommunicationRow(['view', 'add', 'edit', 'delete']);
        $looker = $this->holderOfTheCommunicationRow(['view']);

        // the four verbs, with no module row at all
        $this->comm('GET', '/overview', $admin)->assertOk();
        $this->comm('GET', '/messages', $admin)->assertOk();
        $this->comm('PUT', '/rules', $admin, ['mode' => 'sandbox'])->assertOk();
        $this->assertSame('sandbox', Settings::mode(self::T));
        $this->comm('POST', '/explain', $admin, [])->assertStatus(422);   // past the gate: refused by the validation, not by the right
        $this->comm('DELETE', '/accounts/smtp:999', $admin)->assertNotFound();   // past the gate: the account is not there

        // a person who may only look is stopped at every write
        $this->comm('GET', '/accounts', $looker)->assertOk();
        $this->comm('PUT', '/rules', $looker, ['mode' => 'live'])->assertForbidden();
        $this->comm('POST', '/send', $looker, [])->assertForbidden();
        $this->comm('DELETE', '/accounts/smtp:999', $looker)->assertForbidden();
        $this->assertSame('sandbox', Settings::mode(self::T), 'the refused write changed nothing');

        // a person with neither row, and an administrator of ANOTHER organisation, get nothing of this organisation
        $this->comm('GET', '/accounts', $this->person('administrator', []))->assertForbidden();
        $this->assertSame('observe', Settings::mode(self::T2));
        $this->comm('PUT', '/rules', $this->holderOfTheCommunicationRow(['view', 'add', 'edit', 'delete'], self::T2), ['mode' => 'sandbox'])->assertOk();
        $this->assertSame('sandbox', Settings::mode(self::T2));
        $this->assertSame('sandbox', Settings::mode(self::T), 'and the first organisation is as it was');
    }

    public function test_the_write_endpoint_changes_only_the_callers_organisation_and_needs_the_edit_right(): void
    {
        $editor = $this->person('hr_manager', ['organization' => ['view', 'edit']]);
        $viewer = $this->person('hr_manager', ['organization' => ['view']]);
        $other = $this->person('hr_manager', ['organization' => ['view', 'edit']], self::T2);

        $this->comm('PUT', '/rules', $viewer, ['mode' => 'sandbox'])->assertForbidden();
        $this->comm('PUT', '/rules', $this->person('hr_manager', []), ['mode' => 'sandbox'])->assertForbidden();
        $this->flushHeaders();
        $this->putJson('/api/platform/communication/rules', ['mode' => 'sandbox'])->assertStatus(401);
        $this->assertSame(0, DB::table('tenant_setting')->count(), 'not one refusal wrote anything');

        $this->comm('PUT', '/rules', $editor, ['mode' => 'sandbox'])->assertOk();
        $this->assertSame('sandbox', Settings::mode(self::T));
        $this->assertSame('observe', Settings::mode(self::T2), 'the other organisation is not touched');

        // the other organisation's editor reaches only their own settings, whatever organisation the request names
        $this->comm('PUT', '/rules?sub_institute_id=' . self::T . '&selected_institute_id=' . self::T, $other, ['mode' => 'sandbox', 'sub_institute_id' => self::T])->assertOk();
        $this->assertSame(2, DB::table('tenant_setting')->count());
        $this->assertSame(1, DB::table('tenant_setting')->where('sub_institute_id', self::T)->count(), 'organisation 1 still has only its own one row');
    }

    public function test_every_route_asks_for_the_right_of_its_own_verb(): void
    {
        $expected = [
            'DELETE accounts/{key}' => 'delete',
            'DELETE templates/{type}/{channel}' => 'delete',
            'GET accounts' => 'view',
            'GET message-types' => 'view',
            'GET messages' => 'view',
            'GET messages/{id}' => 'view',
            'GET overview' => 'view',
            'GET rules' => 'view',
            'GET templates/{type}' => 'view',
            'POST accounts' => 'add',
            'POST accounts/{key}/test' => 'edit',
            'POST explain' => 'add',
            'POST messages/{id}/retry' => 'edit',
            'POST send' => 'add',
            'POST templates/{type}/{channel}/preview' => 'edit',
            'POST templates/{type}/{channel}/test' => 'edit',
            'PUT accounts/{key}' => 'edit',
            'PUT rules' => 'edit',
            'PUT templates/{type}/{channel}' => 'edit',
        ];

        $found = [];
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/platform/communication')) {
                continue;
            }

            $gate = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'platformright:'));

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $found[$method . ' ' . substr($route->uri(), strlen('api/platform/communication/'))] = $gate === null ? 'NO GATE' : substr($gate, strrpos($gate, ',') + 1);
            }
        }
        ksort($found);

        $this->assertSame($expected, $found, 'a route whose gate is weaker than its verb, or missing, lets a person past the first door');
    }

    public function test_every_gate_is_the_module_row_or_the_row_of_communication_itself_and_the_self_service_route_asks_only_for_a_token(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/platform/communication')) {
                $gate = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'platformright:'));
                $this->assertMatchesRegularExpression('~^platformright:/platform-services/workflow\?module=\{module\}\|/platform-services/communication,(view|add|edit|delete)$~', (string) $gate, $route->uri());
            }

            if ($route->uri() === 'api/account/communication') {
                $middleware = $route->gatherMiddleware();
                $this->assertContains('api.token', $middleware);
                $this->assertEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'platformright:')), 'the person\'s own choices are not a rights-gated screen');
            }
        }
    }
}
