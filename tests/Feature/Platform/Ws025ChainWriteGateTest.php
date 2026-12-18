<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WS-025: the approval-chain WRITE gate was `view` on ANY of the seven Platform Services module rows (routes/platform.php), and `WorkflowController` never asked whether the
 * person may write the module the chain belongs to. So a person who could only VIEW one module, or who held every right on LMS, could define the HRMS leave-approval chain.
 *
 * Which KIND of check this is: a feature test through the real routes, the real middleware (AiAuth, RequirePlatformRight, AiContextHydrator) and real Sanctum tokens, on the
 * in-memory database. It proves what the API answers and what is left in `g2g_platform_workflows`; it does not prove what the screen shows a person.
 *
 * What it pins: (1) a write needs the right for ITS verb (add, edit, delete) on the module the chain belongs to; (2) the module a person says they are working in (`?module=`)
 * must be the chain's own; (3) every read, the preview and another organisation's id behave exactly as before.
 */
class Ws025ChainWriteGateTest extends TestCase
{
    use BuildsPlatformFixWorld;

    private const ALL = ['view', 'add', 'edit', 'delete'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlatformFixWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownPlatformFixWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $over */
    private function body(string $flowKey, array $over = []): array
    {
        return $over + ['flow_key' => $flowKey, 'name' => 'My chain', 'status' => 'draft', 'steps' => [$this->step()]];
    }

    private function chains(): int
    {
        return DB::table('g2g_platform_workflows')->count();
    }

    // ─── adding ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_who_can_only_view_cannot_add_a_chain(): void
    {
        $viewer = $this->person('hr_manager', ['hrms' => ['view']]);

        $response = $this->api('POST', '/workflow', $viewer, $this->body('hrms.leave.approval'))->assertForbidden();

        $this->assertSame('Your role may not add approval chains for HRMS. An administrator can give it the Add right on Platform Services for HRMS.', $response->json('message'));
        $this->assertFalse($response->json('success'));
        $this->assertSame(0, $this->chains(), 'nothing was written');
    }

    public function test_every_right_on_one_module_does_not_let_a_person_write_another_modules_chain(): void
    {
        // The hole itself: the gate only asks "may you view SOME module?", and LMS qualifies.
        $lmsOnly = $this->person('hr_manager', ['lms' => self::ALL]);

        $this->api('POST', '/workflow', $lmsOnly, $this->body('hrms.leave.approval'))->assertForbidden();
        $this->api('POST', '/workflow?module=lms', $lmsOnly, $this->body('hrms.leave.approval'))->assertForbidden();
        $this->assertSame(0, $this->chains());
    }

    public function test_working_in_one_module_but_naming_another_modules_point_is_refused_even_with_the_right_for_both(): void
    {
        $both = $this->person('hr_manager', ['lms' => self::ALL, 'hrms' => self::ALL]);

        $fromQuery = $this->api('POST', '/workflow?module=lms', $both, $this->body('hrms.leave.approval'))->assertForbidden();
        $fromBody = $this->api('POST', '/workflow', $both, $this->body('hrms.leave.approval', ['module' => 'lms']))->assertForbidden();

        $this->assertSame('You are working in Learning here, but this approval belongs to HRMS. Open it from the HRMS screen.', $fromQuery->json('message'));
        $this->assertSame($fromQuery->json('message'), $fromBody->json('message'), 'the module is read from the query and from the body, exactly as the route gate reads it');
        $this->assertSame(0, $this->chains());
    }

    public function test_a_module_nobody_declared_is_not_a_way_round_it(): void
    {
        $hr = $this->person('hr_manager', ['hrms' => self::ALL]);

        $this->api('POST', '/workflow?module=nonsense', $hr, $this->body('hrms.leave.approval'))->assertForbidden();
        $this->assertSame(0, $this->chains());
    }

    public function test_a_person_with_the_right_for_the_points_own_module_can_add_change_and_remove_a_chain(): void
    {
        $hr = $this->person('hr_manager', ['hrms' => self::ALL]);

        $id = (int) $this->api('POST', '/workflow', $hr, $this->body('hrms.leave.approval'))->assertCreated()->json('data.workflow.id');
        $this->api('PUT', "/workflow/{$id}", $hr, ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.workflow.name', 'Renamed');
        $this->api('PUT', "/workflow/{$id}?module=hrms", $hr, ['name' => 'Renamed again'])->assertOk();
        $this->api('DELETE', "/workflow/{$id}", $hr)->assertOk();

        $this->assertSame(0, $this->chains());
    }

    public function test_the_module_a_person_says_they_work_in_may_be_the_points_own(): void
    {
        $hr = $this->person('hr_manager', ['hrms' => self::ALL]);

        $this->api('POST', '/workflow?module=hrms', $hr, $this->body('hrms.leave.approval'))->assertCreated();
    }

    // ─── changing and removing ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_edit_right_of_one_module_does_not_change_another_modules_chain(): void
    {
        $offer = $this->chain('talent.recruitment.offer', null, 'draft', self::T, ['name' => 'Offer chain']);
        $before = (array) DB::table('g2g_platform_workflows')->find($offer);
        $hrEditor = $this->person('hr_manager', ['hrms' => ['view', 'edit']]);

        $response = $this->api('PUT', "/workflow/{$offer}", $hrEditor, ['name' => 'Hijacked', 'status' => 'disabled'])->assertForbidden();

        $this->assertSame('Your role may not change approval chains for Talent. An administrator can give it the Edit right on Platform Services for Talent.', $response->json('message'));
        $this->assertSame($before, (array) DB::table('g2g_platform_workflows')->find($offer), 'the chain is untouched');
        $this->assertSame(0, DB::table('g2g_platform_workflow_versions')->count(), 'and no version of it was recorded');
    }

    public function test_the_delete_right_of_one_module_does_not_remove_another_modules_chain(): void
    {
        $offer = $this->chain('talent.recruitment.offer', null, 'active');
        $hrDeleter = $this->person('hr_manager', ['hrms' => ['view', 'delete']]);

        $response = $this->api('DELETE', "/workflow/{$offer}", $hrDeleter)->assertForbidden();

        $this->assertSame('Your role may not remove approval chains for Talent. An administrator can give it the Delete right on Platform Services for Talent.', $response->json('message'));
        $this->assertSame(1, $this->chains(), 'the chain survives');
    }

    public function test_the_module_a_person_says_they_work_in_must_be_the_chains_own_when_changing_or_removing(): void
    {
        $leave = $this->chain('hrms.leave.approval', null, 'draft');
        $both = $this->person('hr_manager', ['lms' => self::ALL, 'hrms' => self::ALL]);

        $this->api('PUT', "/workflow/{$leave}?module=lms", $both, ['name' => 'x'])->assertForbidden();
        $this->api('DELETE', "/workflow/{$leave}?module=lms", $both)->assertForbidden();
        $this->assertSame(1, $this->chains());
        $this->assertNotSame('x', DB::table('g2g_platform_workflows')->where('id', $leave)->value('name'));
    }

    public function test_each_verb_is_its_own_right(): void
    {
        $leave = $this->chain('hrms.leave.approval', null, 'draft');
        $editor = $this->person('hr_manager', ['hrms' => ['view', 'edit']]);
        $adder = $this->person('hr_manager', ['hrms' => ['view', 'add']]);
        $deleter = $this->person('hr_manager', ['hrms' => ['view', 'delete']]);

        // edit only: may change, may not add or remove
        $this->api('PUT', "/workflow/{$leave}", $editor, ['name' => 'By the editor'])->assertOk();
        $this->api('POST', '/workflow', $editor, $this->body('hrms.leave.approval'))->assertForbidden();
        $this->api('DELETE', "/workflow/{$leave}", $editor)->assertForbidden();
        // add only: may add, may not change or remove
        $this->api('POST', '/workflow', $adder, $this->body('hrms.leave.approval'))->assertCreated();
        $this->api('PUT', "/workflow/{$leave}", $adder, ['name' => 'By the adder'])->assertForbidden();
        $this->api('DELETE', "/workflow/{$leave}", $adder)->assertForbidden();
        // delete only: may remove, may not add or change
        $this->api('POST', '/workflow', $deleter, $this->body('hrms.leave.approval'))->assertForbidden();
        $this->api('PUT', "/workflow/{$leave}", $deleter, ['name' => 'By the deleter'])->assertForbidden();
        $this->api('DELETE', "/workflow/{$leave}", $deleter)->assertOk();

        $this->assertSame(1, $this->chains(), 'the adder\'s chain is all that is left');
    }

    /**
     * THE DECISION THIS PINS, FOR THE LEAD: an administrator is not a way round the right. The route gate has never had an administrator bypass (it asks the rights matrix), and the new
     * engine's routes do not either, so the controller asks the same question. The module rows were seeded with View only; an administrator whose row for the module has no Add / Edit /
     * Delete tick is refused with a sentence that says which tick to give.
     */
    public function test_an_administrator_whose_row_holds_view_only_is_refused_like_anyone_else(): void
    {
        $admin = $this->person('administrator', ['hrms' => ['view']]);

        $this->api('POST', '/workflow', $admin, $this->body('hrms.leave.approval'))->assertForbidden();
        $this->assertSame(0, $this->chains());

        $granted = $this->person('administrator', ['hrms' => self::ALL]);
        $this->api('POST', '/workflow', $granted, $this->body('hrms.leave.approval'))->assertCreated();
    }

    public function test_a_point_whose_module_has_no_platform_services_row_cannot_be_written_by_anyone(): void
    {
        config(['platform_services.workflows' => config('platform_services.workflows') + ['events.store.sample' => ['label' => 'Sample', 'subject' => 'Thing']]]);
        $everything = $this->person('administrator', array_fill_keys(self::MODULES, self::ALL));

        $this->api('POST', '/workflow', $everything, $this->body('events.store.sample'))->assertForbidden();
        $this->assertSame(0, $this->chains(), 'no row to hold the right on, so the answer is no');
    }

    // ─── what must not change ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_reads_and_the_preview_stay_open_to_a_person_who_can_only_view(): void
    {
        $leave = $this->chain('hrms.leave.approval', null, 'active');
        $this->chain('talent.recruitment.offer', null, 'draft');
        $viewer = $this->person('hr_manager', ['lms' => ['view']]);

        $points = $this->api('GET', '/workflow/points', $viewer)->assertOk();
        $this->assertSame(2, collect($points->json('data.points'))->sum(fn ($p) => count($p['workflows'])), 'every module\'s chains are listed, as before');
        $this->api('GET', '/workflow/points?module=lms', $viewer)->assertOk();   // the module this person may view; another module's screen is the route gate's business, as before
        $this->api('GET', "/workflow/{$leave}/history", $viewer)->assertOk();
        $this->api('POST', '/workflow/simulate', $viewer, ['flow_key' => 'hrms.leave.approval', 'context' => ['leave_days' => 3]])->assertOk()->assertJsonPath('data.matched', true);
    }

    public function test_another_organisations_chain_is_still_not_found_and_never_forbidden(): void
    {
        $theirs = $this->chain('hrms.leave.approval', null, 'draft', self::T2);
        $mine = $this->person('hr_manager', ['hrms' => self::ALL]);

        $this->api('PUT', "/workflow/{$theirs}", $mine, ['name' => 'x'])->assertNotFound()->assertJsonPath('message', 'That workflow no longer exists.');
        $this->api('DELETE', "/workflow/{$theirs}", $mine)->assertNotFound()->assertJsonPath('message', 'That workflow no longer exists.');
        $this->assertSame(1, $this->chains());
    }

    public function test_a_person_with_no_platform_services_right_at_all_is_still_stopped_at_the_route(): void
    {
        // first: `withHeaders` stays on the test's client for every later call, so the call without a token must come before any call with one
        $this->getJson('/api/platform/workflow/points')->assertStatus(401);

        $nobody = $this->person('employee');
        $this->api('POST', '/workflow', $nobody, $this->body('hrms.leave.approval'))->assertForbidden()->assertJsonPath('message', 'Your role does not have access to this screen.');
    }
}
