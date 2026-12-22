<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController;
use App\Services\Dashboard\MeDashboardService;
use App\Services\Competency\ProficiencyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\TestCase;

/**
 * FO11, the whole path an administrator walks: ARCHIVE a competency through the real endpoint, read the person's gap and radar back, RESTORE it through the real endpoint, read them again.
 *
 * Person 101 is on role 900 with the eight requirements of BuildsFoEngineEverywhereWorld. The archive is the real `CompetencyLibraryCrudController::archive` (only the login lookup is
 * replaced), so the rows it writes - the review state, the audit row - are what the readers see; nothing here sets `approve_status` by hand.
 *
 * What it pins (the data-loss guard of this module): archiving deletes and rewrites NOTHING a reader depends on - the requirement row, every rating and the competency itself are exactly
 * as before - and the gap and the radar answer, after the restore, byte for byte what they answered before the archive.
 */
class UsableCompetenciesArchiveFlowTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    private const ARCHIVED = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();
        $this->allOffExplicitly();

        Schema::table('competency', function ($t) {
            $t->string('approve_status', 20)->nullable();
            $t->string('status')->default('active');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::table('tbluser', function ($t) {
            $t->string('user_name')->nullable();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name', 191)->nullable();
            $t->string('action', 191);
            $t->text('description')->nullable();
            $t->string('subject_type', 100)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name', 191)->nullable();
            $t->string('changes', 50)->nullable();
            $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    private function libraryEndpoint(): CompetencyLibraryCrudController
    {
        return new class extends CompetencyLibraryCrudController {
            public function __construct()
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => 6101, 'user_id' => 101];
            }
        };
    }

    private function archive(int $competencyId, bool $restore = false): int
    {
        return $this->libraryEndpoint()->archive(Request::create('/x', 'PUT', ['restore' => $restore]), $competencyId)->getStatusCode();
    }

    /** What every table the archive could possibly touch holds, so "nothing was deleted or rewritten" is a comparison, not a hope. */
    private function holdings(): array
    {
        return [
            'ratings' => DB::table('competency_kasba_rating')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'requirements' => DB::table('jobrole_competency_map')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'items' => DB::table('competency_kasba_item')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'competencies' => DB::table('competency')->orderBy('id')->get(['id', 'sub_institute_id', 'code', 'name'])->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function readBack(): array
    {
        return [
            'gap' => $this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE),
            'radar' => (new MeDashboardService(app(ProficiencyService::class)))->capabilityGap(self::TENANT, self::PERSON_A, self::ROLE),
        ];
    }

    public function test_archive_then_read_then_restore_then_read_back_through_the_real_endpoint(): void
    {
        $held = $this->holdings();
        $before = $this->readBack();
        $this->assertSame(8, $before['gap']['coverage']['competencies_required']);

        // ARCHIVE through the endpoint
        $this->assertSame(200, $this->archive(self::ARCHIVED));
        $this->assertSame('Cancelled', DB::table('competency')->where('id', self::ARCHIVED)->value('approve_status'));

        $during = $this->readBack();
        $this->assertSame(7, $during['gap']['coverage']['competencies_required'], 'the gap no longer counts it');
        $this->assertSame(7, $during['radar']['axes_total']);
        $this->assertNotContains('C4 Self shortfall', array_column($during['gap']['competencies'], 'competency_name'));
        $this->assertSame($held, $this->holdings(), 'not one rating, requirement, item or competency row was deleted or rewritten');

        // RESTORE through the endpoint (it puts the review state back to "never submitted": it had none)
        $this->assertSame(200, $this->archive(self::ARCHIVED, true));
        $this->assertNull(DB::table('competency')->where('id', self::ARCHIVED)->value('approve_status'));

        $this->assertSame(json_encode($before), json_encode($this->readBack()), 'restored: the same answers, her old rating counting again');
        $this->assertSame($held, $this->holdings());
    }
}
