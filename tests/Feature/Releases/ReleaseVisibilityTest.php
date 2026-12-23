<?php

namespace Tests\Feature\Releases;

use App\Domain\Releases\Viewer;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsReleasesWorld;
use Tests\TestCase;

/**
 * THE ONE VISIBILITY RULE (CONTRACT.md section 5), measured through the real routes: which releases a reader may open, which lines and documents inside them, and that a line
 * that is hidden leaves no trace anywhere (a count, the list of modules to filter by, a search, a document, the list of documents).
 *
 * The world: release 1.0.0 is published and has seven lines and five documents, one of each kind of home:
 *
 *   line 1 and document 'general-guide'   no module                                 platform-wide
 *   line 2                                `/platform-services`                      platform-wide
 *   line 3 and document 'hrit-guide'      HRIT (a module with its own right)        shown to a profile that holds `view` on it
 *   line 4 and document 'crm-guide'       CRM  (a module with its own right)        shown to a profile that holds `view` on it
 *   line 5 and document 'support-guide'   Support (switched on, but only for organisation 6)
 *   line 6                                Reports (switched off, `status = 0`)
 *   line 7 and document 'old-guide'       a module that has no menu row any more    platform-wide: a retired module keeps its history visible
 *
 * A word that appears only in the lines and documents of one module (`Hritword`, `Crmword`, `Supportword`, `Reportsword`, `Retiredword`) tells a search apart.
 */
class ReleaseVisibilityTest extends TestCase
{
    use BuildsReleasesWorld;

    /** @var array{id: int, profile: int, tenant: int, h: array<string, string>} */
    private array $owner;

    private int $release;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReleasesWorld();
        $this->owner = $this->owner();

        $this->module('/module/hrit-solutions', 'HRIT Management', ['sort_order' => 5]);
        $this->module('/module/crm', 'Sales & Marketing Intelligence', ['sort_order' => 1]);
        $this->module('/module/crm/support', 'Support', ['sort_order' => 8, 'sub_institute_id' => '6']);
        $this->module('/module/reports', 'Reports', ['sort_order' => 6, 'status' => 0]);

        $this->release = $this->release('1.0.0', 'published');
        $lines = [
            ['new', null, null, 'Everyone sees this change', null, null],
            ['improved', '/platform-services', 'Platform services', 'Platform services improvement', null, null],
            ['fixed', '/module/hrit-solutions', 'HRIT Management', 'Hritword fix', 'Run the migration', 'hp_erp#1'],
            ['new', '/module/crm', 'Sales & Marketing Intelligence', 'Crmword feature', null, 'hp_erp#2 g2gv0#3'],
            ['security', '/module/crm/support', 'Support', 'Supportword hardening', 'Rotate the keys', null],
            ['removed', '/module/reports', 'Reports', 'Reportsword removal', null, null],
            ['deprecated', '/module/retired', 'Retired module', 'Retiredword notice', null, null],
        ];
        foreach ($lines as $position => [$kind, $link, $label, $title, $action, $refs]) {
            $this->line($this->release, [
                'kind' => $kind, 'module_link' => $link, 'module_label' => $label, 'title' => $title, 'sort_order' => $position, 'admin_action' => $action, 'refs' => $refs,
                'detail' => $link === null || $link === '/platform-services' ? 'Nothing special' : 'This concerns the ' . explode(' ', $title)[0] . ' module',
            ]);
        }

        foreach ([
            ['general-guide', 'General guide', null, null, 'General text'],
            ['hrit-guide', 'Hritword guide', '/module/hrit-solutions', 'HRIT Management', 'All about Hritword'],
            ['crm-guide', 'Crmword guide', '/module/crm', 'Sales & Marketing Intelligence', 'All about Crmword'],
            ['support-guide', 'Supportword guide', '/module/crm/support', 'Support', 'All about Supportword'],
            ['old-guide', 'Retiredword guide', '/module/retired', 'Retired module', 'All about Retiredword'],
        ] as $position => [$slug, $title, $link, $label, $body]) {
            $this->doc($this->release, ['slug' => $slug, 'title' => $title, 'module_link' => $link, 'module_label' => $label, 'body' => $body, 'sort_order' => $position]);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownReleasesWorld();
        parent::tearDown();
    }

    /** @return list<string> the titles of the lines a person is shown in 1.0.0 */
    private function titlesOf(?array $as): array
    {
        return array_column($this->releases('GET', '/1.0.0', $as)->assertOk()->json('data.items'), 'title');
    }

    /** @return list<string> */
    private function docsOf(?array $as): array
    {
        return array_column($this->releases('GET', '/1.0.0', $as)->assertOk()->json('data.docs'), 'slug');
    }

