<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\OfferLetterMarkup;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsOfferTemplateWorld;
use Tests\TestCase;

/**
 * Administration > Templates, the endpoints (22 Dec 2026, Offer templates): list, details to insert, show, preview, create, edit, archive, restore.
 *
 * The controller is called as a person with a real Sanctum token, on in-memory sqlite, with the tables built the way SHOW COLUMNS showed them (no deleted_at, no version
 * column). What the route middleware does with each role is in OfferTemplateRouteSecurityTest; here the roles are not asked, the organisations are.
 */
class OfferTemplateEndpointsTest extends TestCase
{
    use BuildsOfferTemplateWorld;

    private int $hr;

    private int $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOfferTemplateWorld();

        $this->hr = $this->otPerson('Hema', 19);
        $this->stranger = $this->otPerson('Omar', 19, self::OTHER_ORG);
    }

    protected function tearDown(): void
    {
        $this->tearDownOfferTemplateWorld();
        parent::tearDown();
    }

    /** Creates a template through the endpoint and returns its data. @param array<string, mixed> $body @return array<string, mixed> */
    private function create(array $body, ?int $as = null): array
    {
        [$status, $json] = $this->asPerson($as ?? $this->hr, 'store', 'POST', $body);
        $this->assertSame(201, $status, json_encode($json));

        return $json['data'];
    }

    // ── placeholders ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_placeholders_lists_every_detail_with_its_token_label_and_sample(): void
    {
        [$status, $json] = $this->asPerson($this->hr, 'placeholders');

        $this->assertSame(200, $status);
        $this->assertSame(1, $json['status']);
        $this->assertCount(count(OfferLetterMarkup::PLACEHOLDERS), $json['data']);
        $this->assertSame(['key' => 'candidate_name', 'token' => '{candidate_name}', 'label' => 'Candidate name', 'sample' => 'Priya Sharma'], $json['data'][0]);
        foreach ($json['data'] as $row) {
            $this->assertSame(['key', 'token', 'label', 'sample'], array_keys($row));
            $this->assertSame('{' . $row['key'] . '}', $row['token']);
        }
    }

    // ── create ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_creating_a_template_stores_safe_html_and_returns_the_text_back(): void
    {
        $body = "Dear {candidate_name},\n\nWe are **pleased** to offer you _{position}_.\n\n- one\n- two";

        [$status, $json] = $this->asPerson($this->hr, 'store', 'POST', ['title' => '  Standard offer  ', 'body' => $body, 'sort_order' => 3]);

        $this->assertSame(201, $status);
        $this->assertSame(1, $json['status']);
        $data = $json['data'];
        $this->assertSame(['id', 'title', 'body', 'status', 'sort_order', 'updated_at'], array_keys($data));
        $this->assertSame('Standard offer', $data['title'], 'the title is trimmed');
        $this->assertSame($body, $data['body']);
        $this->assertSame('active', $data['status']);
        $this->assertSame(3, $data['sort_order']);

        $row = (array) DB::table('talent_offer_templates')->find($data['id']);
        $this->assertSame(self::ORG, (int) $row['sub_institute_id'], 'the organisation of the token');
        $this->assertSame('offer_letter', $row['module_name']);
        $this->assertSame(1, (int) $row['status']);
        $this->assertSame($this->hr, (int) $row['created_by']);
        $this->assertSame('<p>Dear {candidate_name},</p><p>We are <strong>pleased</strong> to offer you <em>{position}</em>.</p><ul><li>one</li><li>two</li></ul>', $row['html_content']);
    }

    public function test_created_by_and_the_organisation_come_from_the_token_never_from_the_request(): void
    {
        $data = $this->create([
            'title' => 'Forged', 'body' => 'Hello', 'created_by' => $this->stranger, 'user_id' => $this->stranger, 'sub_institute_id' => self::OTHER_ORG,
            'status' => 0, 'id' => 9999, 'module_name' => 'something_else', 'html_content' => '<script>alert(1)</script>',
        ]);

        $row = (array) DB::table('talent_offer_templates')->find($data['id']);
        $this->assertSame($this->hr, (int) $row['created_by']);
        $this->assertSame(self::ORG, (int) $row['sub_institute_id']);
        $this->assertSame(1, (int) $row['status']);
        $this->assertSame('offer_letter', $row['module_name']);
        $this->assertSame('<p>Hello</p>', $row['html_content'], 'the author never submits html');
        $this->assertNotSame(9999, (int) $row['id']);
        $this->assertSame(1, DB::table('talent_offer_templates')->count());
    }

    public function test_the_body_is_text_so_html_in_it_is_stored_escaped(): void
    {
        $data = $this->create(['title' => 'Hostile', 'body' => "<script>alert(1)</script>\n\n<img src=http://evil.example/x onerror=alert(2)>"]);

        $html = DB::table('talent_offer_templates')->where('id', $data['id'])->value('html_content');
        $this->assertSame('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p><p>&lt;img src=http://evil.example/x onerror=alert(2)&gt;</p>', $html);
        $this->assertSame("<script>alert(1)</script>\n\n<img src=http://evil.example/x onerror=alert(2)>", $data['body'], 'and the editor gets exactly what was typed');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badCreates(): array
    {
        return [
            'no title'                    => [['body' => 'x'], 'Give the template a title.'],
            'a blank title'               => [['title' => "  \t ", 'body' => 'x'], 'Give the template a title.'],
            'a title that is a list'      => [['title' => ['a'], 'body' => 'x'], 'Give the template a title.'],
            'a title over 191'            => [['title' => str_repeat('t', 192), 'body' => 'x'], 'The title is too long (the limit is 191 characters).'],
            'no body'                     => [['title' => 'T'], 'Write the letter text.'],
            'a blank body'                => [['title' => 'T', 'body' => "  \n\n "], 'Write the letter text.'],
            'a body that is a list'       => [['title' => 'T', 'body' => ['x']], 'Write the letter text.'],
            'a body over 20000'           => [['title' => 'T', 'body' => str_repeat('b', 20001)], 'The letter text is too long (the limit is 20,000 characters).'],
            'a sort order that is text'   => [['title' => 'T', 'body' => 'x', 'sort_order' => 'first'], 'The order must be a whole number.'],
            'a negative sort order'       => [['title' => 'T', 'body' => 'x', 'sort_order' => -1], 'The order must be between 0 and 9999.'],
            'an unknown detail'           => [['title' => 'T', 'body' => 'Dear {candidate_name} {nope} {nope} {also_nope}'], 'These details are not recognised: {nope}, {also_nope}. Choose them from "Insert a detail".'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badCreates')]
    public function test_a_bad_create_is_a_422_with_the_first_message_and_writes_nothing(array $body, string $message): void
    {
        [$status, $json] = $this->asPerson($this->hr, 'store', 'POST', $body);

        $this->assertSame(422, $status);
        $this->assertSame(0, $json['status']);
        $this->assertSame($message, $json['message']);
        $this->assertSame(0, DB::table('talent_offer_templates')->count());
    }

    public function test_the_refusal_for_an_unknown_detail_lists_them(): void
    {
        [, $json] = $this->asPerson($this->hr, 'store', 'POST', ['title' => 'T', 'body' => '{nope} {Candidate_Name} {candidate_name}']);

        $this->assertSame(['nope', 'Candidate_Name'], $json['unknown_placeholders']);
    }

    public function test_a_title_is_unique_in_the_organisation_ignoring_case_archived_ones_included(): void
    {
        $this->create(['title' => 'Offer Letter', 'body' => 'a']);
        $archived = $this->create(['title' => 'Old Wording', 'body' => 'b']);
        $this->asPerson($this->hr, 'archive', 'POST', [], $archived['id']);

        foreach (['Offer Letter', 'offer letter', 'OFFER LETTER', '  Offer Letter  ', 'old wording'] as $title) {
            [$status, $json] = $this->asPerson($this->hr, 'store', 'POST', ['title' => $title, 'body' => 'x']);
            $this->assertSame(422, $status, $title);
            $this->assertSame('Another template already has this title.', $json['message'], $title);
        }
        $this->assertSame(2, DB::table('talent_offer_templates')->count());

        // another organisation may use the same title
        $this->create(['title' => 'Offer Letter', 'body' => 'theirs'], $this->stranger);
        $this->assertSame(3, DB::table('talent_offer_templates')->count());
    }

    // ── list ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_has_the_contract_shape_active_first_and_only_this_organisations_templates(): void
    {
        $author = $this->otPerson('Asha', 20);
        $b = $this->otTemplate(['title' => 'Beta', 'sort_order' => 1, 'created_by' => $author]);
        $a = $this->otTemplate(['title' => 'alpha', 'sort_order' => 1, 'created_by' => $author]);
        $first = $this->otTemplate(['title' => 'Zulu', 'sort_order' => 0]);
        $old = $this->otTemplate(['title' => 'Aardvark', 'sort_order' => 0, 'status' => 0]);
        $unset = $this->otTemplate(['title' => 'Unset', 'sort_order' => null, 'status' => null, 'created_by' => $this->stranger]);
        $theirs = $this->otTemplate(['title' => 'THEIRS'], self::OTHER_ORG);

        // offers that chose a template: counted per template, in this organisation only
        foreach ([[$a, self::ORG], [$a, self::ORG], [$b, self::ORG], [$a, self::OTHER_ORG], [null, self::ORG]] as [$template, $tenant]) {
            $this->otOffer(['template_id' => $template === null ? null : (string) $template], $tenant);
        }

        [$status, $json] = $this->asPerson($this->hr, 'index');

        $this->assertSame(200, $status);
        $this->assertSame(['Zulu', 'alpha', 'Beta', 'Aardvark', 'Unset'], array_column($json['data'], 'title'), 'active first, then by order, then title (any case); archived after');
        $this->assertNotContains($theirs, array_column($json['data'], 'id'));

        $byTitle = array_column($json['data'], null, 'title');
        $this->assertSame(['id', 'title', 'status', 'sort_order', 'used_by_offers', 'updated_at', 'created_by_name'], array_keys($byTitle['alpha']));
        $this->assertSame(['active', 'active', 'active', 'archived', 'archived'], array_column($json['data'], 'status'));
        $this->assertSame(2, $byTitle['alpha']['used_by_offers'], 'the offer of the other organisation is not counted');
        $this->assertSame(1, $byTitle['Beta']['used_by_offers']);
        $this->assertSame(0, $byTitle['Zulu']['used_by_offers']);
        $this->assertSame('Asha Tester', $byTitle['alpha']['created_by_name']);
        $this->assertNull($byTitle['Zulu']['created_by_name']);
        $this->assertNull($byTitle['Unset']['created_by_name'], 'an author from another organisation is not named');
        $this->assertSame(0, $byTitle['Unset']['sort_order']);
        $this->assertSame($first, $byTitle['Zulu']['id']);
        $this->assertSame($old, $byTitle['Aardvark']['id']);
        $this->assertSame($unset, $byTitle['Unset']['id']);
    }

    public function test_an_organisation_with_no_templates_gets_an_empty_list(): void
    {
        [$status, $json] = $this->asPerson($this->hr, 'index');

        $this->assertSame(200, $status);
        $this->assertSame([], $json['data']);
    }

    // ── show ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_show_returns_the_text_not_the_html(): void
    {
        $id = $this->otTemplate(['title' => 'Seen', 'html_content' => '<p>Dear {candidate_name},</p><ul><li>a</li></ul>', 'sort_order' => 4]);

        [$status, $json] = $this->asPerson($this->hr, 'show', 'GET', [], $id);

        $this->assertSame(200, $status);
        $this->assertSame(['id' => $id, 'title' => 'Seen', 'body' => "Dear {candidate_name},\n\n- a", 'status' => 'active', 'sort_order' => 4, 'updated_at' => self::NOW], $json['data']);
    }

    public function test_show_strips_anything_outside_the_subset_that_a_row_might_hold(): void
    {
        $id = $this->otTemplate(['html_content' => '<p>ok</p><script>alert(1)</script><img src=x onerror=alert(2)>']);

        [, $json] = $this->asPerson($this->hr, 'show', 'GET', [], $id);

        $this->assertSame('ok', $json['data']['body']);
    }

    public function test_another_organisations_template_is_a_404_not_a_403_on_show_update_archive_and_restore(): void
    {
        $theirs = $this->otTemplate(['title' => 'THEIRS', 'html_content' => '<p>secret</p>', 'status' => 1], self::OTHER_ORG);
        $before = (array) DB::table('talent_offer_templates')->find($theirs);

        foreach ([
            ['show', 'GET', []],
            ['update', 'PUT', ['title' => 'Hijacked', 'body' => 'taken over']],
            ['archive', 'POST', []],
            ['restore', 'POST', []],
        ] as [$method, $verb, $body]) {
            [$status, $json] = $this->asPerson($this->hr, $method, $verb, $body, $theirs);

            $this->assertSame(404, $status, $method);
            $this->assertSame(['status' => 0, 'message' => 'Template not found'], $json, $method);
        }

        $this->assertSame($before, (array) DB::table('talent_offer_templates')->find($theirs), 'nothing of theirs changed');
    }

    public function test_a_missing_id_is_also_a_404(): void
    {
        foreach (['show', 'archive', 'restore'] as $method) {
            [$status] = $this->asPerson($this->hr, $method, $method === 'show' ? 'GET' : 'POST', [], 424242);
            $this->assertSame(404, $status, $method);
        }
        [$status] = $this->asPerson($this->hr, 'update', 'PUT', ['title' => 'x'], 424242);
        $this->assertSame(404, $status);
    }

    // ── update ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_update_changes_only_what_is_sent_and_keeps_the_author(): void
    {
        $author = $this->otPerson('Asha', 20);
        $id = $this->otTemplate(['title' => 'First', 'html_content' => '<p>Old</p>', 'sort_order' => 2, 'created_by' => $author, 'updated_at' => '2026-12-01 09:00:00']);

        [$status, $json] = $this->asPerson($this->hr, 'update', 'PUT', ['body' => "New **text** for {candidate_name}", 'created_by' => $this->stranger], $id);

        $this->assertSame(200, $status);
        $this->assertSame('First', $json['data']['title']);
        $this->assertSame('New **text** for {candidate_name}', $json['data']['body']);
        $this->assertSame(2, $json['data']['sort_order']);
        $this->assertSame(self::NOW, $json['data']['updated_at'], 'the change date moves');

        $row = (array) DB::table('talent_offer_templates')->find($id);
        $this->assertSame('<p>New <strong>text</strong> for {candidate_name}</p>', $row['html_content']);
        $this->assertSame($author, (int) $row['created_by'], 'the author is who made it, whoever edits');
        $this->assertSame(self::ORG, (int) $row['sub_institute_id']);
    }

    public function test_update_can_rename_reorder_and_does_nothing_when_nothing_is_sent(): void
    {
        $id = $this->otTemplate(['title' => 'First', 'sort_order' => 2, 'updated_at' => '2026-12-01 09:00:00']);

        [, $json] = $this->asPerson($this->hr, 'update', 'PUT', [], $id);
        $this->assertSame('2026-12-01 09:00:00', $json['data']['updated_at'], 'an empty edit does not touch the row');

        [, $json] = $this->asPerson($this->hr, 'update', 'PUT', ['title' => ' Renamed ', 'sort_order' => '7'], $id);
        $this->assertSame('Renamed', $json['data']['title']);
        $this->assertSame(7, $json['data']['sort_order']);
    }

    public function test_renaming_to_another_templates_title_is_a_422_but_keeping_its_own_is_not(): void
    {
        $this->create(['title' => 'Taken', 'body' => 'a']);
        $mine = $this->create(['title' => 'Mine', 'body' => 'b']);

        [$status, $json] = $this->asPerson($this->hr, 'update', 'PUT', ['title' => 'TAKEN'], $mine['id']);
        $this->assertSame(422, $status);
        $this->assertSame('Another template already has this title.', $json['message']);

        [$status] = $this->asPerson($this->hr, 'update', 'PUT', ['title' => 'MINE', 'body' => 'changed'], $mine['id']);
        $this->assertSame(200, $status, 'its own title, in another case');
        $this->assertSame('MINE', DB::table('talent_offer_templates')->where('id', $mine['id'])->value('title'));
    }

    public function test_a_bad_update_is_a_422_and_writes_nothing(): void
    {
        $id = $this->otTemplate(['title' => 'Keep', 'html_content' => '<p>Keep</p>']);
        $before = (array) DB::table('talent_offer_templates')->find($id);

        foreach ([
            [['title' => ''], 'Give the template a title.'],
            [['title' => null], 'Give the template a title.'],
            [['body' => ''], 'Write the letter text.'],
            [['body' => 'x {nope}'], 'These details are not recognised: {nope}. Choose them from "Insert a detail".'],
            [['body' => str_repeat('b', 20001)], 'The letter text is too long (the limit is 20,000 characters).'],
            [['sort_order' => 12345], 'The order must be between 0 and 9999.'],
        ] as [$body, $message]) {
            [$status, $json] = $this->asPerson($this->hr, 'update', 'PUT', $body, $id);

            $this->assertSame(422, $status, json_encode($body));
            $this->assertSame($message, $json['message']);
        }

        $this->assertSame($before, (array) DB::table('talent_offer_templates')->find($id));
    }

    // ── archive / restore ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_archive_and_restore_are_idempotent_and_return_the_show_shape(): void
    {
        $id = $this->otTemplate(['title' => 'Cycle', 'html_content' => '<p>Text</p>']);

        [$status, $json] = $this->asPerson($this->hr, 'archive', 'POST', [], $id);
        $this->assertSame(200, $status);
        $this->assertSame(['id', 'title', 'body', 'status', 'sort_order', 'updated_at'], array_keys($json['data']));
        $this->assertSame('archived', $json['data']['status']);
        $this->assertSame(0, (int) DB::table('talent_offer_templates')->where('id', $id)->value('status'));

        DB::table('talent_offer_templates')->where('id', $id)->update(['updated_at' => '2026-12-02 00:00:00']);
        [$status, $json] = $this->asPerson($this->hr, 'archive', 'POST', [], $id);
        $this->assertSame(200, $status, 'archiving an archived template is fine');
        $this->assertSame('2026-12-02 00:00:00', $json['data']['updated_at'], 'and changes nothing');

        [$status, $json] = $this->asPerson($this->hr, 'restore', 'POST', [], $id);
        $this->assertSame(200, $status);
        $this->assertSame('active', $json['data']['status']);
        $this->assertSame(1, (int) DB::table('talent_offer_templates')->where('id', $id)->value('status'));

        [$status, $json] = $this->asPerson($this->hr, 'restore', 'POST', [], $id);
        $this->assertSame(200, $status);
        $this->assertSame('active', $json['data']['status']);
    }

    public function test_archiving_deletes_nothing_and_an_offer_that_chose_the_template_keeps_it(): void
    {
        $id = $this->otTemplate(['title' => 'Used']);
        $offer = $this->otOffer(['template_id' => (string) $id]);

        $this->asPerson($this->hr, 'archive', 'POST', [], $id);

        $this->assertSame(1, DB::table('talent_offer_templates')->count());
        $this->assertSame((string) $id, DB::table('talent_offers')->where('id', $offer->id)->value('template_id'));
        [, $json] = $this->asPerson($this->hr, 'index');
        $this->assertSame(1, $json['data'][0]['used_by_offers']);
        $this->assertSame('archived', $json['data'][0]['status']);
    }

    public function test_there_is_no_delete_endpoint(): void
    {
        $this->assertFalse(method_exists(\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'destroy'));
        $this->assertFalse(method_exists(\App\Http\Controllers\Api\Talent\OfferTemplateController::class, 'delete'));
    }

    // ── preview ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_preview_returns_the_whole_letter_and_the_unknown_details_and_writes_nothing(): void
    {
        [$status, $json] = $this->asPerson($this->hr, 'preview', 'POST', ['body' => "Dear {candidate_name},\n\nYour start is {start_date}. {oops}"]);

        $this->assertSame(200, $status);
        $this->assertSame(['html', 'unknown_placeholders'], array_keys($json['data']));
        $this->assertSame(['oops'], $json['data']['unknown_placeholders']);
        $this->assertStringContainsString('Dear Priya Sharma,', $json['data']['html']);
        $this->assertStringContainsString('Your start is February 01, 2027. {oops}', $json['data']['html']);
        $this->assertStringContainsString('<html', $json['data']['html']);
        $this->assertSame(0, DB::table('talent_offer_templates')->count());
    }

    public function test_preview_of_hostile_text_is_inert_and_a_bad_body_is_a_422(): void
    {
        [, $json] = $this->asPerson($this->hr, 'preview', 'POST', ['body' => '<script>alert(1)</script>']);
        $this->assertStringNotContainsString('<script', $json['data']['html']);

        foreach ([[[], 'Write the letter text first.'], [['body' => ''], 'Write the letter text first.'], [['body' => " \n "], 'Write the letter text first.'], [['body' => ['x']], 'Write the letter text first.'], [['body' => str_repeat('b', 20001)], 'The letter text is too long (the limit is 20,000 characters).']] as [$body, $message]) {
            [$status, $json] = $this->asPerson($this->hr, 'preview', 'POST', $body);
            $this->assertSame(422, $status, json_encode($body));
            $this->assertSame($message, $json['message']);
        }
    }

    // ── identity ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_no_token_is_a_401_on_every_method(): void
    {
        $id = $this->otTemplate();

        foreach ([['index', 'GET', []], ['placeholders', 'GET', []], ['preview', 'POST', ['body' => 'x']], ['store', 'POST', ['title' => 'T', 'body' => 'x']]] as [$method, $verb, $body]) {
            [$status, $json] = $this->asPerson(null, $method, $verb, $body);
            $this->assertSame(401, $status, $method);
            $this->assertSame(0, $json['status']);
        }
        foreach ([['show', 'GET'], ['update', 'PUT'], ['archive', 'POST'], ['restore', 'POST']] as [$method, $verb]) {
            [$status] = $this->asPerson(null, $method, $verb, ['title' => 'x'], $id);
            $this->assertSame(401, $status, $method);
        }
    }

    public function test_the_organisation_in_the_request_is_ignored(): void
    {
        $mine = $this->otTemplate(['title' => 'Mine']);
        $theirs = $this->otTemplate(['title' => 'THEIRS'], self::OTHER_ORG);

        [, $json] = $this->asPerson($this->hr, 'index', 'GET', ['sub_institute_id' => self::OTHER_ORG]);
        $this->assertSame([$mine], array_column($json['data'], 'id'));

        [$status] = $this->asPerson($this->hr, 'show', 'GET', ['sub_institute_id' => self::OTHER_ORG], $theirs);
        $this->assertSame(404, $status);
    }
}
