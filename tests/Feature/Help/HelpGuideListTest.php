<?php

namespace Tests\Feature\Help;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The list a person reads (contract 4 and 4.2): the modules with their counts, search, the kind filter, the paging limit and the order that puts the nearest guide first.
 *
 * EXPECTED, written before the assertions. The fixture is the master organisation's guides, read by employeeA of organisation 1 (who holds the Help row's view right only):
 *
 *   id  title                       module            place                                          kind        sort  summary
 *   G1  Start here: tasks           Task Management   (whole module)                                 start_here  0
 *   G2  Create a task               Task Management   /module/task-management/my-tasks               task        1     "Create and assign a task"
 *   G3  Archive of old tasks        Task Management   /module/task-management/my-tasks/archive       reference   2
 *   G4  Start here: hiring          Talent Management (whole module)                                 start_here  0
 *   G5  Post a job                  Talent Management /module/talent-management/recruitment          task        1
 *   G6  Payroll register            HRIT Management   (whole module)                                 task        0
 *   G7  Support tickets             Support           (whole module)                                 task        0     (Support is a module of organisation 6 only: never in the list for 1)
 *
 *   modules for employeeA, in menu order then the pseudo-modules: Talent Management 2, Task Management 3, HRIT Management 1, Platform Services 0, Document Library 0.
 *   (Support is not an organisation-1 module; "Old module" is hidden: neither is listed.)
 *
 *   on /module/task-management/my-tasks/archive/2026  : G3 screen, G2 screen, G1 module, then the others: G4 (start_here), then tasks by order: G6, G5 ... see the test for the exact order
 *   on /module/task-management                        : G1 module, then everything else as `other`
 *   on /module/task                                   : nothing matches (a path-segment prefix, not a string prefix)
 */
class HelpGuideListTest extends TestCase
{
    use BuildsHelpGuideWorld;

    /** @var array<string, int> */
    private array $g = [];

    /** @var array{id: int, profile: int, org: int, h: array<string, string>} */
    private array $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHelpGuideWorld();
        FakeDocumentSearch::$calls = [];
        $this->reader = $this->person(self::ORG_A, 'employee', ['view']);

        $make = function (string $key, string $title, array $entry, array $document = []) {
            $this->g[$key] = (int) $this->guide(self::MASTER, $title, $entry, $document)->id;
        };

