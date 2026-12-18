<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Import\ListImporter;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * "Paste a list" (B3, CONTRACT.md sections 1 and 5, decision M9): a written procedure read into steps, with every line it could not read named by number and explained.
 *
 * The old reader failed silently in five ways (PB-04, PB-26). Each has a test here that says what the new reader does with it: READ it, or EXPLAIN it, never drop it.
 */
class ImportTest extends TestCase
{
    use BuildsProcessApiWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /** @return array{steps: list<array<string, mixed>>, edges: list<array<string, mixed>>, issues: list<array<string, mixed>>, meta: array<string, mixed>} */
    private function read(string $text, string $scope = 'department', int $department = 0): array
    {
        return app(ListImporter::class)->preview($text, $scope, $department);
    }

    /** The steps a person does: not Start, not End. @return list<array<string, mixed>> */
    private function people(array $read): array
    {
        return array_values(array_slice($read['steps'], 1, -1));
    }

    /** @return list<int> the line numbers that have an issue of this code */
    private function lines(array $read, string $code): array
    {
        return array_values(array_map(fn ($i) => $i['line'], array_filter($read['issues'], fn ($i) => $i['code'] === $code)));
    }

    // ─── the five silent failures ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_full_stop_after_the_role_no_longer_makes_the_role_vanish(): void
    {
        $read = $this->read("1. Raise the request (IT).\n2. File the contract (HR) .\n3. Approve it (Finance) [approval];");

        $steps = $this->people($read);
        $this->assertSame(['Raise the request', 'File the contract', 'Approve it'], array_column($steps, 'title'));
        $this->assertSame(['IT', 'HR', 'Finance'], array_map(fn ($s) => $s['config']['actor_hint'], $steps), 'the role is read although the line ends in a mark');
        $this->assertSame(['task', 'task', 'approval'], array_column($steps, 'step_type'));
        $this->assertSame([], $read['issues'], 'nothing was lost, so nothing is said');
    }

    public function test_a_role_in_the_middle_of_the_line_is_not_read_as_the_role_and_the_line_says_so(): void
    {
        $read = $this->read("1. Collect the form\n2. Check the form (Finance) and file it\n3. Send it on (HR)");

        $steps = $this->people($read);
        $this->assertSame('Check the form (Finance) and file it', $steps[1]['title'], 'the words are kept exactly as typed');
        $this->assertNull($steps[1]['config'], 'no suggested doer was invented');
        $this->assertSame([2], $this->lines($read, 'actor_not_last'));
        $this->assertStringContainsString('Line 2: "(Finance)" is not at the end of the line', $read['issues'][0]['message']);
        $this->assertStringContainsString('Put it last', $read['issues'][0]['message'], 'and it says how to fix it');
    }

    public function test_a_typo_in_the_sign_off_tag_is_read_as_the_tag_and_said(): void
    {
        $read = $this->read("1. Approve the budget [aproval] (Finance)\n2. Approve the plan [approvel]\n3. Approve the hire [approved: hr.flow] (HR)");

        $steps = $this->people($read);
        $this->assertSame(['approval', 'approval', 'approval'], array_column($steps, 'step_type'), 'a near miss of "approval" is an approval');
        $this->assertSame(['Approve the budget', 'Approve the plan', 'Approve the hire'], array_column($steps, 'title'), 'and the tag is not left in the name');
        $this->assertSame([1, 2, 3], $this->lines($read, 'approval_tag_typo'), 'each one is said, by line');
        $this->assertStringContainsString('"[aproval]" looks like [approval]', $read['issues'][0]['message']);
    }

    public function test_a_tag_that_is_not_the_sign_off_stays_in_the_name_and_is_said(): void
    {
        $read = $this->read("1. Call the client [urgent] (Sales)");

        $this->assertSame('Call the client [urgent]', $this->people($read)[0]['title']);
        $this->assertSame('task', $this->people($read)[0]['step_type']);
        $this->assertSame([1], $this->lines($read, 'unknown_tag'));
    }

    public function test_a_note_in_brackets_is_a_note_not_the_person_who_does_the_step(): void
    {
        $read = $this->read("1. Fill in the application (see form)\n2. Pay the fee (per policy)\n3. Review it (optional)\n4. Sign it (HR Manager)");

        $steps = $this->people($read);
        $this->assertNull($steps[0]['config'], 'no actor_hint: "see form" is not a person');
        $this->assertNull($steps[0]['assignee_type']);
        $this->assertStringContainsString('(see form)', $steps[0]['description'], 'the note is kept on the step');
        $this->assertSame([1, 2, 3], $this->lines($read, 'actor_is_note'));
        $this->assertSame('HR Manager', $steps[3]['config']['actor_hint'], 'a real role is still read');
        $this->assertSame('Line 1: "(see form)" looks like a note, not a person or role, so it is kept as a note on the step. Choose who does this step in the editor.', $read['issues'][0]['message']);
    }

