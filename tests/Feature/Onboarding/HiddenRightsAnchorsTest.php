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
 * CONTRACT.md section 2, rule 1, as amended on 21 Dec 2026: a gate link in the hidden-anchor set (`/platform-services/...`, `/platform-services`, `/settings?s=audit`,
 * `/documents`: the set `RoleRightsService::editableMenus()` already uses) is accepted at `status = 0`, because the sidebar never lists those rows and a `status = 1` rule would
 * hide the whole `platform` journey. Everything else is still required of them (the row exists, is not deleted, is open to the organisation, and the person holds the right),
 * and no other link gets the exception.
 */
class HiddenRightsAnchorsTest extends TestCase
{
    use BuildsGettingStartedWorld;

    /** the four accepted forms, each used as a gate link of one step */
    private const ANCHORS = [
        'platform.prefix' => '/platform-services/communication',
        'platform.root' => '/platform-services',
        'platform.audit' => '/settings?s=audit',
        'platform.documents' => '/documents',
    ];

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

    /** one step per link, for everybody who passes the gate, proved by hand so no table is needed */
    private function catalogueOf(array $links, string $right = 'view'): void
    {
        $steps = [];
        foreach ($links as $key => $link) {
            $steps[] = new Step($key, 'setup', 'org', "Step {$key}", 'why', 'when', new Gate($link, $right), 'Open', $link, ['*'], Proof::manual());
        }

        CatalogueRegistry::using([new Journey('platform', 'Platform', 'Settings', $steps)]);
    }

    /** @return list<string> */
    private function shown(array $person): array
    {
        $overview = (new OnboardingService())->overview($this->viewerOf($person));

        return $overview['journeys'] === [] ? [] : array_column((new OnboardingService())->journey($this->viewerOf($person), 'platform')['steps'], 'key');
    }

    public function test_the_set_is_one_constant_with_exactly_the_four_forms_of_role_rights_service(): void
    {
        $this->assertSame([
            'prefix' => ['/platform-services/'],
            'exact' => ['/platform-services', '/settings?s=audit', '/documents'],
        ], RightsGate::HIDDEN_ANCHORS);
    }

    public function test_each_of_the_four_forms_at_status_0_is_shown_to_a_holder_of_the_right_and_hidden_from_everybody_else(): void
    {
        $this->catalogueOf(self::ANCHORS);
        foreach (self::ANCHORS as $link) {
            $this->menu($link, ['status' => 0]);
        }

        $holder = $this->person('administrator', array_fill_keys(array_values(self::ANCHORS), ['view']));
        $noRow = $this->person('administrator', []);
        $denied = $this->person('administrator', []);
        foreach (self::ANCHORS as $link) {
            $this->grant($denied['profile'], $link, [], self::T);                                  // a row, with no right on it
        }
        $individualDeny = $this->person('administrator', []);
        foreach (self::ANCHORS as $link) {
            $this->grant($individualDeny['profile'], $link, ['view'], self::T, ['right_view' => 'deny']);
        }

        $this->assertSame(array_keys(self::ANCHORS), $this->shown($holder), 'every form, held at status 0');
        $this->assertSame([], $this->shown($noRow));
        $this->assertSame([], $this->shown($denied));
        $this->assertSame([], $this->shown($individualDeny));
    }

    public function test_one_holder_per_form_sees_only_that_form(): void
    {
        $this->catalogueOf(self::ANCHORS);
        foreach (self::ANCHORS as $link) {
            $this->menu($link, ['status' => 0]);
        }

        foreach (self::ANCHORS as $key => $link) {
            $person = $this->person('administrator', [$link => ['view']]);

            $this->assertSame([$key], $this->shown($person), $link);
        }
    }

    public function test_a_link_outside_the_set_stays_hidden_at_status_0_even_for_a_holder(): void
    {
        $outside = [
            'platform.fx' => '/fx/platform/comms',
            'platform.near1' => '/platform-servicesX',          // starts like the root but is not it
            'platform.near2' => '/platform-services-evil/x',    // the prefix has its trailing slash
            'platform.near3' => '/documents/other',             // the exact forms are exact
            'platform.near4' => '/settings?s=other',
            'platform.near5' => '/settings?s=audit&x=1',
            'platform.ai' => '/ai/providers',                   // RoleRightsService lists /ai/% too, onboarding does not
            'platform.module' => '/module/hrit-solutions/leave',
        ];
        $this->catalogueOf($outside);
        foreach ($outside as $link) {
            $this->menu($link, ['status' => 0]);
        }
        $holder = $this->person('administrator', array_fill_keys(array_values($outside), ['view']));

        $this->assertSame([], $this->shown($holder));

        // and the same links at status 1 are shown, so the rows and the rights were fine: only the status kept them out
        DB::table('tblmenumaster_g2g')->update(['status' => 1]);
        $this->assertSame(array_keys($outside), $this->shown($holder));
    }

