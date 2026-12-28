<?php

namespace Tests\Feature\CustomerPortal;

use App\Domain\CustomerPortal\Auth\LoginId;
use App\Domain\CustomerPortal\Auth\PortalPasswords;
use App\Domain\CustomerPortal\PortalAccess;
use App\Http\Controllers\Api\Crm\PortalAccessController;
use App\Models\auth\tbluserModel;
use App\Support\PersonalAccessTokenResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The Customer Portal's access rules (docs/customer-portal/CONTRACT.md section 3), end to end through its own routes. Runs on SQLite with the portal's real
 * migrations and, of the older tables, the columns the code reads.
 *
 * Organisations 1 (Bluebird) and 2 (Cedar) belong to supplier 1; organisation 3 (Delta) to supplier 2. Contacts 11 and 12 are Bluebird's, 21 Cedar's, 31 Delta's.
 */
class PortalAccessControlTest extends TestCase
{
    private const PASSWORD = 'harbour-lantern-42';

    private const WRONG = 'not-the-password-1';

    protected function setUp(): void
    {
        parent::setUp();
        config(['documents.disk' => 'digitalocean', 'portal.demo_tenants' => [], 'portal.url' => null]);
        Storage::fake('digitalocean');
        $this->tables();
        $this->world();
    }

    public function test_a_customer_reaches_only_their_own_organisation_and_supplier(): void
    {
        $this->account(1, 11);
        $token = $this->signIn('asha@bluebird.test');

        $this->portal($token)->getJson('/api/portal/me')->assertOk()
            ->assertJsonPath('data.organization.name', 'Bluebird School')->assertJsonPath('data.supplier.name', 'Acme Software')->assertJsonPath('data.permissions.billing', true);
        $this->assertSame(['1001'], array_column($this->portal($token)->getJson('/api/portal/products')->assertOk()->json('data'), 'id'));
        $this->assertSame(['401'], array_column($this->portal($token)->getJson('/api/portal/tickets')->assertOk()->json('data'), 'id'));

        foreach (['products/2001', 'products/3001', 'tickets/403', 'tickets/404', 'tickets/403/files/1', 'quotes/603', 'quotes/604', 'quotes/603/pdf',
            'invoices/704', 'invoices/705', 'invoices/704/pdf'] as $path) {
            $this->portal($token)->getJson("/api/portal/{$path}")->assertNotFound();
        }
        $this->portal($token)->postJson('/api/portal/tickets/403/replies', ['message' => 'Hello'])->assertNotFound();
        $this->assertSame(0, DB::table('crm_ticket_comments')->where('ticket_id', 403)->count());

        $dashboard = $this->portal($token)->getJson('/api/portal/dashboard')->assertOk()->json('data');
        $this->assertSame(['1001'], array_column($dashboard['products'], 'id'));
        $this->assertSame(['step', 'ticket', 'invoice'], array_column($dashboard['actions'], 'type'));
        $this->assertSame(1, $dashboard['openTickets']);
        $this->assertSame(1, $dashboard['unpaid']['count']);
        $this->assertEquals([['currency' => 'INR', 'amount' => 800]], $dashboard['unpaid']['totals']);

        // Another organisation's product cannot be named, and the organisation and tenant of a new ticket never come from the request.
        $this->portal($token)->postJson('/api/portal/tickets', ['subject' => 'x', 'description' => 'y', 'productId' => 2001])->assertStatus(422);
        $created = $this->portal($token)->postJson('/api/portal/tickets', ['subject' => 'Reports are slow', 'description' => 'Since Monday.', 'productId' => 1001,
            'organizationId' => 2, 'organization_id' => 2, 'sub_institute_id' => 2])->assertCreated();
        $row = DB::table('crm_tickets')->where('id', $created->json('data.id'))->first();
        $this->assertSame([1, 1, 11, 1001, 901, 1, 'portal', 'Open', null], [
            (int) $row->sub_institute_id, (int) $row->organization_id, (int) $row->contact_id, (int) $row->customer_product_id, (int) $row->assigned_to,
            (int) $row->portal_visible, $row->source, $row->status, $row->created_by,
        ]);
        $this->assertSame(1, DB::table('task_management_notifications')->where('user_id', 901)->where('type', 'portal_ticket')->count());
    }

    public function test_employee_and_portal_tokens_do_not_open_each_others_doors(): void
    {
        $employee = $this->employeeToken(1, 902);
        $this->assertNotNull(PersonalAccessTokenResolver::findToken($employee), 'a working employee token');
        $this->portal($employee)->getJson('/api/portal/me')->assertUnauthorized();
        $this->portal($employee)->getJson('/api/portal/quotes')->assertUnauthorized();

        $this->account(1, 11);
        $portal = $this->signIn('asha@bluebird.test');
        $this->portal($portal)->getJson('/api/crm/tickets')->assertUnauthorized();
        $this->portal($portal)->getJson('/api/crm/organizations/1/portal-access')->assertUnauthorized();
        $this->assertNull(PersonalAccessTokenResolver::findToken($portal));

        $this->portal($portal)->postJson('/api/portal/auth/logout')->assertOk();
        $this->portal($portal)->getJson('/api/portal/me')->assertUnauthorized();
        $this->flushHeaders()->getJson('/api/portal/me')->assertUnauthorized();
    }

