<?php

namespace Tests\Feature\SupportProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The eight splices of 16 Dec 2026 (Docs/support-projects/briefs/A-splices.md sections 2, 4, 7, 8 a-c, 9, 10): six readers and writers OUTSIDE the project screens that used to name,
 * list or accept a Support Project the person may not see (CONTRACT D12) and, for the Dashboard's own save, did not follow the one edit rule (CONTRACT D5).
 *
 * ProjectVisibilityReadersTest asks the project screens "who sees a Support Project?" of eleven kinds of person. This class asks the same of the places the census found afterwards, through
 * the application's own routes with real tokens, and always BOTH ways: the people who may see it must see it (a reader that is too strict is a named failure) and nobody else may (a reader
 * that is too loose is a named failure), with the same expected set for every reader:
 *
 *   a  the global search            GET  /api/task-management/search                 (GlobalSearchController, splice 4)
 *   b  the CRM "linked projects"    GET  /api/crm/organizations/{id}/projects and /api/crm/opportunities/{id}/projects   (splice 7)
 *   c  the calendar feed            GET  /api/task-management/calendar               (CalendarFeedService::milestones, ::checkpoints, splice 8 a-c)
 *   d  a calendar event's link      POST/PUT /api/task-management/calendar/events    (CalendarController::linkedTargetExists, splice 9)
 *   e  the bulk task import         POST /api/task-management/bulk-tasks/import     (BulkTaskController::resolveProjectId, splice 10)
 *   f  the Dashboard's own save     PUT  /api/task-management/workspace/{id}        (WorkspaceController::canEditTask, splice 2)
 *
 * The subjects are the eleven of ProjectVisibilityReadersTest (creator, manager, sponsor, member, a holder of the Support Projects VIEW right, a privileged person, the assignee of a task in
 * it, the person who gave that task, the assignee's manager, a colleague with no part in it, a person with no rights at all) and two more: a member of ANOTHER Support Project, who is
 * what makes "a member of any project" different from "a member of this one", and a privileged person who is not the Administrator and so holds no right on the screen, who is what makes
 * "privileged" different from "holds the view right" (the menu migration grants the Administrator's profile and nobody else). Another organisation's administrator is asked separately.
 * Every write is proved by the stored row (what was filed, linked or re-dated) and, where it is refused, by the row that did NOT change.
 *
 * Two things are deliberately out of the way of these tests and named here so that nobody reads their absence as a pass: the project NAME on the calendar chip of a person's OWN task
 * (the optional splice 8 d, not applied: the report's Q20, so the calendar requests below start after the one task's date), and the readers of the optional splices 5 and 11.
 */
class SpliceReadersTest extends TestCase
{
    use SpliceWorld;

    private int $customer;      // the customer organisation of the Support Project
    private int $opportunity;   // the customer's opportunity
    private int $main;          // the main project the Support Project hangs under (visible to everybody)
    private int $standard;      // an ordinary project of the same customer and opportunity (visible to everybody)
    private int $support;       // the Support Project under test
    private int $workstream;    // its workstream (owned by the administrator)
    private int $mainWorkstream;
    private int $t1;            // a task filed in the Support Project: Ann's, given by Dan
    private int $elsewhere;     // Tess: a member of ANOTHER Support Project, and of nothing in this one
    private int $otherSupport;  // that other Support Project (another customer, run by the administrator)

    private const SUPPORT_NAME = 'Zephyrcrest rollout';
    private const SUPPORT_CODE = 'SUP-ZCR-01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSpliceWorld();

        $this->customer = $this->org(null, 'Zephyr Holdings');
        $this->opportunity = (int) DB::table('crm_opportunities')->insertGetId(['name' => 'Zephyr expansion', 'sub_institute_id' => $this->T]);

        $this->main = $this->project(['name' => 'Northwind master plan', 'code' => 'PRJ-NW-01', 'created_by' => $this->admin, 'manager_id' => $this->admin]);
        $this->standard = $this->project([
            'name' => 'Zephyr standard programme', 'code' => 'PRJ-ZS-01', 'crm_organization_id' => $this->customer, 'crm_opportunity_id' => $this->opportunity,
            'created_by' => $this->admin, 'manager_id' => $this->admin,
        ]);
        $this->support = $this->project([
            'name' => self::SUPPORT_NAME, 'code' => self::SUPPORT_CODE, 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->customer, 'crm_opportunity_id' => $this->opportunity,
            'parent_project_id' => $this->main, 'created_by' => $this->creator, 'manager_id' => $this->pm, 'sponsor_id' => $this->sponsor,
        ]);
        $this->addMember($this->support, $this->member);

        // The twelfth kind of person: a member of a DIFFERENT Support Project. Membership of some project must never be membership of this one.
        $this->elsewhere = $this->person('Tess', 'Teammate', $this->P_PLAIN, $this->T);
        $this->otherSupport = $this->project([
            'name' => 'Another customer rollout', 'code' => 'SUP-OTH-01', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org(null, 'Another Customer Ltd'),
            'created_by' => $this->admin, 'manager_id' => $this->admin,
        ]);
        $this->addMember($this->otherSupport, $this->elsewhere);

        $this->workstream = $this->workstream($this->support, 'Import people', ['owner_id' => $this->admin]);
        $this->mainWorkstream = $this->workstream($this->main, 'Master stream', ['owner_id' => $this->admin]);
        $this->t1 = $this->task(['task_title' => 'Clean the workbook']);
        $this->fileTask($this->support, $this->t1, $this->workstream);
    }

    protected function tearDown(): void
    {
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    /** @return array<string,int> the eleven subjects of ProjectVisibilityReadersTest (CONTRACT section 6) and two more, all in the organisation under test */
    private function subjects(): array
    {
        return [
            'creator' => $this->creator, 'manager' => $this->pm, 'sponsor' => $this->sponsor, 'member' => $this->member, 'view-right holder' => $this->rita, 'privileged' => $this->admin,
            'assignee of a task in it' => $this->ann, 'giver of a task in it' => $this->dan, 'assignee\'s manager' => $this->cat, 'colleague' => $this->bob, 'no rights at all' => $this->plain,
            'member of another Support Project' => $this->elsewhere, 'privileged, no right on the screen' => $this->hana,
        ];
    }

    /** Who sees a Support Project in the generic readers (CONTRACT D12). */
    private function mayBeSeenBy(): array
    {
        return ['creator', 'manager', 'sponsor', 'member', 'view-right holder', 'privileged', 'privileged, no right on the screen'];
    }

    /** The six who must not: the rest of the thirteen. */
    private function mustNotSee(): array
    {
        return array_values(array_diff(array_keys($this->subjects()), $this->mayBeSeenBy()));
    }

    /** What a reader that names the Support Project would leak: its name and its code. */
    private function assertNamesNothingOf(string $body, string $who): void
    {
        $this->assertStringNotContainsString(self::SUPPORT_NAME, $body, "{$who}: the name of the Support Project");
        $this->assertStringNotContainsString(self::SUPPORT_CODE, $body, "{$who}: the code of the Support Project");
    }

    // ── the fixture is what the tests say it is (an assertion that cannot pass on a world that is not the one described) ──────────────────

    public function test_the_world_is_the_one_the_tests_describe(): void
    {
        $support = DB::table('task_management_projects')->where('id', $this->support)->first();
        $this->assertSame('SUPPORT', $support->project_kind);
        $this->assertSame(self::SUPPORT_NAME, $support->name);
        $this->assertSame(self::SUPPORT_CODE, $support->code);
        $this->assertEqualsCanonicalizing([$this->creator, $this->pm, $this->sponsor], [(int) $support->created_by, (int) $support->manager_id, (int) $support->sponsor_id]);
        $this->assertSame([$this->member], DB::table('task_management_project_members')->where('project_id', $this->support)->pluck('user_id')->map(fn ($id) => (int) $id)->all());

        foreach ([$this->main, $this->standard] as $project) {
            $this->assertSame('STANDARD', DB::table('task_management_projects')->where('id', $project)->value('project_kind'));
        }
        $this->assertSame($this->customer, (int) DB::table('task_management_projects')->where('id', $this->standard)->value('crm_organization_id'));

        // Each of the six who must not see it has nothing to do with it, and nothing but a plain profile.
        $this->assertCount(6, $this->mustNotSee());
        foreach ($this->mustNotSee() as $subject) {
            $user = $this->subjects()[$subject];
            $this->assertNotContains($user, [$this->creator, $this->pm, $this->sponsor, $this->member, $this->rita, $this->admin], $subject);
            $this->assertSame(0, DB::table('task_management_project_members')->where('project_id', $this->support)->where('user_id', $user)->count(), $subject);
            $this->assertNotContains($this->support, DB::table('task_management_projects')->where('sub_institute_id', $this->T)->where(fn ($q) => $q->where('created_by', $user)->orWhere('manager_id', $user)->orWhere('sponsor_id', $user))->pluck('id')->map(fn ($id) => (int) $id)->all(), $subject);
        }
        // Hana is in the privileged tier and holds no right on the screen: nothing in tblgroupwise_rights_g2g names her profile on the Support Projects row (the Administrator's profile has all four).
        $this->assertTrue(\App\Support\SubjectAuthority::userSatisfies($this->hana, \App\Support\SubjectAuthority::TASK_PRIVILEGED));
        $leaf = DB::table('tblmenumaster_g2g')->where('access_link', \App\Services\TaskManagement\SupportProjects::MENU_LINK)->value('id');
        $this->assertSame(0, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leaf)->where('profile_id', $this->P_PRIVILEGED_ELSE)->count());
        $this->assertSame(1, DB::table('tblgroupwise_rights_g2g')->where('menu_id', $leaf)->where('profile_id', $this->P_PRIVILEGED)->where('can_view', 1)->count(), 'the Administrator IS granted: that is why a second privileged role is needed');
        $this->assertNotContains($this->hana, [$this->creator, $this->pm, $this->sponsor, $this->member, $this->rita, $this->admin]);
        // Tess belongs to a Support Project, just not this one.
        $this->assertSame([$this->otherSupport], DB::table('task_management_project_members')->where('user_id', $this->elsewhere)->pluck('project_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame('SUPPORT', DB::table('task_management_projects')->where('id', $this->otherSupport)->value('project_kind'));
        // Rita holds the VIEW right on the Support Projects row and nothing else; the administrator is the privileged tier.
        $this->assertSame(1, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->P_SUPPORT_VIEW)
            ->where('menu_id', DB::table('tblmenumaster_g2g')->where('access_link', \App\Services\TaskManagement\SupportProjects::MENU_LINK)->value('id'))->where('can_view', 1)->count());
    }

    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
    // (a) THE GLOBAL SEARCH  (splice 4)
    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    /** @return list<int> the ids of the projects the search answers for a term */
    private function searchedProjectIds(string $term, int $as, array $extra = []): array
    {
        $response = $this->api('GET', 'task-management/search', $as, ['q' => $term] + $extra)->assertOk();

        return array_map('intval', array_column($response->json('data.projects') ?? [], 'id'));
    }

    public function test_a_search_by_name_or_by_code_finds_a_support_project_for_the_people_who_may_see_it_and_nobody_else(): void
    {
        foreach (['its name' => 'Zephyrcrest', 'its code' => 'SUP-ZCR'] as $by => $term) {
            $seen = [];
            foreach ($this->subjects() as $subject => $user) {
                $response = $this->api('GET', 'task-management/search', $user, ['q' => $term])->assertOk();

                if (in_array($this->support, array_map('intval', array_column($response->json('data.projects') ?? [], 'id')), true)) {
                    $seen[] = $subject;
                    // What is shown is what is stored, and only the four fields of a project hit.
                    $row = collect($response->json('data.projects'))->firstWhere('id', (string) $this->support);
                    $this->assertSame(['id' => (string) $this->support, 'code' => self::SUPPORT_CODE, 'name' => self::SUPPORT_NAME, 'status' => 'IN PROGRESS'], $row, "{$subject}: the hit for {$by}");
                } else {
                    // Nothing about it: the project part of the answer is empty and the whole answer names neither its name nor its code.
                    $this->assertSame([], $response->json('data.projects'), "{$subject}: the project part of a search for {$by}");
                    $this->assertNamesNothingOf($response->getContent(), "{$subject}, searching for {$by}");
                }
            }
            $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $seen, "search by {$by}: who finds the Support Project");
        }
    }

    public function test_a_main_project_is_found_by_everybody_by_name_or_by_code_as_before(): void
    {
        foreach ($this->subjects() as $subject => $user) {
            $this->assertSame([$this->main], $this->searchedProjectIds('Northwind', $user), "{$subject}: by name");
            $this->assertSame([$this->main], $this->searchedProjectIds('PRJ-NW', $user), "{$subject}: by code");
        }
    }

    public function test_another_organisations_administrator_finds_neither_by_name_or_by_code(): void
    {
        foreach (['Zephyrcrest', 'SUP-ZCR', 'Northwind', 'PRJ-NW'] as $term) {
            $this->assertSame([], $this->searchedProjectIds($term, $this->olive), "the administrator of another organisation searching for {$term}");
        }
        // ...while her own organisation's project is found by her, so the empty answers above are not a search that finds nothing for her.
        $own = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Olive harbour plan', 'code' => 'PRJ-OLV-01', 'created_by' => $this->olive, 'manager_id' => $this->olive]);
        $this->assertSame([$own], $this->searchedProjectIds('harbour', $this->olive));
        $this->assertSame([], $this->searchedProjectIds('harbour', $this->admin), 'and nobody of the first organisation finds it');
    }

    public function test_a_hidden_support_project_does_not_use_up_a_place_of_the_limit_nor_change_the_order(): void
    {
        // The hidden one sorts FIRST by name. A filter applied after the limit would answer an empty list to a person who may see the project behind it.
        $hidden = $this->project(['name' => 'Aaa shared-term plan', 'code' => 'SUP-AAA-01', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->customer, 'created_by' => $this->creator, 'manager_id' => $this->creator]);
        $visible = $this->project(['name' => 'Zzz shared-term plan', 'code' => 'PRJ-ZZZ-01', 'created_by' => $this->admin, 'manager_id' => $this->admin]);

        $this->assertSame([$visible], $this->searchedProjectIds('shared-term', $this->bob, ['limit' => 1]), 'the colleague, limit 1: the main project, not an empty answer');
        $this->assertSame([$visible], $this->searchedProjectIds('shared-term', $this->bob), 'the colleague, no limit given');
        $this->assertSame([$hidden], $this->searchedProjectIds('shared-term', $this->creator, ['limit' => 1]), 'its creator, limit 1: by name, the Support Project is first');
        $this->assertSame([$hidden, $visible], $this->searchedProjectIds('shared-term', $this->creator), 'its creator sees both, in the order of the name');
        $this->assertSame([$hidden, $visible], $this->searchedProjectIds('shared-term', $this->admin), 'the privileged person sees both, in the order of the name');
        $this->assertSame([$hidden, $visible], $this->searchedProjectIds('shared-term', $this->rita), 'the holder of the view right sees both, in the order of the name');
    }

    public function test_the_search_follows_a_person_who_is_added_to_the_team_and_one_who_is_removed(): void
    {
        $this->assertSame([], $this->searchedProjectIds('Zephyrcrest', $this->bob));

        $this->addMember($this->support, $this->bob);
        $this->assertSame([$this->support], $this->searchedProjectIds('Zephyrcrest', $this->bob), 'a person added to the team finds it');

        DB::table('task_management_project_members')->where('project_id', $this->support)->where('user_id', $this->bob)->delete();
        $this->assertSame([], $this->searchedProjectIds('Zephyrcrest', $this->bob), 'a person removed from it does not');
    }

    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
    // (b) THE CRM "LINKED PROJECTS" OF AN ORGANISATION AND OF AN OPPORTUNITY  (splice 7)
    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    /** @return array<string,array{0:string,1:int}> */
    private function crmRecords(): array
    {
        return ['organization' => ['organizations', $this->customer], 'opportunity' => ['opportunities', $this->opportunity]];
    }

    private function linkedProjects(string $record, int $recordId, int $as)
    {
        return $this->api('GET', "crm/{$record}/{$recordId}/projects", $as);
    }

    /** @return list<int> */
    private function linkedProjectIds($response): array
    {
        return array_map('intval', array_column($response->json('data') ?? [], 'id'));
    }

    public function test_the_linked_projects_of_an_organisation_and_of_an_opportunity_name_a_support_project_to_the_people_who_may_see_it_and_nobody_else(): void
    {
        foreach ($this->crmRecords() as $kind => [$record, $recordId]) {
            $seen = [];
            foreach ($this->subjects() as $subject => $user) {
                $response = $this->linkedProjects($record, $recordId, $user)->assertOk();
                $ids = $this->linkedProjectIds($response);

                $this->assertContains($this->standard, $ids, "{$kind}, {$subject}: the ordinary project of the customer is listed to every CRM user, as before");
                if (in_array($this->support, $ids, true)) {
                    $seen[] = $subject;
                    $this->assertEqualsCanonicalizing([$this->standard, $this->support], $ids, "{$kind}, {$subject}: the two projects of the customer");
                    // The row is what is stored: id, code, name, status, priority.
                    $stored = DB::table('task_management_projects')->where('id', $this->support)->first();
                    $this->assertContains(['id' => (string) $stored->id, 'code' => $stored->code, 'name' => $stored->name, 'status' => $stored->status, 'priority' => $stored->priority], $response->json('data'), "{$kind}, {$subject}");
                } else {
                    $this->assertSame([$this->standard], $ids, "{$kind}, {$subject}: only the ordinary project");
                    $this->assertNamesNothingOf($response->getContent(), "{$kind}, {$subject}");
                }
            }
            $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $seen, "the linked projects of the {$kind}: who is told about the Support Project");
        }
    }

    public function test_the_linked_projects_decide_project_by_project_not_for_the_whole_customer(): void
    {
        // A second Support Project of the same customer, run by the colleague: he sees THAT one and not the first; the creator of the first sees the first and not the second.
        $second = $this->project([
            'name' => 'Second rollout', 'code' => 'SUP-ZCR-02', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->customer, 'crm_opportunity_id' => $this->opportunity,
            'created_by' => $this->admin, 'manager_id' => $this->bob,
        ]);

        foreach ($this->crmRecords() as $kind => [$record, $recordId]) {
            $this->assertEqualsCanonicalizing([$this->standard, $second], $this->linkedProjectIds($this->linkedProjects($record, $recordId, $this->bob)->assertOk()), "{$kind}: the colleague runs the second");
            $this->assertEqualsCanonicalizing([$this->standard, $this->support], $this->linkedProjectIds($this->linkedProjects($record, $recordId, $this->creator)->assertOk()), "{$kind}: the creator runs the first");
            $this->assertEqualsCanonicalizing([$this->standard], $this->linkedProjectIds($this->linkedProjects($record, $recordId, $this->plain)->assertOk()), "{$kind}: a person with no part in either");
            $this->assertEqualsCanonicalizing([$this->standard, $this->support, $second], $this->linkedProjectIds($this->linkedProjects($record, $recordId, $this->rita)->assertOk()), "{$kind}: the holder of the view right");
            $this->assertEqualsCanonicalizing([$this->standard, $this->support, $second], $this->linkedProjectIds($this->linkedProjects($record, $recordId, $this->admin)->assertOk()), "{$kind}: the privileged person");
        }
    }

    public function test_another_organisations_record_is_not_found_in_either_direction_as_before(): void
    {
        $theirOrg = $this->org($this->OTHER_T, 'Olive Customer');
        $theirOpp = (int) DB::table('crm_opportunities')->insertGetId(['name' => 'Olive deal', 'sub_institute_id' => $this->OTHER_T]);
        $theirs = $this->project([
            'sub_institute_id' => $this->OTHER_T, 'name' => 'Olive rollout', 'code' => 'SUP-OLV-01', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $theirOrg, 'crm_opportunity_id' => $theirOpp,
            'created_by' => $this->olive, 'manager_id' => $this->olive,
        ]);

        foreach (['organizations' => ['Organization not found.', $this->customer, $theirOrg], 'opportunities' => ['Opportunity not found.', $this->opportunity, $theirOpp]] as $record => [$message, $ours, $other]) {
            // The administrator of the first organisation asking for the other's record, and hers asking for ours: not found, naming nothing.
            foreach ([['the administrator of the first organisation', $this->admin, $other, 'Olive rollout'], ['the administrator of the other organisation', $this->olive, $ours, self::SUPPORT_NAME]] as [$who, $user, $id, $name]) {
                $response = $this->linkedProjects($record, $id, $user);
                $response->assertStatus(404);
                $this->assertSame($message, $response->json('message'), "{$record}, {$who}");
                $this->assertStringNotContainsString($name, $response->getContent(), "{$record}, {$who}");
            }
            // Her own record: she sees her own project (so the 404s above are not a route that is closed to her).
            $own = $this->linkedProjects($record, $other, $this->olive)->assertOk();
            $this->assertSame([$theirs], $this->linkedProjectIds($own), "{$record}: her own Support Project, to her");
        }
    }

    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
    // (c) THE CALENDAR FEED: MILESTONES AND CHECKPOINTS  (splice 8 a-c)
    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    /**
     * The window of every calendar request in this class. It starts AFTER the due date of the one task that is filed in the Support Project (18 Dec): that task's own chip names its
     * project to its assignee on the calendar, which is the optional splice 8 d (the owner's decision, not applied: the report's Q20) and not what these tests are about. The milestones
     * and checkpoints below are dated 15 and 20 Jan 2027, inside the window.
     */
    private function calendarAs(int $as)
    {
        return $this->api('GET', 'task-management/calendar', $as, ['from' => '2027-01-01', 'to' => '2027-01-31'])->assertOk();
    }

    public function test_a_milestone_and_a_checkpoint_of_a_support_project_are_drawn_for_the_people_who_may_see_it_and_nobody_else(): void
    {
        // The owner rule of the calendar (a person sees the entries of themselves, their reports and the people who shared a calendar with them) is out of the way: the administrator
        // who owns the milestone, the workstream and so the checkpoint has shared the calendar with everybody. What is left to decide is whether the person may see the PROJECT.
        $this->shareCalendarWithEveryone($this->admin);
        $milestone = $this->milestoneRow($this->support, 'Go-live signed off', $this->admin);
        $checkpoint = $this->checkpointRow($this->workstream, 'Data load verified', $this->admin);
        $mainMilestone = $this->milestoneRow($this->main, 'Master plan gate', $this->admin);
        $mainCheckpoint = $this->checkpointRow($this->mainWorkstream, 'Master data frozen', $this->admin);

        $seenMilestone = $seenCheckpoint = [];
        foreach ($this->subjects() as $subject => $user) {
            $response = $this->calendarAs($user);
            $entries = collect($response->json('data.entries'));
            $ids = fn (string $kind) => $entries->where('kind', $kind)->pluck('id')->map(fn ($id) => (string) $id)->all();

            // The main project's milestone and checkpoint are drawn for everybody, as before.
            $this->assertContains((string) $mainMilestone, $ids('MILESTONE'), "{$subject}: the main project's milestone");
            $this->assertContains((string) $mainCheckpoint, $ids('CHECKPOINT'), "{$subject}: the main project's checkpoint");

            if (in_array((string) $milestone, $ids('MILESTONE'), true)) {
                $seenMilestone[] = $subject;
                $row = $entries->first(fn ($e) => $e['kind'] === 'MILESTONE' && (string) $e['id'] === (string) $milestone);
                $this->assertSame(['title' => 'Go-live signed off', 'start' => '2027-01-15', 'project_id' => (string) $this->support, 'project_name' => self::SUPPORT_NAME], array_intersect_key($row, array_flip(['title', 'start', 'project_id', 'project_name'])), "{$subject}: the milestone entry");
            }
            if (in_array((string) $checkpoint, $ids('CHECKPOINT'), true)) {
                $seenCheckpoint[] = $subject;
                $row = $entries->first(fn ($e) => $e['kind'] === 'CHECKPOINT' && (string) $e['id'] === (string) $checkpoint);
                $this->assertSame(['title' => 'Data load verified', 'start' => '2027-01-20', 'project_id' => (string) $this->support, 'project_name' => self::SUPPORT_NAME], array_intersect_key($row, array_flip(['title', 'start', 'project_id', 'project_name'])), "{$subject}: the checkpoint entry");
            }
            if (! in_array($subject, $this->mayBeSeenBy(), true)) {
                // Neither the milestone, nor the checkpoint, nor the name of the project is anywhere in what the person is given.
                foreach (['Go-live signed off', 'Data load verified', self::SUPPORT_NAME] as $leak) {
                    $this->assertStringNotContainsString($leak, $response->getContent(), "{$subject}: the calendar must not name {$leak}");
                }
            }
        }
        $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $seenMilestone, 'who is given the milestone');
        $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $seenCheckpoint, 'who is given the checkpoint');
    }

    public function test_the_calendars_own_rule_does_not_show_a_person_a_milestone_or_a_checkpoint_of_a_project_they_may_not_see_even_when_it_is_their_own(): void
    {
        // Each person has made a milestone and a checkpoint of their own in the Support Project (a person removed from a team has made some before). The calendar's owner rule lets a person see
        // their OWN entries, so what is left to decide is the project: only the people who may see the project are shown what they made in it.
        $unowned = $this->workstream($this->support, 'Unowned stream');
        $mine = [];
        foreach ($this->subjects() as $subject => $user) {
            $mine[$subject] = [$this->milestoneRow($this->support, "Milestone of {$subject}", $user), $this->checkpointRow($unowned, "Checkpoint of {$subject}", $user)];
        }

        $seen = [];
        foreach ($this->subjects() as $subject => $user) {
            $response = $this->calendarAs($user);
            $entries = collect($response->json('data.entries'));
            $hasMilestone = $entries->contains(fn ($e) => $e['kind'] === 'MILESTONE' && (string) $e['id'] === (string) $mine[$subject][0]);
            $hasCheckpoint = $entries->contains(fn ($e) => $e['kind'] === 'CHECKPOINT' && (string) $e['id'] === (string) $mine[$subject][1]);

            $this->assertSame($hasMilestone, $hasCheckpoint, "{$subject}: the milestone and the checkpoint of the same project are judged alike");
            if ($hasMilestone) {
                $seen[] = $subject;
            } else {
                $this->assertNamesNothingOf($response->getContent(), "{$subject}'s own calendar");
                // Nothing that anybody made in the project, the person's own entries included.
                $this->assertStringNotContainsString('Milestone of', $response->getContent(), "{$subject}'s calendar: a milestone made in the project");
                $this->assertStringNotContainsString('Checkpoint of', $response->getContent(), "{$subject}'s calendar: a checkpoint made in the project");
            }
        }
        $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $seen, 'who is shown what they made themselves in the project');
    }

    public function test_another_organisations_administrator_is_given_nothing_of_it(): void
    {
        $this->shareCalendarWithEveryone($this->admin);
        $this->milestoneRow($this->support, 'Go-live signed off', $this->admin);
        $this->milestoneRow($this->main, 'Master plan gate', $this->admin);
        $this->checkpointRow($this->workstream, 'Data load verified', $this->admin);

        $this->assertSame([], $this->calendarAs($this->olive)->json('data.entries'));
    }

    public function test_the_calendar_export_is_the_same_feed_so_it_names_the_milestone_and_the_checkpoint_only_to_the_people_who_may_see_the_project(): void
    {
        $this->plantCalendarFixtures();
        $this->milestoneRow($this->main, 'Master plan gate', $this->admin);

        $export = fn (int $as) => $this->api('GET', 'task-management/calendar/export.ics', $as, ['from' => '2027-01-01', 'to' => '2027-01-31'])->assertOk()->getContent();

        foreach ($this->subjects() as $subject => $user) {
            $ics = $export($user);
            $this->assertStringContainsString('SUMMARY:Master plan gate', $ics, "{$subject}: the main project's milestone is in everybody's export");
            if (in_array($subject, $this->mayBeSeenBy(), true)) {
                $this->assertStringContainsString('SUMMARY:Go-live signed off', $ics, "{$subject}: the milestone");
                $this->assertStringContainsString('SUMMARY:Data load verified', $ics, "{$subject}: the checkpoint");
            } else {
                $this->assertStringNotContainsString('Go-live signed off', $ics, "{$subject}: the export must not carry the milestone");
                $this->assertStringNotContainsString('Data load verified', $ics, "{$subject}: the export must not carry the checkpoint");
            }
        }
    }

    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
    // (d) LINKING A CALENDAR EVENT TO A PROJECT OR A WORKSTREAM  (splice 9)
    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    private function postEvent(int $as, string $title, ?string $type = null, ?int $linkedId = null)
    {
        return $this->api('POST', 'task-management/calendar/events', $as, array_filter([
            'title' => $title, 'start_at' => '2026-12-21 10:00:00', 'end_at' => '2026-12-21 11:00:00', 'all_day' => false, 'linked_type' => $type, 'linked_id' => $linkedId,
        ], fn ($value) => $value !== null));
    }

    private function eventRow(string $title): ?object
    {
        return DB::table('task_management_calendar_events')->where('title', $title)->first();
    }

    public function test_the_events_linked_to_a_support_project_or_its_workstream_are_listed_only_to_the_people_who_may_see_it(): void
    {
        // Found by Track A2's probe (16 Dec 2026) and closed by the lead: `GET /calendar/events/linked/{type}/{id}` named the events of a hidden Support Project (title, time, owner) to any colleague.
        foreach (['PROJECT' => $this->support, 'WORKSTREAM' => $this->workstream] as $type => $targetId) {
            $title = "Kick-off with the customer ({$type})";
            $this->postEvent($this->pm, $title, $type, $targetId)->assertStatus(201);

            $listed = [];
            foreach ($this->subjects() as $subject => $user) {
                $response = $this->api('GET', "task-management/calendar/events/linked/{$type}/{$targetId}", $user)->assertOk();
                if (str_contains($response->getContent(), $title)) {
                    $listed[] = $subject;
                }
            }
            $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $listed, "who is shown the events linked to the Support Project's {$type}");
        }

        // A record that is not there, and a main project, answer as they always did.
        $this->api('GET', 'task-management/calendar/events/linked/PROJECT/987654', $this->bob)->assertOk()->assertJsonPath('data.entries', []);
    }

    public function test_an_event_can_be_linked_to_a_support_project_or_its_workstream_only_by_the_people_who_may_see_it(): void
    {
        $targets = ['PROJECT' => $this->support, 'WORKSTREAM' => $this->workstream];
        $n = 0;
        foreach ($targets as $type => $targetId) {
            $linked = [];
            foreach ($this->subjects() as $subject => $user) {
                $title = 'Event ' . ++$n . " by {$subject}";
                $response = $this->postEvent($user, $title, $type, $targetId);
                $row = $this->eventRow($title);

                if ($response->status() === 201) {
                    $linked[] = $subject;
                    $this->assertNotNull($row, "{$type}, {$subject}: a created event is stored");
                    $this->assertSame([$type, $targetId, $user, $this->T, $this->YEAR], [$row->linked_type, (int) $row->linked_id, (int) $row->owner_id, (int) $row->sub_institute_id, $row->syear], "{$type}, {$subject}: the stored link");
                } else {
                    $response->assertStatus(422);
                    $this->assertSame('The linked record was not found.', $response->json('message'), "{$type}, {$subject}");
                    $this->assertNull($row, "{$type}, {$subject}: a refused event is not stored at all");
                }
            }
            $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $linked, "who may link an event to the Support Project's {$type}");
        }
    }

    public function test_linking_to_a_hidden_support_project_is_refused_in_the_words_and_the_status_of_a_target_that_is_not_there(): void
    {
        foreach (['PROJECT' => [$this->support, 987654], 'WORKSTREAM' => [$this->workstream, 987654]] as $type => [$hiddenId, $missingId]) {
            $hidden = $this->postEvent($this->bob, "Hidden {$type}", $type, $hiddenId);
            $missing = $this->postEvent($this->bob, "Missing {$type}", $type, $missingId);

            $this->assertSame(422, $missing->status());
            $this->assertSame($missing->status(), $hidden->status(), "{$type}: the same status");
            $this->assertSame($missing->json(), $hidden->json(), "{$type}: the same answer, word for word: a valid id must not answer differently from an invalid one");
            $this->assertNull($this->eventRow("Hidden {$type}"));
            $this->assertNull($this->eventRow("Missing {$type}"));
        }
    }

    public function test_a_main_project_and_its_workstream_are_open_to_everybody_as_before_and_so_are_the_other_kinds_of_link(): void
    {
        $n = 0;
        foreach ($this->subjects() as $subject => $user) {
            foreach (['PROJECT' => $this->main, 'WORKSTREAM' => $this->mainWorkstream] as $type => $targetId) {
                $title = 'Open link ' . ++$n . " {$subject}";
                $this->postEvent($user, $title, $type, $targetId)->assertStatus(201);
                $row = $this->eventRow($title);
                $this->assertSame([$type, $targetId], [$row->linked_type, (int) $row->linked_id], "{$subject}: the stored {$type} link");
            }
        }

        // The other arms of the same check are untouched: a task, a customer organisation (the colleague, who has no part in the Support Project, is as good as anybody).
        foreach (['TASK' => $this->t1, 'ORGANIZATION' => $this->customer, 'OPPORTUNITY' => $this->opportunity] as $type => $targetId) {
            $this->postEvent($this->bob, "Other kind {$type}", $type, $targetId)->assertStatus(201);
            $this->assertSame([$type, $targetId], [$this->eventRow("Other kind {$type}")->linked_type, (int) $this->eventRow("Other kind {$type}")->linked_id]);
        }
    }

    public function test_the_other_checks_of_the_link_still_hold_the_tenant_the_school_year_and_the_kind(): void
    {
        $other = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Olive harbour plan', 'code' => 'PRJ-OLV-01', 'created_by' => $this->olive, 'manager_id' => $this->olive]);
        $lastYear = $this->project(['name' => 'Last year rollout', 'code' => 'SUP-OLD-01', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->customer, 'syear' => '2024', 'created_by' => $this->creator, 'manager_id' => $this->creator]);

        // Another organisation's project (to the administrator of the first), ours (to the administrator of the other), and a Support Project of another school year (to its own creator): all refused.
        $this->assertSame(422, $this->postEvent($this->admin, 'Foreign project', 'PROJECT', $other)->status());
        $this->assertSame(422, $this->postEvent($this->olive, 'Foreign support project', 'PROJECT', $this->support)->status());
        $this->assertSame(422, $this->postEvent($this->olive, 'Foreign main project', 'PROJECT', $this->main)->status());
        $this->assertSame(422, $this->postEvent($this->creator, 'Other year', 'PROJECT', $lastYear)->status());
        $this->assertSame(422, $this->postEvent($this->creator, 'Unknown kind', 'SUPPORT_PROJECT', $this->support)->status());
        foreach (['Foreign project', 'Foreign support project', 'Foreign main project', 'Other year', 'Unknown kind'] as $title) {
            $this->assertNull($this->eventRow($title), $title);
        }
        // Her own organisation's project is open to her.
        $this->postEvent($this->olive, 'Own project', 'PROJECT', $other)->assertStatus(201);
        $this->assertSame($other, (int) $this->eventRow('Own project')->linked_id);
    }

    public function test_changing_the_link_of_an_event_that_already_exists_follows_the_same_rule_and_leaves_the_stored_row_alone_when_refused(): void
    {
        foreach (['PROJECT' => $this->support, 'WORKSTREAM' => $this->workstream] as $type => $targetId) {
            $changed = [];
            foreach ($this->subjects() as $subject => $user) {
                // The person's own event, linked to nothing.
                $event = (int) DB::table('task_management_calendar_events')->insertGetId([
                    'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'title' => "Own {$type} {$subject}", 'start_at' => '2026-12-21 10:00:00', 'end_at' => '2026-12-21 11:00:00', 'all_day' => 0,
                    'status' => 'Planned', 'visibility' => 'PUBLIC', 'owner_id' => $user, 'created_by' => $user, 'created_at' => now(), 'updated_at' => now(),
                ]);

                $response = $this->api('PUT', "task-management/calendar/events/{$event}", $user, ['linked_type' => $type, 'linked_id' => $targetId]);
                $row = DB::table('task_management_calendar_events')->where('id', $event)->first();

                if ($response->status() === 200) {
                    $changed[] = $subject;
                    $this->assertSame([$type, $targetId, $user], [$row->linked_type, (int) $row->linked_id, (int) $row->updated_by], "{$type}, {$subject}: the stored link");
                } else {
                    $response->assertStatus(422);
                    $this->assertSame('The linked record was not found.', $response->json('message'), "{$type}, {$subject}");
                    $this->assertNull($row->linked_type, "{$type}, {$subject}: the stored row is untouched");
                    $this->assertNull($row->linked_id, "{$type}, {$subject}");
                    $this->assertNull($row->updated_by, "{$type}, {$subject}");
                }
            }
            $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $changed, "who may link an existing event to the Support Project's {$type}");
        }
    }

    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
    // (e) THE BULK TASK IMPORT  (splice 10)
    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    /** One CSV row, as the JSON the importer also takes, sent as the person (the importer reads the person from `user_id`, as every use in that legacy controller does, and the token owns the tenant). */
    private function importAs(int $as, string $title, string $project)
    {
        return $this->api('POST', 'task-management/bulk-tasks/import', $as, [
            'type' => 'API', 'formType' => 'BulkTask', 'user_id' => $as,
            'task_details' => json_encode([['task_title' => $title, 'assigned_to' => 'Ann Assignee', 'project' => $project, 'task_date' => '2026-12-18']]),
        ]);
    }

    private function importedTask(string $title): ?object
    {
        return DB::table('task')->where('task_title', $title)->first();
    }

    public function test_a_row_that_names_a_support_project_by_its_code_or_its_name_files_a_task_only_for_the_people_who_may_see_it(): void
    {
        $n = 0;
        foreach (['code' => self::SUPPORT_CODE, 'name' => self::SUPPORT_NAME] as $by => $reference) {
            $filed = [];
            foreach ($this->subjects() as $subject => $user) {
                $title = 'Import ' . ++$n . " by {$subject}";
                $linksBefore = DB::table('task_management_project_tasks')->where('project_id', $this->support)->count();
                $tasksBefore = DB::table('task')->count();

                $response = $this->importAs($user, $title, $reference)->assertOk();
                $task = $this->importedTask($title);

                if ($response->json('imported') === 1) {
                    $filed[] = $subject;
                    $this->assertNotNull($task, "{$by}, {$subject}: the task is stored");
                    $this->assertSame([$this->ann, $user, $this->T, '2026-12-18'], [(int) $task->task_allocated_to, (int) $task->task_allocated, (int) $task->sub_institute_id, (string) $task->task_date], "{$by}, {$subject}: the stored task");
                    $link = DB::table('task_management_project_tasks')->where('task_id', $task->id)->get();
                    $this->assertCount(1, $link, "{$by}, {$subject}: filed once");
                    $this->assertSame([$this->support, $user], [(int) $link[0]->project_id, (int) $link[0]->created_by], "{$by}, {$subject}: in the Support Project, by the person");
                    $this->assertSame($linksBefore + 1, DB::table('task_management_project_tasks')->where('project_id', $this->support)->count(), "{$by}, {$subject}");
                    $this->assertSame([], $response->json('skipped_details'), "{$by}, {$subject}");
                } else {
                    $this->assertSame(0, $response->json('imported'), "{$by}, {$subject}");
                    $this->assertSame(1, $response->json('skipped_count'), "{$by}, {$subject}");
                    $this->assertSame('Project code not found for this tenant', $response->json('skipped_details.0.reason'), "{$by}, {$subject}");
                    $this->assertNull($task, "{$by}, {$subject}: no task is filed");
                    $this->assertSame($tasksBefore, DB::table('task')->count(), "{$by}, {$subject}: no task at all was stored");
                    $this->assertSame($linksBefore, DB::table('task_management_project_tasks')->where('project_id', $this->support)->count(), "{$by}, {$subject}: nothing was filed in the project");
                }
            }
            $this->assertEqualsCanonicalizing($this->mayBeSeenBy(), $filed, "who may import a task into the Support Project by its {$by}");
        }
    }

    public function test_a_row_that_names_a_hidden_project_is_skipped_in_the_words_of_a_project_that_is_not_there(): void
    {
        $other = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Olive harbour plan', 'code' => 'PRJ-OLV-01', 'created_by' => $this->olive, 'manager_id' => $this->olive]);

        $hidden = $this->importAs($this->bob, 'Row of the hidden one', self::SUPPORT_CODE)->assertOk()->json();
        $missing = $this->importAs($this->bob, 'Row of the missing one', 'PRJ-NOT-THERE')->assertOk()->json();
        $foreign = $this->importAs($this->bob, 'Row of the foreign one', 'PRJ-OLV-01')->assertOk()->json();

        foreach (['hidden' => $hidden, 'foreign' => $foreign] as $which => $answer) {
            $this->assertSame($missing['status_code'], $answer['status_code'], $which);
            $this->assertSame($missing['message'], $answer['message'], $which);
            $this->assertSame(0, $answer['imported'], $which);
            $this->assertSame($missing['skipped_details'][0]['reason'], $answer['skipped_details'][0]['reason'], "{$which}: the same reason, word for word");
        }
        foreach (['Row of the hidden one', 'Row of the missing one', 'Row of the foreign one'] as $title) {
            $this->assertNull($this->importedTask($title), $title);
        }
        $this->assertSame(0, DB::table('task_management_project_tasks')->where('project_id', $other)->count());
    }

    public function test_a_main_project_is_open_to_every_importer_by_code_or_by_name_in_any_case_as_before(): void
    {
        $n = 0;
        foreach ($this->subjects() as $subject => $user) {
            foreach (['code' => 'prj-nw-01', 'name' => 'NORTHWIND MASTER PLAN'] as $by => $reference) {
                $title = 'Main import ' . ++$n . " {$subject}";
                $this->assertSame(1, $this->importAs($user, $title, $reference)->assertOk()->json('imported'), "{$subject}, {$by}");
                $task = $this->importedTask($title);
                $this->assertSame([$this->main], DB::table('task_management_project_tasks')->where('task_id', $task->id)->pluck('project_id')->map(fn ($id) => (int) $id)->all(), "{$subject}, {$by}");
            }
        }
    }

    public function test_a_person_added_to_the_team_can_import_into_it_and_one_removed_cannot(): void
    {
        $this->assertSame(0, $this->importAs($this->bob, 'Before', self::SUPPORT_CODE)->json('imported'));

        $this->addMember($this->support, $this->bob);
        $this->assertSame(1, $this->importAs($this->bob, 'While on the team', self::SUPPORT_CODE)->json('imported'));
        $this->assertSame($this->support, (int) DB::table('task_management_project_tasks')->where('task_id', $this->importedTask('While on the team')->id)->value('project_id'));

        DB::table('task_management_project_members')->where('project_id', $this->support)->where('user_id', $this->bob)->delete();
        $this->assertSame(0, $this->importAs($this->bob, 'After', self::SUPPORT_CODE)->json('imported'));
        $this->assertNull($this->importedTask('After'));
    }

    /** The same file the Import screen takes: a real CSV upload (multipart), not the JSON the importer also accepts. */
    private function importCsvAs(int $as, string $csv)
    {
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('tasks.csv', $csv);

        return $this->withHeaders($this->as($as))->post('/api/task-management/bulk-tasks/import?syear=' . $this->YEAR, [
            'type' => 'API', 'formType' => 'BulkTask', 'user_id' => $as, 'csv_file' => $file,
        ], ['Accept' => 'application/json']);
    }

    private function csvOfFourRows(string $tag): string
    {
        return "Task Title,Assigned To,Project,Task Date\n"
            . "Hidden by code {$tag},Ann Assignee," . self::SUPPORT_CODE . ",2026-12-18\n"
            . "Hidden by name {$tag},Ann Assignee," . self::SUPPORT_NAME . ",2026-12-18\n"
            . "Main by code {$tag},Ann Assignee,PRJ-NW-01,2026-12-18\n"
            . "Main by name {$tag},Ann Assignee,Northwind master plan,2026-12-18\n";
    }

    public function test_a_csv_file_with_rows_for_a_hidden_project_skips_exactly_those_rows_and_files_the_others(): void
    {
        $tasksBefore = DB::table('task')->count();

        // The colleague: rows 2 and 3 name the Support Project and are skipped with the reason; rows 4 and 5 name the main project and are filed.
        $response = $this->importCsvAs($this->bob, $this->csvOfFourRows('by bob'))->assertOk();
        $this->assertSame(1, $response->json('status_code'));
        $this->assertSame(2, $response->json('imported'));
        $this->assertSame(2, $response->json('skipped_count'));
        $this->assertSame([2, 3], array_column($response->json('skipped_details'), 'row'));
        $this->assertSame(['Project code not found for this tenant', 'Project code not found for this tenant'], array_column($response->json('skipped_details'), 'reason'));
        $this->assertSame($tasksBefore + 2, DB::table('task')->count(), 'two tasks were stored, not four');
        $this->assertNull($this->importedTask('Hidden by code by bob'));
        $this->assertNull($this->importedTask('Hidden by name by bob'));
        foreach (['Main by code by bob', 'Main by name by bob'] as $title) {
            $this->assertSame([$this->main], DB::table('task_management_project_tasks')->where('task_id', $this->importedTask($title)->id)->pluck('project_id')->map(fn ($id) => (int) $id)->all(), $title);
        }
        $this->assertSame(0, DB::table('task_management_project_tasks')->where('project_id', $this->support)->where('task_id', '<>', $this->t1)->count(), 'nothing new in the Support Project');

        // The project's manager: all four rows are filed, two in each project.
        $response = $this->importCsvAs($this->pm, $this->csvOfFourRows('by pm'))->assertOk();
        $this->assertSame([4, 0], [$response->json('imported'), $response->json('skipped_count')]);
        foreach (['Hidden by code by pm', 'Hidden by name by pm'] as $title) {
            $this->assertSame([$this->support], DB::table('task_management_project_tasks')->where('task_id', $this->importedTask($title)->id)->pluck('project_id')->map(fn ($id) => (int) $id)->all(), $title);
        }
        foreach (['Main by code by pm', 'Main by name by pm'] as $title) {
            $this->assertSame([$this->main], DB::table('task_management_project_tasks')->where('task_id', $this->importedTask($title)->id)->pluck('project_id')->map(fn ($id) => (int) $id)->all(), $title);
        }
    }

    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
    // (f) THE DASHBOARD'S OWN SAVE  (splice 2)
    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    private const REFUSAL = 'You can only edit tasks you own, created, or are assigned to.';

    /** A task of the Support Project: Ann's, given and created by Dan, due 18 Dec. */
    private function supportTask(string $title, ?int $project = null): int
    {
        $id = $this->task(['task_title' => $title]);
        $this->fileTask($project ?? $this->support, $id);

        return $id;
    }

    /** The Dashboard's save, as the edit form sends it: the whole row as it is stored (the assignee and the giver stay), with a new due date. */
    private function saveOnTheDashboard(int $as, int $taskId, string $dueDate = '2026-12-31')
    {
        $row = $this->taskRow($taskId);

        return $this->api('PUT', "task-management/workspace/{$taskId}", $as, [
            'title' => $row->task_title, 'description' => $row->task_description, 'assignee_id' => (int) $row->task_allocated_to, 'owner_id' => (int) $row->task_allocated, 'status' => 'PENDING', 'priority' => 'Medium',
            'due_date' => $dueDate,
        ]);
    }

    public function test_the_dashboards_save_lets_the_people_who_run_the_project_and_the_tasks_own_people_re_date_the_task_and_nobody_else(): void
    {
        $mayEdit = ['creator', 'manager', 'sponsor', 'privileged', 'privileged, no right on the screen', 'assignee of a task in it', 'giver of a task in it'];
        $edited = [];
        foreach ($this->subjects() as $subject => $user) {
            $task = $this->supportTask("Task of {$subject}");
            $response = $this->saveOnTheDashboard($user, $task);
            $row = $this->taskRow($task);

            if ($response->status() === 200) {
                $edited[] = $subject;
                $this->assertSame(['2026-12-31', $user], [(string) $row->task_date, (int) $row->updated_by], "{$subject}: the stored task");
                $events = $this->eventsOf($task, 'task.workspace_updated');
                $this->assertCount(1, $events, "{$subject}: one audit event");
                $this->assertSame($user, $events[0]['actor_id'], "{$subject}: by the person");
                $this->assertSame('2026-12-18', $events[0]['payload']['before']['task_date'], "{$subject}: the old date is in the event");
            } else {
                $response->assertStatus(403);
                $this->assertSame(self::REFUSAL, $response->json('message'), $subject);
                $this->assertSame('2026-12-18', (string) $row->task_date, "{$subject}: the stored date is untouched");
                $this->assertNull($row->updated_by, "{$subject}: nobody is recorded as the editor");
                $this->assertSame([], $this->eventsOf($task, 'task.workspace_updated'), "{$subject}: no audit event");
            }
        }
        $this->assertEqualsCanonicalizing($mayEdit, $edited, 'who may re-date a task of the Support Project on the Dashboard');
    }

    public function test_the_three_personal_arms_of_the_old_rule_are_kept_each_on_its_own(): void
    {
        // Tasks that are in NO project, so that nothing but the task's own people can open the Dashboard's save: the assignee, the person who gave it, the person who made it. Each person
        // holds ONE of the three arms (the base task is given and made by the same person, which would hide a lost arm).
        $assigned = $this->task(['task_title' => 'Arm one: the assignee', 'task_allocated' => $this->dan, 'created_by' => $this->dan, 'task_allocated_to' => $this->bob]);
        $given = $this->task(['task_title' => 'Arm two: the giver', 'task_allocated' => $this->cat, 'created_by' => $this->dan, 'task_allocated_to' => $this->ann]);
        $made = $this->task(['task_title' => 'Arm three: the maker', 'task_allocated' => $this->dan, 'created_by' => $this->bob, 'task_allocated_to' => $this->ann]);

        foreach (['the assignee' => [$assigned, $this->bob], 'the giver' => [$given, $this->cat], 'the maker' => [$made, $this->bob]] as $arm => [$task, $user]) {
            $this->assertSame(200, $this->saveOnTheDashboard($user, $task, '2026-12-29')->status(), $arm);
            $this->assertSame(['2026-12-29', $user], [(string) $this->taskRow($task)->task_date, (int) $this->taskRow($task)->updated_by], "{$arm}: the stored task");
        }
        // A stranger holds none of them, and the Support Project's manager holds none either, because none of these tasks is in a project.
        foreach (['arm one' => $assigned, 'arm two' => $given, 'arm three' => $made] as $which => $task) {
            foreach (['no rights at all' => $this->plain, 'the Support Project\'s manager' => $this->pm, 'a member' => $this->member] as $who => $user) {
                $before = (string) $this->taskRow($task)->task_date;
                $this->assertSame(403, $this->saveOnTheDashboard($user, $task, '2026-12-30')->status(), "{$who} on {$which}");
                $this->assertSame($before, (string) $this->taskRow($task)->task_date, "{$who} on {$which}: untouched");
            }
        }
    }

    public function test_the_dashboards_rule_is_the_rule_of_every_live_project_not_a_rule_of_support_projects(): void
    {
        // The manager of an ORDINARY project that holds the task re-dates it; the manager of a project that does not hold it does not.
        $ordinary = $this->project(['name' => 'Ordinary plan', 'code' => 'PRJ-ORD-01', 'created_by' => $this->admin, 'manager_id' => $this->pm, 'sponsor_id' => $this->sponsor]);
        $held = $this->supportTask('Held by an ordinary project', $ordinary);
        $this->assertSame(200, $this->saveOnTheDashboard($this->pm, $held)->status());
        $this->assertSame('2026-12-31', (string) $this->taskRow($held)->task_date);

        $free = $this->task(['task_title' => 'Held by no project']);
        $response = $this->saveOnTheDashboard($this->pm, $free);
        $this->assertSame(403, $response->status(), 'the project manager and a task that is in no project');
        $this->assertSame('2026-12-18', (string) $this->taskRow($free)->task_date);

        // ...and a project this person manages that holds ANOTHER task does not give them this one.
        $elsewhere = $this->project(['name' => 'Elsewhere', 'code' => 'PRJ-ELS-01', 'created_by' => $this->admin, 'manager_id' => $this->bob]);
        $theirs = $this->supportTask('Another task of the colleague\'s project', $elsewhere);
        $this->assertSame(200, $this->saveOnTheDashboard($this->bob, $theirs)->status());
        $notTheirs = $this->supportTask('A task of the Support Project');
        $this->assertSame(403, $this->saveOnTheDashboard($this->bob, $notTheirs)->status());
        $this->assertSame('2026-12-18', (string) $this->taskRow($notTheirs)->task_date);
    }

    public function test_an_archived_project_a_project_of_another_year_and_a_plain_team_member_give_no_right_to_re_date_while_the_assignee_still_may(): void
    {
        $task = $this->supportTask('Held by a project that is closed');

        // A plain team member has no authority (the member of the Support Project is not its manager).
        $this->assertSame(403, $this->saveOnTheDashboard($this->member, $task)->status());

        foreach (['archived (archived_at)' => ['archived_at' => now()], 'archived (status)' => ['status' => 'ARCHIVED'], 'of another school year' => ['syear' => '2024']] as $why => $change) {
            DB::table('task_management_projects')->where('id', $this->support)->update($change);
            foreach (['creator' => $this->creator, 'manager' => $this->pm, 'sponsor' => $this->sponsor] as $who => $user) {
                $response = $this->saveOnTheDashboard($user, $task);
                $this->assertSame(403, $response->status(), "{$who}: a project that is {$why}");
                $this->assertSame('2026-12-18', (string) $this->taskRow($task)->task_date, "{$who}: a project that is {$why}: the stored date");
            }
            DB::table('task_management_projects')->where('id', $this->support)->update(['archived_at' => null, 'status' => 'IN PROGRESS', 'syear' => $this->YEAR]);
        }

        // The assignee is still allowed whatever the project is (the old rule, unchanged), and the project is back to live: the manager is allowed again.
        DB::table('task_management_projects')->where('id', $this->support)->update(['archived_at' => now()]);
        $this->assertSame(200, $this->saveOnTheDashboard($this->ann, $task, '2026-12-29')->status());
        $this->assertSame('2026-12-29', (string) $this->taskRow($task)->task_date);
        DB::table('task_management_projects')->where('id', $this->support)->update(['archived_at' => null]);
        $this->assertSame(200, $this->saveOnTheDashboard($this->pm, $task, '2026-12-30')->status());
        $this->assertSame('2026-12-30', (string) $this->taskRow($task)->task_date);
    }

    public function test_the_dashboard_and_the_schedule_route_give_the_project_manager_the_same_answer(): void
    {
        // One rule, in one place (CONTRACT D5): the person who manages the project may re-date the task from the schedule route (the Gantt's and the Calendar's), and so from the Dashboard; a stranger from neither.
        $task = $this->supportTask('Re-dated from three doors');

        $this->assertSame(200, $this->api('PUT', "task-management/workspace/{$task}/schedule", $this->pm, ['due_date' => '2026-12-22'])->status());
        $this->assertSame(200, $this->saveOnTheDashboard($this->pm, $task, '2026-12-23')->status());
        $this->assertSame('2026-12-23', (string) $this->taskRow($task)->task_date);

        $this->assertSame(403, $this->api('PUT', "task-management/workspace/{$task}/schedule", $this->bob, ['due_date' => '2026-12-24'])->status());
        $this->assertSame(403, $this->saveOnTheDashboard($this->bob, $task, '2026-12-24')->status());
        $this->assertSame('2026-12-23', (string) $this->taskRow($task)->task_date, 'the stranger moved nothing through either door');
    }

    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════
    // ACROSS THE SPLICES: the right of the view-right holder is MenuRight's, and a host that has not run the migration answers as before
    // ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    private int $seq = 0;

    /**
     * One reader per place the splices closed, each asking "is the Support Project given to THIS person?". The calendar's milestone and checkpoint are planted by the caller
     * (their ids are handed in): a privileged person's calendar shared with everybody, so only the project decides.
     *
     * @return array<string,callable(int):bool>
     */
    private function spliceReaders(int $milestone, int $checkpoint): array
    {
        $calendarHas = fn (int $as, string $kind, int $id) => collect($this->calendarAs($as)->json('data.entries'))->contains(fn ($e) => $e['kind'] === $kind && (string) $e['id'] === (string) $id);

        return [
            'the global search' => fn (int $as) => in_array($this->support, $this->searchedProjectIds('Zephyrcrest', $as), true),
            'the linked projects of the organisation' => fn (int $as) => in_array($this->support, $this->linkedProjectIds($this->linkedProjects('organizations', $this->customer, $as)->assertOk()), true),
            'the linked projects of the opportunity' => fn (int $as) => in_array($this->support, $this->linkedProjectIds($this->linkedProjects('opportunities', $this->opportunity, $as)->assertOk()), true),
            'the calendar milestone' => fn (int $as) => $calendarHas($as, 'MILESTONE', $milestone),
            'the calendar checkpoint' => fn (int $as) => $calendarHas($as, 'CHECKPOINT', $checkpoint),
            'a calendar event linked to the project' => fn (int $as) => $this->postEvent($as, 'Probe event ' . ++$this->seq, 'PROJECT', $this->support)->status() === 201,
            'a calendar event linked to its workstream' => fn (int $as) => $this->postEvent($as, 'Probe event ' . ++$this->seq, 'WORKSTREAM', $this->workstream)->status() === 201,
            'the bulk import by code' => fn (int $as) => $this->importAs($as, 'Probe import ' . ++$this->seq, self::SUPPORT_CODE)->json('imported') === 1,
        ];
    }

    private function plantCalendarFixtures(): array
    {
        $this->shareCalendarWithEveryone($this->admin);

        return [$this->milestoneRow($this->support, 'Go-live signed off', $this->admin), $this->checkpointRow($this->workstream, 'Data load verified', $this->admin)];
    }

    public function test_an_individual_deny_on_the_view_right_takes_its_holder_out_of_every_one_of_the_places(): void
    {
        [$milestone, $checkpoint] = $this->plantCalendarFixtures();
        $readers = $this->spliceReaders($milestone, $checkpoint);

        foreach ($readers as $reader => $gives) {
            $this->assertTrue($gives($this->rita), "{$reader}: the holder of the view right is given the Support Project");
        }

        // The precedence of rights is MenuRight's: an individual DENY beats the group's tick. A place that read `can_view` by itself would still give her the project.
        $menu = (int) DB::table('tblmenumaster_g2g')->where('access_link', \App\Services\TaskManagement\SupportProjects::MENU_LINK)->value('id');
        $this->assertSame(1, DB::table('tblgroupwise_rights_g2g')->where('profile_id', $this->P_SUPPORT_VIEW)->where('menu_id', $menu)->update(['right_view' => 'deny']));
        \Illuminate\Support\Facades\Cache::flush();

        foreach ($readers as $reader => $gives) {
            $this->assertFalse($gives($this->rita), "{$reader}: with an individual deny she is no longer given it");
        }
        // The people who run the project are not the holders of the right: they still are given it everywhere.
        foreach ($readers as $reader => $gives) {
            $this->assertTrue($gives($this->pm), "{$reader}: the manager, whatever happens to the right");
        }
    }

    public function test_a_host_before_the_migration_answers_every_place_as_before_and_without_an_error(): void
    {
        [$milestone, $checkpoint] = $this->plantCalendarFixtures();
        $task = $this->supportTask('Held on a host before the migration');

        // The host that has not run the migration yet: no project_kind, no parent. Every project is an ordinary one, so nothing is hidden, and no query may name the missing column.
        \Illuminate\Support\Facades\Schema::table('task_management_projects', function ($table) {
            $table->dropIndex('tm_projects_tenant_kind_idx');
            $table->dropIndex('tm_projects_parent_idx');
        });
        \Illuminate\Support\Facades\Schema::table('task_management_projects', fn ($table) => $table->dropColumn(['project_kind', 'parent_project_id']));
        \App\Services\TaskManagement\SupportProjects::forget();

        foreach ($this->spliceReaders($milestone, $checkpoint) as $reader => $gives) {
            foreach (['colleague' => $this->bob, 'no rights at all' => $this->plain, 'member of another project' => $this->elsewhere, 'assignee' => $this->ann] as $who => $user) {
                $this->assertTrue($gives($user), "{$reader}: on a host before the migration {$who} is given the project, as before");
            }
        }
        // The Dashboard's rule is the same on that host: the manager of the project that holds the task re-dates it, the colleague does not.
        $this->assertSame(200, $this->saveOnTheDashboard($this->pm, $task)->status());
        $this->assertSame('2026-12-31', (string) $this->taskRow($task)->task_date);
        $this->assertSame(403, $this->saveOnTheDashboard($this->bob, $task, '2026-12-30')->status());
        $this->assertSame('2026-12-31', (string) $this->taskRow($task)->task_date);
    }
}
