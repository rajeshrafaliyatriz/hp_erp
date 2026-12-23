<?php

namespace Tests\Feature\Releases;

use App\Domain\Releases\Errors\ReleaseInvalid;
use App\Domain\Releases\ReleaseWriter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsReleasesWorld;
use Tests\TestCase;

/**
 * POST THEN READ (CONTRACT.md sections 3 and 6): what a save answers is what is stored and what the next read says, a save without `items` or `docs` leaves them alone, a save with
 * them replaces them exactly and in order, a stale `rev` is refused without a trace, and every refusal says in plain words which field it is about.
 */
class ReleaseWriteEchoTest extends TestCase
{
    use BuildsReleasesWorld;

    /** @var array{id: int, profile: int, tenant: int, h: array<string, string>} */
    private array $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReleasesWorld();
        $this->owner = $this->owner();
        $this->module('/module/hrit-solutions', 'HRIT Management');
        $this->module('/module/crm', 'Sales & Marketing Intelligence', ['sort_order' => 2]);
    }

    protected function tearDown(): void
    {
        $this->tearDownReleasesWorld();
        parent::tearDown();
    }

    /** The release as the editor reads it (with the text of every document). @return array<string, mixed> */
    private function read(string $version): array
    {
        return $this->releases('GET', "/{$version}?include=docs", $this->owner)->assertOk()->json('data');
    }

    /** @param  array<string, mixed>  $body */
    private function save(int $id, int $rev, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->releases('PUT', "/{$id}", $this->owner, ['rev' => $rev] + $body);
    }

    // ─── create, then read ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_release_created_and_then_read_back_is_what_was_sent_and_a_draft_is_hidden_from_readers(): void
    {
        $response = $this->releases('POST', '', $this->owner, [
            'version' => '1.0.0', 'title' => '  First release  ', 'summary' => "The first numbered release.\nEarlier work is not itemised.", 'release_date' => '2026-12-30',
        ])->assertStatus(201);

        $this->assertTrue($response->json('success'));
        $this->assertNull($response->json('errors'));

        $created = $response->json('data');
        $expected = [
            'version' => '1.0.0', 'title' => 'First release', 'summary' => "The first numbered release.\nEarlier work is not itemised.", 'status' => 'draft',
            'release_date' => '2026-12-30', 'published_at' => null, 'revised_at' => null, 'is_current' => false, 'admin_actions' => 0, 'rev' => 1,
            'withdrawn_at' => null, 'withdraw_reason' => null, 'items' => [], 'docs' => [],
        ];
        $actual = array_diff_key($created, ['id' => 1, 'counts' => 1]);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual, 'every field of the ReleaseDetail shape, and no other');
        $this->assertSame(['new' => 0, 'improved' => 0, 'fixed' => 0, 'security' => 0, 'deprecated' => 0, 'removed' => 0], $created['counts']);

        $this->assertSame($created, $this->read('1.0.0'), 'the answer to the save is what the next read says');
        $this->releases('GET', '/1.0.0', $this->person())->assertNotFound();
    }

    public function test_a_new_release_needs_a_version_and_a_title_and_a_taken_version_is_refused_without_a_trace(): void
    {
        $this->releases('POST', '', $this->owner, [])->assertStatus(422)
            ->assertJsonPath('errors.version.0', 'Enter a version like 1.4.0')
            ->assertJsonPath('errors.title.0', 'Enter the title');
        $this->releases('POST', '', $this->owner, ['version' => '1.4', 'title' => 'x'])->assertStatus(422)
            ->assertJsonPath('errors.version.0', 'Use a version like 1.4.0: three numbers separated by dots, with no leading zeros');
        $this->assertSame(0, DB::table('g2g_releases')->count());

        $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => 'First'])->assertStatus(201);
        $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => 'Again'])->assertStatus(422)
            ->assertJsonPath('errors.version.0', 'That version already exists');

        $this->assertSame(1, DB::table('g2g_releases')->count());
        $this->assertSame(1, count($this->events('releases.created')), 'the refusal wrote no event');
    }

    public function test_a_body_that_is_not_an_object_is_refused(): void
    {
        $this->releases('POST', '', $this->owner, ['not', 'an', 'object'])->assertStatus(422)->assertJsonPath('errors.release.0', 'Send the details of the release as an object');
        $this->assertSame(0, DB::table('g2g_releases')->count());
    }

    public function test_text_that_prints_nothing_is_not_a_title_a_change_a_document_or_a_reason(): void
    {
        // The framework already empties a field made only of a zero width space, a byte order mark and the like before it gets here (it trims them from both ends of everything a
        // request carries). The direction controls and isolates below it leaves alone, and the importer and every other caller never pass through it: ReleaseImportTest and the
        // unit tests of ReleaseInput have the rest.
        $invisible = "\u{202A}\u{202E}\u{2066}\u{2069}";

        $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => "\u{200B}"])->assertStatus(422)->assertJsonPath('errors.title.0', 'Enter the title');
        $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => "\u{202E}"])->assertStatus(422)->assertJsonPath('errors.title.0', 'Enter the title');
        $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => $invisible])->assertStatus(422)->assertJsonPath('errors.title.0', 'Enter the title');
        $this->assertSame(0, DB::table('g2g_releases')->count());

        $id = $this->release('1.0.0', 'draft', ['title' => 'Untouched']);
        $response = $this->save($id, 1, [
            'title' => "\u{202D}",
            'items' => [['kind' => 'new', 'title' => "\u{2066}\u{2069}"], ['kind' => 'new', 'title' => 'Fine', 'detail' => "\u{202A}"]],
            'docs' => [['title' => "\u{202C}", 'body' => 'x'], ['title' => 'Fine', 'body' => "\u{2066}\u{00A0}\u{2069}"]],
        ])->assertStatus(422);

        $actual = $response->json('errors');
        $expected = [
            'title' => ['Enter the title'],
            'items.0.title' => ['Enter the title'],
            'docs.0.title' => ['Enter the document title'],
            'docs.1.body' => ['Enter the document text'],
        ];
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual, 'a field with nothing a person could see in it is a field with nothing in it (and an optional one with only that is simply empty)');
        $this->assertSame(['Untouched', 1], [$this->row($id)['title'], $this->row($id)['rev']]);

        // the reason for withdrawing a release
        $published = $this->release('1.1.0', 'published');
        $this->releases('POST', "/{$published}/status", $this->owner, ['to' => 'withdrawn', 'reason' => "\u{202E}"])
            ->assertStatus(422)->assertJsonPath('errors.reason.0', 'Enter the reason for withdrawing it');
        $this->assertSame('published', $this->row($published)['status']);

        // an optional field made only of nothing is nothing: stored as no summary, no detail
        $data = $this->save($id, 1, ['title' => 'A real title', 'summary' => $invisible, 'items' => [['kind' => 'new', 'title' => 'Fine', 'detail' => $invisible, 'admin_action' => "\u{202B}"]]])->assertOk()->json('data');
        $this->assertSame([null, [null, null]], [$data['summary'], [$data['items'][0]['detail'], $data['items'][0]['admin_action']]]);
    }

    public function test_the_characters_that_print_nothing_are_taken_out_of_a_text_that_has_words_and_the_length_is_what_is_left(): void
    {
        $created = $this->releases('POST', '', $this->owner, [
            'version' => '1.0.0', 'title' => "Leave\u{200B} and\u{FEFF} attendance\u{200E}", 'summary' => "First line\u{2028}second line",
        ])->assertStatus(201)->json('data');

        $this->assertSame(['Leave and attendance', "First line\nsecond line"], [$created['title'], $created['summary']], 'a line separator is a new line, not nothing: the words either side stay apart');
        $this->assertSame('Leave and attendance', DB::table('g2g_releases')->value('title'));

        // 160 characters and a great many that print nothing: it is the 160 that count, as it is the 160 that are stored
        $long = str_repeat('é', 160) . str_repeat("\u{200B}", 60);
        $this->releases('POST', '', $this->owner, ['version' => '1.1.0', 'title' => $long])->assertStatus(201);
        $this->assertSame(str_repeat('é', 160), DB::table('g2g_releases')->where('version', '1.1.0')->value('title'));
        $this->releases('POST', '', $this->owner, ['version' => '1.2.0', 'title' => str_repeat('é', 161) . "\u{200B}"])
            ->assertStatus(422)->assertJsonPath('errors.title.0', 'The title can be at most 160 characters');
    }

    public function test_a_gujarati_title_with_ordinary_conjuncts_is_saved_and_read_back_as_it_was_and_the_joiners_a_word_needs_stay(): void
    {
        $title = 'ક્ષેત્ર અને જ્ઞાન: ગુજરાતી સંસ્કરણ';            // the conjuncts are made with the virama (U+0ACD) alone
        $joined = "ર\u{0ACD}\u{200D}ક અને ક\u{0ACD}\u{200C}ષ";     // an explicit half form (joiner) and an explicit "no conjunct" (non-joiner)

        $created = $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => $title, 'summary' => $joined])->assertStatus(201)->json('data');

        $this->assertSame([$title, $joined], [$created['title'], $created['summary']]);
        $this->assertSame([$title, $joined], [DB::table('g2g_releases')->value('title'), DB::table('g2g_releases')->value('summary')]);
        $this->assertSame($created, $this->read('1.0.0'));

        $saved = $this->save($created['id'], 1, ['items' => [['kind' => 'new', 'title' => $title, 'detail' => $joined]], 'docs' => [['title' => $title, 'body' => "# {$title}\n\n{$joined}"]]])->assertOk()->json('data');
        $this->assertSame([$title, $joined], [$saved['items'][0]['title'], $saved['items'][0]['detail']]);
        $this->assertSame([$title, "# {$title}\n\n{$joined}"], [$saved['docs'][0]['title'], $saved['docs'][0]['body']]);
    }

    public function test_the_documents_of_another_release_can_be_copied_into_a_new_one_but_not_its_changes(): void
    {
        $source = $this->release('1.0.0', 'published');
        $this->line($source, ['title' => 'A change']);
        $this->doc($source, ['slug' => 'one', 'title' => 'One', 'body' => 'First body', 'sort_order' => 0, 'module_link' => '/module/crm', 'module_label' => 'Sales']);
        $this->doc($source, ['slug' => 'two', 'title' => 'Two', 'body' => 'Second body', 'sort_order' => 1]);

        $data = $this->releases('POST', '', $this->owner, ['version' => '1.1.0', 'title' => 'Next', 'copy_docs_from' => '1.0.0'])->assertStatus(201)->json('data');

        $this->assertSame([], $data['items']);
        $this->assertSame(['one', 'two'], array_column($data['docs'], 'slug'));
        $this->assertSame(['First body', 'Second body'], array_column($data['docs'], 'body'));
        $this->assertSame('Sales', $data['docs'][0]['module_label']);
        $this->assertSame(2, DB::table('g2g_release_docs')->where('release_id', $data['id'])->count());
        $this->assertSame(2, DB::table('g2g_release_docs')->where('release_id', $source)->count(), 'the source keeps its own');
        $this->assertNotSame(
            DB::table('g2g_release_docs')->where('release_id', $source)->pluck('id')->all(),
            DB::table('g2g_release_docs')->where('release_id', $data['id'])->pluck('id')->all(),
            'copies, not the same rows'
        );

        $this->releases('POST', '', $this->owner, ['version' => '1.2.0', 'title' => 'Nope', 'copy_docs_from' => '9.9.9'])->assertStatus(422)
            ->assertJsonPath('errors.copy_docs_from.0', 'That version does not exist');
        $this->assertNull(DB::table('g2g_releases')->where('version', '1.2.0')->first(), 'a refused copy creates nothing');
    }

    // ─── a save without items or docs ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_without_items_or_docs_leaves_them_exactly_as_they_were(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $this->line($id, ['title' => 'One', 'kind' => 'fixed', 'detail' => 'Detail one', 'sort_order' => 0]);
        $this->line($id, ['title' => 'Two', 'sort_order' => 1, 'admin_action' => 'Do a thing', 'refs' => 'hp_erp#5']);
        $this->doc($id, ['slug' => 'x', 'title' => 'X', 'body' => 'Body x', 'sort_order' => 0]);
        $this->doc($id, ['slug' => 'y', 'title' => 'Y', 'body' => 'Body y', 'sort_order' => 1]);
        $before = $this->read('1.0.0');

        $this->save($id, 1, ['title' => 'A new title', 'summary' => 'And a summary'])->assertOk();
        $after = $this->read('1.0.0');

        $this->assertSame($before['items'], $after['items']);
        $this->assertSame($before['docs'], $after['docs']);
        $this->assertSame(['A new title', 'And a summary', 2], [$after['title'], $after['summary'], $after['rev']]);
    }

    // ─── a save with items ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_with_items_replaces_them_exactly_and_in_the_order_sent(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $a = $this->line($id, ['title' => 'A', 'sort_order' => 0]);
        $b = $this->line($id, ['title' => 'B', 'sort_order' => 1]);
        $c = $this->line($id, ['title' => 'C', 'sort_order' => 2]);

        $response = $this->save($id, 1, ['items' => [
            ['id' => $c, 'kind' => 'fixed', 'module_link' => '/module/hrit-solutions', 'title' => '  C edited ', 'detail' => ' A detail. ', 'admin_action' => 'Switch it on', 'refs' => 'hp_erp#1, g2gv0#2'],
            ['kind' => 'security', 'title' => 'Brand new'],
            ['id' => (string) $a, 'kind' => 'new', 'title' => 'A', 'module_label' => 'Sent by the browser, ignored'],
        ]])->assertOk();

        $items = $response->json('data.items');
        $this->assertCount(3, $items);
        $this->assertSame([$c, $a], [$items[0]['id'], $items[2]['id']], 'existing rows keep their id');
        $this->assertNotContains($items[1]['id'], [$a, $b, $c], 'the new one has an id of its own');
        $this->assertSame([0, 1, 2], array_column($items, 'sort_order'));
        $this->assertSame(['C edited', 'Brand new', 'A'], array_column($items, 'title'));
        $this->assertSame(['fixed', 'security', 'new'], array_column($items, 'kind'));
        $this->assertSame(
            ['/module/hrit-solutions', 'HRIT Management', 'A detail.', 'Switch it on', 'hp_erp#1 g2gv0#2'],
            [$items[0]['module_link'], $items[0]['module_label'], $items[0]['detail'], $items[0]['admin_action'], $items[0]['refs']],
        );
        $this->assertSame([null, null, null, null], [$items[1]['module_link'], $items[1]['module_label'], $items[1]['detail'], $items[1]['admin_action']]);
        $this->assertNull($items[2]['module_label'], 'the label comes from the menu, never from the request');

        $this->assertNull(DB::table('g2g_release_items')->where('id', $b)->first(), 'a row that is not in the list is deleted');
        $this->assertSame(3, DB::table('g2g_release_items')->where('release_id', $id)->count());
        $this->assertSame($response->json('data'), $this->read('1.0.0'), 'the answer to the save is what the next read says');
    }

    public function test_an_empty_list_removes_every_change_and_every_document(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $this->line($id);
        $this->doc($id);

        $data = $this->save($id, 1, ['items' => [], 'docs' => []])->assertOk()->json('data');

        $this->assertSame([[], []], [$data['items'], $data['docs']]);
        $this->assertSame([0, 0], [DB::table('g2g_release_items')->count(), DB::table('g2g_release_docs')->count()]);
        $this->assertSame(2, $data['rev']);
    }

    public function test_another_release_is_never_touched_by_a_save(): void
    {
        $one = $this->release('1.0.0', 'draft');
        $two = $this->release('1.1.0', 'draft');
        $this->line($one, ['title' => 'Mine']);
        $theirs = $this->line($two, ['title' => 'Theirs']);
        $this->doc($two, ['slug' => 'theirs']);

        $this->save($one, 1, ['items' => [], 'docs' => []])->assertOk();

        $this->assertSame('Theirs', DB::table('g2g_release_items')->where('id', $theirs)->value('title'));
        $this->assertSame(1, DB::table('g2g_release_docs')->where('release_id', $two)->count());
    }

    // ─── a save with docs ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_with_docs_replaces_them_exactly_and_gives_a_new_document_an_address_from_its_title(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $keep = $this->doc($id, ['slug' => 'overview', 'title' => 'Overview', 'body' => 'Old body', 'sort_order' => 0]);
        $drop = $this->doc($id, ['slug' => 'dropped', 'title' => 'Dropped', 'body' => 'Gone', 'sort_order' => 1]);

        $response = $this->save($id, 1, ['docs' => [
            ['title' => 'How to start', 'body' => "# Start\n\nOpen the screen.", 'module_link' => '/module/crm'],
            ['id' => $keep, 'title' => 'Overview, rewritten', 'body' => 'New body'],
            ['title' => 'How to start', 'body' => 'A second page with the same title'],
            ['title' => 'Chosen', 'slug' => 'my-address', 'body' => 'Asked for an address'],
        ]])->assertOk();

        $docs = $response->json('data.docs');
        $this->assertSame(['how-to-start', 'overview', 'how-to-start-2', 'my-address'], array_column($docs, 'slug'), 'an address is kept, asked for, or made from the title and numbered when taken');
        $this->assertSame([0, 1, 2, 3], array_column($docs, 'sort_order'));
        $this->assertSame($keep, $docs[1]['id']);
        $this->assertSame(["# Start\n\nOpen the screen.", 'New body', 'A second page with the same title', 'Asked for an address'], array_column($docs, 'body'));
        $this->assertSame(['/module/crm', 'Sales & Marketing Intelligence'], [$docs[0]['module_link'], $docs[0]['module_label']]);
        $this->assertNull(DB::table('g2g_release_docs')->where('id', $drop)->first());
        $this->assertSame($response->json('data'), $this->read('1.0.0'));
        $this->assertSame([$this->owner['id']], [DB::table('g2g_release_docs')->where('id', $keep)->value('updated_by')], 'who saved it');
    }

    public function test_two_documents_can_swap_addresses_in_one_save(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $one = $this->doc($id, ['slug' => 'one', 'title' => 'One', 'body' => 'First', 'sort_order' => 0]);
        $two = $this->doc($id, ['slug' => 'two', 'title' => 'Two', 'body' => 'Second', 'sort_order' => 1]);

        $docs = $this->save($id, 1, ['docs' => [
            ['id' => $two, 'slug' => 'one', 'title' => 'Two', 'body' => 'Second'],
            ['id' => $one, 'slug' => 'two', 'title' => 'One', 'body' => 'First'],
        ]])->assertOk()->json('data.docs');

        $this->assertSame([[$two, 'one'], [$one, 'two']], array_map(fn (array $doc) => [$doc['id'], $doc['slug']], $docs));
    }

    public function test_two_documents_asking_for_the_same_address_are_refused_and_nothing_is_written(): void
    {
        $id = $this->release('1.0.0', 'draft');

        $this->save($id, 1, ['docs' => [
            ['title' => 'A', 'slug' => 'same', 'body' => 'a'],
            ['title' => 'B', 'slug' => 'same', 'body' => 'b'],
        ]])->assertStatus(422)->assertJsonPath('errors', ['docs.1.slug' => ['Two documents cannot share an address']]);

        $this->assertSame(0, DB::table('g2g_release_docs')->count());
        $this->assertSame(1, $this->row($id)['rev']);
    }

    // ─── rev ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_stale_rev_is_409_and_writes_nothing_whatever_else_the_request_says(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $this->save($id, 1, ['title' => 'First save'])->assertOk()->assertJsonPath('data.rev', 2);

        $stale = $this->save($id, 1, ['title' => 'Second save from an old screen', 'items' => [['kind' => 'new', 'title' => 'Lost']]])->assertStatus(409);

        $this->assertFalse($stale->json('success'));
        $this->assertSame('Someone else changed this release. Reload it and try again', $stale->json('message'));
        $this->assertSame(['First save', 2], [$this->row($id)['title'], $this->row($id)['rev']]);
        $this->assertSame(0, DB::table('g2g_release_items')->count());

        // the stale answer does not wait for the rest of the request to be valid
        $this->save($id, 1, ['title' => str_repeat('x', 500)])->assertStatus(409);
        // and the same rev one step ahead is a real "future" and is refused too
        $this->save($id, 3, ['title' => 'From the future'])->assertStatus(409);

        $this->save($id, 2, ['title' => 'Third save'])->assertOk()->assertJsonPath('data.rev', 3);
    }

    public function test_a_save_without_a_usable_rev_is_422_and_says_to_reload(): void
    {
        $id = $this->release('1.0.0', 'draft');

        foreach ([[], ['rev' => null], ['rev' => 0], ['rev' => -1], ['rev' => 'abc'], ['rev' => 1.5], ['rev' => [1]], ['rev' => true]] as $body) {
            $this->releases('PUT', "/{$id}", $this->owner, $body + ['title' => 'x'])->assertStatus(422)->assertJsonPath('errors.rev.0', 'Reload the release and try again');
        }

        $this->assertSame(1, $this->row($id)['rev']);
        $this->releases('PUT', "/{$id}", $this->owner, ['rev' => '1', 'title' => 'rev as text'])->assertOk()->assertJsonPath('data.rev', 2);
    }

    public function test_every_write_bumps_the_rev_by_one(): void
    {
        $id = $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => 'First', 'release_date' => '2026-12-30'])->assertStatus(201)->assertJsonPath('data.rev', 1)->json('data.id');

        $this->save($id, 1, ['title' => 'Two'])->assertJsonPath('data.rev', 2);
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'upcoming'])->assertJsonPath('data.rev', 3);
        $this->save($id, 3, ['summary' => 'Four'])->assertJsonPath('data.rev', 4);
        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertJsonPath('data.rev', 5);
    }

    // ─── a version that is taken ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_version_taken_between_the_check_and_the_write_of_a_save_is_the_same_plain_refusal_as_one_that_was_already_taken(): void
    {
        $id = $this->release('1.0.0', 'draft', ['title' => 'Untouched']);
        $line = $this->line($id, ['title' => 'Untouched too']);

        // One connection cannot race itself, so the other platform owner's release is put in place by the database at the moment this save WRITES: after the save found the
        // version free, before its write. The write then meets the unique key `g2g_rel_version_uq`, exactly as it would on MariaDB. This is a stand-in for the race, not the race.
        DB::unprepared("CREATE TRIGGER race BEFORE UPDATE ON g2g_releases WHEN NEW.version = '1.5.0' AND OLD.version <> '1.5.0' BEGIN INSERT INTO g2g_releases (version, ver_major, ver_minor, ver_patch, title, status, rev, source) VALUES ('1.5.0', 1, 5, 0, 'The other owner', 'draft', 1, 'manual'); END");

        $response = $this->save($id, 1, [
            'version' => '1.5.0', 'title' => 'Renamed',
            'items' => [['id' => $line, 'kind' => 'new', 'title' => 'Edited']],
        ])->assertStatus(422);

        $this->assertFalse($response->json('success'));
        $this->assertSame('That version already exists', $response->json('message'));
        $this->assertSame(['version' => ['That version already exists']], $response->json('errors'));

        $this->assertSame(['1.0.0', 'Untouched', 1], [$this->row($id)['version'], $this->row($id)['title'], $this->row($id)['rev']], 'nothing of the save stayed');
        $this->assertSame('Untouched too', DB::table('g2g_release_items')->where('id', $line)->value('title'));
        $this->assertSame(1, DB::table('g2g_releases')->count());
        $this->assertSame(0, DB::table('g2g_event')->count(), 'and no event was written');
    }

    public function test_a_version_that_is_taken_is_recognised_by_the_wording_of_each_database_and_no_other_failure_is_taken_for_it(): void
    {
        $writer = new ReleaseWriter();
        $translate = new \ReflectionMethod($writer, 'translatingDuplicate');
        $failure = fn (string $message, string $state = '23000') => new QueryException(
            'mysql', 'update `g2g_releases` set `version` = ? where `id` = ?', ['1.5.0', 1],
            new class($message, $state) extends \PDOException {
                public function __construct(string $message, string $state)
                {
                    parent::__construct($message);
                    $this->code = $state;
                }
            },
        );

        foreach ([
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1.5.0' for key 'g2g_rel_version_uq'",
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1.5.0' for key 'g2g_releases.g2g_rel_version_uq'",
            'SQLSTATE[23000]: Integrity constraint violation: 19 UNIQUE constraint failed: g2g_releases.version',
        ] as $message) {
            try {
                $translate->invoke($writer, fn () => throw $failure($message));
                $this->fail("not translated: {$message}");
            } catch (ReleaseInvalid $e) {
                $this->assertSame(['version' => ['That version already exists']], $e->errors(), $message);
            }
        }

        // anything else goes on as it was: another unique key, another kind of failure, and work that did not fail
        foreach ([
            $failure("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '5-overview' for key 'g2g_reldoc_slug_uq'"),
            $failure("SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded (g2g_rel_version_uq)", 'HY000'),
        ] as $other) {
            try {
                $translate->invoke($writer, fn () => throw $other);
                $this->fail('a failure that is not a taken version was translated');
            } catch (QueryException $e) {
                $this->assertSame($other, $e);
            }
        }

        $this->assertSame(42, $translate->invoke($writer, fn () => 42));
    }

    // ─── what is refused, in plain words, field by field ───────────────────────────────────────────────────────────────────────────

    public function test_every_refusal_names_its_field_and_says_what_to_do_in_plain_words(): void
    {
        $id = $this->release('1.0.0', 'draft');

        $response = $this->save($id, 1, [
            'title' => str_repeat('t', 161), 'summary' => str_repeat('s', 501), 'release_date' => '2026-02-30',
            'items' => [
                ['kind' => 'bogus', 'title' => ''],
                ['kind' => 'new', 'title' => str_repeat('t', 201), 'detail' => str_repeat('d', 601), 'admin_action' => str_repeat('a', 256), 'refs' => 'see the pull request', 'module_link' => '/module/nowhere'],
                ['kind' => 'new', 'title' => ['not text']],
                'not an object',
            ],
            'docs' => [
                ['title' => '', 'body' => ''],
                ['title' => 'Fine', 'body' => 'x', 'slug' => 'Not A Slug', 'module_link' => '/module/nowhere'],
                ['title' => str_repeat('t', 201), 'body' => str_repeat('b', 200001)],
            ],
        ])->assertStatus(422);

        $this->assertSame('Some details need your attention', $response->json('message'));

        $expected = [
            'title' => ['The title can be at most 160 characters'],
            'summary' => ['The summary can be at most 500 characters'],
            'release_date' => ['Use a real date like 2026-12-23'],
            'items.0.kind' => ['Choose what kind of change this is'],
            'items.0.title' => ['Enter the title'],
            'items.1.module_link' => ['Choose a module from the list'],
            'items.1.title' => ['The title can be at most 200 characters'],
            'items.1.detail' => ['The detail can be at most 600 characters'],
            'items.1.admin_action' => ['The action for administrators can be at most 255 characters'],
            'items.1.refs' => ['Write pull request numbers like hp_erp#677 or g2gv0#472, separated by spaces'],
            'items.2.title' => ['The title must be text'],
            'items.3' => ['Each change needs its details'],
            'docs.0.title' => ['Enter the document title'],
            'docs.0.body' => ['Enter the document text'],
            'docs.1.module_link' => ['Choose a module from the list'],
            'docs.1.slug' => ['Use lowercase letters, numbers and single hyphens in the address of a document'],
            'docs.2.title' => ['The document title can be at most 200 characters'],
            'docs.2.body' => ['The document text can be at most 200,000 characters'],
        ];
        $actual = $response->json('errors');
        ksort($expected);
        ksort($actual);

        $this->assertSame($expected, $actual, 'every field, every message, and nothing else');
        $this->assertSame(1, $this->row($id)['rev'], 'nothing was written');
    }

    public function test_one_refusal_is_its_own_message_and_a_refused_save_writes_nothing(): void
    {
        $id = $this->release('1.0.0', 'draft', ['title' => 'Untouched']);
        $line = $this->line($id, ['title' => 'Untouched too']);

        $this->save($id, 1, ['title' => 'Changed', 'items' => [['id' => $line, 'kind' => 'bogus', 'title' => 'Changed too']]])
            ->assertStatus(422)->assertJsonPath('message', 'Choose what kind of change this is');

        $this->assertSame(['Untouched', 1], [$this->row($id)['title'], $this->row($id)['rev']]);
        $this->assertSame('Untouched too', DB::table('g2g_release_items')->where('id', $line)->value('title'));
        $this->assertSame([], $this->events('releases.updated'));
    }

    public function test_an_id_that_is_not_this_releases_is_refused_for_a_change_and_for_a_document(): void
    {
        $mine = $this->release('1.0.0', 'draft');
        $theirs = $this->release('1.1.0', 'draft');
        $theirLine = $this->line($theirs, ['title' => 'Theirs']);
        $theirDoc = $this->doc($theirs, ['slug' => 'theirs']);

        $this->save($mine, 1, ['items' => [['id' => $theirLine, 'kind' => 'new', 'title' => 'Stolen']]])
            ->assertStatus(422)->assertJsonPath('errors', ['items.0.id' => ['That change does not belong to this release']]);
        $this->save($mine, 1, ['docs' => [['id' => $theirDoc, 'title' => 'Stolen', 'body' => 'x']]])
            ->assertStatus(422)->assertJsonPath('errors', ['docs.0.id' => ['That document does not belong to this release']]);
        $this->save($mine, 1, ['items' => [['id' => 99999, 'kind' => 'new', 'title' => 'Nowhere']]])->assertStatus(422);
        $this->save($mine, 1, ['items' => [['id' => 'abc', 'kind' => 'new', 'title' => 'Not a number']]])->assertStatus(422);

        $this->assertSame('Theirs', DB::table('g2g_release_items')->where('id', $theirLine)->value('title'));
        $this->assertSame($theirs, (int) DB::table('g2g_release_items')->where('id', $theirLine)->value('release_id'), 'it is still theirs');
        $this->assertSame(1, $this->row($mine)['rev']);
    }

    public function test_the_same_change_twice_in_one_list_is_refused(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $line = $this->line($id);

        $this->save($id, 1, ['items' => [['id' => $line, 'kind' => 'new', 'title' => 'One'], ['id' => $line, 'kind' => 'new', 'title' => 'Two']]])
            ->assertStatus(422)->assertJsonPath('errors', ['items.1.id' => ['That change is in the list twice']]);
    }

    public function test_a_list_that_is_not_a_list_and_a_list_that_is_too_long_are_refused(): void
    {
        $id = $this->release('1.0.0', 'draft');

        $this->save($id, 1, ['items' => 'nope'])->assertStatus(422)->assertJsonPath('errors', ['items' => ['Send the changes as a list']]);
        $this->save($id, 1, ['items' => null])->assertStatus(422)->assertJsonPath('errors', ['items' => ['Send the changes as a list']]);
        $this->save($id, 1, ['docs' => ['a' => ['title' => 'x', 'body' => 'x']]])->assertStatus(422)->assertJsonPath('errors', ['docs' => ['Send the documents as a list']]);

        $tooMany = array_fill(0, 301, ['kind' => 'new', 'title' => 'x']);
        $this->save($id, 1, ['items' => $tooMany])->assertStatus(422)->assertJsonPath('errors', ['items' => ['A release can have at most 300 changes']]);
        $this->save($id, 1, ['items' => array_slice($tooMany, 0, 300)])->assertOk();
        $this->assertSame(300, DB::table('g2g_release_items')->where('release_id', $id)->count());

        $manyDocs = array_map(fn (int $n) => ['title' => 'Doc ' . $n, 'body' => 'x'], range(1, 81));
        $this->save($id, 2, ['docs' => $manyDocs])->assertStatus(422)->assertJsonPath('errors', ['docs' => ['A release can have at most 80 documents']]);
        $this->save($id, 2, ['docs' => array_slice($manyDocs, 0, 80)])->assertOk();
        $this->assertSame(80, DB::table('g2g_release_docs')->where('release_id', $id)->count());
    }

    public function test_a_document_of_exactly_200000_characters_is_saved_whole_and_one_more_is_not(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $body = str_repeat('é', 200000);

        $this->save($id, 1, ['docs' => [['title' => 'Long', 'body' => $body]]])->assertOk();
        $this->assertSame(200000, mb_strlen((string) DB::table('g2g_release_docs')->where('release_id', $id)->value('body'), 'UTF-8'));

        $this->save($id, 2, ['docs' => [['title' => 'Longer', 'body' => $body . 'x']]])->assertStatus(422);
        $this->assertSame('Long', DB::table('g2g_release_docs')->where('release_id', $id)->value('title'));
    }

    // ─── the module of a line ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_label_of_a_module_is_kept_while_its_link_is_unchanged_and_the_row_is_gone_but_a_new_link_must_exist(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $line = $this->save($id, 1, ['items' => [['kind' => 'new', 'title' => 'About HRIT', 'module_link' => '/module/hrit-solutions']]])->assertOk()->json('data.items.0.id');
        $this->assertSame('HRIT Management', DB::table('g2g_release_items')->where('id', $line)->value('module_label'));

        // the menu is renamed: the next save takes the new name
        DB::table('tblmenumaster_g2g')->where('access_link', '/module/hrit-solutions')->update(['menu_name' => 'HR and IT']);
        $this->save($id, 2, ['items' => [['id' => $line, 'kind' => 'new', 'title' => 'About HRIT', 'module_link' => '/module/hrit-solutions']]])->assertOk();
        $this->assertSame('HR and IT', DB::table('g2g_release_items')->where('id', $line)->value('module_label'));

        // the module is retired: the line keeps link and name while the link is unchanged
        DB::table('tblmenumaster_g2g')->where('access_link', '/module/hrit-solutions')->delete();
        $kept = $this->save($id, 3, ['items' => [['id' => $line, 'kind' => 'fixed', 'title' => 'About HRIT, edited', 'module_link' => '/module/hrit-solutions']]])->assertOk()->json('data.items.0');
        $this->assertSame(['/module/hrit-solutions', 'HR and IT'], [$kept['module_link'], $kept['module_label']]);

        // but nobody can file something NEW under a link the menu does not offer: a mistyped link would quietly become platform-wide
        $this->save($id, 4, ['items' => [['id' => $line, 'kind' => 'new', 'title' => 'x', 'module_link' => '/module/hrit-solutions'], ['kind' => 'new', 'title' => 'New one', 'module_link' => '/module/hrit-solutions']]])
            ->assertStatus(422)->assertJsonPath('errors', ['items.1.module_link' => ['Choose a module from the list']]);
        // and a different link for the same line is a change of link, so it must exist too
        $this->save($id, 4, ['items' => [['id' => $line, 'kind' => 'new', 'title' => 'x', 'module_link' => '/module/gone']]])->assertStatus(422);

        // platform services is always there, and no link at all is fine
        $this->save($id, 4, ['items' => [
            ['id' => $line, 'kind' => 'new', 'title' => 'x', 'module_link' => '/platform-services'],
            ['kind' => 'new', 'title' => 'y', 'module_link' => '   '],
            ['kind' => 'new', 'title' => 'z', 'module_link' => '/MODULE/CRM'],
        ]])->assertOk();
        $items = $this->read('1.0.0')['items'];
        $this->assertSame([['/platform-services', 'Platform services'], [null, null], ['/module/crm', 'Sales & Marketing Intelligence']], array_map(fn (array $i) => [$i['module_link'], $i['module_label']], $items), 'a link is matched without regard to case and stored as the menu spells it');
    }

    public function test_a_module_name_is_cut_to_the_width_of_its_column(): void
    {
        $this->module('/module/long', str_repeat('N', 120), ['sort_order' => 3]);
        $id = $this->release('1.0.0', 'draft');

        $label = $this->save($id, 1, ['items' => [['kind' => 'new', 'title' => 'x', 'module_link' => '/module/long']]])->assertOk()->json('data.items.0.module_label');

        $this->assertSame(str_repeat('N', 80), $label);
    }

    // ─── what a save does not do ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_withdrawn_release_cannot_be_saved_until_it_is_restored(): void
    {
        $id = $this->release('1.0.0', 'withdrawn');

        $this->save($id, 1, ['title' => 'Edit while withdrawn'])->assertStatus(422)->assertJsonPath('message', 'A withdrawn release cannot be edited. Restore it first');
        $this->assertSame('Release 1.0.0', $this->row($id)['title']);

        $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'published'])->assertOk();
        $this->save($id, 2, ['title' => 'Edit after restoring'])->assertOk();
    }

    public function test_an_upcoming_or_published_release_cannot_lose_its_date(): void
    {
        $upcoming = $this->release('1.0.0', 'upcoming');
        $published = $this->release('1.1.0', 'published');

        $this->save($upcoming, 1, ['release_date' => null])->assertStatus(422)->assertJsonPath('errors.release_date.0', 'An upcoming release needs a release date');
        $this->save($published, 1, ['release_date' => ''])->assertStatus(422)->assertJsonPath('errors.release_date.0', 'A published release needs a release date');
        $this->save($upcoming, 1, ['release_date' => '2027-01-15'])->assertOk()->assertJsonPath('data.release_date', '2027-01-15');
    }

    public function test_a_save_for_a_release_that_is_not_there_is_404(): void
    {
        $this->save(9999, 1, ['title' => 'x'])->assertNotFound();
    }

    public function test_the_envelope_is_the_platforms_usual_one(): void
    {
        $id = $this->release('1.0.0', 'draft');

        $ok = $this->save($id, 1, ['title' => 'x'])->assertOk()->json();
        $this->assertSame(['success', 'message', 'data', 'errors'], array_keys($ok));
        $this->assertSame([true, 'Saved', null], [$ok['success'], $ok['message'], $ok['errors']]);

        $refused = $this->save($id, 2, ['title' => ''])->assertStatus(422)->json();
        $this->assertSame(['success', 'message', 'data', 'errors'], array_keys($refused));
        $this->assertSame([false, null], [$refused['success'], $refused['data']]);
    }

    public function test_no_message_a_person_may_read_uses_a_word_the_screens_do_not_use_or_ends_in_a_full_stop(): void
    {
        $id = $this->release('1.0.0', 'draft');
        $messages = [];

        foreach ([
            fn () => $this->save($id, 1, ['title' => '', 'items' => [['kind' => 'x', 'title' => 1, 'module_link' => 'x', 'refs' => 'x']], 'docs' => [['title' => '', 'body' => '', 'slug' => 'X']]]),
            fn () => $this->save($id, 9, ['title' => 'x']),
            fn () => $this->releases('POST', '', $this->owner, ['version' => 'x', 'copy_docs_from' => '9.9.9', 'title' => 'x']),
            fn () => $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn']),
            fn () => $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'withdrawn', 'reason' => 'x']),
            fn () => $this->releases('POST', "/{$id}/status", $this->owner, ['to' => 'upcoming']),
            fn () => $this->releases('GET', '/search?q=x', $this->owner),
            fn () => $this->releases('GET', '/search?q=xx&version=abc', $this->owner),
            fn () => $this->releases('GET', '?status=nonsense', $this->owner),
            fn () => $this->releases('DELETE', '/9999', $this->owner),
        ] as $call) {
            $response = $call();
            $messages[] = (string) $response->json('message');

            foreach ((array) $response->json('errors') as $list) {
                $messages = array_merge($messages, (array) $list);
            }
        }

        $this->assertNotEmpty($messages);

        foreach ($messages as $message) {
            $this->assertStringNotContainsStringIgnoringCase('payload', $message);
            foreach (['cron', 'utc', 'endpoint', 'json', 'slug', 'enum', 'scope', 'trigger', 'tenant', 'token', 'entity'] as $banned) {
                $this->assertDoesNotMatchRegularExpression('/\b' . $banned . '\b/i', $message, "\"{$message}\" uses the word {$banned}");
            }
            $this->assertStringNotContainsString('!', $message);
            $this->assertStringEndsNotWith('.', $message, "\"{$message}\" ends in a full stop");
        }
    }
}