    public function test_the_routes_are_guarded(): void
    {
        $open = [];
        $staff = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $middleware = $route->gatherMiddleware();
            if (str_starts_with($uri, 'api/portal/') && ! in_array('portal.auth', $middleware, true)) {
                $open[] = $uri;
            }
            if (str_contains($uri, 'portal-access') || str_contains($uri, 'portal-invite')) {
                $staff++;
                $this->assertContains('api.token', $middleware, $uri);
                $this->assertNotEmpty(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'platformright:/module/crm/marketing/contacts|')), $uri);
            }
        }
        sort($open);

        $this->assertSame(['api/portal/auth/activate', 'api/portal/auth/activation', 'api/portal/auth/choose', 'api/portal/auth/forgot', 'api/portal/auth/login'], $open);
        $this->assertSame(5, $staff);
    }

    public function test_drafts_hidden_things_and_internal_notes_are_not_there(): void
    {
        $this->account(1, 11);
        $token = $this->signIn('98765 00001'); // the mobile number, written another way

        $this->assertSame(['601'], array_column($this->portal($token)->getJson('/api/portal/quotes')->assertOk()->json('data'), 'id'));
        $this->assertSame(['701'], array_column($this->portal($token)->getJson('/api/portal/invoices')->assertOk()->json('data'), 'id'));
        foreach (['quotes/602', 'quotes/602/pdf', 'invoices/702', 'invoices/703', 'invoices/703/pdf', 'tickets/402', 'products/1002'] as $path) {
            $this->portal($token)->getJson("/api/portal/{$path}")->assertNotFound();
        }

        $invoice = $this->portal($token)->getJson('/api/portal/invoices/701')->assertOk()->json('data');
        $this->assertSame('Partially Paid', $invoice['paymentStatus']);
        $this->assertTrue($invoice['overdue']);
        $this->assertCount(1, $invoice['items']);
        // Moved to Paid by staff with no payment recorded: the customer is told it is settled, not asked for the money.
        DB::table('crm_invoices')->insert(['id' => 706, 'sub_institute_id' => 1, 'organization_id' => 1, 'invoice_no' => 'INV/2026-27/706', 'subject' => 'Settled', 'invoice_stage' => 'Paid',
            'invoice_date' => now()->subDays(40)->toDateString(), 'due_date' => now()->subDays(10)->toDateString(), 'currency' => 'INR', 'subtotal' => 1000, 'total' => 1000, 'amount_paid' => 0, 'created_at' => now()]);
        $settled = $this->portal($token)->getJson('/api/portal/invoices/706')->assertOk()->json('data');
        $this->assertSame(['Paid', false], [$settled['paymentStatus'], $settled['overdue']]);
        $this->assertEquals(0, $settled['balanceDue']);
        foreach (['quotes/601/pdf', 'invoices/701/pdf'] as $path) {
            $pdf = $this->portal($token)->get("/api/portal/{$path}")->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
            $this->assertStringStartsWith('attachment;', (string) $pdf->headers->get('Content-Disposition'));
        }

        $ticket = $this->portal($token)->getJson('/api/portal/tickets/401')->assertOk()->json('data');
        $this->assertSame(['We are looking into it.'], array_column($ticket['messages'], 'body'));
        $this->assertSame('support', $ticket['messages'][0]['from']);
        $this->assertSame(['screenshot.txt'], array_column($ticket['files'], 'name'));
        $this->assertStringNotContainsString('INTERNAL', json_encode($ticket));
        $this->portal($token)->getJson('/api/portal/tickets/401/files/2')->assertNotFound(); // an internal file
        $this->portal($token)->get('/api/portal/tickets/401/files/1')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $product = $this->portal($token)->getJson('/api/portal/products/1001')->assertOk()->json('data');
        $this->assertSame(['Send us your student list'], array_column($product['steps'], 'title'));
        $this->assertSame(['Setup has started'], array_column($product['updates'], 'title'));
        $this->assertStringNotContainsString('INTERNAL', json_encode($product));

        $this->assertSame(['For Campus ERP', 'For everyone'], array_column($this->portal($token)->getJson('/api/portal/faqs')->assertOk()->json('data'), 'question'));
        $this->assertSame(['For Campus ERP'], array_column($this->portal($token)->getJson('/api/portal/faqs?productId=1001&search=Campus')->assertOk()->json('data'), 'question'));
        $this->portal($token)->getJson('/api/portal/faqs?productId=2001')->assertNotFound();
        $this->assertSame(['Setup has started'], array_column($this->portal($token)->getJson('/api/portal/updates')->assertOk()->json('data'), 'title'));
        $this->assertSame([], $this->portal($token)->getJson('/api/portal/tickets?status=closed')->assertOk()->json('data'));
        $this->assertCount(1, $this->portal($token)->getJson('/api/portal/quotes/601')->assertOk()->json('data.items'));
    }

    public function test_changing_the_password_needs_the_current_one_and_signs_out_everywhere(): void
    {
        $this->account(1, 11);
        $here = $this->signIn('asha@bluebird.test');
        $elsewhere = $this->signIn('asha@bluebird.test');

        // A mistyped current password is not a "please sign in again".
        $this->portal($here)->postJson('/api/portal/auth/password', ['currentPassword' => self::WRONG, 'newPassword' => 'quiet-river-stone-7'])->assertStatus(422);
        $this->portal($here)->postJson('/api/portal/auth/password', ['currentPassword' => self::PASSWORD, 'newPassword' => 'quiet-river-stone-7'])->assertOk();
        $this->portal($here)->getJson('/api/portal/me')->assertUnauthorized();
        $this->portal($elsewhere)->getJson('/api/portal/me')->assertUnauthorized();

        $this->flushHeaders()->postJson('/api/portal/auth/login', ['login' => 'asha@bluebird.test', 'password' => self::PASSWORD])->assertUnauthorized();
        $this->signIn('asha@bluebird.test', 'quiet-river-stone-7');
    }

    public function test_without_the_permission_billing_or_tickets_do_not_exist(): void
    {
        $account = $this->account(1, 11, ['perm_billing' => 0]);
        $token = $this->signIn('asha@bluebird.test');

        foreach (['quotes', 'quotes/601', 'quotes/601/pdf', 'invoices', 'invoices/701', 'invoices/701/pdf'] as $path) {
            $this->portal($token)->getJson("/api/portal/{$path}")->assertNotFound();
        }
        $dashboard = $this->portal($token)->getJson('/api/portal/dashboard')->assertOk()->json('data');
        $this->assertNull($dashboard['unpaid']);
        $this->assertNotContains('invoice', array_column($dashboard['actions'], 'type'));

        DB::table('crm_portal_accounts')->where('id', $account)->update(['perm_billing' => 1, 'perm_tickets' => 0]);
        foreach (['tickets', 'tickets/401', 'tickets/401/files/1'] as $path) {
            $this->portal($token)->getJson("/api/portal/{$path}")->assertNotFound();
        }
        $this->portal($token)->postJson('/api/portal/tickets', ['subject' => 'x', 'description' => 'y'])->assertNotFound();
        $dashboard = $this->portal($token)->getJson('/api/portal/dashboard')->assertOk()->json('data');
        $this->assertSame(0, $dashboard['openTickets']);
        $this->assertNotContains('ticket', array_column($dashboard['actions'], 'type'));
    }

    public function test_a_changed_contact_suspends_the_account_and_ends_its_sessions(): void
    {
        $account = $this->account(1, 11);
        $token = $this->signIn('asha@bluebird.test');

        DB::table('crm_contacts')->where('id', 11)->update(['email' => 'asha.new@bluebird.test']);
        $this->portal($token)->getJson('/api/portal/me')->assertUnauthorized();
        $row = DB::table('crm_portal_accounts')->where('id', $account)->first();
        $this->assertSame('suspended', $row->status);
        $this->assertNotEmpty($row->status_reason);
        $this->assertSame(0, DB::table('crm_portal_tokens')->where('account_id', $account)->where('kind', 'session')->count());

        // Putting the address back does not bring the account back by itself.
        DB::table('crm_contacts')->where('id', 11)->update(['email' => 'asha@bluebird.test']);
        $this->flushHeaders()->postJson('/api/portal/auth/login', ['login' => 'asha@bluebird.test', 'password' => self::PASSWORD])->assertUnauthorized();
    }

    public function test_a_link_works_once_and_not_after_it_is_replaced_or_expires(): void
    {
        $link = $this->invite(12);
        $this->getJson("/api/portal/auth/activation?token={$link}")->assertOk()
            ->assertJsonPath('data.valid', true)->assertJsonPath('data.kind', 'invite')->assertJsonPath('data.loginHint', 'r***@bluebird.test');

        // A refused password leaves the link usable.
        $this->postJson('/api/portal/auth/activate', ['token' => $link, 'password' => 'password123'])->assertStatus(422);
        $session = $this->postJson('/api/portal/auth/activate', ['token' => $link, 'password' => self::PASSWORD])->assertOk()->json('data.token');
        $this->portal($session)->getJson('/api/portal/me')->assertOk();

        $this->flushHeaders()->postJson('/api/portal/auth/activate', ['token' => $link, 'password' => self::PASSWORD])->assertStatus(422);
        $this->getJson("/api/portal/auth/activation?token={$link}")->assertJsonPath('data.valid', false);

        $replaced = $this->invite(12);
        $expiring = $this->invite(12);
        $this->postJson('/api/portal/auth/activate', ['token' => $replaced, 'password' => self::PASSWORD])->assertStatus(422);
        $this->travel(73)->hours();
        $this->postJson('/api/portal/auth/activate', ['token' => $expiring, 'password' => self::PASSWORD])->assertStatus(422);
    }

    public function test_ten_wrong_passwords_lock_the_login_and_an_unknown_one_answers_the_same(): void
    {
        $this->account(1, 11);

        foreach (['asha@bluebird.test', 'nobody@bluebird.test'] as $login) {
            for ($try = 1; $try <= 10; $try++) {
                $this->postJson('/api/portal/auth/login', ['login' => $login, 'password' => self::WRONG])->assertStatus($try < 10 ? 401 : 423);
                if ($try % 5 === 0) {
                    $this->travel(61)->seconds(); // past the per-minute limit
                }
            }
            $this->postJson('/api/portal/auth/login', ['login' => $login, 'password' => self::PASSWORD])->assertStatus(423);
        }

        $this->travel(16)->minutes();
        $this->postJson('/api/portal/auth/login', ['login' => 'asha@bluebird.test', 'password' => self::PASSWORD])->assertOk();

        // The sixth try inside a minute is refused before any password is looked at.
        for ($try = 1; $try <= 4; $try++) {
            $this->postJson('/api/portal/auth/login', ['login' => 'asha@bluebird.test', 'password' => self::PASSWORD])->assertOk();
        }
        $this->postJson('/api/portal/auth/login', ['login' => 'asha@bluebird.test', 'password' => self::PASSWORD])->assertStatus(429);
    }

    public function test_an_account_locked_through_both_its_logins_answers_like_any_wrong_password(): void
    {
        $this->account(1, 11);

        // Five wrong passwords by e-mail and five by mobile: neither login is locked by itself, the account is.
        foreach (['asha@bluebird.test', '9876500001'] as $login) {
            for ($try = 1; $try <= 5; $try++) {
                $this->postJson('/api/portal/auth/login', ['login' => $login, 'password' => self::WRONG])->assertUnauthorized();
            }
        }
        $this->travel(61)->seconds();

        $locked = $this->postJson('/api/portal/auth/login', ['login' => 'asha@bluebird.test', 'password' => self::PASSWORD])->assertUnauthorized()->json('message');
        $unknown = $this->postJson('/api/portal/auth/login', ['login' => 'nobody@bluebird.test', 'password' => self::PASSWORD])->assertUnauthorized()->json('message');
        $this->assertSame($unknown, $locked);

        $this->travel(16)->minutes();
        $this->postJson('/api/portal/auth/login', ['login' => '+91 98765-00001', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_a_forgotten_password_is_reset_only_by_the_one_hour_link_sent_to_the_account(): void
    {
        config(['portal.url' => 'https://portal.example.test']);
        DB::table('school_setup')->where('id', 1)->update(['outbound_email_enabled' => 1]);
        Schema::create('smtp_details', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('module_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        $this->account(1, 11);
        $outbox = fn () => Mail::mailer()->getSymfonyTransport()->messages(); // the "array" transport of the tests: nothing leaves

        $known = $this->postJson('/api/portal/auth/forgot', ['login' => 'asha@bluebird.test'])->assertOk()->json('message');
        $this->assertSame($known, $this->postJson('/api/portal/auth/forgot', ['login' => 'nobody@bluebird.test'])->assertOk()->json('message'));
        $this->assertCount(1, $outbox());
        $mail = $outbox()->first()->getOriginalMessage();
        $this->assertSame('asha@bluebird.test', $mail->getTo()[0]->getAddress());
        $this->assertSame(1, preg_match('~https://portal\.example\.test/portal/activate\?token=([0-9a-f]{64})~', (string) $mail->getTextBody(), $found));

        $this->getJson("/api/portal/auth/activation?token={$found[1]}")->assertJsonPath('data.kind', 'reset');
        $this->travel(61)->minutes();
        $this->postJson('/api/portal/auth/activate', ['token' => $found[1], 'password' => 'quiet-river-stone-7'])->assertStatus(422);

        $this->postJson('/api/portal/auth/forgot', ['login' => 'asha@bluebird.test'])->assertOk();
        preg_match('~token=([0-9a-f]{64})~', (string) $outbox()->last()->getOriginalMessage()->getTextBody(), $again);
        $this->postJson('/api/portal/auth/activate', ['token' => $again[1], 'password' => 'quiet-river-stone-7'])->assertOk();
        $this->postJson('/api/portal/auth/login', ['login' => 'asha@bluebird.test', 'password' => self::PASSWORD])->assertUnauthorized();
        $this->signIn('asha@bluebird.test', 'quiet-river-stone-7');
    }

    public function test_one_login_at_two_suppliers_is_asked_which_and_gets_only_that_one(): void
    {
        DB::table('crm_contacts')->where('id', 31)->update(['email' => 'asha@bluebird.test']);
        $this->account(1, 11);
        $this->account(2, 31);

        $answer = $this->postJson('/api/portal/auth/login', ['login' => 'asha@bluebird.test', 'password' => self::PASSWORD])->assertOk()->json('data');
        $this->assertArrayNotHasKey('token', $answer);
        $this->assertSame(['Acme Software', 'Northwind Systems'], array_column($answer['choices'], 'supplierName'));

        $picked = $this->postJson('/api/portal/auth/choose', ['chooseToken' => $answer['chooseToken'], 'key' => $answer['choices'][1]['key']])->assertOk()->json('data');
        $this->portal($picked['token'])->getJson('/api/portal/me')->assertJsonPath('data.organization.name', 'Delta Academy');
        $this->portal($picked['token'])->getJson('/api/portal/tickets/401')->assertNotFound();

        $this->flushHeaders()->postJson('/api/portal/auth/choose', ['chooseToken' => $answer['chooseToken'], 'key' => '1'])->assertStatus(422);
        $this->postJson('/api/portal/auth/choose', ['chooseToken' => 'not-a-token', 'key' => '1'])->assertStatus(422);
    }

    public function test_a_reply_reopens_the_ticket_and_its_file_is_the_customers_own(): void
    {
        $this->account(1, 11);
        $this->account(1, 21);
        $token = $this->signIn('asha@bluebird.test');

        $detail = $this->portal($token)->post('/api/portal/tickets/401/replies', [
            'message' => 'Here is the log.',
            'files' => [UploadedFile::fake()->createWithContent('log.txt', "first line\n")],
        ], ['Accept' => 'application/json'])->assertOk()->json('data');

        $this->assertSame('Open', $detail['status']);
        $this->assertFalse($detail['needsYou']);
        $mine = end($detail['messages']);
        $this->assertSame(['you', 'Asha Rao', 'Here is the log.'], [$mine['from'], $mine['authorName'], $mine['body']]);
        $this->assertSame(['log.txt'], array_column($mine['files'], 'name'));
        $this->assertSame('Wait For Response', DB::table('crm_ticket_status_history')->where('ticket_id', 401)->value('from_status'));
        $this->assertNotNull(DB::table('crm_tickets')->where('id', 401)->value('last_customer_reply_at'));

        $file = $mine['files'][0]['id'];
        $this->portal($token)->get("/api/portal/tickets/401/files/{$file}")->assertOk();
        $other = $this->signIn('meera@cedar.test');
        $this->portal($other)->getJson("/api/portal/tickets/401/files/{$file}")->assertNotFound();
        $this->portal($other)->getJson("/api/portal/tickets/403/files/{$file}")->assertNotFound();

        $this->portal($token)->post('/api/portal/tickets/401/replies', ['message' => 'x', 'files' => [UploadedFile::fake()->create('run.exe', 1)]], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_a_demo_login_works_only_while_its_organisation_is_listed(): void
    {
        $this->artisan('portal:demo', ['tenant' => 1, 'contact' => 12])->assertFailed();

        config(['portal.demo_tenants' => [1]]);
        $this->artisan('portal:demo', ['tenant' => 1, 'contact' => 12])->assertSuccessful();
        $token = $this->signIn('ravi@bluebird.test', 'customer');
        $this->portal($token)->getJson('/api/portal/me')->assertOk();

        config(['portal.demo_tenants' => []]);
        $this->portal($token)->getJson('/api/portal/me')->assertUnauthorized();
        $this->flushHeaders()->postJson('/api/portal/auth/login', ['login' => 'ravi@bluebird.test', 'password' => 'customer'])->assertUnauthorized();

        // A real account is never made into a demo one.
        config(['portal.demo_tenants' => [1]]);
        $this->account(1, 11);
        $this->artisan('portal:demo', ['tenant' => 1, 'contact' => 11])->assertFailed();
    }

    public function test_staff_manage_access_only_inside_their_own_organisation(): void
    {
        $plain = $this->employeeToken(1, 902);
        $staff = function (string $method = 'GET', array $body = []) use ($plain): Request {
            $request = Request::create('/', $method, $body);
            $request->headers->set('Authorization', "Bearer {$plain}");

            return $request;
        };
        $controller = app(PortalAccessController::class);

        $overview = $controller->index($staff(), 1)->getData(true)['data'];
        $this->assertSame(['11', '12'], array_column($overview['contacts'], 'contactId'));
        $this->assertFalse($overview['portalUrlConfigured']);
        $invited = $controller->invite($staff('POST', ['send' => 'email']), 12)->getData(true)['data'];
        $this->assertStringStartsWith('/portal/activate?token=', $invited['activationPath']);
        $this->assertSame([null, false, 'invite'], [$invited['activationUrl'], $invited['emailed'], $invited['kind']]);

        $this->assertSame(404, $controller->invite($staff('POST', ['send' => 'link']), 31)->getStatusCode());
        $this->assertSame(404, $controller->index($staff(), 3)->getStatusCode());
        $this->assertSame(404, $controller->inviteAll($staff('POST', ['send' => 'link']), 3)->getStatusCode());

        $this->account(1, 11);
        $token = $this->signIn('asha@bluebird.test');
        $changed = $controller->update($staff('PATCH', ['permBilling' => false]), 11)->getData(true)['data'];
        $this->assertFalse($changed['permBilling']);
        $this->portal($token)->getJson('/api/portal/quotes')->assertNotFound();

        $this->assertSame(200, $controller->destroy($staff('DELETE'), 11)->getStatusCode());
        $this->portal($token)->getJson('/api/portal/me')->assertUnauthorized();
        $row = DB::table('crm_portal_accounts')->where('contact_id', 11)->first();
        $this->assertSame(['revoked', null], [$row->status, $row->password_hash]);

        // Invite everyone: the removed one is left out, the invited one gets a new link.
        $results = $controller->inviteAll($staff('POST', ['send' => 'link']), 1)->getData(true)['data']['results'];
        $this->assertSame([['11', false], ['12', true]], array_map(fn (array $r) => [$r['contactId'], $r['ok']], $results));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function portal(string $token): static
    {
        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    private function signIn(string $login, string $password = self::PASSWORD): string
    {
        return (string) $this->flushHeaders()->postJson('/api/portal/auth/login', ['login' => $login, 'password' => $password])->assertOk()->json('data.token');
    }

    /** The token of an invitation link for a contact of organisation 1, made the way the staff screen makes it. */
    private function invite(int $contactId): string
    {
        $result = PortalAccess::invite(1, DB::table('crm_contacts')->where('id', $contactId)->first(), false, 901);
        $this->assertTrue($result['ok'], $result['message']);

        return Str::after($result['data']['activationPath'], 'token=');
    }

    private function account(int $tenant, int $contactId, array $overrides = []): int
    {
        $contact = DB::table('crm_contacts')->where('id', $contactId)->first();

        return DB::table('crm_portal_accounts')->insertGetId($overrides + [
            'sub_institute_id' => $tenant, 'contact_id' => $contactId, 'organization_id' => $contact->organization_id,
            'login_email' => LoginId::email($contact->email), 'login_mobile' => LoginId::mobile($contact->mobile),
            'password_hash' => PortalPasswords::hash(self::PASSWORD), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function employeeToken(int $tenant, int $userId): string
    {
        DB::table('tbluser')->insert(['id' => $userId, 'sub_institute_id' => $tenant, 'first_name' => 'Sam', 'last_name' => 'Staff', 'status' => 1]);
        $secret = Str::random(40);
        $id = DB::table('personal_access_tokens')->insertGetId([
            'tokenable_type' => tbluserModel::class, 'tokenable_id' => $userId, 'name' => 'web', 'token' => hash('sha256', $secret), 'abilities' => '["*"]',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return "{$id}|{$secret}";
    }

    private function tables(): void
    {
        $table = function (string $name, array $columns): void {
            Schema::create($name, function (Blueprint $t) use ($columns) {
                $t->bigIncrements('id');
                foreach ($columns as $column => $type) {
                    $column = is_int($column) ? $type : $column;
                    $type = $column === $type ? 'string' : $type;
                    $t->{$type}($column)->nullable();
                }
            });
        };

        $table('school_setup', ['SchoolName', 'ReceiptHeader', 'outbound_email_enabled' => 'boolean']);
        $table('tbluser', ['sub_institute_id' => 'integer', 'first_name', 'middle_name', 'last_name', 'status' => 'integer', 'deleted_at' => 'timestamp']);
        $table('personal_access_tokens', ['tokenable_type', 'tokenable_id' => 'integer', 'name', 'token', 'abilities', 'last_used_at' => 'timestamp',
            'expires_at' => 'timestamp', 'created_at' => 'timestamp', 'updated_at' => 'timestamp']);
        $table('crm_organizations', ['sub_institute_id' => 'integer', 'name', 'deleted_at' => 'timestamp']);
        $table('crm_contacts', ['sub_institute_id' => 'integer', 'organization_id' => 'integer', 'first_name', 'last_name', 'email', 'mobile',
            'is_primary' => 'integer', 'email_opt_out' => 'integer', 'deleted_at' => 'timestamp']);
        $table('g2g_product_master', ['sub_institute_id' => 'integer', 'name']);
        $table('task', ['sub_institute_id' => 'integer', 'task_title', 'status', 'task_date' => 'date', 'planned_start_date' => 'date', 'task_allocated_to' => 'integer',
            'updated_at' => 'timestamp', 'deleted_at' => 'timestamp']);
        $table('crm_tickets', ['ticket_no', 'title', 'organization_id' => 'integer', 'contact_id' => 'integer', 'service_contract_id' => 'integer', 'status',
            'priority', 'description' => 'text', 'hours' => 'integer', 'days' => 'integer', 'assigned_to' => 'integer', 'created_by' => 'integer',
            'updated_by' => 'integer', 'sub_institute_id' => 'integer', 'created_at' => 'timestamp', 'updated_at' => 'timestamp', 'deleted_at' => 'timestamp']);
        $table('crm_ticket_comments', ['ticket_id' => 'integer', 'sub_institute_id' => 'integer', 'comment' => 'text', 'created_by' => 'integer',
            'created_at' => 'timestamp', 'updated_at' => 'timestamp']);
        $table('crm_ticket_status_history', ['ticket_id' => 'integer', 'from_status', 'to_status', 'changed_by' => 'integer', 'created_at' => 'timestamp']);
        $table('crm_faqs', ['faq_no', 'question', 'answer' => 'text', 'category', 'status', 'sub_institute_id' => 'integer', 'deleted_at' => 'timestamp']);
        $money = ['sub_institute_id' => 'integer', 'subject', 'organization_id' => 'integer', 'contact_id' => 'integer', 'currency', 'subtotal' => 'float',
            'discount_percent' => 'float', 'discount_amount' => 'float', 'shipping_handling_amount' => 'float', 'adjustment' => 'float', 'tax_total' => 'float',
            'total' => 'float', 'billing_street', 'billing_city', 'billing_state', 'billing_code', 'billing_country', 'shipping_street', 'shipping_city',
            'shipping_state', 'shipping_code', 'shipping_country', 'terms_conditions', 'description', 'assigned_to' => 'integer', 'created_at' => 'timestamp',
            'updated_at' => 'timestamp', 'deleted_at' => 'timestamp'];
        $table('crm_quotes', array_merge($money, ['quote_no', 'quote_stage', 'valid_till' => 'date']));
        $table('crm_invoices', array_merge($money, ['invoice_no', 'invoice_stage', 'invoice_date' => 'date', 'due_date' => 'date', 'amount_paid' => 'float']));
        $line = ['description', 'quantity' => 'float', 'unit_price' => 'float', 'discount_percent' => 'float', 'discount_amount' => 'float', 'tax_name_snapshot',
            'tax_percent_snapshot' => 'float', 'line_total' => 'float', 'sequence_no' => 'integer'];
        $table('crm_quote_line_items', array_merge($line, ['quote_id' => 'integer']));
        $table('crm_invoice_line_items', array_merge($line, ['invoice_id' => 'integer']));
        $table('task_management_notifications', ['sub_institute_id' => 'integer', 'user_id' => 'integer', 'task_id' => 'integer', 'type', 'title', 'body',
            'created_at' => 'timestamp', 'read_at' => 'timestamp']);

        foreach (['090100_create_crm_customer_products', '090200_create_crm_implementation_tables', '090400_create_crm_portal_tables',
            '090500_add_portal_columns_to_crm_tickets', '090600_add_portal_columns_to_crm_faqs'] as $migration) {
            (require database_path("migrations/2027_02_01_{$migration}.php"))->up();
        }
    }

    private function world(): void
    {
        $rows = fn (string $table, array $list) => array_walk($list, fn (array $row) => DB::table($table)->insert($row));
        $now = now()->toDateTimeString();

        $rows('school_setup', [['id' => 1, 'SchoolName' => 'Acme Software', 'ReceiptHeader' => 'Acme Software Pvt Ltd'], ['id' => 2, 'SchoolName' => 'Northwind Systems']]);
        $rows('tbluser', [['id' => 901, 'sub_institute_id' => 1, 'first_name' => 'Olive', 'last_name' => 'Owner', 'status' => 1]]);
        $rows('crm_organizations', [
            ['id' => 1, 'sub_institute_id' => 1, 'name' => 'Bluebird School'],
            ['id' => 2, 'sub_institute_id' => 1, 'name' => 'Cedar College'],
            ['id' => 3, 'sub_institute_id' => 2, 'name' => 'Delta Academy'],
        ]);
        foreach ([[11, 1, 1, 'Asha', 'Rao', 'asha@bluebird.test', '9876500001', 1], [12, 1, 1, 'Ravi', 'Shah', 'ravi@bluebird.test', null, 0],
            [21, 1, 2, 'Meera', 'Iyer', 'meera@cedar.test', null, 1], [31, 2, 3, 'John', 'Doe', 'john@delta.test', null, 1]] as [$id, $tenant, $org, $first, $last, $email, $mobile, $primary]) {
            DB::table('crm_contacts')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'organization_id' => $org, 'first_name' => $first, 'last_name' => $last,
                'email' => $email, 'mobile' => $mobile, 'is_primary' => $primary, 'email_opt_out' => 0]);
        }
        $rows('g2g_product_master', [['id' => 100, 'sub_institute_id' => 1, 'name' => 'Campus ERP'], ['id' => 101, 'sub_institute_id' => 1, 'name' => 'Library'],
            ['id' => 200, 'sub_institute_id' => 2, 'name' => 'Campus ERP']]);
        foreach ([[1001, 1, 1, 100, 901, 1], [1002, 1, 1, 101, null, 0], [2001, 1, 2, 100, null, 1], [3001, 2, 3, 200, null, 1]] as [$id, $tenant, $org, $product, $owner, $visible]) {
            DB::table('crm_customer_products')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'organization_id' => $org, 'product_master_id' => $product,
                'status' => 'in_progress', 'owner_id' => $owner, 'portal_visible' => $visible, 'purchased_on' => '2026-11-01']);
        }
        $rows('crm_implementation_items', [
            ['sub_institute_id' => 1, 'customer_product_id' => 1001, 'title' => 'Data', 'customer_label' => 'Send us your student list', 'customer_visible' => 1, 'needs_customer' => 1],
            ['sub_institute_id' => 1, 'customer_product_id' => 1001, 'title' => 'INTERNAL migration check', 'customer_label' => null, 'customer_visible' => 0, 'needs_customer' => 0],
        ]);
        $rows('crm_customer_updates', [
            ['sub_institute_id' => 1, 'organization_id' => 1, 'customer_product_id' => 1001, 'title' => 'Setup has started', 'body' => 'We began today.', 'published_at' => $now],
            ['sub_institute_id' => 1, 'organization_id' => 1, 'customer_product_id' => 1001, 'title' => 'INTERNAL draft', 'body' => 'Not yet.', 'published_at' => null],
        ]);
        foreach ([[401, 1, 1, 'Wait For Response', 1, 'Login page is blank'], [402, 1, 1, 'Open', 0, 'INTERNAL ticket'], [403, 1, 2, 'Open', 1, 'Cedar ticket'],
            [404, 2, 3, 'Open', 1, 'Delta ticket']] as [$id, $tenant, $org, $status, $visible, $title]) {
            DB::table('crm_tickets')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'organization_id' => $org, 'ticket_no' => "TT-{$id}", 'title' => $title,
                'status' => $status, 'portal_visible' => $visible, 'description' => 'Details.', 'assigned_to' => 901, 'created_at' => $now, 'updated_at' => $now]);
        }
        $rows('crm_ticket_comments', [
            ['ticket_id' => 401, 'sub_institute_id' => 1, 'comment' => 'We are looking into it.', 'created_by' => 901, 'visibility' => 'customer', 'created_at' => $now],
            ['ticket_id' => 401, 'sub_institute_id' => 1, 'comment' => 'INTERNAL: the client is wrong', 'created_by' => 901, 'visibility' => 'internal', 'created_at' => $now],
        ]);
        foreach ([[1, 'screenshot.txt', 'customer'], [2, 'INTERNAL-notes.txt', 'internal']] as [$id, $name, $visibility]) {
            DB::table('crm_ticket_files')->insert(['id' => $id, 'sub_institute_id' => 1, 'ticket_id' => 401, 'file_name' => $name, 'mime_type' => 'text/plain',
                'size' => 5, 'storage_path' => "test/{$name}", 'visibility' => $visibility]);
            Storage::disk('digitalocean')->put("test/{$name}", 'hello');
        }
        foreach ([[601, 1, 1, 'Sent'], [602, 1, 1, 'Draft'], [603, 1, 2, 'Sent'], [604, 2, 3, 'Sent']] as [$id, $tenant, $org, $stage]) {
            DB::table('crm_quotes')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'organization_id' => $org, 'contact_id' => 11, 'quote_no' => "QT-{$id}",
                'subject' => 'Annual licence', 'quote_stage' => $stage, 'currency' => 'INR', 'subtotal' => 1000, 'total' => 1000, 'created_at' => $now]);
            DB::table('crm_quote_line_items')->insert(['quote_id' => $id, 'description' => 'Licence', 'quantity' => 1, 'unit_price' => 1000, 'line_total' => 1000, 'sequence_no' => 1]);
        }
        foreach ([[701, 1, 1, 'Sent'], [702, 1, 1, 'Draft'], [703, 1, 1, 'Cancelled'], [704, 1, 2, 'Sent'], [705, 2, 3, 'Sent']] as [$id, $tenant, $org, $stage]) {
            DB::table('crm_invoices')->insert(['id' => $id, 'sub_institute_id' => $tenant, 'organization_id' => $org, 'invoice_no' => "INV/2026-27/{$id}",
                'subject' => 'Annual licence', 'invoice_stage' => $stage, 'invoice_date' => now()->subDays(40)->toDateString(), 'due_date' => now()->subDays(10)->toDateString(),
                'currency' => 'INR', 'subtotal' => 1000, 'total' => 1000, 'amount_paid' => 200, 'created_at' => $now]);
            DB::table('crm_invoice_line_items')->insert(['invoice_id' => $id, 'description' => 'Licence', 'quantity' => 1, 'unit_price' => 1000, 'line_total' => 1000, 'sequence_no' => 1]);
        }
        foreach ([[1, 'For everyone', null, 'Published', 1], [2, 'For Campus ERP', 100, 'Published', 1], [3, 'For a hidden product', 101, 'Published', 1],
            [4, 'Draft answer', null, 'Draft', 1], [5, 'Not for the portal', null, 'Published', 0]] as [$id, $question, $product, $status, $visible]) {
            DB::table('crm_faqs')->insert(['id' => $id, 'sub_institute_id' => 1, 'faq_no' => "FAQ-{$id}", 'question' => $question, 'answer' => 'Yes.', 'status' => $status,
                'product_master_id' => $product, 'portal_visible' => $visible]);
        }
        DB::table('crm_faqs')->insert(['id' => 6, 'sub_institute_id' => 2, 'faq_no' => 'FAQ-6', 'question' => 'Other supplier', 'answer' => 'No.', 'status' => 'Published', 'portal_visible' => 1]);
    }
}
