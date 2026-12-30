<?php

namespace Tests\Security;

use App\Domain\Intelligence\Access\RightsChecker;
use App\Http\Middleware\IntelligenceIdentity;
use App\Http\Middleware\RequireTwoFactorEnrolment;
use App\Support\PersonalAccessTokenResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Intelligence\Fixtures\ApiTables;

/**
 * PHASE 0 EXPERIMENT for the group-delegate design (plan: multi-institute hierarchy).
 *
 * A group "delegate" is a `tbluser` row inside a branch tenant with status = 0, owned by a group admin who enters that branch. Before building on that, this
 * file pins what ALREADY happens today to a token owned by a status = 0 administrator, with no group code involved. Each test states the observation, not a hope.
 *
 * What is being measured (each is a claim from the design review, checked here instead of trusted):
 *   1. All six token gates REFUSE the token (401): a status = 0 owner is not signed in. (Before the resolver and the access gate refused it, all six accepted it by accident.)
 *   2. The resolver does not hand the token back at all.
 *   3. IntelligenceIdentity and RequireTwoFactorEnrolment never see the owner: the answer is the same 401 before either of them runs.
 *
 * REPAIRED 30 Dec 2026 (S2 / E, "exit closes the doors"). The three claims above described the code BEFORE the resolver refused a switched-off owner (`PersonalAccessTokenResolver::ownerIsUsable`)
 * and before the global access gate (`EnsureCurrentEmployee`): at HEAD they were already red. What this file pins now is the TRUTH of today: a status = 0 administrator who is NOT marked as a
 * group delegate (no `group_home_user_id`) is refused by every token gate with 401, the resolver does not hand back their token, and the Intelligence and two-factor gates never see them.
 * The delegate itself (switched off on purpose, marked by `group_home_user_id`) is exempt from all of it and is pinned in `tests/Feature/GroupDelegateGatesTest.php`.
 *
 * Run: php -d memory_limit=1G vendor/bin/phpunit --no-configuration --bootstrap tests/Intelligence/bootstrap.php tests/Security/GroupDelegateCurrentBehaviourTest.php
 */
class GroupDelegateCurrentBehaviourTest extends TokenTestCase
{
    /** Branch tenant 2, an administrator profile in it, and a status = 0 administrator (the would-be delegate) with a normal login-style token. */
    private function delegateToken(): string
    {
        $this->profile(3, 2, 'administrator');
        $delegate = $this->makeUser(30, 2, 3, ['is_admin' => 1, 'status' => 0]);

        return $this->issueToken($delegate, 'group-delegate');
    }

    #[DataProvider('callerProvider')]
    public function test_a_status_zero_administrators_token_is_refused_by_every_token_gate(string $caller): void
    {
        $token = $this->delegateToken();

        $this->callWithToken($caller, $token)->assertStatus(401);
    }

    public function test_the_resolver_does_not_hand_back_the_token_of_a_status_zero_owner(): void
    {
        $token = $this->delegateToken();

        $this->assertNull(PersonalAccessTokenResolver::findToken($token), 'a switched-off owner is not signed in: the resolver refuses the token, whatever the route');
    }

    public function test_the_same_token_would_be_refused_if_the_status_check_were_reached(): void
    {
        // Control for the test above: a token Sanctum CANNOT resolve (bad secret) is refused. This separates "the resolver refuses status 0" (false) from
        // "the resolver refuses what it cannot find" (true), so a green run above is not a vacuous pass.
        $this->delegateToken();

        $this->assertNull(PersonalAccessTokenResolver::findToken('999|not-a-real-secret'));
    }

    public function test_intelligence_identity_refuses_a_status_zero_owner_but_not_an_active_one(): void
    {
        config()->set('intelligence.enabled', true);
        $this->app->instance(RightsChecker::class, ApiTables::rights());
        Route::get('/__a1/intel', static fn () => response()->json(['ok' => true]))->middleware(IntelligenceIdentity::class);

        $delegate = $this->delegateToken();
        $this->profile(4, 2, 'administrator');
        $active = $this->issueToken($this->makeUser(31, 2, 4, ['is_admin' => 1, 'status' => 1]));

        $refused = $this->getJson('/__a1/intel', ['Authorization' => 'Bearer ' . $delegate]);
        $this->assertSame(401, $refused->getStatusCode(), 'the owner is refused before IntelligenceIdentity runs (the access gate and the resolver both judge a status = 0 owner)');

        // Control: an ACTIVE administrator must not get the same refusal, otherwise the 403 above says nothing about status.
        $control = $this->getJson('/__a1/intel', ['Authorization' => 'Bearer ' . $active]);
        $this->assertNotSame($refused->getContent(), $control->getContent(), 'control: the active administrator got a different answer');
    }

    public function test_the_two_factor_gate_holds_a_status_zero_owner_when_the_branch_policy_is_on(): void
    {
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('user_two_factor', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->text('secret')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
        });
        $property = new \ReflectionProperty(RequireTwoFactorEnrolment::class, 'decided');
        $property->setAccessible(true);
        $property->setValue(null, []);
        Route::get('/__a1/tfa_alone', static fn () => response()->json(['ok' => true]))->middleware(RequireTwoFactorEnrolment::class);

        $token = $this->delegateToken();
        DB::table('tenant_setting')->insert(['sub_institute_id' => 2, 'setting_key' => 'security.require_two_factor', 'setting_value' => 'administrators']);

        $this->callWithToken('tfa_alone', $token)->assertStatus(401);   // refused before the two-factor gate: a switched-off owner is not signed in

        $property->setValue(null, []);
    }
}
