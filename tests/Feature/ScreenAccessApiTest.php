<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * D10 (14 Dec 2026): GET /user/ajax_screen_access_g2g, the screens of the content map the shell must refuse to open for the caller.
 *
 * The shell used to mount a screen from its address whether or not the role held View on it. The server now says which normal screens (status 1, visible to the caller's
 * organisation, a `/module/...` address) the role does NOT hold View on, with the same rule as every other gate (MenuRight). Hidden rows, the dashboard and other pages are
 * never in the list, an administrator is always in, and the answer is the caller's own (identity from the token). Same world as the Role and Permissions tests:
 * see BuildsRolePermissionsWorld (menu 3 = the Role and Permissions screen, 4 = Employee Directory, 5 = a hidden row, 8 = an active screen under a hidden parent).
 */
class ScreenAccessApiTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    private const URL = '/user/ajax_screen_access_g2g';

    private const SCREEN_LINK = '/module/organizational-management/user-management/role-and-permissions';

    private const DIRECTORY_LINK = '/module/organizational-management/user-management/employee-directory';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRolePermissionsWorld();
    }

    /** @return array<int,string> */
    private function denied(string $who): array
    {
        $response = $this->asPerson($who, 'GET', self::URL)->assertOk();

        return collect($response->json('data.denied_links'))->sort()->values()->all();
    }

    public function test_an_employee_is_refused_the_screens_the_role_does_not_hold_and_nothing_else(): void
    {
        // Employee (804) holds 1, 2, 4 and 8, plus a hidden row 5. It does not hold the Role and Permissions screen (3).
        $this->assertSame([self::SCREEN_LINK], $this->denied('e1'));
        $this->asPerson('e1', 'GET', self::URL)->assertJsonPath('data.administrator', false);
    }

    public function test_hr_holds_less_so_more_screens_are_refused(): void
    {
        // HR (802) holds 1, 2 and 4: not the screen (3), and not the active row under a hidden parent (8).
        $this->assertSame(['/module/crm/hidden/screen', self::SCREEN_LINK], $this->denied('h1'));
    }

    public function test_hidden_rows_the_dashboard_other_pages_and_other_organisations_screens_are_never_in_the_list(): void
    {
        $everything = $this->denied('t1');   // Team Lead (805) holds nothing at all

        $this->assertContains(self::SCREEN_LINK, $everything);
        $this->assertContains(self::DIRECTORY_LINK, $everything);
        $this->assertNotContains('/module/crm/hidden', $everything, 'a hidden (status 0) row is not a screen the shell judges');
        $this->assertNotContains('/module/other', $everything, 'a menu row of another organisation is not this organisation\'s screen');
        $this->assertNotContains('/dashboard', $everything, 'an ACTIVE row that is not a /module/ address (the landing page) is never judged: nobody is refused their home page');
        $this->assertNotContains('/platform-services', $everything, 'only /module/ addresses are judged');
        $this->assertNotContains('/settings?s=audit', $everything);
    }

    public function test_an_administrator_is_always_in_whatever_rows_the_role_holds(): void
    {
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 801)->where('menu_id', 4)->delete();   // the Administrator role loses a row

        $this->asPerson('a1', 'GET', self::URL)->assertOk()->assertJsonPath('data.administrator', true)->assertJsonPath('data.denied_links', []);
    }

    public function test_the_precedence_is_the_one_every_other_gate_uses(): void
    {
        // An individual deny beats the group's View (MenuRight::permits): the screen is refused although can_view is 1.
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 804)->where('menu_id', 4)->update(['right_view' => 'deny']);

        $this->assertSame([self::DIRECTORY_LINK, self::SCREEN_LINK], $this->denied('e1'));
    }

    public function test_the_row_stamped_with_the_organisation_wins_over_a_legacy_row(): void
    {
        // Two rows for one (role, menu): the organisation's own row, which does not grant View, and a LATER legacy row with no stamp that does. The stamped one decides (MenuRight,
        // F-152) whatever order the rows come back in: the legacy row is inserted last so that "the last row wins" would get this wrong.
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', 804)->where('menu_id', 4)->update(['can_view' => 0, 'sub_institute_id' => (string) self::T]);
        DB::table('tblgroupwise_rights_g2g')->insert(['profile_id' => 804, 'menu_id' => 4, 'can_view' => 1, 'sub_institute_id' => null]);

        $this->assertContains(self::DIRECTORY_LINK, $this->denied('e1'));
    }

    public function test_it_is_the_callers_own_answer_and_a_bad_token_is_refused(): void
    {
        $this->assertSame($this->denied('e1'), $this->denied('e2'), 'two people on one role get one answer');
        $this->assertNotSame($this->denied('e1'), $this->denied('h1'));

        $this->withHeaders(['Authorization' => 'Bearer not-a-token', 'Accept' => 'application/json'])->json('GET', self::URL)->assertStatus(401);
        $this->json('GET', self::URL, [], ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_the_other_organisation_is_judged_on_its_own_rows(): void
    {
        // Employee of the OTHER organisation (812) holds nothing: every screen that organisation can see is refused, including the one that exists only for it.
        $other = $this->denied('e3');

        $this->assertContains('/module/other', $other, 'its own screen, which it does not hold');
        $this->assertCount(6, $other, 'menus 1, 2, 3, 4 and 8 (global) and 7 (its own): the hidden rows are not judged');
    }
}
