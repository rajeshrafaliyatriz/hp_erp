<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world of the splice tests (Docs/support-projects, Track A2). Not a test itself.
 *
 * SupportProjectsWorld is the base (the same eleven kinds of person, the real routes, real Sanctum tokens, the three migrations of this effort). The eight splices of 16 Dec 2026 touch
 * readers and writers that the base world has no table for, so this trait adds only what those controllers read, in the shape the dev database has it (the verified schema file
 * `Docs/support-projects/_evidence/db/schema-mysql-20261215.sql`) or, where a real migration file builds the table, from that file:
 *
 *   - the calendar's share table (CalendarVisibilityService reads it for every viewer who is not privileged) and the status and priority sets (real migration files);
 *   - the columns of `task` that the bulk importer inserts, and of `tbluser` and `s_user_jobrole` that it reads to find the person a row names;
 *   - `recurrence_id` and `ical_uid` on the calendar events (the event resource reads them);
 *   - the two CRM menu rows the CRM routes hang their rights on, with the VIEW right for every profile of the world: the people under test are all CRM users, so what keeps them out
 *     of a Support Project is the project's own visibility and nothing else.
 *
 * Nothing in the base world is changed; its tables are dropped by its own tear down, and the four tables added here are dropped by this trait's.
 */
trait SpliceWorld
{
    use SupportProjectsWorld;

    /** Cora: the person who created the Support Project (a plain profile, no menu right on the Support Projects row). */
    protected int $creator;

    /** Hana: in the privileged tier through a role that is NOT the Administrator's, so the Support Projects migration granted her profile nothing: she holds no right on the screen at all. */
    protected int $hana;

    protected int $P_PRIVILEGED_ELSE = 97150;

    protected int $crmOrganizationsMenu;

    protected int $crmOpportunitiesMenu;

    private const SPLICE_TABLES = ['task_management_calendar_shares', 'task_management_priorities', 'task_management_statuses', 's_user_jobrole_task', 's_user_jobrole'];

    protected function buildSpliceWorld(): void
    {
        foreach (self::SPLICE_TABLES as $table) {
            Schema::dropIfExists($table);
        }

        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);

        // The real files, so the keys under test are the ones that ship (each checks hasTable / hasColumn first).
        foreach ([
            '2026_08_05_100000_create_task_option_sets',
            '2026_11_09_090000_add_color_to_task_management_priorities',
            '2026_10_26_090000_create_task_management_calendar_shares_table',
            '2026_11_16_091500_add_color_to_task_management_calendar_shares',
        ] as $file) {
            (include base_path("database/migrations/{$file}.php"))->up();
        }

        // The columns of `task` the bulk importer writes (schema-mysql-20261215.sql): the base world keeps a task table with the columns the readers use.
        Schema::table('task', function (Blueprint $t) {
            $t->string('repeat_days', 255)->nullable();
            $t->longText('taskcompletation_remarks')->nullable();
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->string('CREATED_IP_ADDRESS', 191)->nullable();
        });
        // What the importer reads to find the person a CSV row names (and ResolvesTaskDuty reads to find the duty): tbluser.allocated_standards, jobtitle_id and the two job-role tables.
        Schema::table('tbluser', function (Blueprint $t) {
            $t->text('allocated_standards')->nullable();
            $t->unsignedBigInteger('jobtitle_id')->nullable();
        });
        Schema::create('s_user_jobrole', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole', 191)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole_task', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('task', 255)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // The calendar event resource reads these two (schema-mysql-20261215.sql has them; the base world's minimal table does not).
        Schema::table('task_management_calendar_events', function (Blueprint $t) {
            $t->unsignedBigInteger('recurrence_id')->nullable();
            $t->string('ical_uid', 191)->nullable();
        });

        // Everybody of the world is a CRM user: the VIEW right on the Organizations and Opportunities screens, for every profile (the fifth is Hana's, created below).
        DB::table('tblmenumaster_g2g')->insert([
            ['id' => 601, 'menu_name' => 'Organizations', 'parent_id' => 0, 'level' => 3, 'page_type' => 'page', 'access_link' => '/module/crm/marketing/organizations', 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => ''],
            ['id' => 602, 'menu_name' => 'Opportunities', 'parent_id' => 0, 'level' => 3, 'page_type' => 'page', 'access_link' => '/module/crm/sales/opportunities', 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => ''],
        ]);
        $this->crmOrganizationsMenu = 601;
        $this->crmOpportunitiesMenu = 602;
        foreach ([$this->P_PRIVILEGED, $this->P_PLAIN, $this->P_SUPPORT_VIEW, $this->P_OTHER_PRIVILEGED, $this->P_PRIVILEGED_ELSE] as $profile) {
            $this->grantMenu($profile, '/module/crm/marketing/organizations', ['view']);
            $this->grantMenu($profile, '/module/crm/sales/opportunities', ['view']);
        }

        // The one holder of the Support Projects VIEW right (Rita), and the person who created the project (Cora).
        $this->grantMenu($this->P_SUPPORT_VIEW, SupportProjects::MENU_LINK, ['view']);
        $this->creator = $this->person('Cora', 'Creator', $this->P_PLAIN, $this->T);

        // The privileged tier is six roles (SubjectAuthority::TASK_PRIVILEGED); the menu migration grants the Administrator's profile only. A second role of the tier, read from the tier and not
        // written here, gives a person who is privileged and holds NO right on the Support Projects screen: what tells the "privileged" branch from the "view right" branch.
        DB::table('tbluserprofilemaster')->insert(['id' => $this->P_PRIVILEGED_ELSE, 'name' => 'Privileged, not the Administrator', 'role_key' => \App\Support\SubjectAuthority::TASK_PRIVILEGED[1], 'sub_institute_id' => $this->T]);
        $this->hana = $this->person('Hana', 'Head', $this->P_PRIVILEGED_ELSE, $this->T);
    }

    protected function tearDownSpliceWorld(): void
    {
        foreach (self::SPLICE_TABLES as $table) {
            Schema::dropIfExists($table);
        }
        $this->tearDownSupportWorld();
    }

    // ── rows ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    protected function milestoneRow(int $projectId, string $name, int $createdBy, string $targetDate = '2027-01-15'): int
    {
        return (int) DB::table('task_management_milestones')->insertGetId([
            'project_id' => $projectId, 'name' => $name, 'target_date' => $targetDate, 'status' => 'UPCOMING', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR,
            'created_by' => $createdBy, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function checkpointRow(int $workstreamId, string $name, int $createdBy, string $targetDate = '2027-01-20'): int
    {
        return (int) DB::table('task_management_workstream_checkpoints')->insertGetId([
            'workstream_id' => $workstreamId, 'name' => $name, 'target_date' => $targetDate, 'status' => 'UPCOMING', 'created_by' => $createdBy,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Share one person's calendar with everybody of the organisation (CalendarShareService::EVERYONE is viewer 0): what a milestone or a checkpoint of theirs needs to be drawn for anyone. */
    protected function shareCalendarWithEveryone(int $ownerId): void
    {
        DB::table('task_management_calendar_shares')->insert([
            'sub_institute_id' => $this->T, 'owner_user_id' => $ownerId, 'viewer_user_id' => 0, 'can_edit' => 0, 'created_by' => $ownerId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