        $make('G1', 'Start here: tasks', ['content_type' => 'start_here', 'sort_order' => 0]);
        $make('G2', 'Create a task', ['place_link' => self::MY_TASKS, 'sort_order' => 1, 'summary' => 'Create and assign a task'], ['extracted_text' => 'Press New task, fill the title and choose a colleague']);
        $make('G3', 'Archive of old tasks', ['place_link' => self::MY_TASKS . '/archive', 'content_type' => 'reference', 'sort_order' => 2]);
        $make('G4', 'Start here: hiring', ['module_link' => self::TALENT, 'content_type' => 'start_here', 'sort_order' => 0]);
        $make('G5', 'Post a job', ['module_link' => self::TALENT, 'place_link' => self::RECRUITMENT, 'sort_order' => 1]);
        $make('G6', 'Payroll register', ['module_link' => '/module/hrit-solutions', 'sort_order' => 0]);
        $make('G7', 'Support tickets', ['module_link' => self::SUPPORT]);
    }

    protected function tearDown(): void
    {
        $this->tearDownHelpGuideWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function list(array $query = [], ?array $as = null): array
    {
        return $this->withHeaders(($as ?? $this->reader)['h'])->json('GET', '/api/platform/help-guides', $query)->assertOk()->assertJsonPath('success', true)->json('data');
    }

    public function test_the_modules_are_the_organisations_own_in_menu_order_with_what_this_person_may_read_in_each(): void
    {
        $modules = $this->list()['modules'];

        $this->assertSame([
            ['link' => self::TALENT, 'name' => 'Talent Management', 'count' => 2],
            ['link' => self::TASKS, 'name' => 'Task Management', 'count' => 3],
            ['link' => '/module/hrit-solutions', 'name' => 'HRIT Management', 'count' => 1],
            ['link' => '/platform-services', 'name' => 'Platform Services', 'count' => 0],
            ['link' => '/documents', 'name' => 'Document Library', 'count' => 0],
        ], $modules, 'Support is organisation 6\'s, the hidden module is nobody\'s; a module with no guide is still listed (an author places the first one there)');

        $master = $this->list([], $this->person(self::MASTER, 'employee', ['view']))['modules'];
        $this->assertContains(self::SUPPORT, array_column($master, 'link'), 'organisation 6 has Support');
        $this->assertSame(1, collect($master)->firstWhere('link', self::SUPPORT)['count']);
    }

    public function test_the_list_tells_the_screen_what_the_person_may_do_and_whether_their_organisation_is_the_master_one_so_it_never_probes_the_insights(): void
    {
        $flags = fn (array $as) => array_intersect_key($this->list([], $as), array_flip(['can_add', 'can_edit', 'is_master']));

        $this->assertSame(['can_add' => false, 'can_edit' => false, 'is_master' => false], $flags($this->reader));
        $this->assertSame(['can_add' => true, 'can_edit' => false, 'is_master' => false], $flags($this->person(self::ORG_A, 'employee', ['view', 'add'])));
        $this->assertSame(['can_add' => false, 'can_edit' => true, 'is_master' => false], $flags($this->person(self::ORG_A, 'employee', ['view', 'edit'])));
        $this->assertSame(['can_add' => true, 'can_edit' => true, 'is_master' => false], $flags($this->person(self::ORG_B, 'administrator', ['view', 'add', 'edit', 'delete'])));
        $this->assertSame(['can_add' => false, 'can_edit' => false, 'is_master' => true], $flags($this->person(self::MASTER, 'employee', ['view'])));
        $this->assertSame(['can_add' => true, 'can_edit' => true, 'is_master' => true], $flags($this->person(self::MASTER, 'administrator', ['view', 'add', 'edit', 'delete'])));

        foreach (['can_add', 'can_edit', 'is_master'] as $key) {
            $this->assertIsBool($this->list()[$key], "{$key} is a real boolean, not 0 or null");
        }

        config(['help_guides.master_sub_institute_id' => self::ORG_B]);
        $this->assertTrue($this->list([], $this->person(self::ORG_B, 'employee', ['view']))['is_master'], 'the master organisation is the one the config names');
        $this->assertFalse($this->list([], $this->person(self::MASTER, 'employee', ['view']))['is_master']);
    }

    public function test_the_modules_are_every_module_the_organisation_sees_each_with_its_published_guides_and_a_draft_is_not_counted(): void
    {
        $master = $this->person(self::MASTER, 'administrator', ['view', 'add', 'edit', 'delete']);
        $this->guide(self::MASTER, 'A draft on talent', ['module_link' => self::TALENT, 'status' => 'draft']);

        $asAuthor = $this->list([], $master);
        $this->assertContains('A draft on talent', $this->titles($asAuthor['entries']), 'the author sees the draft in the list');
        $counts = array_column($asAuthor['modules'], 'count', 'link');
        $this->assertSame([2, 3, 1, 1], [$counts[self::TALENT], $counts[self::TASKS], $counts['/module/hrit-solutions'], $counts[self::SUPPORT]], 'but only published guides are counted: Talent is still 2');

        // every module of the organisation is there, those with nothing as 0, and nothing that is not the organisation's
        $links = array_column($asAuthor['modules'], 'link');
        $this->assertSame([self::TALENT, self::TASKS, self::SUPPORT, '/module/hrit-solutions', '/platform-services', '/documents'], $links);
        $this->assertSame([0, 0], [$counts['/platform-services'], $counts['/documents']]);
        $this->assertNotContains('/module/old', $links, 'a hidden menu row is not a module');
        $this->assertNotContains(self::SUPPORT, array_column($this->list()['modules'], 'link'), 'Support is a module of organisation 6 only');
    }

    public function test_every_entry_has_exactly_the_shape_of_the_contract(): void
    {
        $entry = collect($this->list(['module_link' => self::TASKS])['entries'])->firstWhere('title', 'Create a task');

        $this->assertSame(
            ['id', 'document_id', 'title', 'summary', 'module_link', 'module_name', 'place_link', 'place_name', 'content_type', 'content_type_label', 'scope', 'status', 'sort_order',
                'required_link', 'version', 'size', 'updated_at', 'verified_commit', 'can_edit'],
            array_keys($entry)
        );
        $this->assertSame([$this->g['G2'], 'Create a task', 'Create and assign a task', self::TASKS, 'Task Management', self::MY_TASKS, 'My Tasks', 'task', 'How to', 'platform', 'published', 1, null, 1, false],
            [$entry['id'], $entry['title'], $entry['summary'], $entry['module_link'], $entry['module_name'], $entry['place_link'], $entry['place_name'], $entry['content_type'], $entry['content_type_label'],
                $entry['scope'], $entry['status'], $entry['sort_order'], $entry['required_link'], $entry['version'], $entry['can_edit']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $entry['updated_at']);
        $this->assertArrayNotHasKey('match', $entry, 'no path was given');
    }

    public function test_without_a_path_start_here_comes_first_then_the_authors_order_then_the_title(): void
    {
        $this->assertSame(['Start here: hiring', 'Start here: tasks', 'Payroll register', 'Create a task', 'Post a job', 'Archive of old tasks'], $this->titles($this->list()['entries']));
    }

    public function test_a_module_filter_narrows_the_guides_but_not_the_counts_of_the_rail(): void
    {
        $answer = $this->list(['module_link' => self::TALENT]);

        $this->assertSame(['Start here: hiring', 'Post a job'], $this->titles($answer['entries']));
        $this->assertSame([2, 3, 1], array_slice(array_column($answer['modules'], 'count'), 0, 3));
    }

    public function test_search_finds_words_in_the_title_the_summary_or_the_text_of_the_document_in_any_order(): void
    {
        $this->assertSame(['Create a task'], $this->titles($this->list(['q' => 'task create'])['entries']), 'every word, any order, title');
        $this->assertSame(['Create a task'], $this->titles($this->list(['q' => 'assign'])['entries']), 'the one-line summary');
        $this->assertSame(['Create a task'], $this->titles($this->list(['q' => 'colleague'])['entries']), 'the text inside the document');
        $this->assertSame([], $this->list(['q' => 'colleague banana'])['entries'], 'every word must be found');
        $this->assertSame([], $this->list(['q' => 'zebra'])['entries']);

        $answer = $this->list(['q' => 'task']);
        $this->assertSame(['Start here: tasks', 'Create a task', 'Archive of old tasks'], $this->titles($answer['entries']));
        $this->assertSame([0, 3, 0], array_slice(array_column($answer['modules'], 'count'), 0, 3), 'the rail counts what the search found, so it shows where the answers are');
    }

    public function test_the_document_search_can_add_a_match_but_never_a_document_the_rules_hide(): void
    {
        $author = $this->person(self::ORG_A, 'employee', ['view', 'add', 'edit']);
        $this->guide(self::ORG_A, 'Our visible guide');
        $this->guide(self::ORG_A, 'Private recipe', [], ['visibility' => 'private', 'owner_id' => $author['id'], 'extracted_text' => 'the secret colleague plan']);

        $found = $this->titles($this->list(['q' => 'colleague'])['entries']);

        $this->assertSame(['Create a task'], $found, 'the private document of somebody else contains the word and is not listed');
        $this->assertContains(['q' => 'colleague', 'tenant' => self::ORG_A, 'caller' => $this->reader['id']], FakeDocumentSearch::$calls, 'the search ran inside the reader\'s own organisation, as the reader');
        $this->assertContains(['q' => 'colleague', 'tenant' => self::MASTER, 'caller' => $this->reader['id']], FakeDocumentSearch::$calls, 'and inside the master organisation, as the reader');
    }

    public function test_the_kind_filter_and_its_validation(): void
    {
        $this->assertSame(['Start here: hiring', 'Start here: tasks'], $this->titles($this->list(['content_type' => 'start_here'])['entries']));
        $this->assertSame(['Archive of old tasks'], $this->titles($this->list(['content_type' => 'reference'])['entries']));

        $this->withHeaders($this->reader['h'])->json('GET', '/api/platform/help-guides', ['content_type' => 'banana'])->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_the_limit_is_honoured_and_bounded(): void
    {
        $this->assertCount(2, $this->list(['limit' => 2])['entries']);
        $this->assertCount(6, $this->list(['limit' => 100000])['entries']);
        $this->assertCount(1, $this->list(['limit' => 0])['entries'], 'a nonsense limit is the smallest page, not an error');
    }

    public function test_on_a_screen_the_nearest_guide_comes_first_the_most_specific_screen_before_the_less_specific(): void
    {
        $entries = $this->list(['path' => '/module/task-management/my-tasks/archive/2026?tab=old#top'])['entries'];

        $this->assertSame(
            [['Archive of old tasks', 'screen'], ['Create a task', 'screen'], ['Start here: tasks', 'module'], ['Start here: hiring', 'other'], ['Payroll register', 'other'], ['Post a job', 'other']],
            array_map(fn ($e) => [$e['title'], $e['match']], $entries),
            'screen (longest place first), module, then everything else in the ordinary order; a query string or fragment on the path is ignored'
        );

        $module = $this->list(['path' => '/module/task-management'])['entries'];
        $this->assertSame(['Start here: tasks', 'module'], [$module[0]['title'], $module[0]['match']]);
        $this->assertSame(['other'], array_values(array_unique(array_column(array_slice($module, 1), 'match'))), 'a guide of one screen is not near the module\'s own page');
    }

    public function test_a_path_is_matched_by_whole_segments_not_by_characters(): void
    {
        $this->assertSame(['other'], array_values(array_unique(array_column($this->list(['path' => '/module/task'])['entries'], 'match'))));
        $this->assertSame(['other'], array_values(array_unique(array_column($this->list(['path' => '/module/task-managementx/my-tasks'])['entries'], 'match'))));
        $this->assertSame('screen', collect($this->list(['path' => self::MY_TASKS . '/'])['entries'])->firstWhere('title', 'Create a task')['match'], 'a trailing slash does not matter');
    }

    public function test_events_are_recorded_for_a_guide_the_person_may_read_and_for_a_search_that_found_nothing(): void
    {
        $as = $this->reader;
        $record = fn (array $body) => $this->withHeaders($as['h'])->json('POST', '/api/platform/help-guides/events', $body);

        $record(['kind' => 'open', 'entry_id' => $this->g['G1'], 'module_link' => self::TASKS])->assertStatus(201)->assertJsonPath('success', true);
        $record(['kind' => 'helpful_no', 'entry_id' => $this->g['G1']])->assertStatus(201);
        $record(['kind' => 'helpful_yes', 'entry_id' => $this->g['G2']])->assertStatus(201);
        $record(['kind' => 'search_zero', 'query' => '  ' . str_repeat('x', 250) . '  ', 'module_link' => self::TASKS])->assertStatus(201);

        $rows = DB::table('help_guide_events')->orderBy('id')->get();
        $this->assertSame(['open', 'helpful_no', 'helpful_yes', 'search_zero'], $rows->pluck('kind')->all());
        $this->assertSame([self::ORG_A, $as['id']], [(int) $rows[0]->sub_institute_id, (int) $rows[0]->user_id], 'the organisation and the person are the token\'s');
        $this->assertSame([$this->g['G1'], self::TASKS, null], [(int) $rows[0]->entry_id, $rows[0]->module_link, $rows[0]->query]);
        $this->assertSame([null, 191], [$rows[3]->entry_id, mb_strlen($rows[3]->query)], 'the search text is trimmed to 191 characters and no guide is named');
        $this->assertNotNull($rows[0]->created_at);
    }

    public function test_an_event_is_refused_when_it_names_nothing_a_guide_the_person_may_not_read_or_a_kind_that_does_not_exist(): void
    {
        $as = $this->reader;
        $record = fn (array $body) => $this->withHeaders($as['h'])->json('POST', '/api/platform/help-guides/events', $body);

        $record(['kind' => 'open', 'entry_id' => $this->g['G7']])->assertNotFound();           // Support: not organisation 1's
        $record(['kind' => 'open', 'entry_id' => 999999])->assertNotFound();
        $record(['kind' => 'open'])->assertStatus(422);
        $record(['kind' => 'search_zero'])->assertStatus(422);
        $record(['kind' => 'search_zero', 'query' => '   '])->assertStatus(422);
        $record(['kind' => 'banana', 'entry_id' => $this->g['G1']])->assertStatus(422);
        $record([])->assertStatus(422);

        $this->assertSame(0, DB::table('help_guide_events')->count(), 'a refused event leaves nothing behind');
    }

    public function test_the_insights_are_an_authors_and_own_organisation_only_and_cover_the_last_90_days(): void
    {
        $author = $this->person(self::ORG_A, 'administrator', ['view', 'add', 'edit', 'delete']);
        $other = $this->person(self::ORG_B, 'employee', ['view']);
        $own = $this->guide(self::ORG_A, 'Our own guide');

        $event = fn (array $as, array $body) => $this->withHeaders($as['h'])->json('POST', '/api/platform/help-guides/events', $body)->assertStatus(201);
        foreach (['Payslip', 'payslip', 'PAYSLIP ', 'leave balance'] as $words) {
            $event($this->reader, ['kind' => 'search_zero', 'query' => $words]);
        }
        $event($other, ['kind' => 'search_zero', 'query' => 'payslip']);   // organisation 2's search is organisation 2's
        $event($this->reader, ['kind' => 'helpful_no', 'entry_id' => $this->g['G2']]);
        $event($author, ['kind' => 'helpful_no', 'entry_id' => $this->g['G2']]);
        $event($other, ['kind' => 'helpful_no', 'entry_id' => $this->g['G2']]);
        $event($this->reader, ['kind' => 'open', 'entry_id' => $own->id]);
        $event($this->reader, ['kind' => 'open', 'entry_id' => $this->g['G1']]);
        $event($this->reader, ['kind' => 'open', 'entry_id' => $this->g['G1']]);
        DB::table('help_guide_events')->insert(['kind' => 'search_zero', 'query' => 'long ago', 'sub_institute_id' => self::ORG_A, 'user_id' => $this->reader['id'], 'created_at' => now()->subDays(91)]);
        DB::table('help_guide_events')->insert(['kind' => 'helpful_no', 'entry_id' => $this->g['G1'], 'sub_institute_id' => self::ORG_A, 'user_id' => $this->reader['id'], 'created_at' => now()->subDays(120)]);

        $insights = $this->withHeaders($author['h'])->json('GET', '/api/platform/help-guides/insights')->assertOk()->json('data');

        $this->assertSame(['zero_result_queries', 'not_helpful', 'most_opened'], array_keys($insights));
        $this->assertSame([['payslip', 3], ['leave balance', 1]], array_map(fn ($row) => [strtolower($row['query']), $row['count']], $insights['zero_result_queries']), 'the same words, whatever the case, counted together; older than 90 days and organisation 2\'s are not');
        $this->assertSame([['entry_id' => $this->g['G2'], 'title' => 'Create a task', 'count' => 2]], $insights['not_helpful'], 'organisation 1\'s two answers; the 120-day-old one and organisation 2\'s are not counted');
        $this->assertSame([['entry_id' => $this->g['G1'], 'title' => 'Start here: tasks', 'count' => 2], ['entry_id' => (int) $own->id, 'title' => 'Our own guide', 'count' => 1]], $insights['most_opened']);

        $this->withHeaders($this->reader['h'])->json('GET', '/api/platform/help-guides/insights')->assertStatus(403);
    }
}
