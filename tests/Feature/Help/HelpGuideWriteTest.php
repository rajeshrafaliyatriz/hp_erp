<?php

namespace Tests\Feature\Help;

use App\Models\Help\HelpGuideEntry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Who may place, change and take off a guide (contract 4.4). EXPECTED, written before the assertions:
 *
 *   POST /entries (add)         own organisation's PDF document, a module the organisation has, a place under it, a real required screen, a known kind.
 *                               The SERVER sets the scope: platform in the master organisation, tenant everywhere else; a client's `scope` is ignored.
 *   refused 404                 a document of another organisation, a deleted one, one the person may not read (somebody else's private document)
 *   refused 422                 not a PDF; a module that is not in the menu, is hidden, or is another organisation's (Support for organisation 1); a place outside the module;
 *                               a required screen that no menu row has; an unknown kind or status; a summary of 256 characters; a negative order; no module, no kind
 *   refused 409                 the same document in the same module and place a second time (also for "the whole module", where a database sees two NULLs as different)
 *   a placement that was taken off and is placed again is the SAME row, brought back
 *   PUT /entries/{id} (edit)    the fields of the contract except the document; another organisation's entry is 404; the same checks as above on what changed; a clash is 409
 *   DELETE /entries/{id} (delete)   the placement goes; the DOCUMENT stays in the library; another organisation's entry is 404
 *   rights                      a person who holds view only is 403 on all three; add does not give edit, edit does not give delete
 */
class HelpGuideWriteTest extends TestCase
{
    use BuildsHelpGuideWorld;

    /** @var array{id: int, profile: int, org: int, h: array<string, string>} */
    private array $adminA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHelpGuideWorld();
        $this->adminA = $this->person(self::ORG_A, 'administrator', ['view', 'add', 'edit', 'delete']);
    }

    protected function tearDown(): void
    {
        $this->tearDownHelpGuideWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $body */
    private function place(int $document, array $body = [], ?array $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->help('POST', '/entries', $as ?? $this->adminA, $body + ['document_id' => $document, 'module_link' => self::TASKS, 'content_type' => 'task']);
    }

    public function test_an_administrator_places_a_document_of_their_own_organisation_and_the_server_sets_the_scope(): void
    {
        $document = $this->guideDocument(self::ORG_A, 'Create a task');

        $res = $this->place($document, ['place_link' => self::MY_TASKS, 'summary' => 'Create and assign a task', 'sort_order' => 3, 'scope' => 'platform', 'sub_institute_id' => self::MASTER, 'status' => 'published'])
            ->assertStatus(201)->assertJsonPath('success', true);

        $data = $res->json('data');
        $this->assertSame(
            ['id', 'document_id', 'title', 'summary', 'module_link', 'module_name', 'place_link', 'place_name', 'content_type', 'content_type_label', 'scope', 'status', 'sort_order',
                'required_link', 'version', 'size', 'updated_at', 'verified_commit', 'can_edit'],
            array_keys($data)
        );
        $this->assertSame(['tenant', 'published', 'Task Management', 'My Tasks', 3, true], [$data['scope'], $data['status'], $data['module_name'], $data['place_name'], $data['sort_order'], $data['can_edit']], 'the client\'s scope and organisation are ignored');

        $row = DB::table('help_guide_entries')->where('id', $data['id'])->first();
        $this->assertSame([self::ORG_A, $this->adminA['id'], $this->adminA['id'], $document], [(int) $row->sub_institute_id, (int) $row->created_by, (int) $row->updated_by, (int) $row->document_id]);
    }

    public function test_in_the_master_organisation_the_scope_is_platform_and_a_new_placement_is_a_draft_until_it_is_published(): void
    {
        $master = $this->person(self::MASTER, 'administrator', ['view', 'add', 'edit', 'delete']);
        $document = $this->guideDocument(self::MASTER, 'Start here: tasks');

        $created = $this->place($document, ['content_type' => 'start_here'], $master)->assertStatus(201)->json('data');
        $this->assertSame(['platform', 'draft'], [$created['scope'], $created['status']]);

        $employeeElsewhere = $this->person(self::ORG_B, 'employee', ['view']);
        $this->assertSame([], $this->titles($this->help('GET', '', $employeeElsewhere)->json('data.entries')), 'a draft is nobody else\'s');

        $this->help('PUT', "/entries/{$created['id']}", $master, ['status' => 'published'])->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertSame(['Start here: tasks'], $this->titles($this->help('GET', '', $employeeElsewhere)->json('data.entries')), 'published, and every organisation reads it');
    }

    public function test_a_document_the_person_may_not_place_is_not_found(): void
    {
        $other = $this->guideDocument(self::ORG_B, 'Org B guide');
        $deleted = $this->guideDocument(self::ORG_A, 'Gone', ['deleted_at' => now()]);
        $author = $this->person(self::ORG_A, 'employee', ['view', 'add']);
        $private = $this->guideDocument(self::ORG_A, 'Somebody\'s private notes', ['visibility' => 'private', 'owner_id' => $this->adminA['id']]);

        foreach ([$other, $deleted, 999999] as $document) {
            $this->place($document)->assertNotFound();
        }
        $this->place($private, [], $author)->assertNotFound();
        $this->place($private)->assertStatus(201);   // the administrator is an HR role and may read it
        $this->assertSame(1, DB::table('help_guide_entries')->count(), 'nothing was written by the refusals');
    }

    public function test_only_a_pdf_can_be_a_guide(): void
    {
        $docx = $this->guideDocument(self::ORG_A, 'A word file', ['mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);

        $this->place($docx)->assertStatus(422)->assertJsonPath('message', 'A help guide must be a PDF.');
        $this->assertSame(0, DB::table('help_guide_entries')->count());
    }

    public function test_the_module_the_place_and_the_required_screen_must_be_real_and_the_organisations_own(): void
    {
        $document = $this->guideDocument(self::ORG_A, 'A guide');

        $this->place($document, ['module_link' => '/module/nope'])->assertStatus(422);
        $this->place($document, ['module_link' => '/module/old'])->assertStatus(422);            // a hidden module (status 0)
        $this->place($document, ['module_link' => self::SUPPORT])->assertStatus(422);            // Support is organisation 6's
        $this->place($document, ['place_link' => self::RECRUITMENT])->assertStatus(422);         // a screen of another module
        $this->place($document, ['place_link' => '/elsewhere/entirely'])->assertStatus(422);
        $this->place($document, ['place_link' => '/module/task-management-extra/x'])->assertStatus(422);   // a string prefix is not a path prefix
        $this->place($document, ['required_link' => '/module/a-screen-nobody-made'])->assertStatus(422);
        $this->assertSame(0, DB::table('help_guide_entries')->count());

        // and what is real is accepted: a screen under the module by the menu tree, a hidden screen of it, a link that begins with the module's, the pseudo-modules, a real required screen
        $this->place($document, ['place_link' => self::MY_TASKS])->assertStatus(201);
        $this->place($document, ['place_link' => self::TASKS . '/hidden'])->assertStatus(201);
        $this->place($document, ['place_link' => self::TASKS . '/something-new'])->assertStatus(201);
        $this->place($document, ['module_link' => '/platform-services', 'place_link' => '/platform-services/communication'])->assertStatus(201);
        $this->place($document, ['module_link' => '/documents'])->assertStatus(201);
        $this->place($document, ['module_link' => '/module/hrit-solutions', 'place_link' => self::PAYROLL, 'required_link' => self::PAYROLL])->assertStatus(201);
        $this->assertSame(6, DB::table('help_guide_entries')->count());
    }

    public function test_the_fields_are_validated_in_plain_words(): void
    {
        $document = $this->guideDocument(self::ORG_A, 'A guide');

        $this->place($document, ['content_type' => 'banana'])->assertStatus(422);
        $this->place($document, ['status' => 'archived'])->assertStatus(422)->assertJsonPath('message', 'The status must be draft or published.');
        $this->place($document, ['summary' => str_repeat('x', 256)])->assertStatus(422);
        $this->place($document, ['sort_order' => -1])->assertStatus(422);
        $this->place($document, ['sort_order' => 'soon'])->assertStatus(422);
        $this->help('POST', '/entries', $this->adminA, ['document_id' => $document, 'content_type' => 'task'])->assertStatus(422)->assertJsonPath('message', 'Choose the module this guide belongs to.');
        $this->help('POST', '/entries', $this->adminA, ['document_id' => $document, 'module_link' => self::TASKS])->assertStatus(422)->assertJsonPath('message', 'Choose what kind of guide this is.');
        $this->help('POST', '/entries', $this->adminA, ['module_link' => self::TASKS, 'content_type' => 'task'])->assertStatus(422);
        $this->assertSame(0, DB::table('help_guide_entries')->count());
    }

    public function test_the_same_placement_twice_is_a_conflict_and_a_placement_taken_off_comes_back_as_the_same_row(): void
    {
        $document = $this->guideDocument(self::ORG_A, 'A guide');

        $first = $this->place($document)->assertStatus(201)->json('data.id');
        $this->place($document)->assertStatus(409);                                                       // whole module twice: two NULLs a database would call different
        $this->place($document, ['place_link' => self::MY_TASKS])->assertStatus(201);                    // another place is another placement
        $this->place($document, ['place_link' => self::MY_TASKS])->assertStatus(409);
        $this->assertSame(2, DB::table('help_guide_entries')->count());

        $this->help('DELETE', "/entries/{$first}", $this->adminA)->assertOk();
        $this->assertSame(1, DB::table('help_guide_entries')->whereNull('deleted_at')->count());

        $again = $this->place($document, ['summary' => 'Back again'])->assertStatus(201)->json('data');
        $this->assertSame([$first, 'Back again'], [$again['id'], $again['summary']], 'the unique key spans deleted rows, so the same row comes back');
        $this->assertSame(2, DB::table('help_guide_entries')->count());
        $this->assertNull(DB::table('help_guide_entries')->where('id', $first)->value('deleted_at'));
    }

    public function test_changing_a_placement_checks_what_changed_and_never_moves_it_to_another_document(): void
    {
        $document = $this->guideDocument(self::ORG_A, 'A guide');
        $other = $this->guideDocument(self::ORG_A, 'Another guide');
        $id = (int) $this->place($document, ['summary' => 'Before'])->json('data.id');
        $this->place($document, ['place_link' => self::MY_TASKS]);

        $changed = $this->help('PUT', "/entries/{$id}", $this->adminA, ['summary' => 'After', 'sort_order' => 7, 'content_type' => 'reference', 'status' => 'published', 'required_link' => self::PAYROLL])->assertOk()->json('data');
        $this->assertSame(['After', 7, 'reference', 'published', self::PAYROLL], [$changed['summary'], $changed['sort_order'], $changed['content_type'], $changed['status'], $changed['required_link']]);
        $this->assertSame(['After', self::TASKS], [$changed['summary'], $changed['module_link']], 'a field that was not sent is not changed');

        $this->help('PUT', "/entries/{$id}", $this->adminA, ['summary' => null])->assertOk()->assertJsonPath('data.summary', null);
        $this->help('PUT', "/entries/{$id}", $this->adminA, ['document_id' => $other])->assertStatus(422);
        $this->help('PUT', "/entries/{$id}", $this->adminA, ['module_link' => '/module/nope'])->assertStatus(422);
        $this->help('PUT', "/entries/{$id}", $this->adminA, ['place_link' => self::RECRUITMENT])->assertStatus(422);
        $this->help('PUT', "/entries/{$id}", $this->adminA, ['required_link' => '/module/a-screen-nobody-made'])->assertStatus(422);
        $this->help('PUT', "/entries/{$id}", $this->adminA, ['place_link' => self::MY_TASKS])->assertStatus(409);   // already placed there
        $this->help('PUT', "/entries/{$id}", $this->adminA, ['status' => 'banana'])->assertStatus(422);
        $this->assertSame(self::TASKS, DB::table('help_guide_entries')->where('id', $id)->value('module_link'));
        $this->assertSame($document, (int) DB::table('help_guide_entries')->where('id', $id)->value('document_id'));
    }

    public function test_another_organisations_placement_is_not_found_to_change_or_take_off(): void
    {
        $entry = $this->guide(self::ORG_B, 'Org B guide');
        $platform = $this->guide(self::MASTER, 'A platform guide');

        foreach ([$entry, $platform] as $theirs) {
            $this->help('PUT', "/entries/{$theirs->id}", $this->adminA, ['summary' => 'Hijacked'])->assertNotFound();
            $this->help('DELETE', "/entries/{$theirs->id}", $this->adminA)->assertNotFound();
        }

        $this->assertNull(HelpGuideEntry::find($entry->id)->summary);
        $this->assertNull(HelpGuideEntry::find($platform->id)->deleted_at);
    }

    public function test_taking_a_guide_off_leaves_the_document_in_the_library(): void
    {
        $document = $this->guideDocument(self::ORG_A, 'A guide');
        $id = (int) $this->place($document, ['status' => 'published'])->json('data.id');
        $reader = $this->person(self::ORG_A, 'employee', ['view']);

        $this->assertSame(['A guide'], $this->titles($this->help('GET', '', $reader)->json('data.entries')));

        $this->help('DELETE', "/entries/{$id}", $this->adminA)->assertOk()->assertJsonPath('success', true);

        $this->assertSame([], $this->titles($this->help('GET', '', $reader)->json('data.entries')));
        $this->help('GET', "/{$id}", $reader)->assertNotFound();
        $this->assertNull(DB::table('document_library')->where('id', $document)->value('deleted_at'), 'the document stays');
        $this->assertNotNull(DB::table('help_guide_entries')->where('id', $id)->value('deleted_at'), 'the placement is soft-deleted');
    }

    public function test_each_write_needs_its_own_right_and_a_reader_has_none(): void
    {
        $document = $this->guideDocument(self::ORG_A, 'A guide');
        $entry = $this->entry($document, ['sub_institute_id' => self::ORG_A, 'scope' => 'tenant']);

        $viewer = $this->person(self::ORG_A, 'employee', ['view']);
        $adder = $this->person(self::ORG_A, 'employee', ['view', 'add']);
        $editor = $this->person(self::ORG_A, 'employee', ['view', 'edit']);
        $deleter = $this->person(self::ORG_A, 'employee', ['view', 'delete']);

        $post = fn (array $as) => $this->place($document, ['place_link' => self::MY_TASKS], $as);
        $put = fn (array $as) => $this->help('PUT', "/entries/{$entry->id}", $as, ['summary' => 'x']);
        $delete = fn (array $as) => $this->help('DELETE', "/entries/{$entry->id}", $as);

        $post($viewer)->assertStatus(403);
        $put($viewer)->assertStatus(403);
        $delete($viewer)->assertStatus(403);
        $put($adder)->assertStatus(403);
        $delete($adder)->assertStatus(403);
        $post($editor)->assertStatus(403);
        $delete($editor)->assertStatus(403);
        $post($deleter)->assertStatus(403);
        $put($deleter)->assertStatus(403);

        $post($adder)->assertStatus(201);
        $put($editor)->assertOk();
        $delete($deleter)->assertOk();
    }

    public function test_the_service_refuses_by_itself_what_the_route_would_also_refuse(): void
    {
        // the Document Library upload reaches HelpGuideEntries without this route, so the right is checked there as well
        $document = $this->guideDocument(self::ORG_A, 'A guide');
        $viewer = $this->person(self::ORG_A, 'employee', ['view']);
        $caller = \App\Services\Help\HelpGuideCaller::forUser($viewer['id'], self::ORG_A);

        $this->expectException(\App\Services\Help\HelpGuideRefusal::class);
        $this->expectExceptionMessage('Your role may not add help guides.');
        (new \App\Services\Help\HelpGuideEntries($caller))->create(['document_id' => $document, 'module_link' => self::TASKS, 'content_type' => 'task']);
    }
}