    public function test_more_than_forty_steps_are_all_accounted_for_by_line_including_the_completion_line(): void
    {
        $lines = ['Objective: A long one'];
        for ($i = 1; $i <= 45; $i++) {
            $lines[] = "{$i}. Step number {$i} (HR)";
        }
        $lines[] = 'Completion: Everything is done';

        $read = $this->read(implode("\n", $lines));

        $this->assertCount(40, $this->people($read), 'the reader takes up to 40');
        $cut = $this->lines($read, 'step_limit');
        $this->assertSame(range(42, 47), $cut, 'steps 41 to 45 (lines 42 to 46) and the Completion line (47): every line past the limit is named');
        $this->assertStringContainsString('A paste can hold up to 40 steps', $read['issues'][count($read['issues']) - 1]['message']);
        $this->assertStringContainsString('Add the rest in the step editor', $read['issues'][0]['message']);
    }

    // ─── every line is read or explained ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_line_that_is_not_a_step_is_named_by_its_number_in_the_text_that_was_pasted(): void
    {
        // two blank lines first: the parser trims them, the person's textarea does not
        $text = "\n\nObjective: Hire somebody\nThis paragraph explains it all\n1. Post the job (HR)\n\nSee the handbook for more\n2. Interview (Manager)";
        $read = $this->read($text);

        $this->assertSame([4, 7], $this->lines($read, 'not_a_step'), 'line numbers are the pasted lines, blank ones counted');
        $this->assertSame('This paragraph explains it all', $read['issues'][0]['text']);
        $this->assertSame('Line 4: This line is not read as a step. Start each step on its own line with a number, like "1. Check the form (HR)".', $read['issues'][0]['message']);
        $this->assertSame(['Post the job', 'Interview'], array_column($this->people($read), 'title'));
    }

    public function test_every_line_of_a_mixed_paste_is_a_step_a_heading_a_list_item_or_an_issue(): void
    {
        $text = implode("\n", [
            'Objective: Onboard a joiner',                 // 1 heading
            'Trigger: Offer accepted',                     // 2 heading
            'Preconditions:',                              // 3 list heading
            '- The contract is signed',                    // 4 list item
            'A stray sentence',                            // 5 read as a list item (it follows a list heading)
            '1. Raise the IT request (IT)',                // 6 step
            '2. Approve the seat [approval] (Facilities)', // 7 step
            '??? ',                                        // 8 unread
            '3. Send the welcome email',                   // 9 step
            'Completion: They can start',                  // 10 heading
        ]);
        $read = $this->read($text);

        $explained = array_column($read['issues'], 'line');
        $steps = [6, 7, 9];
        $headingsAndListItems = [1, 2, 3, 4, 5, 10];   // line 5 follows "Preconditions:", so the reader takes it for one of its items, as it always did
        $accounted = array_merge($steps, $headingsAndListItems, array_filter($explained));
        sort($accounted);

        $this->assertSame(range(1, 10), $accounted, 'no line is silently dropped');
        $this->assertSame([8], $this->lines($read, 'not_a_step'));
        $this->assertSame(['The contract is signed', 'A stray sentence'], $read['meta']['preconditions'], 'a list item is kept, not lost');
    }

    public function test_a_paste_with_no_steps_says_so(): void
    {
        $read = $this->read("Objective: Something\nWhen it happens, somebody should do it");

        $this->assertSame([], $this->people($read));
        $codes = array_column($read['issues'], 'code');
        $this->assertContains('no_steps', $codes);
        $this->assertContains('not_a_step', $codes);
        $this->assertSame('No steps found. Start each step on its own line with a number, like "1. Check the form (HR)".', collect($read['issues'])->firstWhere('code', 'no_steps')['message']);
    }

