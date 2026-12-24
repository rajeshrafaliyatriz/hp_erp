<?php

namespace Tests\Feature\Releases;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsReleasesWorld;
use Tests\TestCase;

/**
 * SEARCH (CONTRACT.md section 6): words in the lines and documents a person may read. The rules that are not about who may read what (that is ReleaseVisibilityTest): the query is
 * two to eighty characters, `%`, `_` and `\` in it are ordinary characters, it is bound and never joined into the SQL, at most twenty results come back and `truncated` says when
 * there were more, newest release first, lines before documents.
 */
class ReleaseSearchTest extends TestCase
{
    use BuildsReleasesWorld;

    /** @var array{id: int, profile: int, tenant: int, h: array<string, string>} */
    private array $reader;

    /** @var array{id: int, profile: int, tenant: int, h: array<string, string>} */
    private array $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReleasesWorld();
        $this->reader = $this->person();
        $this->owner = $this->owner();
    }

    protected function tearDown(): void
    {
        $this->tearDownReleasesWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function find(string $q, ?array $as = null, string $more = ''): array
    {
        return $this->releases('GET', '/search?q=' . rawurlencode($q) . $more, $as ?? $this->reader)->assertOk()->json('data');
    }

    /** @return list<string> */
    private function titles(string $q, ?array $as = null): array
    {
        return array_column($this->find($q, $as)['results'], 'title');
    }

    // ─── the query ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_percent_underscore_backslash_and_the_escape_character_are_ordinary_characters(): void
    {
        $id = $this->release('1.0.0', 'published');
        foreach (['Save 50% now', 'Save 50 now', 'a_b rule', 'axb rule', 'path C:\\temp', 'path C:/temp', 'bang! here', 'bang here', '100%% sure', 'x!%y'] as $position => $title) {
            $this->line($id, ['title' => $title, 'sort_order' => $position]);
        }

        $this->assertSame(['Save 50% now'], $this->titles('50%'), '% is not "anything"');
        $this->assertSame(['a_b rule'], $this->titles('a_b'), '_ is not "any one character"');
        $this->assertSame(['path C:\\temp'], $this->titles('C:\\temp'), '\\ is not an escape');
        $this->assertSame(['bang! here'], $this->titles('bang!'), 'the character the database is told to escape with is itself');
        $this->assertSame(['100%% sure'], $this->titles('0%%'));
        $this->assertSame(['x!%y'], $this->titles('x!%'));
        $this->assertSame(['Save 50% now', 'Save 50 now'], $this->titles('Save 50'));
        $this->assertSame([], $this->titles('%%%'), 'not a pattern that matches everything');
        $this->assertSame([], $this->titles('__'));
    }

    public function test_the_query_is_bound_never_joined_into_the_sql(): void
    {
        $id = $this->release('1.0.0', 'published');
        $this->line($id, ['title' => 'A harmless line']);

        foreach (["x' OR '1'='1", "'; DROP TABLE g2g_releases; --", '" OR 1=1 --', "%' UNION SELECT 1 --", 'harmless\\'] as $attack) {
            $this->assertSame([], $this->titles($attack), $attack);
        }

        $this->assertSame(1, DB::table('g2g_releases')->count(), 'the table is still there');
        $this->assertSame(['A harmless line'], $this->titles('harmless'));
    }

    public function test_the_query_must_be_between_two_and_eighty_characters(): void
    {
        $this->releases('GET', '/search?q=a', $this->reader)->assertStatus(422)->assertJsonPath('errors.q.0', 'Type at least 2 characters to search');
        $this->releases('GET', '/search?q=%20a%20', $this->reader)->assertStatus(422);
        $this->releases('GET', '/search', $this->reader)->assertStatus(422);
        $this->releases('GET', '/search?q=', $this->reader)->assertStatus(422);
        $this->releases('GET', '/search?q[]=ab', $this->reader)->assertStatus(422)->assertJsonPath('errors.q.0', 'Search for words, not a list');
        $this->releases('GET', '/search?q=' . str_repeat('a', 81), $this->reader)->assertStatus(422)->assertJsonPath('errors.q.0', 'Search for 80 characters or fewer');

        $this->assertSame(str_repeat('a', 80), $this->find(str_repeat('a', 80))['query']);
        $this->assertSame('ab', $this->find('  ab  ')['query'], 'the query comes back as it was understood');
        $this->assertSame('multi word query', $this->find("multi\n  word\tquery")['query']);
    }

    public function test_the_match_ignores_case(): void
    {
        $id = $this->release('1.0.0', 'published');
        $this->line($id, ['title' => 'Leave Balance report']);

        $this->assertSame(['Leave Balance report'], $this->titles('leave BALANCE'));
    }

    // ─── what is found ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_line_is_found_by_its_title_its_detail_or_its_action_for_administrators_and_a_document_by_its_title_or_text_but_never_by_the_pull_request_numbers(): void
    {
        $id = $this->release('1.0.0', 'published');
        $this->line($id, ['title' => 'Titleword here', 'sort_order' => 0]);
        $this->line($id, ['title' => 'Plain', 'detail' => 'Contains detailword inside', 'sort_order' => 1]);
        $this->line($id, ['title' => 'Plain too', 'admin_action' => 'Run actionword once', 'sort_order' => 2]);
        $this->line($id, ['title' => 'Plain three', 'refs' => 'hp_erp#98765', 'sort_order' => 3]);
        $this->doc($id, ['slug' => 'a', 'title' => 'Docwordtitle', 'body' => 'nothing', 'sort_order' => 0]);
        $this->doc($id, ['slug' => 'b', 'title' => 'Other', 'body' => 'The bodyword is here', 'sort_order' => 1]);

        $this->assertSame(['Titleword here'], $this->titles('Titleword'));
        $this->assertSame(['Plain'], $this->titles('detailword'));
        $this->assertSame(['Plain too'], $this->titles('actionword'));
        $this->assertSame(['Docwordtitle'], $this->titles('Docwordtitle'));
        $this->assertSame(['Other'], $this->titles('bodyword'));
        $this->assertSame([], $this->titles('98765'), 'a reader cannot find a line by what they cannot see');
        $this->assertSame([], $this->titles('98765', $this->owner), 'and the numbers are not searched for anybody');
    }

    public function test_a_result_has_the_shape_the_screen_reads_and_a_line_and_a_document_differ_in_the_right_fields(): void
    {
        $id = $this->release('1.0.0', 'published');
        $this->line($id, ['title' => 'Needle line', 'kind' => 'fixed', 'module_label' => 'HRIT Management', 'detail' => 'A needle in the detail']);
        $this->doc($id, ['slug' => 'needle-guide', 'title' => 'Needle guide', 'module_label' => null, 'body' => 'All about the needle']);

        $results = $this->find('needle')['results'];

        $this->assertSame(['type', 'version', 'title', 'excerpt', 'module_label', 'kind', 'slug'], array_keys($results[0]));
        $this->assertSame(['line', '1.0.0', 'Needle line', 'A needle in the detail', 'HRIT Management', 'fixed', null], array_values($results[0]));
        $this->assertSame(['doc', '1.0.0', 'Needle guide', 'All about the needle', null, null, 'needle-guide'], array_values($results[1]));
        $this->assertSame(['query', 'results', 'truncated'], array_keys($this->find('needle')));
    }

    public function test_results_come_newest_release_first_and_lines_before_documents_inside_a_release(): void
    {
        $old = $this->release('1.9.0', 'published');
        $new = $this->release('1.10.0', 'published');
        $upcoming = $this->release('2.0.0', 'upcoming');
        $this->doc($old, ['slug' => 'old-doc', 'title' => 'Common doc old']);
        $this->line($old, ['title' => 'Common line old']);
        $this->doc($new, ['slug' => 'new-doc', 'title' => 'Common doc new']);
        $this->line($new, ['title' => 'Common line new']);
        $this->line($upcoming, ['title' => 'Common line upcoming']);

        $this->assertSame(
            ['Common line upcoming', 'Common line new', 'Common doc new', 'Common line old', 'Common doc old'],
            $this->titles('Common'),
            '2.0.0 above 1.10.0 above 1.9.0',
        );
    }

    public function test_a_search_can_be_limited_to_one_release(): void
    {
        $one = $this->release('1.0.0', 'published');
        $two = $this->release('1.1.0', 'published');
        $this->line($one, ['title' => 'Shared word one']);
        $this->line($two, ['title' => 'Shared word two']);

        $this->assertSame(['Shared word one'], array_column($this->find('Shared', null, '&version=1.0.0')['results'], 'title'));
        $this->assertSame([], $this->find('Shared', null, '&version=9.9.9')['results'], 'a version nobody has: nothing, and nothing to tell it from one that is hidden');
        $this->releases('GET', '/search?q=Shared&version=abc', $this->reader)->assertStatus(422)->assertJsonPath('errors.version.0', 'That is not a version number');
        $this->assertCount(2, $this->find('Shared', null, '&version=')['results'], 'an empty version is no version');
    }

    public function test_drafts_and_withdrawn_releases_are_searched_for_owners_only(): void
    {
        $this->line($this->release('1.0.0', 'draft'), ['title' => 'Secretword in a draft']);
        $this->line($this->release('1.1.0', 'withdrawn'), ['title' => 'Secretword in a withdrawn release']);
        $this->line($this->release('1.2.0', 'upcoming'), ['title' => 'Secretword in an upcoming release']);

        $this->assertSame(['Secretword in an upcoming release'], $this->titles('Secretword'));
        $this->assertCount(3, $this->titles('Secretword', $this->owner));
        $this->assertSame(['Secretword in a draft'], array_column($this->find('Secretword', $this->owner, '&version=1.0.0')['results'], 'title'));
        $this->assertSame([], $this->find('Secretword', $this->reader, '&version=1.0.0')['results']);
    }

    // ─── how many ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: int, 1: int, 2: bool}> lines, documents, whether the answer is cut short */
    public static function howManyMatch(): array
    {
        return [
            'none' => [0, 0, false],
            'one' => [1, 0, false],
            'twenty lines' => [20, 0, false],
            'twenty one lines' => [21, 0, true],
            'fifty lines' => [50, 0, true],
            'twenty documents' => [0, 20, false],
            'twenty one documents' => [0, 21, true],
            'ten and ten' => [10, 10, false],
            'ten and eleven' => [10, 11, true],
            'thirty and thirty' => [30, 30, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('howManyMatch')]
    public function test_at_most_twenty_results_come_back_and_truncated_says_when_there_were_more(int $lines, int $docs, bool $cut): void
    {
        $id = $this->release('1.0.0', 'published');
        for ($n = 1; $n <= $lines; $n++) {
            $this->line($id, ['title' => "Manyword line {$n}", 'sort_order' => $n]);
        }
        for ($n = 1; $n <= $docs; $n++) {
            $this->doc($id, ['slug' => "doc-{$n}", 'title' => "Manyword doc {$n}", 'sort_order' => $n]);
        }

        $data = $this->find('Manyword');

        $this->assertCount(min(20, $lines + $docs), $data['results']);
        $this->assertSame($cut, $data['truncated']);

        if ($lines + $docs > 0) {
            $types = array_column($data['results'], 'type');
            $this->assertSame(array_merge(array_fill(0, min(20, $lines), 'line'), array_fill(0, max(0, min(20 - $lines, $docs)), 'doc')), $types, 'lines first, documents after them');
        }
    }

    // ─── the excerpt ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_excerpt_is_about_one_line_around_the_match_with_the_markdown_marks_taken_out(): void
    {
        $id = $this->release('1.0.0', 'published');
        $body = "# A heading\n\n- first item with **bold** and [a link](https://example.test/page) and `code`\n- second\n\n" . str_repeat('Filler words go here. ', 30) . 'The needle is right here, in the middle. ' . str_repeat('More filler follows. ', 30);
        $this->doc($id, ['slug' => 'long', 'title' => 'A long page', 'body' => $body]);

        $excerpt = $this->find('needle')['results'][0]['excerpt'];

        $this->assertStringContainsString('needle', $excerpt);
        $this->assertStringStartsWith('…', $excerpt);
        $this->assertStringEndsWith('…', $excerpt);
        $this->assertLessThanOrEqual(2 + 80 + 6 + 80, mb_strlen($excerpt, 'UTF-8'));
        $this->assertDoesNotMatchRegularExpression('/[\n\r\t]/', $excerpt);

        // a match in the title only: the opening of the text, with the marks removed
        $title = $this->find('long page')['results'][0]['excerpt'];
        $this->assertStringStartsWith('A heading first item with bold and a link and code second', $title);
        $this->assertStringNotContainsString('**', $title);
        $this->assertStringNotContainsString('](', $title);
        $this->assertStringNotContainsString('`', $title);
    }

    public function test_a_short_text_is_its_own_excerpt_without_dots(): void
    {
        $id = $this->release('1.0.0', 'published');
        $this->line($id, ['title' => 'Short', 'detail' => 'Needle in a short detail']);

        $this->assertSame('Needle in a short detail', $this->find('needle')['results'][0]['excerpt']);
    }
}
