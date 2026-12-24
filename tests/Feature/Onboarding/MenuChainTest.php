<?php

namespace Tests\Feature\Onboarding;

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Proof\Proof;
use App\Domain\Onboarding\Visibility\RightsGate;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * THE SIDEBAR CHAIN (CONTRACT.md section 2, rule 1: "reachable"). The product's own sidebar lists a screen only when every row from it up to a root is switched on, not deleted,
 * open to the organisation AND viewable by the profile (stamped row over legacy row), and drops a container none of whose children can be reached. A step whose screen the
 * person holds a right on but cannot reach that way is not shown. The hidden rights anchors stay exempt: they are not in the sidebar by design.
 *
 * The tree used here:  root (/fx/mod, parent 0)  >  group (/fx/group)  >  leaf (/fx/leaf) and editleaf (/fx/editleaf).
 */
class MenuChainTest extends TestCase
{
    use BuildsGettingStartedWorld;

    private int $root;

    private int $group;

    private int $leaf;

    private int $editLeaf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGettingStartedWorld();

        CatalogueRegistry::using([new Journey('hrms', 'HRMS', 'Leave', [
            new Step('hrms.leaf', 'use', 'user', 'Use the leaf', 'why', 'when', Gate::view('/fx/leaf'), 'Open', '/fx/leaf', ['*'], Proof::manual()),
            new Step('hrms.edit', 'setup', 'org', 'Configure the leaf', 'why', 'when', Gate::edit('/fx/editleaf'), 'Open', '/fx/editleaf', ['*'], Proof::manual()),
        ])]);