    public function test_a_title_or_a_heading_that_is_left_out_is_a_note_and_never_a_problem(): void
    {
        $read = $this->read("Procedure: Hiring approval\n\n1. Post the job (HR)\nSteps:\n2. Interview (Manager)\nThis paragraph explains it all");

        $this->assertSame(['Post the job', 'Interview'], array_column($this->people($read), 'title'));
        $this->assertSame([1], $this->lines($read, 'title_line'), 'a short first line with no number is the list\'s title');
        $this->assertSame([4], $this->lines($read, 'heading_line'), 'a line that ends with a colon is a heading');
        $this->assertSame([6], $this->lines($read, 'not_a_step'), 'anything else that could not be read is still a problem');
        $this->assertSame(['note', 'note', 'problem'], array_column($read['issues'], 'severity'));
        $this->assertSame('Line 1: This line is read as a title and is left out.', $read['issues'][0]['message']);
        $this->assertSame('Line 4: This line is read as a heading and is left out.', $read['issues'][1]['message']);
    }

    public function test_a_long_first_line_is_a_paragraph_that_could_not_be_read_and_not_a_title(): void
    {
        $read = $this->read(str_repeat('This is a long explanation of the whole thing. ', 4) . "\n1. Do it (HR)");

        $this->assertSame([1], $this->lines($read, 'not_a_step'));
        $this->assertSame([], $this->lines($read, 'title_line'));
        $this->assertSame('problem', $read['issues'][0]['severity']);
    }

    public function test_a_step_with_nothing_after_its_number_is_left_out_and_said(): void
    {
        $read = $this->read("1. Do the first thing\n2. [approval]\n3. Do the last thing");

        $this->assertSame(['Do the first thing', 'Do the last thing'], array_column($this->people($read), 'title'));
        $this->assertSame([2], $this->lines($read, 'empty_step'));
    }

    // ─── what is read ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_plain_bulleted_list_is_read_as_steps_but_bullets_under_a_heading_are_list_items(): void
    {
        $bullets = $this->read("- Order the laptop (IT)\n- Set up the account (IT)");
        $this->assertSame(['Order the laptop', 'Set up the account'], array_column($this->people($bullets), 'title'));
        $this->assertSame([1], $this->lines($bullets, 'bullets_as_steps'));
        $this->assertSame('Lines 1 to 2 start with a dash, so each one is read as a step.', $bullets['issues'][0]['message']);

        $listed = $this->read("Inputs:\n- A signed form\n- A photo\n1. Check the form (HR)");
        $this->assertSame(['Check the form'], array_column($this->people($listed), 'title'), 'with a heading present a bullet is a list item');
        $this->assertSame(['A signed form', 'A photo'], $listed['meta']['inputs']);
        $this->assertSame([], $listed['issues']);
    }

    public function test_the_five_column_form_is_read_cell_by_cell(): void
    {
        $read = $this->read('1. Fees officer | Enters the amount | Validates the balance | Is the amount within the balance? | Amount accepted');

        $step = $this->people($read)[0];
        $this->assertSame('Enters the amount', $step['title']);
        $this->assertSame('Fees officer', $step['config']['actor_hint']);
        $this->assertStringContainsString('System: Validates the balance', $step['description']);
        $this->assertStringContainsString('Decision: Is the amount within the balance?', $step['description']);
        $this->assertStringContainsString('Result: Amount accepted', $step['description']);
        $this->assertSame([], $read['issues'], 'the brackets rule does not apply to a cell of its own');
    }

    public function test_the_text_is_a_straight_line_start_trigger_to_end_completion(): void
    {
        $read = $this->read("Objective: Hire\nTrigger: A role opens\n1. Post it (HR)\n2. Interview (Manager)\nCompletion: The role is filled");

        $steps = $read['steps'];
        $this->assertSame(['start', 'task', 'task', 'end'], array_column($steps, 'step_type'));
        $this->assertSame(['A role opens', 'Post it', 'Interview', 'The role is filled'], array_column($steps, 'title'));
        $this->assertCount(3, $read['edges']);
        foreach ($read['edges'] as $i => $edge) {
            $this->assertSame($steps[$i]['node_key'], $edge['source_node_key']);
            $this->assertSame($steps[$i + 1]['node_key'], $edge['target_node_key']);
        }
        $this->assertSame('Hire', $read['meta']['name']);
        $this->assertSame('Hire', $read['meta']['objective']);
        $this->assertCount(4, array_unique(array_column($steps, 'node_key')), 'every step has a key of its own');
        $this->assertSame(7, $this->people($read)[0]['sla_value'], 'due as long as the old page suggested');
    }

