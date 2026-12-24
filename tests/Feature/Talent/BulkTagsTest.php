<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\BulkRecruitingSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * Tags on many candidates at once, and the list of tags in use (22 Dec 2026, bulk actions on candidates).
 *
 * `changeTags` and `tags` are the real controller methods with a real Sanctum token on in-memory sqlite. SQLite compares text byte by byte, so the case-insensitive rule is NOT
 * handed to the unique index here (on MySQL / MariaDB the column's collation also enforces it): these tests prove the code's own check, which is the one that must hold on every
 * host. The rules (Docs/talent-management/BULK-ACTIONS-CONTRACT.md): a tag is trimmed with inner spaces collapsed, 1..40 characters of letters, digits, space and - _ / & . ;
 * the same tag in other capitals is the same tag; at most 10 per candidate; removing a tag the candidate does not have changes nothing; every candidate is looked up inside the
 * caller's organisation; a candidate is changed all or nothing.
 */
class BulkTagsTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld();

        $this->hr = $this->bwPerson('Hema', 19);
    }

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $extra
     * @return array{0:int, 1:array<string, mixed>}
     */
    private function tag(array $ids, array $add = [], array $remove = [], array $extra = []): array
    {
        return $this->asPerson($this->hr, 'changeTags', ['application_ids' => $ids] + ($add === [] ? [] : ['add' => $add]) + ($remove === [] ? [] : ['remove' => $remove]) + $extra);
    }

    // ── adding ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_tags_are_added_to_every_candidate_asked_for_and_to_nobody_else(): void
    {
        $a = $this->bwApplication();
        $b = $this->bwApplication();
        $other = $this->bwApplication();

        [$status, $json] = $this->tag([$a, $b], ['Java', 'Priority']);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $this->assertSame(['updated' => 2, 'skipped' => []], $json['data']);
        $this->assertSame(['Java', 'Priority'], $this->bwTagsOf($a));
        $this->assertSame(['Java', 'Priority'], $this->bwTagsOf($b));
        $this->assertSame([], $this->bwTagsOf($other));
    }

    public function test_a_tag_is_trimmed_and_its_inner_spaces_collapsed(): void
    {
        $a = $this->bwApplication();

        [$status] = $this->tag([$a], ["  Senior \t  Java   Dev  "]);

        $this->assertSame(200, $status);
        $this->assertSame(['Senior Java Dev'], $this->bwTagsOf($a));
    }

    public function test_the_row_records_the_organisation_and_the_actor_from_the_token_never_from_the_request(): void
    {
        $a = $this->bwApplication();

        $this->tag([$a], ['Java'], [], ['created_by' => 999, 'sub_institute_id' => self::OTHER_ORG]);

        $row = DB::table('talent_application_tags')->first();
        $this->assertSame(self::ORG, (int) $row->sub_institute_id);
        $this->assertSame($this->hr, (int) $row->created_by);
        $this->assertSame($a, (int) $row->application_id);
    }

    public function test_the_characters_that_are_allowed(): void
    {
        $a = $this->bwApplication();
        $allowed = ['R&D', 'front-end', 'a/b', 'node.js', 'under_score', 'Level 2', '2026', 'ગુજરાતી', 'Zoë', str_repeat('x', 40)];

        [$status, $json] = $this->tag([$a], $allowed);

        $this->assertSame(200, $status, $json['message']);
        $this->assertSame($allowed, $this->bwTagsOf($a));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function refusedTags(): array
    {
        return [
            'only spaces'          => ['   ', 'A tag cannot be empty.'],
            'empty'                => ['', 'A tag cannot be empty.'],
            'forty-one characters' => [str_repeat('x', 41), 'The tag "' . str_repeat('x', 40) . '..." is longer than 40 characters.'],
            'angle brackets'       => ['<b>', 'The tag "<b>" can only contain letters, numbers, spaces and - _ / & .'],
            'a hash'               => ['#hot', 'The tag "#hot" can only contain letters, numbers, spaces and - _ / & .'],
            'a comma'              => ['a,b', 'The tag "a,b" can only contain letters, numbers, spaces and - _ / & .'],
            'a semicolon'          => ['a;b', 'The tag "a;b" can only contain letters, numbers, spaces and - _ / & .'],
            'a quote'              => ["it's", 'The tag "it\'s" can only contain letters, numbers, spaces and - _ / & .'],
            'a plus'               => ['C++', 'The tag "C++" can only contain letters, numbers, spaces and - _ / & .'],
            'an emoji'             => ["hot \u{1F525}", "The tag \"hot \u{1F525}\" can only contain letters, numbers, spaces and - _ / & ."],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedTags')]
    public function test_a_tag_that_is_not_allowed_refuses_the_whole_request_with_one_sentence_and_changes_nothing(string $tag, string $message): void
    {
        $a = $this->bwApplication();

        [$status, $json] = $this->tag([$a], ['Fine', $tag]);

        $this->assertSame(422, $status);
        $this->assertSame(0, $json['status']);
        $this->assertSame($message, $json['message']);
        $this->assertSame([], $this->bwTagsOf($a), 'not even the good tag was added');
    }

    public function test_a_tag_of_exactly_forty_characters_is_accepted_and_forty_one_is_not(): void
    {
        $a = $this->bwApplication();

        [$status] = $this->tag([$a], [str_repeat('é', 40)]);
        $this->assertSame(200, $status, 'forty characters, counted as characters and not as bytes');

        [$status] = $this->tag([$a], [str_repeat('é', 41)]);
        $this->assertSame(422, $status);
    }

    // ── one tag, whatever its capitals ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_same_tag_in_other_capitals_is_not_added_a_second_time(): void
    {
        $a = $this->bwApplication();
        $this->tag([$a], ['Java']);

        [$status, $json] = $this->tag([$a], ['java', 'JAVA']);

        $this->assertSame(200, $status);
        $this->assertSame(['updated' => 1, 'skipped' => []], $json['data'], 'already as asked: nothing to do, nothing wrong');
        $this->assertSame(['Java'], $this->bwTagsOf($a), 'the first spelling stays');
    }

    public function test_the_same_tag_twice_in_one_request_is_added_once(): void
    {
        $a = $this->bwApplication();

        [$status] = $this->tag([$a], ['Java', 'JAVA', 'java ']);

        $this->assertSame(200, $status);
        $this->assertSame(['Java'], $this->bwTagsOf($a));
    }

    public function test_two_candidates_may_spell_a_tag_differently_but_one_candidate_never_holds_two_spellings(): void
    {
        $a = $this->bwApplication();
        $b = $this->bwApplication();

        $this->tag([$a], ['Java']);
        $this->tag([$b], ['java']);
        $this->tag([$a, $b], ['JAVA']);

        $this->assertSame(['Java'], $this->bwTagsOf($a));
        $this->assertSame(['java'], $this->bwTagsOf($b));
    }

    // ── the limit of ten ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_candidate_may_hold_ten_tags_and_the_eleventh_is_skipped_with_a_reason(): void
    {
        $full = $this->bwApplication();
        $roomy = $this->bwApplication();
        foreach (range(1, 10) as $i) {
            $this->bwTag($full, 'tag' . $i);
        }

        [$status, $json] = $this->tag([$full, $roomy], ['Eleventh']);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['data']['updated']);
        $this->assertSame(
            [['application_id' => $full, 'reason' => 'A candidate can have at most 10 tags, so nothing was changed for this one.']],
            $json['data']['skipped']
        );
        $this->assertCount(10, $this->bwTagsOf($full));
        $this->assertNotContains('Eleventh', $this->bwTagsOf($full));
        $this->assertSame(['Eleventh'], $this->bwTagsOf($roomy), 'the others are done');
    }

    public function test_a_candidate_is_changed_all_or_nothing_when_only_some_of_the_new_tags_would_fit(): void
    {
        $a = $this->bwApplication();
        foreach (range(1, 9) as $i) {
            $this->bwTag($a, 'tag' . $i);
        }

        [, $json] = $this->tag([$a], ['One more', 'Two more']);

        $this->assertSame(0, $json['data']['updated']);
        $this->assertCount(1, $json['data']['skipped']);
        $this->assertCount(9, $this->bwTagsOf($a), 'neither was added');

        [, $json] = $this->tag([$a], ['One more']);
        $this->assertSame(1, $json['data']['updated']);
        $this->assertCount(10, $this->bwTagsOf($a));
    }

    public function test_removing_one_and_adding_one_fits_a_full_candidate(): void
    {
        $a = $this->bwApplication();
        foreach (range(1, 10) as $i) {
            $this->bwTag($a, 'tag' . $i);
        }

        [, $json] = $this->tag([$a], ['Fresh'], ['tag1']);

        $this->assertSame(['updated' => 1, 'skipped' => []], $json['data']);
        $tags = $this->bwTagsOf($a);
        $this->assertCount(10, $tags);
        $this->assertContains('Fresh', $tags);
        $this->assertNotContains('tag1', $tags);
    }

    public function test_a_skipped_candidate_keeps_what_it_had_even_when_the_request_also_removed_something(): void
    {
        $a = $this->bwApplication();
        foreach (range(1, 10) as $i) {
            $this->bwTag($a, 'tag' . $i);
        }

        // removing one and adding two would leave 11: nothing at all happens to this candidate
        [, $json] = $this->tag([$a], ['A', 'B'], ['tag1']);

        $this->assertSame(0, $json['data']['updated']);
        $this->assertCount(10, $this->bwTagsOf($a));
        $this->assertContains('tag1', $this->bwTagsOf($a));
    }

    public function test_more_than_ten_tags_in_one_request_is_refused(): void
    {
        $a = $this->bwApplication();

        [$status, $json] = $this->tag([$a], array_map(fn ($i) => 'tag' . $i, range(1, 11)));

        $this->assertSame(422, $status);
        $this->assertSame('Add at most 10 tags at a time.', $json['message']);
    }

    // ── removing ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_tag_is_removed_whatever_its_capitals_and_other_tags_stay(): void
    {
        $a = $this->bwApplication();
        $b = $this->bwApplication();
        $this->bwTag($a, 'Java');
        $this->bwTag($a, 'Keep');
        $this->bwTag($b, 'java');

        [$status, $json] = $this->tag([$a, $b], [], ['JAVA']);

        $this->assertSame(200, $status);
        $this->assertSame(['updated' => 2, 'skipped' => []], $json['data']);
        $this->assertSame(['Keep'], $this->bwTagsOf($a));
        $this->assertSame([], $this->bwTagsOf($b));
    }

    public function test_removing_a_tag_the_candidate_does_not_have_is_a_no_op_not_an_error(): void
    {
        $a = $this->bwApplication();
        $this->bwTag($a, 'Keep');

        [$status, $json] = $this->tag([$a], [], ['Never had it']);

        $this->assertSame(200, $status);
        $this->assertSame(['updated' => 1, 'skipped' => []], $json['data']);
        $this->assertSame(['Keep'], $this->bwTagsOf($a));
    }

    public function test_adding_and_removing_in_one_request_work_together(): void
    {
        $a = $this->bwApplication();
        $this->bwTag($a, 'Old');

        $this->tag([$a], ['New'], ['Old']);

        $this->assertSame(['New'], $this->bwTagsOf($a));
    }

    public function test_the_same_tag_cannot_be_added_and_removed_in_one_request(): void
    {
        $a = $this->bwApplication();

        [$status, $json] = $this->tag([$a], ['Java'], ['JAVA']);

        $this->assertSame(422, $status);
        $this->assertSame('The same tag cannot be added and removed in one go.', $json['message']);
    }

    public function test_a_request_that_changes_nothing_is_refused(): void
    {
        $a = $this->bwApplication();

        [$status, $json] = $this->asPerson($this->hr, 'changeTags', ['application_ids' => [$a], 'add' => [], 'remove' => []]);

        $this->assertSame(422, $status);
        $this->assertSame('Choose at least one tag to add or remove.', $json['message']);
    }

    // ── whose candidates ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_candidate_is_skipped_by_id_and_never_tagged_or_untagged(): void
    {
        $mine = $this->bwApplication();
        $theirs = $this->bwApplication([], self::OTHER_ORG);
        $this->bwTag($theirs, 'Theirs', self::OTHER_ORG);

        [$status, $json] = $this->tag([$theirs, $mine, 777777], ['Java'], ['Theirs']);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['data']['updated']);
        $this->assertSame(
            [['application_id' => $theirs, 'reason' => 'Candidate not found.'], ['application_id' => 777777, 'reason' => 'Candidate not found.']],
            $json['data']['skipped']
        );
        $this->assertSame(['Java'], $this->bwTagsOf($mine));
        $this->assertSame(['Theirs'], $this->bwTagsOf($theirs), 'the other organisation keeps its tag and gets no new one');
    }

    public function test_a_deleted_application_is_not_found(): void
    {
        $gone = $this->bwApplication(['deleted_at' => self::NOW]);

        [, $json] = $this->tag([$gone], ['Java']);

        $this->assertSame(0, $json['data']['updated']);
        $this->assertSame([], $this->bwTagsOf($gone));
    }

    public function test_the_same_candidate_named_twice_is_changed_once(): void
    {
        $a = $this->bwApplication();

        [, $json] = $this->tag([$a, $a], ['Java']);

        $this->assertSame(['updated' => 1, 'skipped' => []], $json['data']);
        $this->assertSame(['Java'], $this->bwTagsOf($a));
    }

    // ── a duplicate the database itself refuses ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_tag_the_table_treats_as_a_duplicate_undoes_that_candidate_completely_and_the_others_go_ahead(): void
    {
        // On MySQL the unique index is case- and accent-insensitive, so "Cafe" can collide with "Café" although the code sees two tags. SQLite can be taught a similar
        // collation: here "Node" and "Node." are the same to the index and different to the code.
        DB::connection()->getPdo()->sqliteCreateCollation('NODOT', static fn (string $a, string $b): int => strcmp(rtrim($a, '.'), rtrim($b, '.')));
        DB::statement('CREATE UNIQUE INDEX test_nodot ON talent_application_tags (application_id, tag COLLATE NODOT)');

        $clash = $this->bwApplication();
        $fine = $this->bwApplication();
        $this->bwTag($clash, 'Node');
        $this->bwTag($clash, 'Old');

        [$status, $json] = $this->tag([$clash, $fine], ['Node.'], ['Old']);

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['data']['updated']);
        $this->assertSame(
            [['application_id' => $clash, 'reason' => 'This candidate already has a tag that differs only by capitals or accents, so nothing was changed.']],
            $json['data']['skipped']
        );
        $this->assertSame(['Node', 'Old'], $this->bwTagsOf($clash), 'the removal of "Old" was undone with the rest');
        $this->assertSame(['Node.'], $this->bwTagsOf($fine));
    }

    // ── the request ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_of_candidates_is_checked_like_every_bulk_request(): void
    {
        foreach ([
            'no ids' => [['add' => ['x']], 'Choose at least one candidate.'],
            'an empty list' => [['application_ids' => [], 'add' => ['x']], 'Choose at least one candidate.'],
            'a bad id' => [['application_ids' => ['x'], 'add' => ['x']], 'The list of candidates is not valid.'],
            'tags that are not a list' => [['application_ids' => [1], 'add' => 'x'], 'The tags to add must be a list.'],
            'a tag that is not text' => [['application_ids' => [1], 'add' => [['x']]], 'Each tag must be text.'],
        ] as $label => [$body, $message]) {
            [$status, $json] = $this->asPerson($this->hr, 'changeTags', $body);

            $this->assertSame(422, $status, $label);
            $this->assertSame($message, $json['message'], $label);
        }
    }

    public function test_two_hundred_candidates_are_allowed_and_two_hundred_and_one_are_not(): void
    {
        $ids = [];
        for ($i = 0; $i < 201; $i++) {
            $ids[] = $this->bwApplication();
        }

        [$status, $json] = $this->tag($ids, ['Bulk']);
        $this->assertSame(422, $status);
        $this->assertSame('Choose at most 200 candidates at a time.', $json['message']);
        $this->assertSame(0, $this->bwCount('talent_application_tags'));

        [$status, $json] = $this->tag(array_slice($ids, 0, 200), ['Bulk']);
        $this->assertSame(200, $status);
        $this->assertSame(200, $json['data']['updated']);
        $this->assertSame(200, $this->bwCount('talent_application_tags'));
    }

    public function test_without_a_token_nothing_happens(): void
    {
        $a = $this->bwApplication();

        [$status] = $this->asPerson(null, 'changeTags', ['application_ids' => [$a], 'add' => ['Java']]);

        $this->assertSame(401, $status);
        $this->assertSame(0, $this->bwCount('talent_application_tags'));
    }

    public function test_before_the_database_update_both_tag_endpoints_answer_409(): void
    {
        Schema::dropIfExists('talent_application_tags');
        BulkRecruitingSchema::forget();
        $a = $this->bwApplication();

        [$status, $json] = $this->tag([$a], ['Java']);
        $this->assertSame(409, $status);
        $this->assertSame('This needs a database update that has not been applied yet.', $json['message']);

        [$status, $json] = $this->asPerson($this->hr, 'tags');
        $this->assertSame(409, $status);
        $this->assertSame(0, $json['status']);
    }

    // ── the list of tags in use ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_tags_in_use_are_counted_per_tag_most_used_first_for_this_organisation_only(): void
    {
        $a = $this->bwApplication();
        $b = $this->bwApplication();
        $c = $this->bwApplication();
        $theirs = $this->bwApplication([], self::OTHER_ORG);
        foreach ([$a, $b, $c] as $id) {
            $this->bwTag($id, 'Java');
        }
        $this->bwTag($a, 'Zed');
        $this->bwTag($b, 'Alpha');
        $this->bwTag($c, 'Alpha');
        $this->bwTag($a, 'Single');
        // another organisation's tags are neither listed nor counted, even for the same words
        $this->bwTag($theirs, 'Java', self::OTHER_ORG);
        $this->bwTag($theirs, 'Theirs only', self::OTHER_ORG);

        [$status, $json] = $this->asPerson($this->hr, 'tags');

        $this->assertSame(200, $status);
        $this->assertSame(
            [['tag' => 'Java', 'count' => 3], ['tag' => 'Alpha', 'count' => 2], ['tag' => 'Single', 'count' => 1], ['tag' => 'Zed', 'count' => 1]],
            $json['data']
        );
    }

    public function test_one_tag_in_different_capitals_on_different_candidates_is_counted_once(): void
    {
        $a = $this->bwApplication();
        $b = $this->bwApplication();
        $this->bwTag($a, 'java');
        $this->bwTag($b, 'Java');

        [, $json] = $this->asPerson($this->hr, 'tags');

        $this->assertSame([['tag' => 'Java', 'count' => 2]], $json['data']);
    }

    public function test_tags_of_a_deleted_application_are_not_counted_and_an_empty_organisation_has_an_empty_list(): void
    {
        $gone = $this->bwApplication(['deleted_at' => self::NOW]);
        $this->bwTag($gone, 'Ghost');

        [$status, $json] = $this->asPerson($this->hr, 'tags');

        $this->assertSame(200, $status);
        $this->assertSame([], $json['data']);
    }
}