        $this->root = $this->menu('/fx/mod', ['parent_id' => 0]);
        $this->group = $this->menu('/fx/group', ['parent_id' => $this->root]);
        $this->leaf = $this->menu('/fx/leaf', ['parent_id' => $this->group]);
        $this->editLeaf = $this->menu('/fx/editleaf', ['parent_id' => $this->group]);
    }

    protected function tearDown(): void
    {
        $this->tearDownGettingStartedWorld();
        parent::tearDown();
    }

    /** the leaf, plus the rows of the chain, viewable by a person of the organisation */
    private function holder(array $chain = ['/fx/mod', '/fx/group'], array $extra = []): array
    {
        $rights = ['/fx/leaf' => ['view'], '/fx/editleaf' => ['view', 'edit']];
        foreach ($chain as $link) {
            $rights[$link] = ['view'];
        }

        return $this->person('administrator', $extra + $rights);
    }

    /** @return list<string> */
    private function shown(array $person): array
    {
        $service = new OnboardingService();
        $journeys = $service->overview($this->viewerOf($person))['journeys'];

        return $journeys === [] ? [] : array_column($service->journey($this->viewerOf($person), 'hrms')['steps'], 'key');
    }

    public function test_the_whole_chain_open_shows_the_steps(): void
    {
        $this->assertSame(['hrms.leaf', 'hrms.edit'], $this->shown($this->holder()));
    }

    public function test_a_leaf_the_person_may_view_under_a_parent_they_may_not_view_is_hidden(): void
    {
        $this->assertSame([], $this->shown($this->holder(['/fx/mod'])), 'no right at all on the group');
        $this->assertSame([], $this->shown($this->holder(['/fx/group'])), 'no right at all on the root');
        $this->assertSame([], $this->shown($this->holder([])), 'no right on either');

        // a row with the right switched off is the same as no row
        $person = $this->holder(['/fx/mod']);
        $this->grant($person['profile'], '/fx/group', [], self::T);
        $this->assertSame([], $this->shown($person));

        // a right that is only an add or an edit on the parent is not a view
        $person = $this->holder(['/fx/mod']);
        $this->grant($person['profile'], '/fx/group', ['add', 'edit'], self::T);
        $this->assertSame([], $this->shown($person));

        // an individual deny on the parent beats the group's allow, as it does everywhere else
        $person = $this->holder(['/fx/mod']);
        $this->grant($person['profile'], '/fx/group', ['view'], self::T, ['right_view' => 'deny']);
        $this->assertSame([], $this->shown($person));
    }

    public function test_a_leaf_under_a_parent_that_is_switched_off_deleted_or_not_open_to_the_organisation_is_hidden(): void
    {
        $person = $this->holder();
        $this->assertSame(['hrms.leaf', 'hrms.edit'], $this->shown($person));

        DB::table('tblmenumaster_g2g')->where('id', $this->group)->update(['status' => 0]);
        $this->assertSame([], $this->shown($person), 'the parent is switched off');

        DB::table('tblmenumaster_g2g')->where('id', $this->group)->update(['status' => 1, 'deleted_at' => '2026-12-01 10:00:00']);
        $this->assertSame([], $this->shown($person), 'the parent is soft-deleted');

        DB::table('tblmenumaster_g2g')->where('id', $this->group)->update(['deleted_at' => null, 'sub_institute_id' => '5,6']);
        $this->assertSame([], $this->shown($person), 'the parent is listed for other organisations only');

        foreach ([null, '', '1', '5,1,6'] as $open) {
            DB::table('tblmenumaster_g2g')->where('id', $this->group)->update(['sub_institute_id' => $open]);
            $this->assertSame(['hrms.leaf', 'hrms.edit'], $this->shown($person), 'open to the organisation: ' . var_export($open, true));
        }
    }

    public function test_every_level_of_the_chain_counts_not_only_the_nearest_parent(): void
    {
        $person = $this->holder();

        DB::table('tblmenumaster_g2g')->where('id', $this->root)->update(['status' => 0]);
        $this->assertSame([], $this->shown($person), 'the grandparent (the module) is switched off');

        DB::table('tblmenumaster_g2g')->where('id', $this->root)->update(['status' => 1, 'sub_institute_id' => '5,6']);
        $this->assertSame([], $this->shown($person), 'the module belongs to other organisations: the module is not assigned to this one');

        DB::table('tblmenumaster_g2g')->where('id', $this->root)->update(['sub_institute_id' => null, 'deleted_at' => '2026-12-01 10:00:00']);
        $this->assertSame([], $this->shown($person), 'the module is deleted');

        DB::table('tblmenumaster_g2g')->where('id', $this->root)->update(['deleted_at' => null]);
        $this->assertSame(['hrms.leaf', 'hrms.edit'], $this->shown($person));

        // a person who holds the group but not the module
        $this->assertSame([], $this->shown($this->holder(['/fx/group'])));
    }

    public function test_a_parent_viewable_only_through_a_legacy_unstamped_row_still_opens_the_chain_and_a_stamped_row_wins_over_it(): void
    {
        $person = $this->person('administrator', ['/fx/leaf' => ['view']]);
        $this->grant($person['profile'], '/fx/mod', ['view'], null);          // legacy rows (the usual state on live)
        $this->grant($person['profile'], '/fx/group', ['view'], null);
        $this->assertSame(['hrms.leaf'], $this->shown($person));

        // a stamped row that says no beats the legacy row that says yes
        $this->grant($person['profile'], '/fx/group', [], self::T);
        $this->assertSame([], $this->shown($person));

        // and a stamped row that says yes beats a legacy row that says no
        $other = $this->person('administrator', ['/fx/leaf' => ['view']]);
        $this->grant($other['profile'], '/fx/mod', ['view'], self::T);
        $this->grant($other['profile'], '/fx/group', [], null);
        $this->grant($other['profile'], '/fx/group', ['view'], self::T);
        $this->assertSame(['hrms.leaf'], $this->shown($other));
    }

    public function test_the_row_itself_must_be_viewable_not_only_hold_the_verb_the_step_needs(): void
    {
        // edit on the screen but no view: the sidebar does not list it
        $person = $this->person('administrator', ['/fx/mod' => ['view'], '/fx/group' => ['view'], '/fx/editleaf' => ['edit']]);
        $this->assertSame([], $this->shown($person));

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $person['profile'])->where('menu_id', $this->editLeaf)->update(['can_view' => 1]);
        $this->assertSame(['hrms.edit'], $this->shown($person));
    }

    public function test_a_row_with_no_parent_or_a_missing_parent_or_a_circle_is_hidden_and_never_loops_or_fails(): void
    {
        $person = $this->holder();

        DB::table('tblmenumaster_g2g')->where('id', $this->leaf)->update(['parent_id' => null]);
        $this->assertSame(['hrms.edit'], $this->shown($person), 'a NULL parent id: the sidebar never reaches it (the other leaf is untouched)');

        DB::table('tblmenumaster_g2g')->where('id', $this->leaf)->update(['parent_id' => 99999]);
        $this->assertSame(['hrms.edit'], $this->shown($person), 'a parent id nobody has');

        DB::table('tblmenumaster_g2g')->where('id', $this->leaf)->update(['parent_id' => $this->leaf]);
        $this->assertSame(['hrms.edit'], $this->shown($person), 'its own parent');

        // a circle: group -> editleaf -> group
        DB::table('tblmenumaster_g2g')->where('id', $this->leaf)->update(['parent_id' => $this->group]);
        DB::table('tblmenumaster_g2g')->where('id', $this->group)->update(['parent_id' => $this->editLeaf]);
        $this->assertSame([], $this->shown($person), 'a circle of parents: nothing in it is reachable, and nothing loops');

        // a circle that does not include the step's own row but sits above it
        DB::table('tblmenumaster_g2g')->where('id', $this->group)->update(['parent_id' => $this->root]);
        DB::table('tblmenumaster_g2g')->where('id', $this->root)->update(['parent_id' => $this->group]);
        $this->assertSame([], $this->shown($person));

        DB::table('tblmenumaster_g2g')->where('id', $this->root)->update(['parent_id' => 0]);
        $this->assertSame(['hrms.leaf', 'hrms.edit'], $this->shown($person), 'and mended, it is shown again');
    }

    public function test_a_container_none_of_whose_children_can_be_reached_is_dropped_as_the_sidebar_drops_it(): void
    {
        // the step points at the GROUP, which has the two leaves as children
        CatalogueRegistry::using([new Journey('hrms', 'HRMS', 'Leave', [
            new Step('hrms.group', 'use', 'user', 'Use the group', 'why', 'when', Gate::view('/fx/group'), 'Open', '/fx/group', ['*'], Proof::manual()),
        ])]);

        $onlyGroup = $this->person('administrator', ['/fx/mod' => ['view'], '/fx/group' => ['view']]);
        $this->assertSame([], $this->shown($onlyGroup), 'both children are out of reach, so the sidebar has no entry for the group');

        $withChild = $this->person('administrator', ['/fx/mod' => ['view'], '/fx/group' => ['view'], '/fx/leaf' => ['view']]);
        $this->assertSame(['hrms.group'], $this->shown($withChild));

        // the child is there but switched off: the group has no switched-on children at all, so it is a leaf again
        DB::table('tblmenumaster_g2g')->whereIn('id', [$this->leaf, $this->editLeaf])->update(['status' => 0]);
        $this->assertSame(['hrms.group'], $this->shown($onlyGroup));
    }

    public function test_a_screen_at_the_top_of_the_tree_needs_only_its_own_right(): void
    {
        CatalogueRegistry::using([new Journey('hrms', 'HRMS', 'Leave', [
            new Step('hrms.top', 'use', 'user', 'Use the top', 'why', 'when', Gate::view('/fx/top'), 'Open', '/fx/top', ['*'], Proof::manual()),
        ])]);
        $this->menu('/fx/top', ['parent_id' => 0]);

        $this->assertSame(['hrms.top'], $this->shown($this->person('administrator', ['/fx/top' => ['view']])));
        $this->assertSame([], $this->shown($this->person('administrator', [])));
    }

    public function test_the_hidden_rights_anchors_keep_their_exemption_whatever_state_their_parents_are_in(): void
    {
        $anchors = ['platform.a' => '/platform-services/communication', 'platform.b' => '/platform-services', 'platform.c' => '/settings?s=audit', 'platform.d' => '/documents'];
        $steps = [];
        foreach ($anchors as $key => $link) {
            $steps[] = new Step($key, 'setup', 'org', "Step {$key}", 'why', 'when', Gate::view($link), 'Open', $link, ['*'], Proof::manual());
        }
        CatalogueRegistry::using([new Journey('platform', 'Platform', 'Settings', $steps)]);

        // a different parent state for each: missing, switched off, a parent the person may not view, a circle
        $off = $this->menu('/fx/off', ['status' => 0]);
        $closed = $this->menu('/fx/closed', ['status' => 1]);
        $self = $this->menu('/fx/self');
        DB::table('tblmenumaster_g2g')->where('id', $self)->update(['parent_id' => $self]);
        $parents = [99999, $off, $closed, $self];
        foreach (array_values($anchors) as $i => $link) {
            $this->menu($link, ['status' => 0, 'parent_id' => $parents[$i]]);
        }

        $holder = $this->person('administrator', array_fill_keys(array_values($anchors), ['view']));
        $nobody = $this->person('administrator', []);

        $service = new OnboardingService();
        $this->assertSame(array_keys($anchors), array_column($service->journey($this->viewerOf($holder), 'platform')['steps'], 'key'));
        $this->assertSame([], $service->overview($this->viewerOf($nobody))['journeys']);
    }

    public function test_a_non_anchor_row_at_status_0_is_still_hidden_whatever_its_chain(): void
    {
        CatalogueRegistry::using([new Journey('hrms', 'HRMS', 'Leave', [
            new Step('hrms.off', 'use', 'user', 'Use it', 'why', 'when', Gate::view('/fx/off'), 'Open', '/fx/off', ['*'], Proof::manual()),
        ])]);
        $this->menu('/fx/off', ['status' => 0, 'parent_id' => 0]);

        $this->assertSame([], $this->shown($this->person('administrator', ['/fx/off' => ['view']])));
    }

    public function test_the_chain_costs_one_extra_query_and_the_view_query_covers_it(): void
    {
        $person = $this->holder();
        $catalogue = CatalogueRegistry::current();
        $count = function () use ($person, $catalogue) {
            $gate = new RightsGate($person['tenant'], $catalogue->gateLinks());
            DB::flushQueryLog();
            DB::enableQueryLog();
            $granted = $gate->granted($person['profile'], array_values($catalogue->steps()));
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            return [$queries, $granted];
        };

        [$queries, $granted] = $count();

        $this->assertSame(['hrms.leaf' => true, 'hrms.edit' => true], $granted);
        // the menu rows of the links, the organisation's switched-on rows, then the rights for view (steps and chain in one) and for edit
        $this->assertCount(4, $queries, implode("\n", array_column($queries, 'query')));
    }

    public function test_the_gate_of_a_catalogue_with_nothing_to_chain_does_not_load_the_tree(): void
    {
        CatalogueRegistry::using([new Journey('platform', 'Platform', 'Settings', [
            new Step('platform.a', 'setup', 'org', 'A', 'why', 'when', Gate::view('/platform-services/communication'), 'Open', '/x', ['*'], Proof::manual()),
        ])]);
        $this->menu('/platform-services/communication', ['status' => 0]);
        $person = $this->person('administrator', ['/platform-services/communication' => ['view']]);
        $catalogue = CatalogueRegistry::current();

        $gate = new RightsGate($person['tenant'], $catalogue->gateLinks());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $granted = $gate->granted($person['profile'], array_values($catalogue->steps()));
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(['platform.a' => true], $granted);
        $this->assertSame(2, $count, 'the menu rows and the view right: only anchors, so no chain');
    }

    public function test_one_organisations_module_is_not_assigned_to_another(): void
    {
        $mine = $this->holder();
        $theirs = $this->person('administrator', ['/fx/leaf' => ['view'], '/fx/mod' => ['view'], '/fx/group' => ['view']], self::T2);

        DB::table('tblmenumaster_g2g')->where('id', $this->root)->update(['sub_institute_id' => '2']);   // the module is assigned to organisation 2 only

        $this->assertSame([], $this->shown($mine));
        $this->assertSame(['hrms.leaf'], $this->shown($theirs), 'organisation 2 has no right on the editleaf row, only the leaf');
    }
}