    public function test_a_hidden_anchor_is_still_refused_when_deleted_or_not_open_to_the_organisation_or_the_right_is_the_wrong_one(): void
    {
        $this->catalogueOf(['platform.a' => '/platform-services/communication']);
        $this->menu('/platform-services/communication', ['status' => 0]);
        $holder = $this->person('administrator', ['/platform-services/communication' => ['view']]);
        $this->assertSame(['platform.a'], $this->shown($holder));

        DB::table('tblmenumaster_g2g')->update(['deleted_at' => '2026-12-01 10:00:00']);
        $this->assertSame([], $this->shown($holder), 'soft-deleted');

        DB::table('tblmenumaster_g2g')->update(['deleted_at' => null, 'sub_institute_id' => '5,6']);
        $this->assertSame([], $this->shown($holder), 'listed for other organisations only');

        DB::table('tblmenumaster_g2g')->update(['sub_institute_id' => null]);
        $this->assertSame(['platform.a'], $this->shown($holder));

        // a step that needs edit is not met by view
        $this->catalogueOf(['platform.a' => '/platform-services/communication'], 'edit');
        $this->assertSame([], $this->shown($holder));
        $this->grant($holder['profile'], '/platform-services/communication', ['edit'], self::T, []);
        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $holder['profile'])->where('can_edit', 0)->delete();
        $this->assertSame(['platform.a'], $this->shown($holder));
    }

    public function test_the_exception_does_not_let_status_0_through_for_a_row_that_does_not_exist_or_for_an_other_organisations_holder(): void
    {
        $this->catalogueOf(['platform.a' => '/platform-services/communication']);

        $holder = $this->person('administrator', []);
        $this->assertSame([], $this->shown($holder), 'no row at all');

        $this->menu('/platform-services/communication', ['status' => 0]);
        $other = $this->person('administrator', ['/platform-services/communication' => ['view']], self::T2);
        $mine = $this->person('administrator', []);

        $this->assertSame(['platform.a'], $this->shown($other));
        $this->assertSame([], $this->shown($mine), 'another organisation\'s grant is not mine');
    }

    /**
     * Since the ancestor-chain rule a status-0 row of a link that is NOT an anchor is refused twice: by the first layer (the query for the catalogue's links) and by the chain
     * (whose rows are the switched-on ones only). Through the whole gate the two cannot be told apart, so this asks the first layer on its own: it must hand back a status-0 row
     * for an anchor link and for no other link.
     */
    public function test_the_first_layer_on_its_own_accepts_status_0_only_for_the_anchors(): void
    {
        $links = [...array_values(self::ANCHORS), '/fx/off', '/platform-servicesX', '/documents/other', '/ai/providers'];
        foreach ($links as $link) {
            $this->menu($link, ['status' => 0]);
        }
        $this->menu('/fx/on', ['status' => 1]);

        $menus = new \ReflectionMethod(RightsGate::class, 'menus');
        $found = $menus->invoke(new RightsGate(self::T, [...$links, '/fx/on']));

        $expected = [...array_values(self::ANCHORS), '/fx/on'];
        $actual = array_keys($found);
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);
    }

    public function test_the_hidden_row_does_not_pull_a_status_0_sibling_in_with_it(): void
    {
        // two rows share a link: one switched off in a hidden-anchor link (accepted), the other a different link at status 0 (not accepted)
        $this->catalogueOf(['platform.a' => '/platform-services/communication', 'platform.b' => '/fx/other']);
        $this->menu('/platform-services/communication', ['status' => 0]);
        $this->menu('/fx/other', ['status' => 0]);
        $holder = $this->person('administrator', ['/platform-services/communication' => ['view'], '/fx/other' => ['view']]);

        $this->assertSame(['platform.a'], $this->shown($holder));
    }

    public function test_the_real_platform_journey_is_shown_through_its_hidden_rows_when_the_rights_are_held(): void
    {
        CatalogueRegistry::reset();
        $platform = CatalogueRegistry::default()->journey('platform');

        if ($platform === null) {
            $this->markTestSkipped('the platform journey is not written yet');
        }

        // every link of the journey as a row that is switched OFF, the way the hidden anchors are on a real server: the journey must still be shown
        foreach ($platform->steps as $step) {
            if (! DB::table('tblmenumaster_g2g')->where('access_link', $step->gate->link)->exists()) {
                $this->menu($step->gate->link, ['status' => 0]);
            }
        }

        $rights = [];
        foreach ($platform->steps as $step) {
            $rights[$step->gate->link] = array_values(array_unique([...($rights[$step->gate->link] ?? []), $step->gate->right]));
        }
        $admin = $this->person('administrator', $rights);
        $none = $this->person('administrator', []);

        $service = new OnboardingService();
        $shown = array_column($service->journey($this->viewerOf($admin), 'platform')['steps'], 'key');

        $this->assertSame(array_map(fn (Step $step) => $step->key, array_values(array_filter($platform->steps, fn (Step $step) => $step->isForRole('administrator')))), $shown);
        $this->assertNotContains('platform', array_column($service->overview($this->viewerOf($none))['journeys'], 'module'));
    }
}
