<?php

namespace Tests\Feature;

use App\Domain\Intelligence\Access\RightsChecker;
use App\Http\Middleware\IntelligenceIdentity;
use App\Http\Middleware\RequireTwoFactorEnrolment;
use App\Models\auth\tbluserModel;
use App\Services\Group\GroupDelegates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Intelligence\Fixtures\ApiTables;
use Tests\Support\BuildsGroupWorld;
use Tests\TestCase;

/**
 * The gates a group delegate (a status-0 administrator row with a `group_home_user_id` marker) has to pass or be kept out of, each pinned against the ORDINARY
 * status-0 account that has no marker, so a green test cannot mean "the gate just lets everything through".
 *
 *   - IntelligenceIdentity refuses status != 1 EXCEPT a marked delegate.
 *   - The two-factor gate asks about the PERSON behind a delegate (the group admin), not the delegate row.
 *   - TouchTokenActivity never slides a delegate token's fixed lifetime.
 *   - Sign-out / suspension / password change of the group admin end their delegate tokens (and close the audit entry).
 *   - The employee directory never lists, opens, restores or invites a delegate (source pin; the real-database check is part of the demo rollout).
 */
class GroupDelegateGatesTest extends TestCase
{
    use BuildsGroupWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGroupWorld();

        $memo = new \ReflectionProperty(RequireTwoFactorEnrolment::class, 'decided');
        $memo->setAccessible(true);
        $memo->setValue(null, []);
    }

    protected function tearDown(): void
    {
        $memo = new \ReflectionProperty(RequireTwoFactorEnrolment::class, 'decided');
        $memo->setAccessible(true);
        $memo->setValue(null, []);
        parent::tearDown();
    }

    /** Enter branch A as the group admin and return the delegate token. */
    private function enterBranchA(): string
    {
        return $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');
    }

    /** A status-0 administrator of branch A with NO marker: what the delegate would be if the marker did not exist. */
    private function plainStatusZeroAdmin(): string
    {
        DB::table('tbluser')->insert([
            'id' => 90, 'user_name' => 'plain0', 'first_name' => 'Plain', 'last_name' => 'Zero', 'email' => 'plain0@example.test', 'password' => 'x',
            'sub_institute_id' => self::BRANCH_A, 'user_profile_id' => self::BRANCH_A * 10 + 1, 'is_admin' => 1, 'status' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->homeToken(90);
    }

    /** An ordinary ACTIVE administrator of branch A: the same row as the one above, but switched on. */
    private function plainStatusOneAdmin(): string
    {
        DB::table('tbluser')->insert([
            'id' => 91, 'user_name' => 'plain1', 'first_name' => 'Plain', 'last_name' => 'One', 'email' => 'plain1@example.test', 'password' => 'x',
            'sub_institute_id' => self::BRANCH_A, 'user_profile_id' => self::BRANCH_A * 10 + 1, 'is_admin' => 1, 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->homeToken(91);
    }

    // ── the Intelligence gate ────────────────────────────────────────────

    public function test_the_intelligence_gate_admits_a_marked_delegate_but_still_refuses_an_ordinary_status_zero_account(): void
    {
        config()->set('intelligence.enabled', true);
        $this->app->instance(RightsChecker::class, ApiTables::rights());
        Route::get('/__intel', static fn () => response()->json(['ok' => true]))->middleware(IntelligenceIdentity::class);

        $delegate = $this->getJson('/__intel', $this->bearer($this->enterBranchA()));
        $plain = $this->getJson('/__intel', $this->bearer($this->plainStatusZeroAdmin()));

        // Since the exit doors (30 Dec 2026) the global gate EnsureCurrentEmployee answers first: an ordinary status-0 account is a switched-off login, 401 with its own code, on every route; before that
        // it was refused at this gate with 403 (IntelligenceIdentity.php: active means status 1), which it still would be if it ever got this far.
        $this->assertSame(401, $plain->getStatusCode(), 'an ordinary status-0 account is still refused');
        $this->assertSame('login_switched_off', $plain->json('code'));
        $this->assertNotSame($plain->getContent(), $delegate->getContent(), 'the marked delegate is NOT given the same refusal');
        $this->assertNotSame('unavailable', strtolower((string) $delegate->json('message')), 'and not an "unavailable" one');
    }

    // ── the two-factor gate ──────────────────────────────────────────────

    private function requireTwoFactorInBranchA(): void
    {
        DB::table('tenant_setting')->insert(['sub_institute_id' => self::BRANCH_A, 'setting_key' => 'security.require_two_factor', 'setting_value' => 'administrators', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_two_factor_gate_asks_about_the_person_behind_the_delegate(): void
    {
        $this->requireTwoFactorInBranchA();
        $delegateToken = $this->enterBranchA();

        // The group admin has NOT enrolled: the branch's policy applies to them, so the delegate is held back.
        $this->getJson('/api/group/me', $this->bearer($delegateToken))->assertStatus(403)->assertJsonPath('two_factor_setup_required', true);

        // The group admin enrols (confirmed): the delegate passes, though the delegate row itself has no second factor.
        DB::table('user_two_factor')->insert(['user_id' => self::GROUP_ADMIN, 'secret' => 'x', 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->resetTwoFactorMemo();

        $this->getJson('/api/group/me', $this->bearer($delegateToken))->assertOk()->assertJsonPath('data.is_inside_branch', true);
    }

    public function test_an_ordinary_status_zero_administrator_is_refused_at_the_token_and_the_two_factor_gate_is_unchanged_for_an_ordinary_one(): void
    {
        $this->requireTwoFactorInBranchA();
        $zero = $this->plainStatusZeroAdmin();
        $one = $this->plainStatusOneAdmin();

        // Since 4e1877818 (11 Dec 2026) PersonalAccessTokenResolver refuses the token of any status-0 account that carries no delegate marker, so it never reaches the second-factor gate
        // (before that it did, and was held at 403 there). Since the exit doors (30 Dec 2026) the global gate EnsureCurrentEmployee refuses it first, in its own words and with its own code.
        // The marked delegate above still gets through both.
        $this->getJson('/api/group/me', $this->bearer($zero))->assertStatus(401)->assertJsonPath('code', 'login_switched_off');

        // An ordinary active administrator of the branch is held at the second-factor gate, as before
        $this->getJson('/api/group/me', $this->bearer($one))->assertStatus(403)->assertJsonPath('two_factor_setup_required', true);

        // enrolling the group admin must not rescue an unrelated account, whichever of the two it is
        DB::table('user_two_factor')->insert(['user_id' => self::GROUP_ADMIN, 'secret' => 'x', 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->resetTwoFactorMemo();
        $this->getJson('/api/group/me', $this->bearer($zero))->assertStatus(401);
        $this->getJson('/api/group/me', $this->bearer($one))->assertStatus(403)->assertJsonPath('two_factor_setup_required', true);
    }

    private function resetTwoFactorMemo(): void
    {
        $memo = new \ReflectionProperty(RequireTwoFactorEnrolment::class, 'decided');
        $memo->setAccessible(true);
        $memo->setValue(null, []);
    }

    // ── token lifetime ───────────────────────────────────────────────────

    public function test_using_a_delegate_token_never_extends_its_fixed_lifetime_but_an_ordinary_token_still_slides(): void
    {
        $delegateToken = $this->enterBranchA();
        $delegateRow = DB::table('personal_access_tokens')->where('name', GroupDelegates::TOKEN_NAME)->first();
        $expiryAtEntry = $delegateRow->expires_at;
        $this->assertTrue(\Carbon\Carbon::parse($expiryAtEntry)->lessThan(now()->addHours(GroupDelegates::TOKEN_HOURS + 1)), 'issued for hours, not days');

        $this->getJson('/api/group/me', $this->bearer($delegateToken))->assertOk();

        $after = DB::table('personal_access_tokens')->where('id', $delegateRow->id)->first();
        $this->assertSame($expiryAtEntry, $after->expires_at, 'the delegate token was NOT slid forward');
        $this->assertNotNull($after->last_used_at, 'but its use is still recorded');

        // control: the same request with an ordinary token DOES slide (otherwise the assertion above proves nothing)
        $ordinary = $this->homeToken(self::BRANCH_A_ADMIN);
        $ordinaryRow = DB::table('personal_access_tokens')->where('tokenable_id', self::BRANCH_A_ADMIN)->first();
        DB::table('personal_access_tokens')->where('id', $ordinaryRow->id)->update(['expires_at' => now()->addDay()]);

        $this->getJson('/api/group/me', $this->bearer($ordinary))->assertOk();

        $this->assertTrue(\Carbon\Carbon::parse(DB::table('personal_access_tokens')->where('id', $ordinaryRow->id)->value('expires_at'))->greaterThan(now()->addDays(20)), 'an ordinary token slides to ~30 days');
    }

    public function test_an_expired_delegate_token_is_refused_and_reaped(): void
    {
        $delegateToken = $this->enterBranchA();
        DB::table('personal_access_tokens')->where('name', GroupDelegates::TOKEN_NAME)->update(['expires_at' => now()->subMinute()]);

        $this->getJson('/api/group/me', $this->bearer($delegateToken))->assertStatus(401);

        $this->assertSame(1, GroupDelegates::reap()['tokens']);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('name', GroupDelegates::TOKEN_NAME)->count());
    }

    // ── ending sessions ends the delegates ───────────────────────────────

    public function test_signing_out_everywhere_or_changing_the_password_of_the_group_admin_ends_their_delegate_tokens(): void
    {
        $delegateToken = $this->enterBranchA();
        $this->getJson('/api/group/me', $this->bearer($delegateToken))->assertOk();

        GroupDelegates::revokeWithAccount(self::GROUP_ADMIN);

        $this->getJson('/api/group/me', $this->bearer($delegateToken))->assertStatus(401);
        $this->assertNotNull(DB::table('group_switch_audit')->where('action', 'enter')->value('ended_at'), 'and the audit entry is closed');
    }

    public function test_signing_out_of_a_branch_closes_the_audit_entry(): void
    {
        $this->enterBranchA();
        $delegateId = (int) tbluserModel::query()->whereNotNull('group_home_user_id')->value('id');
        $this->assertNull(DB::table('group_switch_audit')->where('action', 'enter')->value('ended_at'));

        GroupDelegates::closeEntriesOfDelegate($delegateId);

        $this->assertNotNull(DB::table('group_switch_audit')->where('action', 'enter')->value('ended_at'));
    }

    // ── the directory (source pin; the real-database check is run in the rollout) ──

    public function test_the_employee_directory_hides_delegates_and_every_single_person_action_resolves_through_the_guarded_lookup(): void
    {
        $source = (string) file_get_contents(base_path('app/Http/Controllers/HRMS/EmployeeDirectoryController.php'));

        $this->assertSame(3, substr_count($source, "->when(\\App\\Services\\Group\\GroupDelegates::markerColumnExists(), fn (\$w) => \$w->whereNull('u.group_home_user_id'))"), 'list query, the numbers on the Employees and Ex-employees tabs, and findForTenant()');
        $this->assertStringContainsString('GroupDelegates::revokeWithAccount((int) $id);', $source, 'suspending a group admin ends their delegate tokens');

        // setStatus (Restore access), invite, show and update all go through findForTenant(); none builds its own tbluser lookup by id.
        foreach (['setStatus', 'invite', 'show', 'update'] as $method) {
            $body = $this->methodBody($source, $method);
            $this->assertStringContainsString('findForTenant(', $body, "{$method}() resolves its target through findForTenant()");
        }
    }

    public function test_the_resolver_exempts_the_marker_explicitly(): void
    {
        $source = (string) file_get_contents(base_path('app/Support/PersonalAccessTokenResolver.php'));

        $this->assertStringContainsString("(int) \$owner->status !== 1 && empty(\$owner->group_home_user_id)", $source);
    }

    private function methodBody(string $source, string $method): string
    {
        $start = strpos($source, "public function {$method}(");
        $this->assertNotFalse($start, "{$method}() exists");
        $next = strpos($source, "\n    public function ", $start + 10);

        return substr($source, $start, ($next === false ? strlen($source) : $next) - $start);
    }
}
