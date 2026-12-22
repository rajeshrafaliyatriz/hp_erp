<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Models\auth\tbluserModel;
use App\Services\Group\GroupAccess;
use App\Services\Group\GroupDelegates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsGroupWorld;
use Tests\TestCase;

/**
 * The group-of-institutes switch, end to end through the REAL routes, middleware and login-context builder (sqlite in memory, sentinel tenant ids; see
 * Tests\Support\BuildsGroupWorld for the world). What each test pins is in its name; the ones that matter most for isolation are marked ISOLATION.
 */
class GroupSwitchTest extends TestCase
{
    use BuildsGroupWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGroupWorld();

        // A real-shaped protected route: the tenant comes from the token owner (ResolvesApiIdentity), and it reads a tenant table with that tenant.
        Route::get('/api/zz-who', function (Request $request) {
            $probe = new class {
                use ResolvesApiIdentity;

                public function identity(Request $r)
                {
                    return $this->resolveApiIdentity($r);
                }
            };
            $identity = $probe->identity($request);

            if (! is_array($identity)) {
                return $identity;
            }

            return response()->json([
                'status' => 1,
                'user_id' => $identity['user_id'],
                'sub_institute_id' => $identity['sub_institute_id'],
                'people' => DB::table('tbluser')->where('sub_institute_id', $identity['sub_institute_id'])->where('status', 1)->pluck('id')->all(),
            ]);
        })->middleware('api.token');
    }

    // ── who is a group admin ─────────────────────────────────────────────

    public function test_me_says_who_is_a_group_admin(): void
    {
        $this->getJson('/api/group/me', $this->bearer($this->homeToken(self::GROUP_ADMIN)))
            ->assertOk()->assertJsonPath('data.is_group_admin', true)->assertJsonPath('data.parent_sub_institute_id', self::PARENT)
            ->assertJsonPath('data.is_inside_branch', false);

        foreach ([self::PARENT_ADMIN, self::BRANCH_A_ADMIN, self::OUTSIDER_ADMIN] as $notAdmin) {
            $this->getJson('/api/group/me', $this->bearer($this->homeToken($notAdmin)))
                ->assertOk()->assertJsonPath('data.is_group_admin', false);
        }
    }

    public function test_a_grant_is_worthless_to_someone_who_does_not_live_in_the_parent(): void
    {
        // user 5 holds a group_admins row naming parent 7001 but lives in 7099
        $token = $this->homeToken(self::OUTSIDER_ADMIN);

        $this->getJson('/api/group/institutes', $this->bearer($token))->assertStatus(404);
        $this->postSwitch($token, self::BRANCH_A)->assertStatus(404);
        $this->assertSame(0, DB::table('group_delegates')->count());
    }

    public function test_an_ordinary_administrator_of_the_parent_cannot_enter_a_branch(): void
    {
        $token = $this->homeToken(self::PARENT_ADMIN);

        $this->getJson('/api/group/institutes', $this->bearer($token))->assertStatus(404);
        $this->postSwitch($token, self::BRANCH_A)->assertStatus(404);
        $this->assertSame(0, tbluserModel::query()->whereNotNull('group_home_user_id')->count(), 'no delegate was created');
    }

    public function test_a_revoked_grant_stops_being_authority_immediately(): void
    {
        DB::table('group_admins')->where('user_id', self::GROUP_ADMIN)->update(['revoked_at' => now()]);

        $this->getJson('/api/group/institutes', $this->bearer($this->homeToken(self::GROUP_ADMIN)))->assertStatus(404);
    }

    public function test_the_dropdown_lists_the_branches_and_greys_out_the_one_whose_term_ended(): void
    {
        $res = $this->getJson('/api/group/institutes', $this->bearer($this->homeToken(self::GROUP_ADMIN)))->assertOk();

        $this->assertSame(self::PARENT, $res->json('parent.id'));
        $this->assertSame(self::PARENT, $res->json('current_sub_institute_id'));
        $byId = collect($res->json('institutes'))->keyBy('id');
        $this->assertSame([self::BRANCH_A, self::BRANCH_B, self::BRANCH_OLD], $byId->keys()->sort()->values()->all(), 'exactly this parent\'s branches, never the outsider');
        $this->assertTrue($byId[self::BRANCH_A]['term_open']);
        $this->assertFalse($byId[self::BRANCH_OLD]['term_open']);
    }

    // ── entering a branch ────────────────────────────────────────────────

    public function test_entering_a_branch_gives_a_sign_in_shaped_response_for_that_branch(): void
    {
        $home = $this->homeToken(self::GROUP_ADMIN);

        $res = $this->postSwitch($home, self::BRANCH_A)->assertOk();

        $this->assertSame(1, $res->json('status'));
        $this->assertSame(self::BRANCH_A, $res->json('sessionData.sub_institute_id'));
        $this->assertSame(self::BRANCH_A, $res->json('sessionData.org_id'));
        $this->assertSame('Branch A', $res->json('sessionData.org_name'));
        $this->assertSame('administrator', $res->json('sessionData.role_key'), 'the branch\'s own Administrator profile');
        $this->assertSame(self::BRANCH_A, $res->json('data.sub_institute_id'));
        $this->assertNotEmpty($res->json('sessionData.token'));
        $this->assertNotSame($home, $res->json('sessionData.token'));
        $this->assertSame(['status', 'message', 'data', 'academicTerms', 'academicYears', 'sessionData'], array_keys($res->json()));

        $delegate = tbluserModel::query()->whereNotNull('group_home_user_id')->sole();
        $this->assertSame(self::GROUP_ADMIN, (int) $delegate->group_home_user_id);
        $this->assertSame(self::BRANCH_A, (int) $delegate->sub_institute_id);
        $this->assertSame(0, (int) $delegate->status, 'status 0: it cannot sign in and the status-filtered readers skip it');
        $this->assertNull($delegate->employee_no);
        $this->assertSame(self::BRANCH_A * 10 + 1, (int) $delegate->user_profile_id);
        $this->assertStringEndsWith('@delegates.invalid', $delegate->email);
    }

    public function test_a_delegate_cannot_sign_in_with_a_password(): void
    {
        $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk();
        $delegate = tbluserModel::query()->whereNotNull('group_home_user_id')->sole();

        // Nobody knows the random password, but that alone is not the guarantee. Give it a KNOWN one and the status gate must still refuse the sign-in:
        // otherwise this test passes only because the guess is wrong.
        $this->postJson('/login', ['email' => $delegate->email, 'password' => 'anything', 'type' => 'API'])
            ->assertJsonPath('message', 'Invalid User Id And Password');

        DB::table('tbluser')->where('id', $delegate->id)->update(['password' => \Illuminate\Support\Facades\Hash::make('known-password')]);

        $this->postJson('/login', ['email' => $delegate->email, 'password' => 'known-password', 'type' => 'API'])
            ->assertStatus(403)->assertJsonPath('status', 0);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $delegate->id)->where('name', '!=', GroupDelegates::TOKEN_NAME)->count(), 'and no sign-in token was minted');
    }

    public function test_ISOLATION_the_delegate_token_is_the_branch_and_only_the_branch(): void
    {
        $branchToken = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = [$q->sql, $q->bindings];
        });

        $res = $this->getJson('/api/zz-who', $this->bearer($branchToken))->assertOk();

        $this->assertSame(self::BRANCH_A, $res->json('sub_institute_id'));
        $this->assertEqualsCanonicalizing([self::BRANCH_A_ADMIN, self::BRANCH_A_STAFF], $res->json('people'), 'the branch\'s own people, and NOT the delegate (status 0 is skipped by a status-filtered reader)');

        // every tenant-table statement the request ran bound the BRANCH id; the parent, a sibling and the outsider never appear in any binding
        $bound = collect($queries)->flatMap(fn ($q) => $q[1])->map(fn ($v) => (string) $v)->all();
        $this->assertContains((string) self::BRANCH_A, $bound);
        foreach ([self::PARENT, self::BRANCH_B, self::BRANCH_OLD, self::OUTSIDER] as $other) {
            $this->assertNotContains((string) $other, $bound, "tenant {$other} appeared in a SQL binding while acting in " . self::BRANCH_A);
        }
    }

    public function test_entering_retires_the_token_that_made_the_call(): void
    {
        $home = $this->homeToken(self::GROUP_ADMIN);

        $this->postSwitch($home, self::BRANCH_A)->assertOk();

        $this->getJson('/api/zz-who', $this->bearer($home))->assertStatus(401);
    }

    public function test_ISOLATION_a_branch_the_group_does_not_own_is_a_404_and_creates_nothing(): void
    {
        $home = $this->homeToken(self::GROUP_ADMIN);

        $this->postSwitch($home, self::OUTSIDER)->assertStatus(404);
        $this->postSwitch($home, self::PARENT)->assertStatus(404);   // the parent is not one of its own branches
        $this->postSwitch($home, 999999)->assertStatus(404);

        $this->assertSame(0, DB::table('group_delegates')->count());
        $this->getJson('/api/zz-who', $this->bearer($home))->assertOk();     // and the home token is untouched
    }

    public function test_a_branch_whose_term_has_ended_is_refused_like_sign_in_and_nothing_changes(): void
    {
        $home = $this->homeToken(self::GROUP_ADMIN);

        $res = $this->postSwitch($home, self::BRANCH_OLD)->assertOk();

        $this->assertSame(0, $res->json('status'));
        $this->assertSame('Academic Term Date Expired', $res->json('message'));
        $this->assertSame(0, DB::table('group_delegates')->count());
        $this->getJson('/api/zz-who', $this->bearer($home))->assertOk();
    }

    public function test_entering_the_same_branch_twice_reuses_one_delegate(): void
    {
        $first = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk();
        $back = $this->postReturn($first->json('sessionData.token'))->assertOk();
        $second = $this->postSwitch($back->json('sessionData.token'), self::BRANCH_A)->assertOk();

        $this->assertSame(1, DB::table('group_delegates')->count());
        $this->assertSame(1, tbluserModel::query()->whereNotNull('group_home_user_id')->count());
        $this->assertSame(self::BRANCH_A, $second->json('sessionData.sub_institute_id'));
    }

    public function test_hopping_from_one_branch_to_another_retires_the_first_branch_token(): void
    {
        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');

        $inB = $this->postSwitch($inA, self::BRANCH_B)->assertOk();

        $this->assertSame(self::BRANCH_B, $inB->json('sessionData.sub_institute_id'));
        $this->getJson('/api/zz-who', $this->bearer($inA))->assertStatus(401);
        $this->getJson('/api/zz-who', $this->bearer($inB->json('sessionData.token')))->assertOk()->assertJsonPath('sub_institute_id', self::BRANCH_B);
        $this->postSwitch($inB->json('sessionData.token'), self::BRANCH_B)->assertStatus(422);   // already there
    }

    public function test_returning_gives_the_parent_back_as_the_group_admin(): void
    {
        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');

        $back = $this->postReturn($inA)->assertOk();

        $this->assertSame(self::PARENT, $back->json('sessionData.sub_institute_id'));
        $this->assertSame(self::GROUP_ADMIN, $back->json('data.id'));
        $homeToken = $back->json('sessionData.token');
        $this->getJson('/api/zz-who', $this->bearer($homeToken))->assertOk()->assertJsonPath('user_id', self::GROUP_ADMIN);
        $this->getJson('/api/zz-who', $this->bearer($inA))->assertStatus(401);
        $this->assertNotSame(GroupDelegates::TOKEN_NAME, DB::table('personal_access_tokens')->where('tokenable_id', self::GROUP_ADMIN)->latest('id')->value('name'), 'the returned token is an ordinary one, not a delegate token');
    }

    public function test_returning_from_the_parent_is_refused(): void
    {
        $this->postReturn($this->homeToken(self::GROUP_ADMIN))->assertStatus(422);
    }

    public function test_every_entry_and_return_is_audited_and_the_entry_is_closed_by_the_return(): void
    {
        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');
        $this->assertNull(DB::table('group_switch_audit')->where('action', 'enter')->value('ended_at'), 'open while inside');

        $this->postReturn($inA)->assertOk();

        $rows = DB::table('group_switch_audit')->orderBy('id')->get();
        $this->assertSame(['enter', 'return'], $rows->pluck('action')->all());
        $this->assertSame(self::BRANCH_A, (int) $rows[0]->child_sub_institute_id);
        $this->assertSame(self::GROUP_ADMIN, (int) $rows[0]->home_user_id);
        $this->assertNotNull($rows[0]->ended_at, 'closed by the return');
    }

    public function test_the_branch_administrator_sees_who_entered_their_institute_and_nobody_else_does(): void
    {
        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');
        $this->postReturn($inA)->assertOk();
        $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk();   // a second, still-open visit

        // the branch's own administrator: both visits, newest first, the first one closed
        $visits = $this->getJson('/api/group/visits', $this->bearer($this->homeToken(self::BRANCH_A_ADMIN)))->assertOk()->json('data');
        $this->assertCount(2, $visits);
        $this->assertSame(self::GROUP_ADMIN, $visits[0]['group_admin_id']);
        $this->assertSame('user1@example.test', $visits[0]['group_admin_email']);
        $this->assertNull($visits[0]['ended_at'], 'the newest visit is still open');
        $this->assertNotNull($visits[1]['ended_at'], 'the earlier one was closed by the return');

        // an ordinary employee of the branch: not found
        $this->getJson('/api/group/visits', $this->bearer($this->homeToken(self::BRANCH_A_STAFF)))->assertStatus(404);

        // another branch's administrator sees nothing of branch A's visits (the list is scoped by the caller's OWN institute, never a request value)
        $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_B)->assertOk();
        $other = $this->getJson('/api/group/visits?sub_institute_id=' . self::BRANCH_A, $this->bearer($this->homeToken(self::OUTSIDER_ADMIN)))->assertOk()->json('data');
        $this->assertSame([], $other, 'the outsider\'s own institute has no visits, whatever tenant the request names');
    }

    // ── the server session ───────────────────────────────────────────────

    public function test_ISOLATION_entering_replaces_the_whole_server_session(): void
    {
        $this->withSession(['user_id' => self::GROUP_ADMIN, 'sub_institute_id' => self::PARENT, 'multiSchool' => '1', 'stale_parent_key' => 'x']);

        $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk();

        $session = app('session')->driver()->all();
        $this->assertArrayNotHasKey('stale_parent_key', $session);
        $this->assertArrayNotHasKey('multiSchool', $session, 'the parent\'s client flag must not leak into the branch');
        $this->assertSame(self::BRANCH_A, $session['sub_institute_id']);
        $this->assertSame((int) tbluserModel::query()->whereNotNull('group_home_user_id')->value('id'), $session['user_id']);
    }

    // ── revocation ───────────────────────────────────────────────────────

    public function test_revoking_a_group_admin_deletes_their_delegate_tokens(): void
    {
        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');
        $this->getJson('/api/zz-who', $this->bearer($inA))->assertOk();

        $deleted = GroupDelegates::revokeFor(self::GROUP_ADMIN, null, true);

        $this->assertSame(1, $deleted);
        $this->getJson('/api/zz-who', $this->bearer($inA))->assertStatus(401);
        $this->assertNotNull(DB::table('group_delegates')->value('revoked_at'));
    }

    public function test_the_reaper_kills_a_delegate_whose_grant_was_revoked_behind_its_back(): void
    {
        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');
        DB::table('group_admins')->where('user_id', self::GROUP_ADMIN)->update(['revoked_at' => now()]);

        $report = GroupDelegates::reap();

        $this->assertSame(1, $report['revoked']);
        $this->getJson('/api/zz-who', $this->bearer($inA))->assertStatus(401);
    }

    public function test_a_branch_whose_delegate_user_was_hard_deleted_can_still_be_entered_after_the_reaper_has_run(): void
    {
        // The Future Varsity case on db3: the delegate's tbluser row vanished, the hourly reaper marked the pointer row revoked, and the next click used to be refused
        // with "inconsistent; run group:reap" - a repair group:reap cannot make.
        $first = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk();
        $oldDelegateId = (int) DB::table('group_delegates')->value('delegate_user_id');
        $back = $this->postReturn($first->json('sessionData.token'))->assertOk();

        DB::table('tbluser')->where('id', $oldDelegateId)->delete();
        GroupDelegates::reap();
        $this->assertNotNull(DB::table('group_delegates')->value('revoked_at'), 'precondition: the reaper revoked the dangling row');

        $again = $this->postSwitch($back->json('sessionData.token'), self::BRANCH_A)->assertOk();

        $this->assertSame(self::BRANCH_A, $again->json('sessionData.sub_institute_id'));
        $this->assertSame(1, DB::table('group_delegates')->count(), 'one pointer row, not two');
        $row = DB::table('group_delegates')->first();
        $this->assertNotSame($oldDelegateId, (int) $row->delegate_user_id, 'a fresh delegate was built');
        $this->assertNull($row->revoked_at);
        $this->assertSame(1, tbluserModel::query()->whereNotNull('group_home_user_id')->count());
        $delegate = DB::table('tbluser')->where('id', $row->delegate_user_id)->first();
        $this->assertSame(self::GROUP_ADMIN, (int) $delegate->group_home_user_id);
        $this->assertSame(self::BRANCH_A, (int) $delegate->sub_institute_id);
        $this->assertSame(0, (int) $delegate->status);
        $this->getJson('/api/zz-who', $this->bearer($again->json('sessionData.token')))->assertOk()->assertJsonPath('sub_institute_id', self::BRANCH_A);
    }

    public function test_a_pointer_row_aimed_at_a_live_user_who_is_not_the_delegate_is_refused_and_nothing_is_touched(): void
    {
        $first = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk();
        $back = $this->postReturn($first->json('sessionData.token'))->assertOk();

        // Never adopt, overwrite or delete somebody else's real account: aim the pointer at the branch's own administrator.
        DB::table('group_delegates')->update(['delegate_user_id' => self::BRANCH_A_ADMIN]);
        $before = (array) DB::table('tbluser')->where('id', self::BRANCH_A_ADMIN)->first();
        $users = DB::table('tbluser')->count();

        $this->postSwitch($back->json('sessionData.token'), self::BRANCH_A)
            ->assertStatus(409)
            ->assertJsonPath('status', 0);

        $this->assertSame($before, (array) DB::table('tbluser')->where('id', self::BRANCH_A_ADMIN)->first());
        $this->assertSame($users, DB::table('tbluser')->count());
        $this->assertSame(self::BRANCH_A_ADMIN, (int) DB::table('group_delegates')->value('delegate_user_id'));
    }

    public function test_detaching_a_branch_deletes_the_tokens_that_could_enter_it(): void
    {
        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');

        $this->assertSame(1, GroupAccess::detach(self::BRANCH_A));

        $this->getJson('/api/zz-who', $this->bearer($inA))->assertStatus(401);
        $this->assertNull(DB::table('school_setup')->where('id', self::BRANCH_A)->value('parent_sub_institute_id'));
        $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertStatus(404);
    }

    public function test_a_delegate_token_stops_working_as_group_authority_when_its_owner_is_suspended(): void
    {
        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');
        DB::table('tbluser')->where('id', self::GROUP_ADMIN)->update(['status' => 0]);

        $this->getJson('/api/group/institutes', $this->bearer($inA))->assertStatus(404);
        $this->postReturn($inA)->assertStatus(404);
    }

    // ── depth is two ─────────────────────────────────────────────────────

    public function test_the_hierarchy_is_exactly_two_levels(): void
    {
        $refuses = function (callable $attempt, string $needle) {
            try {
                $attempt();
                $this->fail("expected a refusal containing '{$needle}'");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        };

        $refuses(fn () => GroupAccess::attach(self::BRANCH_A, self::BRANCH_A), 'itself');
        $refuses(fn () => GroupAccess::attach(self::OUTSIDER, self::BRANCH_A), 'itself a branch');      // parent must be top level
        $refuses(fn () => GroupAccess::attach(self::PARENT, self::OUTSIDER), 'branches of its own');     // a parent cannot become a branch
        $refuses(fn () => GroupAccess::attach(self::BRANCH_A, self::OUTSIDER), 'already a branch');      // unlink first

        GroupAccess::attach(self::OUTSIDER, self::PARENT);                                                // a valid link works
        $this->assertSame(self::PARENT, (int) DB::table('school_setup')->where('id', self::OUTSIDER)->value('parent_sub_institute_id'));
    }

}