    public function test_a_role_is_matched_only_on_its_exact_name_and_a_person_never(): void
    {
        $text = "1. Sign off (HR Manager)\n2. Chase it (HR)\n3. Check it (Department Head)\n4. File it (Priya Shah)\n5. Cancel it (Administrator)";

        $inDepartment = $this->people($this->read($text, 'department'));
        $this->assertSame(['role', null, 'department_head', null, 'role'], array_column($inDepartment, 'assignee_type'));
        $this->assertSame(['hr_manager', null, null, null, 'administrator'], array_column($inDepartment, 'assignee_value'));

        $inModule = $this->people($this->read($text, 'module'));
        $this->assertSame(['role', 'department_head'], [$inModule[0]['assignee_type'], $inModule[2]['assignee_value']], 'outside a department "Department Head" is anyone with that role');
        $this->assertNotContains('specific_user', array_column($inModule, 'assignee_type'), 'a person is never guessed from a name');
        $this->assertSame('HR', $inModule[1]['config']['actor_hint'], '"HR" alone is ambiguous: it stays a suggestion');
        $this->assertSame('Priya Shah', $inModule[3]['config']['actor_hint']);
    }

    public function test_a_long_name_is_cut_with_the_full_text_kept_and_said(): void
    {
        $long = str_repeat('word ', 60);
        $read = $this->read("1. {$long}(HR)");

        $step = $this->people($read)[0];
        $this->assertSame(191, mb_strlen($step['title']));
        $this->assertStringContainsString(trim($long), $step['description'], 'the whole text is in the instructions');
        $this->assertSame([1], $this->lines($read, 'title_cut'));
    }

    public function test_markup_is_taken_out_of_the_words_but_a_sentence_with_a_less_than_sign_is_not(): void
    {
        $read = $this->read("1. <b>Check</b> the form<script>x()</script> (HR)\n2. Reply in <5 days");

        $this->assertSame(['Check the form', 'Reply in <5 days'], array_column($this->people($read), 'title'));
    }

    public function test_a_cited_rule_the_department_does_not_have_is_said_with_its_line_and_one_it_has_is_linked(): void
    {
        $department = $this->makeDepartment('Fees');
        DB::table('department_rules')->insert(['department_id' => $department, 'code' => 'BR-02', 'title' => 'Fee must match the balance']);

        $read = $this->read("1. Take the payment [BR-02] (Cashier)\n2. Issue the receipt [BR-09] (Cashier)", 'department', $department);

        $this->assertSame((int) DB::table('department_rules')->value('id'), $this->people($read)[0]['linked_rule_id'], 'a rule the department has is linked to the step');
        $this->assertNull($this->people($read)[1]['linked_rule_id']);
        $this->assertSame([2], $this->lines($read, 'unknown_rule'));
        $this->assertSame('Line 2: The rule BR-09 was not found in this department\'s rules, so it was not linked.', $read['issues'][0]['message']);
    }

    // ─── through the API ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_route_stores_nothing_and_needs_the_add_right(): void
    {
        $adder = $this->makePerson('Adam', 'employee', [self::ADD_PROCESS => ['view', 'add']]);
        $viewer = $this->makePerson('Vera', 'employee', [self::ADD_PROCESS => ['view']]);
        $before = [DB::table('department_processes')->count(), DB::table('department_process_steps')->count(), DB::table('department_process_edges')->count(), DB::table('g2g_event')->count()];

        $this->callApi('POST', '/import-preview', $viewer, ['source_text' => '1. Do it (HR)'])->assertForbidden();
        $ok = $this->callApi('POST', '/import-preview', $adder, ['source_text' => "1. Do it (HR).\nSee above"])->assertOk();

        $this->assertSame(['steps', 'edges', 'issues', 'meta'], array_keys($ok->json('data')));
        $this->assertCount(3, $ok->json('data.steps'));
        $this->assertSame([2], array_column($ok->json('data.issues'), 'line'));
        $this->assertSame($before, [DB::table('department_processes')->count(), DB::table('department_process_steps')->count(), DB::table('department_process_edges')->count(), DB::table('g2g_event')->count()], 'nothing at all was written');
    }

    public function test_the_preview_route_refuses_nothing_to_read_and_too_much_to_read(): void
    {
        $adder = $this->makePerson('Adam', 'employee', [self::ADD_PROCESS => ['view', 'add']]);

        $this->callApi('POST', '/import-preview', $adder, ['source_text' => '   '])->assertStatus(422)->assertJsonPath('message', 'Paste the list first.');
        $this->callApi('POST', '/import-preview', $adder, [])->assertStatus(422);
        $this->callApi('POST', '/import-preview', $adder, ['source_text' => str_repeat('1. a (HR)' . "\n", 3000)])->assertStatus(422)->assertJsonPath('message', 'That list is too long. Paste up to 20,000 characters at a time.');
        $this->callApi('POST', '/import-preview', $adder, ['source_text' => '1. a', 'department_id' => 999999])->assertStatus(422)->assertJsonPath('message', 'That department does not exist.');
    }

