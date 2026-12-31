<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Documents\DocumentLibraryController;
use App\Http\Controllers\user\tblmenumasterG2gController;
use App\Models\auth\tbluserModel;
use App\Services\Attendance\ShiftSchema;
use App\Support\CurrentEmployee;
use App\Support\ExitAccessRules;
use App\Support\RoleKey;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * WHAT A PERSON BEHIND DOOR 1 OF AN EXIT SEES (S2 / E, 30 Dec 2026), on the world of My Talent with the clock at 21 Dec 2026 10:00 UTC (15:30 the same day on the organisation's clock):
 *
 *   `CurrentEmployee::behindDoorOne`  true only inside the window (last working day passed, grace days not over), for a query row, an array and an Eloquent model alike (a bare `(array)` cast
 *                                     of a model loses its attributes, which would have made the check answer "no" for the one kind of object the controllers hold);
 *   the sidebar                       a person behind Door 1 keeps only the rows `ExitAccessRules::SIDEBAR_LINKS` names, and the module rows that hold them;
 *   "My documents" download           a person behind Door 1 opens ONLY a document they own: not the organisation's, not their department's, not one shared with them. (The library's own rule
 *                                     lets a person view all of those; the leaver keeps "my payslips and documents" and nothing else.)
 */
class DoorOneScreensTest extends TestCase
{
    use BuildsMyTalentWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 3, 'sub_institute_id' => self::ORG, 'name' => 'Employee', 'role_key' => 'employee']);
        Schema::create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('title')->nullable();
            $t->string('visibility')->default('private');
            $t->text('view_principals')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('storage_path')->nullable();
            $t->string('source_system')->nullable();
            $t->string('original_file_name')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        ShiftSchema::flush();
        RoleKey::flushCache();
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        ShiftSchema::flush();
        parent::tearDown();
    }

    // ── the one check ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_behind_door_one_is_true_only_inside_the_window_for_every_kind_of_object(): void
    {
        $row = fn (?string $left, array $over = []) => $over + ['status' => 1, 'deleted_at' => null, 'terminated_date' => $left];   // what the test overrides wins over the plain defaults

        foreach ([
            'left 3 days ago' => ['2026-12-18', true],
            'the window ends today (left 30 days ago)' => ['2026-11-21', true],
            'the window ended yesterday' => ['2026-11-20', false],
            'the last working day is today' => ['2026-12-21', false],
            'leaves in the future' => ['2027-01-15', false],
            'never left' => [null, false],
            'the legacy zero date' => ['0000-00-00', false],
        ] as $what => [$left, $expected]) {
            $this->assertSame($expected, CurrentEmployee::behindDoorOne($row($left), self::ORG), "{$what}: an array");
            $this->assertSame($expected, CurrentEmployee::behindDoorOne((object) $row($left), self::ORG), "{$what}: a query row");
            $this->assertSame($expected, CurrentEmployee::behindDoorOne((new tbluserModel())->forceFill($row($left)), self::ORG), "{$what}: an Eloquent model");
        }

        $this->assertFalse(CurrentEmployee::behindDoorOne(null, self::ORG), 'nobody');
        $this->assertFalse(CurrentEmployee::behindDoorOne($row('2026-12-18', ['status' => 0]), self::ORG), 'a switched-off person is behind Door 2, not Door 1');
        $this->assertFalse(CurrentEmployee::behindDoorOne($row('2026-12-18', ['group_home_user_id' => 5]), self::ORG), 'a group delegate is never closed');
    }

    public function test_the_door_of_an_eloquent_model_is_read_from_its_attributes(): void
    {
        $model = (new tbluserModel())->forceFill(['status' => 1, 'deleted_at' => null, 'terminated_date' => '2026-12-18']);

        $this->assertSame(CurrentEmployee::WORK_CLOSED, CurrentEmployee::doorOf($model, '2026-12-21', 30));
        $this->assertSame('2026-12-18', CurrentEmployee::leavingDate($model));
    }

    // ── the sidebar ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_sidebar_of_a_person_behind_door_one_keeps_only_the_my_hr_row_and_the_module_that_holds_it(): void
    {
        $tree = [
            ['id' => 1, 'label' => 'Talent', 'access_link' => '/module/talent', 'menus' => [
                ['id' => 11, 'label' => 'Offboarding', 'access_link' => '/module/talent/offboarding'],
                ['id' => 12, 'label' => 'Interviews', 'access_link' => '/module/talent/interviews'],
            ]],
            ['id' => 2, 'label' => 'HRIT', 'access_link' => '/module/hrit-solutions', 'menus' => [
                ['id' => 21, 'label' => 'Attendance', 'access_link' => '/module/hrit-solutions/attendance'],
                ['id' => 22, 'label' => 'My HR', 'access_link' => '/module/hrit-solutions/my-hr'],
            ]],
            ['id' => 3, 'label' => 'CRM', 'access_link' => '/module/crm', 'menus' => []],
        ];

        $filter = new ReflectionMethod(tblmenumasterG2gController::class, 'onlyExitRows');
        $filter->setAccessible(true);
        $kept = $filter->invoke(new tblmenumasterG2gController(), $tree);

        $this->assertSame(['/module/hrit-solutions'], array_column($kept, 'access_link'), 'only the module that holds My HR');
        $this->assertSame(['/module/hrit-solutions/my-hr'], array_column($kept[0]['menus'], 'access_link'));
        $this->assertSame(ExitAccessRules::SIDEBAR_LINKS, array_column($kept[0]['menus'], 'access_link'), 'exactly the rows the exit rules name');
        $this->assertSame([], $filter->invoke(new tblmenumasterG2gController(), []), 'an empty sidebar stays empty');
    }

    // ── "My documents" ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function download(int $as, int $document): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/api/account/documents/' . $document . '/download', 'GET');
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . $this->mtToken($as));

        return app(DocumentLibraryController::class)->download($request, $document);
    }

    private function doc(int $owner, string $visibility, array $over = []): int
    {
        return (int) DB::table('document_library')->insertGetId($over + ['sub_institute_id' => self::ORG, 'owner_id' => $owner, 'visibility' => $visibility, 'title' => 'A document', 'storage_path' => null]);
    }

    public function test_a_person_behind_door_one_opens_only_their_own_documents(): void
    {
        $left = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Left', 'user_profile_id' => 3, 'terminated_date' => '2026-12-18']);
        $colleague = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Stays', 'user_profile_id' => 3]);

        $own = $this->doc($left, 'private');
        $organisationWide = $this->doc($colleague, 'organization');
        $shared = $this->doc($colleague, 'private', ['view_principals' => json_encode(['user:' . $left])]);

        // their own: it is not refused (the file itself is missing in this world, and the answer says so: a different answer from "not found")
        $mine = $this->download($left, $own);
        $this->assertSame(404, $mine->getStatusCode());
        $this->assertStringContainsString('its file is missing', (string) $mine->getContent(), 'their own document was found: only its file is missing here');

        foreach (['the organisation\'s' => $organisationWide, 'one shared with them' => $shared] as $what => $id) {
            $response = $this->download($left, $id);
            $this->assertSame(404, $response->getStatusCode(), $what);
            $this->assertStringNotContainsString('its file is missing', (string) $response->getContent(), "{$what}: refused as not found");
        }
    }

    public function test_a_person_who_works_here_still_opens_what_the_library_lets_them(): void
    {
        $works = $this->mtUser(['first_name' => 'Esha', 'last_name' => 'Works', 'user_profile_id' => 3]);
        $colleague = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Stays', 'user_profile_id' => 3]);
        $organisationWide = $this->doc($colleague, 'organization');

        $response = $this->download($works, $organisationWide);

        $this->assertStringContainsString('its file is missing', (string) $response->getContent(), 'the library rule is as before for somebody who works here: found');
    }

    public function test_the_window_is_the_clock_of_the_organisation(): void
    {
        $left = $this->mtUser(['first_name' => 'Zara', 'last_name' => 'Left', 'user_profile_id' => 3, 'terminated_date' => '2026-12-20']);
        $colleague = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Stays', 'user_profile_id' => 3]);
        $organisationWide = $this->doc($colleague, 'organization');

        // 20 Dec 18:29 UTC = 23:59 on the last working day: not behind Door 1 yet
        Carbon::setTestNow(Carbon::parse('2026-12-20 18:29:00', 'UTC'));
        $this->assertStringContainsString('its file is missing', (string) $this->download($left, $organisationWide)->getContent());

        Carbon::setTestNow(Carbon::parse('2026-12-20 18:30:00', 'UTC'));
        $this->assertStringNotContainsString('its file is missing', (string) $this->download($left, $organisationWide)->getContent());
    }
}
