<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyDefinitionController;
use App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController;
use App\Http\Controllers\Api\Competency\RoleCompetencyMapController;
use App\Support\Competency\CompetencyArchive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Archived competencies leave the pickers, and what was already picked keeps its name (QF2b; gap GAP14 "archive means nothing").
 *
 * Archive is `competency.approve_status = 'Cancelled'`. Before this step every picker still offered an archived competency, because the two lists that feed them
 * (`GET /competency/definitions` for the Role Requirements, Course Competencies and Task Competencies panels, and `GET /competency-library/competency-list` for the
 * inline panels and the two create forms) tested only `deleted_at`. The rule now lives in ONE place (`CompetencyArchive`) and both lists apply it; each has an explicit
 * `include_archived` switch for the screen that must still see them (the Competency Library, which is where an archive is undone).
 *
 * What is pinned, and why:
 *  - the definitions list hides archived by default, shows them (flagged) with the switch, and never shows another organisation's or a deleted competency;
 *  - the library list hides them by default too, shows them with the switch, and answers the screen's own "Archived competencies" view (status = Cancelled) without it;
 *  - the export shares that query, so an export launched from the screen matches the screen;
 *  - THE NAME OF AN ALREADY-PICKED ARCHIVED COMPETENCY STILL RESOLVES: a role that requires an archived competency still reads its name through the real role-map read,
 *    while the picker no longer offers it (a silent blank is this module's recurring failure).
 *
 * The REAL controllers are driven; only the login lookup is replaced by a subclass. In-memory sqlite. Tenant ids 6201 / 6202 are sentinels.
 * The gap and the engine are deliberately NOT touched here (FO11): an archived requirement still counts, which is what the role-map read below shows.
 */
class CompetencyArchivePickersTest extends TestCase
{
    private const T = 6201;

    private const OTHER = 6202;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('framework_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code');
            $t->string('name');
            $t->text('description')->nullable();
            $t->string('competency_type')->nullable();
            $t->string('criticality')->nullable();
            $t->string('status')->default('active');
            $t->string('approve_status')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_frameworks', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
        });
        Schema::create('competency_kasba_item', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('competency_id');
            $t->string('kasba_type')->default('skill');
            $t->unsignedBigInteger('item_id')->nullable();
            $t->string('item_label')->nullable();
            $t->decimal('weight', 5, 2)->default(1);
            $t->timestamps();
        });
        Schema::create('jobrole_competency_map', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('jobrole_id');
            $t->unsignedBigInteger('competency_id');
            $t->unsignedTinyInteger('required_proficiency')->default(3);
            $t->boolean('is_mandatory')->default(false);
        });
    }

    /** Tenant T holds four competencies (one never submitted, one approved, one archived, one deleted); tenant OTHER holds an active and an archived one of its own. */
    private function world(): array
    {
        $make = fn (int $tenant, string $name, ?string $approve, ?string $deleted = null) => (int) DB::table('competency')->insertGetId([
            'sub_institute_id' => $tenant, 'code' => strtoupper(substr(md5($name . $tenant), 0, 8)), 'name' => $name, 'status' => 'active', 'approve_status' => $approve,
            'deleted_at' => $deleted, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [
            'never' => $make(self::T, 'Stakeholder Management', null),
            'approved' => $make(self::T, 'Secure Software Engineering', 'Approved'),
            'archived' => $make(self::T, 'Retired Practice', 'Cancelled'),
            'deleted' => $make(self::T, 'Removed For Good', null, now()->toDateTimeString()),
            'other_active' => $make(self::OTHER, 'Another Organisation Active', null),
            'other_archived' => $make(self::OTHER, 'Another Organisation Archived', 'Cancelled'),
        ];
    }

    /** One of the three real controllers, with the login lookup replaced by "tenant $tenant, user 7". */
    private function controller(string $which, int $tenant)
    {
        return match ($which) {
            'definitions' => new class($tenant) extends CompetencyDefinitionController {
                public function __construct(private int $tenant) {}

                protected function competencyContext(Request $request)
                {
                    return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
                }
            },
            'roles' => new class($tenant) extends RoleCompetencyMapController {
                public function __construct(private int $tenant) {}

                protected function competencyContext(Request $request)
                {
                    return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
                }
            },
            default => new class($tenant) extends CompetencyLibraryCrudController {
                public function __construct(private int $tenant) {}

                protected function competencyContext(Request $request)
                {
                    return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
                }
            },
        };
    }

    private function read(string $which, string $method, array $query = [], int $tenant = self::T): array
    {
        $response = $this->controller($which, $tenant)->{$method}(Request::create('/x', 'GET', $query));

        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    /** The names of the rows in a reply, in alphabetical order (the library list sorts by last update, which is not what is being tested). */
    private function names(array $reply): array
    {
        $names = array_map(fn ($row) => $row['name'], $reply['body']['data']);
        sort($names);

        return array_values($names);
    }

    public function test_the_definitions_list_hides_archived_by_default_and_shows_them_flagged_with_the_switch(): void
    {
        $this->world();

        $default = $this->read('definitions', 'index');
        $this->assertSame(200, $default['status']);
        $this->assertSame(['Secure Software Engineering', 'Stakeholder Management'], $this->names($default), 'the archived one is not offered; another organisation\'s and a deleted one never are');
        foreach ($default['body']['data'] as $row) {
            $this->assertFalse($row['archived'], 'every row says whether it is archived');
        }

        $with = $this->read('definitions', 'index', ['include_archived' => '1']);
        $this->assertSame(['Retired Practice', 'Secure Software Engineering', 'Stakeholder Management'], $this->names($with), 'the switch brings the archived one back, and still no deleted or foreign row');
        $flags = array_column($with['body']['data'], 'archived', 'name');
        $this->assertTrue($flags['Retired Practice']);
        $this->assertFalse($flags['Stakeholder Management']);

        foreach (['0', 'false', ''] as $off) {
            $this->assertCount(2, $this->read('definitions', 'index', ['include_archived' => $off])['body']['data'], "include_archived={$off} is off");
        }
    }

    public function test_the_library_list_and_its_export_hide_archived_by_default_and_the_screen_can_still_ask_for_them(): void
    {
        $this->world();

        $default = $this->read('library', 'index');
        $this->assertSame(['Secure Software Engineering', 'Stakeholder Management'], $this->names($default));
        $this->assertSame(2, $default['body']['pagination']['total'], 'the count the screen shows agrees with the rows');

        $with = $this->read('library', 'index', ['include_archived' => '1']);
        $this->assertSame(3, $with['body']['pagination']['total']);
        $this->assertContains('Retired Practice', $this->names($with));

        // the "Archived competencies" saved view asks for status = Cancelled and must work even from an older screen that does not send the switch
        $this->assertSame(['Retired Practice'], $this->names($this->read('library', 'index', ['status' => 'Cancelled'])));
        $this->assertSame(['Secure Software Engineering'], $this->names($this->read('library', 'index', ['status' => 'Approved'])), 'another filter does not bring archived rows back');

        // the export shares the list's query, so an export launched from the screen matches the screen
        $this->assertCount(2, $this->read('library', 'export')['body']['data']);
        $this->assertCount(3, $this->read('library', 'export', ['include_archived' => '1'])['body']['data']);
    }

    public function test_the_name_of_an_already_picked_archived_competency_still_resolves_while_the_picker_no_longer_offers_it(): void
    {
        $ids = $this->world();
        // role 77 requires the competency that was later archived (and one that was not)
        DB::table('jobrole_competency_map')->insert([
            ['sub_institute_id' => self::T, 'jobrole_id' => 77, 'competency_id' => $ids['archived'], 'required_proficiency' => 4, 'is_mandatory' => true],
            ['sub_institute_id' => self::T, 'jobrole_id' => 77, 'competency_id' => $ids['never'], 'required_proficiency' => 2, 'is_mandatory' => false],
        ]);

        $picked = $this->read('roles', 'index', ['jobrole_id' => 77]);
        $this->assertSame(200, $picked['status']);
        $byId = array_column($picked['body']['data'], 'competency_name', 'competency_id');
        $this->assertSame('Retired Practice', $byId[$ids['archived']], 'the requirement still names the archived competency - never null, never blank');
        $this->assertSame('Stakeholder Management', $byId[$ids['never']]);

        $offered = $this->names($this->read('definitions', 'index'));
        $this->assertNotContains('Retired Practice', $offered, 'but it is not offered for a NEW choice');
        $this->assertContains('Stakeholder Management', $offered);
    }

    public function test_the_helper_reads_the_stored_marker_the_way_the_screens_do(): void
    {
        $this->assertTrue(CompetencyArchive::isArchived('Cancelled'));
        $this->assertTrue(CompetencyArchive::isArchived(' cancelled '), 'case and spaces do not decide it');
        foreach ([null, '', 'Approved', 'Pending', 'Rejected'] as $notArchived) {
            $this->assertFalse(CompetencyArchive::isArchived($notArchived));
        }
    }
}
