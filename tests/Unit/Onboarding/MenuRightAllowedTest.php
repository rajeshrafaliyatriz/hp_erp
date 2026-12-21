<?php

namespace Tests\Unit\Onboarding;

use App\Support\MenuRight;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Onboarding\BuildsGettingStartedWorld;
use Tests\TestCase;

/**
 * `MenuRight::allowed()` is `MenuRight::can()` for many menu rows at once. Onboarding trusts it to judge a whole catalogue in one query, so it must give, for every
 * combination of row shape and right, exactly the answer `can()` gives for the same row: the stamped row wins over a legacy one, then individual deny, group deny,
 * individual allow, group allow, deny. `viewable()` (used by the shell) must be unchanged: it is `allowed(..., 'view')`.
 */
class MenuRightAllowedTest extends TestCase
{
    use BuildsGettingStartedWorld;

    private const PROFILE = 7;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGettingStartedWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownGettingStartedWorld();
        parent::tearDown();
    }

    /** every shape one row can have for one right: the group column (0/1) x the individual column (none / allow / deny) */
    private static function shapes(): array
    {
        $shapes = [];

        foreach ([0, 1] as $group) {
            foreach ([null, 'allow', 'deny'] as $individual) {
                $shapes[] = [$group, $individual];
            }
        }

        return $shapes;
    }

    private function insertRow(int $menu, ?int $stamp, int $group, ?string $individual, string $action): void
    {
        DB::table('tblgroupwise_rights_g2g')->insert([
            'sub_institute_id' => $stamp, 'menu_id' => $menu, 'profile_id' => self::PROFILE,
            "can_{$action}" => $group, "right_{$action}" => $individual,
        ]);
    }

    public function test_one_row_for_every_shape_and_every_right_agrees_with_can(): void
    {
        $menu = $this->menu('/m/one');

        foreach (['view', 'add', 'edit', 'delete'] as $action) {
            foreach ([self::T, null, self::T2] as $stamp) {          // stamped for the person's organisation, a legacy NULL row, another organisation's stamp
                foreach (self::shapes() as [$group, $individual]) {
                    DB::table('tblgroupwise_rights_g2g')->delete();
                    $this->insertRow($menu, $stamp, $group, $individual, $action);

                    $this->assertSame(
                        MenuRight::can(self::PROFILE, $menu, self::T, $action),
                        in_array($menu, MenuRight::allowed(self::PROFILE, self::T, [$menu], $action), true),
                        "{$action}: stamp=" . var_export($stamp, true) . " group={$group} individual=" . var_export($individual, true),
                    );
                }
            }
        }
    }

    public function test_a_stamped_row_wins_over_a_legacy_row_in_both_directions_for_every_pair_of_shapes(): void
    {
        $menu = $this->menu('/m/two');
        $checked = 0;

        foreach (self::shapes() as [$stampedGroup, $stampedIndividual]) {
            foreach (self::shapes() as [$legacyGroup, $legacyIndividual]) {
                DB::table('tblgroupwise_rights_g2g')->delete();
                // the legacy row is inserted FIRST, so a "first row wins" shortcut would pick it
                $this->insertRow($menu, null, $legacyGroup, $legacyIndividual, 'view');
                $this->insertRow($menu, self::T, $stampedGroup, $stampedIndividual, 'view');

                $expected = MenuRight::can(self::PROFILE, $menu, self::T, 'view');
                $this->assertSame($expected, in_array($menu, MenuRight::allowed(self::PROFILE, self::T, [$menu], 'view'), true), "stamped {$stampedGroup}/" . var_export($stampedIndividual, true) . " vs legacy {$legacyGroup}/" . var_export($legacyIndividual, true));

                // and the stamped row alone decides it
                $alone = $stampedGroup === 1 && $stampedIndividual !== 'deny';
                $this->assertSame($alone, $expected);
                $checked++;
            }
        }

        $this->assertSame(36, $checked);
    }

    public function test_many_rows_are_judged_one_by_one_in_a_single_query(): void
    {
        $menus = [];
        foreach (['view', 'add'] as $action) {
            foreach (self::shapes() as $i => [$group, $individual]) {
                $menu = $this->menu("/m/{$action}/{$i}");
                $this->insertRow($menu, self::T, $group, $individual, $action);
                $menus[$action][$menu] = $group === 1 && $individual !== 'deny';
            }
        }

        foreach (['view', 'add'] as $action) {
            $ids = array_keys($menus[$action]);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $allowed = MenuRight::allowed(self::PROFILE, self::T, $ids, $action);
            $this->assertCount(1, DB::getQueryLog(), 'one query however many screens');
            DB::disableQueryLog();

            $this->assertSame(array_keys(array_filter($menus[$action])), array_values(array_intersect($ids, $allowed)));
            foreach ($ids as $id) {
                $this->assertSame(MenuRight::can(self::PROFILE, $id, self::T, $action), in_array($id, $allowed, true));
            }
        }
    }

    public function test_a_screen_with_no_row_is_not_allowed_and_another_profiles_row_is_not_this_profiles(): void
    {
        $menu = $this->menu('/m/three');
        DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => self::T, 'menu_id' => $menu, 'profile_id' => 999, 'can_view' => 1]);

        $this->assertSame([], MenuRight::allowed(self::PROFILE, self::T, [$menu], 'view'));
        $this->assertFalse(MenuRight::can(self::PROFILE, $menu, self::T, 'view'));
        $this->assertSame([], MenuRight::allowed(self::PROFILE, self::T, [], 'view'));
    }

    public function test_viewable_is_unchanged_and_is_allowed_for_view(): void
    {
        $granted = $this->menu('/m/granted');
        $denied = $this->menu('/m/denied');
        $editOnly = $this->menu('/m/editonly');
        $this->insertRow($granted, self::T, 1, null, 'view');
        $this->insertRow($denied, self::T, 1, 'deny', 'view');
        $this->insertRow($editOnly, self::T, 1, null, 'edit');

        $ids = [$granted, $denied, $editOnly, 9999];

        $this->assertSame([$granted], MenuRight::viewable(self::PROFILE, self::T, $ids));
        $this->assertSame(MenuRight::viewable(self::PROFILE, self::T, $ids), MenuRight::allowed(self::PROFILE, self::T, $ids, 'view'));
        $this->assertSame([$editOnly], MenuRight::allowed(self::PROFILE, self::T, $ids, 'edit'));
        $this->assertSame([], MenuRight::viewable(self::PROFILE, self::T, []));
    }
}