    // ─── the lines ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_line_is_shown_when_it_is_platform_wide_or_its_module_is_one_the_reader_holds_view_on(): void
    {
        $platform = ['Everyone sees this change', 'Platform services improvement', 'Retiredword notice'];

        $this->assertSame($platform, $this->titlesOf($this->person()), 'no right on anything: only what belongs to nobody');
        $this->assertSame(['Everyone sees this change', 'Platform services improvement', 'Hritword fix', 'Retiredword notice'], $this->titlesOf($this->person(['/module/hrit-solutions' => ['view']])));
        $this->assertSame(['Everyone sees this change', 'Platform services improvement', 'Crmword feature', 'Retiredword notice'], $this->titlesOf($this->person(['/module/crm' => ['view']])));
        $this->assertSame(
            ['Everyone sees this change', 'Platform services improvement', 'Hritword fix', 'Crmword feature', 'Retiredword notice'],
            $this->titlesOf($this->person(['/module/hrit-solutions' => ['view'], '/module/crm' => ['view']])),
        );
    }

    public function test_a_platform_owner_sees_every_line_and_the_fields_only_an_owner_sees(): void
    {
        $detail = $this->releases('GET', '/1.0.0', $this->owner)->assertOk()->json('data');

        $this->assertCount(7, $detail['items']);
        $this->assertSame(['hp_erp#1', 'hp_erp#2 g2gv0#3'], array_values(array_filter(array_column($detail['items'], 'refs'))));
        $this->assertSame(1, $detail['rev']);
    }

    public function test_a_reader_never_receives_refs_rev_or_the_withdrawal(): void
    {
        $detail = $this->releases('GET', '/1.0.0', $this->person(['/module/hrit-solutions' => ['view']]))->assertOk()->json('data');

        $this->assertSame([null, null, null], [$detail['rev'], $detail['withdrawn_at'], $detail['withdraw_reason']]);
        $this->assertSame([null], array_unique(array_column($detail['items'], 'refs')), 'the line that carries hp_erp#1 shows none of it');
        $this->assertStringNotContainsString('hp_erp#', json_encode($detail));
        $this->assertArrayHasKey('refs', $detail['items'][0], 'the field is there, and null');
    }