    public function test_a_process_is_made_from_a_pasted_list_and_keeps_the_text_and_what_was_unread(): void
    {
        $admin = $this->makeAdmin();
        $text = "Objective: Onboard a joiner\nTrigger: Offer accepted\n1. Raise the IT request (IT)\nA stray line\n2. Approve the seat [aproval] (Facilities)\nCompletion: They can start";

        $made = $this->callApi('POST', '/processes', $admin, ['name' => 'Joiner', 'scope_type' => 'organization', 'from' => ['kind' => 'import', 'source_text' => $text]])->assertCreated();

        $steps = $made->json('data.steps');
        $this->assertSame(['start', 'task', 'approval', 'end'], array_column($steps, 'step_type'));
        $this->assertSame('Onboard a joiner', $made->json('data.description'), 'the objective is the description');
        $this->assertSame(['not_a_step', 'approval_tag_typo'], array_column($made->json('data.import_issues'), 'code'), 'what could not be read comes back with the process');
        $this->assertSame([4, 5], array_column($made->json('data.import_issues'), 'line'));

        $stored = json_decode((string) DB::table('department_processes')->where('id', $made->json('data.id'))->value('canvas_meta'), true);
        $this->assertSame($text, $stored['import']['source_text'], 'the words are kept, so the import can be redone');
        $this->assertSame('Offer accepted', $stored['import']['trigger']);
    }

    /**
     * The cold review's finding: the new-process sheet sends the pasted words as `from: {kind: 'import', spec: "<text>"}` (the key CONTRACT section 4 names), the server read only
     * `source_text` or a steps array, so "Paste a list, then Open in the editor" answered 422 on the real stack while each side's own tests passed. This posts the screen's exact body.
     */
    public function test_a_process_is_made_from_a_pasted_list_sent_the_way_the_screen_sends_it(): void
    {
        $admin = $this->makeAdmin();
        $text = "1. Raise the IT request (IT)\nA stray line\n2. [approval] Sign off (Facilities)";

        $made = $this->callApi('POST', '/processes', $admin, ['name' => 'Welcome a joiner', 'scope_type' => 'organization', 'from' => ['kind' => 'import', 'spec' => $text]])->assertCreated();

        $this->assertSame(['start', 'task', 'approval', 'end'], array_column($made->json('data.steps'), 'step_type'));
        $this->assertSame(['not_a_step'], array_column($made->json('data.import_issues'), 'code'), 'what could not be read comes back with the process');
        $stored = json_decode((string) DB::table('department_processes')->where('id', $made->json('data.id'))->value('canvas_meta'), true);
        $this->assertSame($text, $stored['import']['source_text'], 'the words are kept, so the import can be redone');
    }

    public function test_a_process_is_made_from_the_steps_a_person_reviewed_after_the_preview(): void
    {
        $admin = $this->makeAdmin();
        $preview = $this->callApi('POST', '/import-preview', $admin, ['source_text' => "1. Raise it (IT)\n2. Check it (HR)"])->assertOk()->json('data');
        $preview['steps'][1]['title'] = 'Raise it, properly';   // the person edited a step in the preview

        $made = $this->callApi('POST', '/processes', $admin, ['name' => 'Reviewed', 'scope_type' => 'organization', 'from' => ['kind' => 'import', 'spec' => ['steps' => $preview['steps'], 'edges' => $preview['edges']]]])->assertCreated();

        $this->assertSame(['Start', 'Raise it, properly', 'Check it', 'Done'], array_column($made->json('data.steps'), 'title'));
    }

    public function test_an_import_that_found_no_steps_makes_nothing(): void
    {
        $admin = $this->makeAdmin();

        $this->callApi('POST', '/processes', $admin, ['name' => 'Nothing', 'scope_type' => 'organization', 'from' => ['kind' => 'import', 'source_text' => 'Just some words']])
            ->assertStatus(422)->assertJsonPath('message', 'No steps were found in that list.')->assertJsonPath('errors.1.code', 'no_steps');
        $this->assertSame(0, DB::table('department_processes')->count());
    }
}