    /** @return array<string, array{0: string}> */
    public static function peopleWhoSeeOnlyWhatBelongsToNobody(): array
    {
        return [
            'no right at all' => ['none'],
            'a profile that cannot be resolved' => ['homeless'],
            'a right on a module switched off' => ['reports'],
            'a right on a module that is closed to their organisation' => ['support1'],
            'the right is explicitly denied' => ['denied'],
            'the group has not granted it (a row with can_view = 0)' => ['groupDeny'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('peopleWhoSeeOnlyWhatBelongsToNobody')]
    public function test_a_hidden_module_hides_its_lines_documents_counts_and_filters_for_everybody_who_is_not_an_owner(string $who): void
    {
        $person = match ($who) {
            'none' => $this->person(),
            'homeless' => $this->person([], self::ORG, [], false),
            'reports' => $this->person(['/module/reports' => ['view']]),
            'support1' => $this->person(['/module/crm/support' => ['view']]),
            'denied' => $this->deniedPerson(),
            'groupDeny' => $this->groupDeniedPerson(),
        };

        $this->assertSame(['Everyone sees this change', 'Platform services improvement', 'Retiredword notice'], $this->titlesOf($person), $who);
        $this->assertSame(['general-guide', 'old-guide'], $this->docsOf($person), $who);

        $detail = $this->releases('GET', '/1.0.0', $person)->json('data');
        $this->assertSame(['new' => 1, 'improved' => 1, 'fixed' => 0, 'security' => 0, 'deprecated' => 1, 'removed' => 0], $detail['counts'], $who);
        $this->assertSame([0, 2], [$detail['admin_actions'], count($detail['docs'])], $who);

        $summary = $this->releases('GET', '/summary', $person)->assertOk()->json('data');
        $this->assertSame(['Platform services', 'Retired module'], array_column($summary['modules'], 'label'), $who);
        $this->assertSame($detail['counts'], $summary['current']['counts']);

        $this->releases('GET', '/1.0.0/docs/hrit-guide', $person)->assertNotFound();
    }

    private function deniedPerson(): array
    {
        $person = $this->person();
        $this->grant($person['profile'], '/module/hrit-solutions', ['view'], self::ORG, ['right_view' => 'deny']);

        return $person;
    }

    private function groupDeniedPerson(): array
    {
        $person = $this->person();
        $this->grant($person['profile'], '/module/hrit-solutions', [], self::ORG);      // a row, with no right on it

        return $person;
    }

    public function test_the_support_module_that_is_open_to_organisation_6_only_is_shown_there_to_those_who_hold_the_right(): void
    {
        $inSix = $this->person(['/module/crm/support' => ['view']], 6);
        $inSixWithout = $this->person([], 6);

        $this->assertSame(['Everyone sees this change', 'Platform services improvement', 'Supportword hardening', 'Retiredword notice'], $this->titlesOf($inSix));
        $this->assertSame(['Everyone sees this change', 'Platform services improvement', 'Retiredword notice'], $this->titlesOf($inSixWithout), 'the module is open to the organisation, the right is the person\'s');
        $this->assertSame(['general-guide', 'support-guide', 'old-guide'], $this->docsOf($inSix));
    }

    public function test_a_person_who_has_no_organisation_is_judged_by_none_and_cannot_choose_one_by_naming_it_in_the_request(): void
    {
        // They hold the right on Support, a module that is open to organisation 6 only. Their account belongs to no organisation, and the platform's own scope would act for whichever
        // one a request names (a header) for a person in that position: here the person is judged by their own organisation, which is none.
        $homeless = $this->person(['/module/crm/support' => ['view']], 6, ['sub_institute_id' => null]);
        $zero = $this->person(['/module/crm/support' => ['view']], 6, ['sub_institute_id' => 0]);
        $inSix = $this->person(['/module/crm/support' => ['view']], 6);

        $call = function (array $person, string $path, ?string $names) {
            $this->flushHeaders();

            return $this->withHeaders($person['h'] + ($names === null ? [] : ['X-AI-Institute-Id' => $names]))->json('GET', '/api/platform/releases' . $path);
        };
        $everyone = ['Everyone sees this change', 'Platform services improvement', 'Retiredword notice'];

        foreach ([$homeless, $zero] as $position => $person) {
            foreach (['6', '1', '2'] as $names) {
                $detail = $call($person, '/1.0.0', $names)->assertOk()->json('data');

                $this->assertSame($everyone, array_column($detail['items'], 'title'), "person {$position} names organisation {$names}: only what belongs to nobody");
                $this->assertSame(['general-guide', 'old-guide'], array_column($detail['docs'], 'slug'), "person {$position} names organisation {$names}");
                $this->assertSame(['new' => 1, 'improved' => 1, 'fixed' => 0, 'security' => 0, 'deprecated' => 1, 'removed' => 0], $detail['counts']);
            }

            $this->assertSame([], $call($person, '/search?q=Supportword', '6')->assertOk()->json('data.results'), 'a search finds nothing of Support either');
            $call($person, '/1.0.0/docs/support-guide', '6')->assertNotFound();
            $this->assertSame(['Platform services', 'Retired module'], array_column($call($person, '/summary', '6')->assertOk()->json('data.modules'), 'label'), 'nor does the list of modules offer it');
        }

        // a person who has an organisation is judged by it, whatever organisation they name: the one they are in is the one that counts, in both directions
        $this->assertSame(['Everyone sees this change', 'Platform services improvement', 'Supportword hardening', 'Retiredword notice'], array_column($call($inSix, '/1.0.0', '1')->assertOk()->json('data.items'), 'title'));
        $this->assertSame(['Everyone sees this change', 'Platform services improvement', 'Supportword hardening', 'Retiredword notice'], array_column($call($inSix, '/1.0.0', null)->assertOk()->json('data.items'), 'title'));
        $inOne = $this->person(['/module/crm/support' => ['view']], self::ORG);
        $this->assertSame($everyone, array_column($call($inOne, '/1.0.0', '6')->assertOk()->json('data.items'), 'title'), 'a person of organisation 1 who names organisation 6 gains nothing');

        // an owner is above the organisations: they still see everything, whichever they name
        $this->assertCount(7, $call($this->owner, '/1.0.0', '2')->assertOk()->json('data.items'));
    }

    public function test_the_organisation_a_person_is_judged_by_is_their_own_unless_they_are_a_platform_owner_and_chose_another(): void
    {
        $scope = fn (int $userId, int $chosen) => new AiRequestScope($userId, 'staff', $chosen, [$chosen], 77, null, false, false);

        $homeless = $this->person([], self::ORG, ['sub_institute_id' => null]);
        $zero = $this->person([], self::ORG, ['sub_institute_id' => 0]);
        $inOne = $this->person([], self::ORG);
        $inSix = $this->person([], 6);

        $this->assertSame(0, Viewer::fromScope($scope($homeless['id'], 6))->tenant, 'no organisation of their own: none, not the one the request named');
        $this->assertSame(0, Viewer::fromScope($scope($zero['id'], 6))->tenant);
        $this->assertSame(self::ORG, Viewer::fromScope($scope($inOne['id'], 6))->tenant, 'their own, not the one named');
        $this->assertSame(6, Viewer::fromScope($scope($inSix['id'], 1))->tenant);
        $this->assertSame(0, Viewer::fromScope($scope(987654, 6))->tenant, 'a user that is not there has none');

        $viewer = Viewer::fromScope($scope($homeless['id'], 6));
        $this->assertFalse($viewer->isOwner);
        $this->assertSame([$homeless['id'], 77], [$viewer->userId, $viewer->profileId], 'who they are and their profile are still the token\'s, as before');

        // a platform owner keeps the organisation they selected (they see every release in full whichever it is; their audit rows are written under their own, see ReleaseWriter::auditTenant)
        $owner = Viewer::fromScope($scope($this->owner['id'], 6));
        $this->assertTrue($owner->isOwner);
        $this->assertSame(6, $owner->tenant);
    }

    public function test_a_right_in_a_row_that_belongs_to_no_organisation_still_counts_the_way_the_rest_of_the_product_reads_it(): void
    {
        $person = $this->person();
        $this->grant($person['profile'], '/module/hrit-solutions', ['view'], null);       // a legacy, unstamped rights row

        $this->assertContains('Hritword fix', $this->titlesOf($person));
    }

    public function test_a_module_that_has_no_menu_row_any_more_keeps_its_history_visible_whether_the_row_was_deleted_or_soft_deleted(): void
    {
        $nobody = $this->person();
        $this->assertNotContains('Crmword feature', $this->titlesOf($nobody));

        DB::table('tblmenumaster_g2g')->where('access_link', '/module/crm')->update(['deleted_at' => self::NOW]);
        $this->assertContains('Crmword feature', $this->titlesOf($nobody), 'a soft-deleted row is gone to the product, so the module is retired');

        DB::table('tblmenumaster_g2g')->where('access_link', '/module/hrit-solutions')->delete();
        $this->assertContains('Hritword fix', $this->titlesOf($nobody), 'a row that is gone altogether');
    }

    public function test_a_link_that_points_at_a_screen_inside_a_module_and_not_at_the_module_is_hidden_not_shown_to_everybody(): void
    {
        DB::table('tblmenumaster_g2g')->insert(['menu_name' => 'A screen', 'access_link' => '/module/crm/marketing/leads', 'parent_id' => 199, 'level' => 2, 'status' => 1]);
        $this->line($this->release, ['title' => 'Leads screen change', 'module_link' => '/module/crm/marketing/leads', 'module_label' => 'Leads', 'sort_order' => 9]);

        $this->assertNotContains('Leads screen change', $this->titlesOf($this->person()));
        $this->assertContains('Leads screen change', $this->titlesOf($this->owner));
    }

    // ─── what is counted, listed and searched ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_counts_the_modules_to_filter_by_and_the_documents_come_from_the_same_filtered_lines_on_every_screen(): void
    {
        $person = $this->person(['/module/hrit-solutions' => ['view']]);

        $detail = $this->releases('GET', '/1.0.0', $person)->json('data');
        $row = $this->releases('GET', '', $person)->assertOk()->json('data.rows.0');
        $summary = $this->releases('GET', '/summary', $person)->json('data');

        $this->assertSame(['new' => 1, 'improved' => 1, 'fixed' => 1, 'security' => 0, 'deprecated' => 1, 'removed' => 0], $detail['counts']);
        $this->assertSame([1, 3], [$detail['admin_actions'], count($detail['docs'])]);

        foreach (['counts', 'admin_actions', 'is_current', 'version'] as $key) {
            $this->assertSame($detail[$key], $row[$key], "the list says the same as the release: {$key}");
            $this->assertSame($detail[$key], $summary['current'][$key], "the summary says the same as the release: {$key}");
        }
        $this->assertSame(3, $row['docs'], 'the list carries the number of documents this person may open');
        $this->assertSame(3, $summary['current']['docs']);

        $this->assertSame(
            [['link' => '/module/hrit-solutions', 'label' => 'HRIT Management'], ['link' => '/platform-services', 'label' => 'Platform services'], ['link' => '/module/retired', 'label' => 'Retired module']],
            $summary['modules'],
            'only the modules that have a line this person may read, by name',
        );
    }

    public function test_a_hidden_row_leaves_no_gap_in_the_order_a_reader_is_given_while_an_owner_gets_the_stored_order(): void
    {
        // stored with gaps, as an editor that has deleted and moved rows for years leaves them: 10, 20, 30 ...
        foreach (DB::table('g2g_release_items')->where('release_id', $this->release)->orderBy('sort_order')->get() as $position => $line) {
            DB::table('g2g_release_items')->where('id', $line->id)->update(['sort_order' => ($position + 1) * 10]);
        }
        foreach (DB::table('g2g_release_docs')->where('release_id', $this->release)->orderBy('sort_order')->get() as $position => $doc) {
            DB::table('g2g_release_docs')->where('id', $doc->id)->update(['sort_order' => ($position + 1) * 10]);
        }

        $orders = function (?array $as): array {
            $detail = $this->releases('GET', '/1.0.0', $as)->assertOk()->json('data');

            return [array_column($detail['items'], 'sort_order'), array_column($detail['docs'], 'sort_order')];
        };

        // seen: lines 1, 2 and 7 (stored 10, 20, 70) and documents 'general-guide' and 'old-guide' (stored 10, 50)
        $this->assertSame([[0, 1, 2], [0, 1]], $orders($this->person()), 'no right: the position among the rows they see, from 0, with no hole where the hidden ones were');
        // seen: lines 1, 2, 3 and 7 and three documents
        $this->assertSame([[0, 1, 2, 3], [0, 1, 2]], $orders($this->person(['/module/hrit-solutions' => ['view']])));
        $this->assertSame([[0, 1, 2, 3, 4], [0, 1, 2, 3]], $orders($this->person(['/module/hrit-solutions' => ['view'], '/module/crm' => ['view']])));
        // an owner sees every row, and the order it was stored with
        $this->assertSame([[10, 20, 30, 40, 50, 60, 70], [10, 20, 30, 40, 50]], $orders($this->owner));

        // the same for one document on its own page, and for the editor's copy of the documents with their text
        $this->assertSame(1, $this->releases('GET', '/1.0.0/docs/old-guide', $this->person())->assertOk()->json('data.sort_order'));
        $this->assertSame(0, $this->releases('GET', '/1.0.0/docs/general-guide', $this->person())->assertOk()->json('data.sort_order'));
        $this->assertSame(50, $this->releases('GET', '/1.0.0/docs/old-guide', $this->owner)->assertOk()->json('data.sort_order'));
        $this->assertSame([10, 20, 30, 40, 50], array_column($this->releases('GET', '/1.0.0?include=docs', $this->owner)->json('data.docs'), 'sort_order'));

        // what is stored does not change because somebody read it
        $this->assertSame([10, 20, 30, 40, 50, 60, 70], DB::table('g2g_release_items')->where('release_id', $this->release)->orderBy('sort_order')->pluck('sort_order')->map(fn ($n) => (int) $n)->all());
    }

    public function test_an_owner_is_counted_and_offered_everything(): void
    {
        $detail = $this->releases('GET', '/1.0.0', $this->owner)->json('data');
        $summary = $this->releases('GET', '/summary', $this->owner)->json('data');

        $this->assertSame(['new' => 2, 'improved' => 1, 'fixed' => 1, 'security' => 1, 'deprecated' => 1, 'removed' => 1], $detail['counts']);
        $this->assertSame([2, 5], [$detail['admin_actions'], count($detail['docs'])]);
        $this->assertSame(
            ['HRIT Management', 'Platform services', 'Reports', 'Retired module', 'Sales & Marketing Intelligence', 'Support'],
            array_column($summary['modules'], 'label'),
        );
        $this->assertTrue($summary['viewer']['can_manage']);
        $this->assertFalse($this->releases('GET', '/summary', $this->person())->json('data.viewer.can_manage'));
    }

    public function test_search_finds_only_what_the_reader_may_read_and_a_hidden_word_finds_nothing(): void
    {
        $hr = $this->person(['/module/hrit-solutions' => ['view']]);
        $nobody = $this->person();

        $find = fn (?array $as, string $q) => $this->releases('GET', '/search?q=' . urlencode($q), $as)->assertOk()->json('data');

        $this->assertSame([['line', 'Hritword fix'], ['doc', 'Hritword guide']], array_map(fn ($r) => [$r['type'], $r['title']], $find($hr, 'Hritword')['results']));
        $this->assertSame([], $find($nobody, 'Hritword')['results']);
        $this->assertSame([], $find($hr, 'Crmword')['results'], 'a hidden module leaves no trace');
        $this->assertSame([], $find($hr, 'Supportword')['results']);
        $this->assertSame([], $find($hr, 'Reportsword')['results']);
        $this->assertCount(2, $find($nobody, 'Retiredword')['results'], 'a retired module is platform-wide: its line and its document are for everybody');

        // a word every module's lines and documents share: each person gets exactly their own
        $this->assertSame(['Hritword fix', 'Retiredword notice', 'Hritword guide', 'Retiredword guide'], array_column($find($hr, 'word')['results'], 'title'));
        $this->assertSame(['Retiredword notice', 'Retiredword guide'], array_column($find($nobody, 'word')['results'], 'title'));
        $this->assertCount(9, $find($this->owner, 'word')['results'], '5 lines and 4 documents carry it');
    }

    public function test_a_hidden_line_leaves_no_trace_in_the_list_of_documents_or_the_excerpt_of_a_search(): void
    {
        $hr = $this->person(['/module/hrit-solutions' => ['view']]);

        $results = $this->releases('GET', '/search?q=module', $hr)->assertOk()->json('data.results');

        foreach ($results as $result) {
            $this->assertStringNotContainsString('Crm', $result['title'] . $result['excerpt']);
            $this->assertStringNotContainsString('Support', $result['title'] . $result['excerpt']);
            $this->assertStringNotContainsString('Reports', $result['title'] . $result['excerpt']);
        }
        $this->assertNotEmpty($results);
    }

    // ─── documents ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_document_of_a_module_the_reader_cannot_open_is_not_found_and_says_the_same_as_one_that_does_not_exist(): void
    {
        $hr = $this->person(['/module/hrit-solutions' => ['view']]);

        $hidden = $this->releases('GET', '/1.0.0/docs/crm-guide', $hr)->assertNotFound();
        $unknown = $this->releases('GET', '/1.0.0/docs/no-such-guide', $hr)->assertNotFound();
        $unknownVersion = $this->releases('GET', '/9.9.9/docs/crm-guide', $hr)->assertNotFound();

        $this->assertSame($hidden->json(), $unknown->json());
        $this->assertSame($hidden->json(), $unknownVersion->json());
        $this->assertFalse($hidden->json('success'));
        $this->assertStringNotContainsString('Crmword', $hidden->getContent());
    }

    public function test_a_document_knows_the_one_before_and_the_one_after_among_those_the_reader_may_read(): void
    {
        $sales = $this->person(['/module/crm' => ['view']]);

        $crm = $this->releases('GET', '/1.0.0/docs/crm-guide', $sales)->assertOk()->json('data');

        $this->assertSame('crm-guide', $crm['slug']);
        $this->assertSame('All about Crmword', $crm['body']);
        $this->assertSame('1.0.0', $crm['version']);
        $this->assertSame(['slug' => 'general-guide', 'title' => 'General guide'], $crm['prev']);
        $this->assertSame(['slug' => 'old-guide', 'title' => 'Retiredword guide'], $crm['next'], 'the support guide between them is not this reader\'s');
        $this->assertSame(['id', 'slug', 'title', 'module_link', 'module_label', 'sort_order', 'body', 'version', 'prev', 'next'], array_keys($crm));

        $first = $this->releases('GET', '/1.0.0/docs/general-guide', $sales)->json('data');
        $this->assertNull($first['prev']);
        $last = $this->releases('GET', '/1.0.0/docs/old-guide', $sales)->json('data');
        $this->assertNull($last['next']);

        $owner = $this->releases('GET', '/1.0.0/docs/crm-guide', $this->owner)->json('data');
        $this->assertSame('hrit-guide', $owner['prev']['slug']);
        $this->assertSame('support-guide', $owner['next']['slug']);
    }

    public function test_the_index_of_documents_in_a_release_has_no_text_for_a_reader_and_none_unless_an_owner_asks(): void
    {
        $reader = $this->releases('GET', '/1.0.0?include=docs', $this->person())->assertOk()->json('data.docs');
        $ownerPlain = $this->releases('GET', '/1.0.0', $this->owner)->json('data.docs');
        $ownerWithText = $this->releases('GET', '/1.0.0?include=docs', $this->owner)->json('data.docs');

        $this->assertArrayNotHasKey('body', $reader[0], 'asking for the text does not give it to a reader');
        $this->assertArrayNotHasKey('body', $ownerPlain[0]);
        $this->assertSame(['General text', 'All about Hritword', 'All about Crmword', 'All about Supportword', 'All about Retiredword'], array_column($ownerWithText, 'body'));
        $this->assertSame(['id', 'slug', 'title', 'module_link', 'module_label', 'sort_order'], array_keys($reader[0]));
    }

    // ─── which releases ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function moreReleases(): void
    {
        $this->release('1.1.0', 'upcoming');
        $this->release('1.2.0', 'draft');
        $this->release('0.9.0', 'withdrawn');
    }

    public function test_a_reader_sees_published_and_upcoming_releases_and_a_draft_or_a_withdrawn_one_is_not_found_like_an_unknown_one(): void
    {
        $this->moreReleases();
        $reader = $this->person();

        $this->releases('GET', '/1.0.0', $reader)->assertOk();
        $this->releases('GET', '/1.1.0', $reader)->assertOk()->assertJsonPath('data.status', 'upcoming');

        $draft = $this->releases('GET', '/1.2.0', $reader)->assertNotFound();
        $withdrawn = $this->releases('GET', '/0.9.0', $reader)->assertNotFound();
        $unknown = $this->releases('GET', '/7.7.7', $reader)->assertNotFound();
        $this->assertSame($draft->json(), $unknown->json());
        $this->assertSame($withdrawn->json(), $unknown->json());

        foreach (['1.2.0', '0.9.0'] as $version) {
            $this->releases('GET', "/{$version}/docs/anything", $reader)->assertNotFound();
        }

        $this->releases('GET', '/1.2.0', $this->owner)->assertOk()->assertJsonPath('data.status', 'draft');
        $this->releases('GET', '/0.9.0', $this->owner)->assertOk()->assertJsonPath('data.status', 'withdrawn');
    }

    public function test_the_list_gives_a_reader_upcoming_then_published_newest_first_and_an_owner_every_status(): void
    {
        $this->moreReleases();
        $this->release('2.0.0', 'published');
        $this->release('1.10.0', 'published');
        $this->release('1.9.0', 'published');
        $reader = $this->person();

        $this->assertSame(['1.1.0', '2.0.0', '1.10.0', '1.9.0', '1.0.0'], array_column($this->releases('GET', '', $reader)->json('data.rows'), 'version'), 'upcoming first, then 2.0.0, 1.10.0 above 1.9.0');
        $this->assertSame(['1.2.0', '1.1.0', '2.0.0', '1.10.0', '1.9.0', '1.0.0', '0.9.0'], array_column($this->releases('GET', '', $this->owner)->json('data.rows'), 'version'), 'drafts, upcoming, published, withdrawn');

        $this->assertSame(['1.2.0'], array_column($this->releases('GET', '?status=draft', $this->owner)->json('data.rows'), 'version'));
        $this->assertSame(['0.9.0'], array_column($this->releases('GET', '?status=withdrawn', $this->owner)->json('data.rows'), 'version'));
        $this->assertSame(['2.0.0', '1.10.0', '1.9.0', '1.0.0'], array_column($this->releases('GET', '?status=published', $reader)->json('data.rows'), 'version'));

        // a reader who asks for what they may not see finds nothing out
        foreach (['draft', 'withdrawn'] as $status) {
            $response = $this->releases('GET', "?status={$status}", $reader)->assertOk();
            $this->assertSame([[], 0, false], [$response->json('data.rows'), $response->json('data.total'), $response->json('data.has_more')], $status);
        }
        $this->assertSame(
            array_column($this->releases('GET', '', $reader)->json('data.rows'), 'version'),
            array_column($this->releases('GET', '?status=all', $reader)->json('data.rows'), 'version'),
        );
        $this->releases('GET', '?status=nonsense', $reader)->assertStatus(422)->assertJsonPath('errors.status.0', 'Choose draft, upcoming, published, withdrawn or all');
    }

    public function test_the_list_is_paged_and_says_whether_there_is_more(): void
    {
        foreach (range(1, 12) as $minor) {
            $this->release("2.{$minor}.0", 'published');
        }
        $reader = $this->person();

        $one = $this->releases('GET', '?per_page=5&page=1', $reader)->assertOk()->json('data');
        $three = $this->releases('GET', '?per_page=5&page=3', $reader)->json('data');
        $past = $this->releases('GET', '?per_page=5&page=9', $reader)->json('data');

        $this->assertSame([13, 1, 5, true, 5], [$one['total'], $one['page'], $one['per_page'], $one['has_more'], count($one['rows'])]);
        $this->assertSame(['2.12.0', '2.11.0', '2.10.0', '2.9.0', '2.8.0'], array_column($one['rows'], 'version'));
        $this->assertSame([3, false, 3], [$three['page'], $three['has_more'], count($three['rows'])]);
        $this->assertSame([[], false], [$past['rows'], $past['has_more']]);

        $this->assertSame(100, $this->releases('GET', '?per_page=5000', $reader)->json('data.per_page'), 'a page is at most 100');
        $this->assertSame(1, $this->releases('GET', '?per_page=0', $reader)->json('data.per_page'));
        $this->assertSame(50, $this->releases('GET', '', $reader)->json('data.per_page'), 'fifty by default');
        $this->assertSame(1, $this->releases('GET', '?page=-4', $reader)->json('data.page'));
    }

    public function test_the_current_version_is_the_highest_published_one_and_nothing_else_is_ever_current(): void
    {
        $this->release('1.9.0', 'published');
        $this->release('1.10.0', 'published');
        $this->release('3.0.0', 'upcoming');
        $this->release('4.0.0', 'draft');
        $this->release('5.0.0', 'withdrawn');
        $reader = $this->person();

        $rows = $this->releases('GET', '', $this->owner)->json('data.rows');
        $current = array_column(array_filter($rows, fn ($r) => $r['is_current']), 'version');
        $this->assertSame(['1.10.0'], $current, '1.10.0 is above 1.9.0 and 1.0.0; upcoming, draft and withdrawn releases above it are not current');

        $summary = $this->releases('GET', '/summary', $reader)->json('data');
        $this->assertSame('1.10.0', $summary['current']['version']);
        $this->assertSame(['3.0.0'], array_column($summary['upcoming'], 'version'));
        $this->assertSame(3, $summary['total_published']);
        $this->assertTrue($this->releases('GET', '/1.10.0', $reader)->json('data.is_current'));
        $this->assertFalse($this->releases('GET', '/1.9.0', $reader)->json('data.is_current'));
    }

    public function test_the_summary_of_nothing_is_empty_and_says_so(): void
    {
        DB::table('g2g_release_items')->delete();
        DB::table('g2g_release_docs')->delete();
        DB::table('g2g_releases')->delete();

        $data = $this->releases('GET', '/summary', $this->person())->assertOk()->json('data');

        $this->assertSame(['viewer' => ['can_manage' => false], 'current' => null, 'upcoming' => [], 'total_published' => 0, 'modules' => []], $data);
        $this->assertSame([], $this->releases('GET', '', $this->person())->json('data.rows'));
    }

    public function test_the_summary_lists_at_most_three_upcoming_releases_soonest_first(): void
    {
        foreach (['2.0.0' => '2027-03-01', '2.1.0' => '2027-01-15', '2.2.0' => '2027-02-10', '2.3.0' => '2027-01-02'] as $version => $date) {
            $this->release($version, 'upcoming', ['release_date' => $date]);
        }

        $upcoming = $this->releases('GET', '/summary', $this->person())->json('data.upcoming');

        $this->assertSame(['2.3.0', '2.1.0', '2.2.0'], array_column($upcoming, 'version'));
    }

    // ─── how much it costs ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function menuAndRightsQueries(callable $call): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($log, fn (array $q) => str_contains($q['query'], 'tblmenumaster_g2g') || str_contains($q['query'], 'tblgroupwise_rights_g2g')));
    }

    public function test_judging_the_lines_costs_the_same_few_queries_whether_there_are_seven_or_three_hundred(): void
    {
        $hr = $this->person(['/module/hrit-solutions' => ['view']]);

        $big = $this->release('2.0.0', 'published');
        foreach (range(1, 300) as $n) {
            $link = ['/module/hrit-solutions', '/module/crm', '/module/crm/support', '/module/reports', '/module/retired', null, '/platform-services'][$n % 7];
            $this->line($big, ['title' => 'Line ' . $n, 'module_link' => $link, 'module_label' => 'x', 'sort_order' => $n]);
        }

        $small = $this->menuAndRightsQueries(fn () => $this->releases('GET', '/1.0.0', $hr)->assertOk());
        $large = $this->menuAndRightsQueries(fn () => $this->releases('GET', '/2.0.0', $hr)->assertOk());
        $list = $this->menuAndRightsQueries(fn () => $this->releases('GET', '', $hr)->assertOk());
        $summary = $this->menuAndRightsQueries(fn () => $this->releases('GET', '/summary', $hr)->assertOk());
        $search = $this->menuAndRightsQueries(fn () => $this->releases('GET', '/search?q=Line', $hr)->assertOk());

        $this->assertSame($small, $large, 'seven lines or three hundred: the same number of queries');
        foreach (['release' => $small, 'list' => $list, 'summary' => $summary, 'search' => $search] as $what => $queries) {
            $this->assertLessThanOrEqual(3, $queries, "{$what}: one query for the menu rows, one for the ones open to the organisation, one for the rights");
            $this->assertGreaterThanOrEqual(2, $queries, $what);
        }
    }

    public function test_a_platform_owner_asks_the_menu_nothing_at_all(): void
    {
        $this->assertSame(0, $this->menuAndRightsQueries(fn () => $this->releases('GET', '/1.0.0', $this->owner)->assertOk()));
        $this->assertSame(0, $this->menuAndRightsQueries(fn () => $this->releases('GET', '', $this->owner)->assertOk()));
    }
}
