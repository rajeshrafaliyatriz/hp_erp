<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController;
use App\Support\Competency\ApprovalGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The places the approval gate (FO10, DEC6 = A) did not reach at first, closed by the lead on 5 Dec 2026 (track H's REQUESTS 4 and 5):
 *
 *  - the Competency Library list (`GET /competency-library/competency-list`) feeds four pickers (the job-role form, the course form and the two inline panels). With the gate ON they now
 *    offer only APPROVED competencies, exactly as the definitions list does; the Library itself asks for the whole list (`include_archived=1`) and still sees everything, because that is
 *    where a competency is approved;
 *  - the course and task writers refuse to ADD an unapproved competency (`ApprovalGate::refusalFor`), judging only what they do not already hold, as the role-requirement writer does.
 *
 * With the gate OFF - the default - nothing here changes. The REAL library controller is driven (only the login lookup is replaced) and the REAL helper; the two writers' wiring is pinned by
 * reading their source, and was run for real through the server by the lead's check. In-memory sqlite; tenant 6301 / 6302 are sentinels.
 */
class ApprovalGateFollowUpsTest extends TestCase
{
    private const T = 6301;

    private const OTHER = 6302;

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
        Schema::create('s_competency_settings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('scope', 50);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->string('key', 100);
            $t->text('value')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
    }

    /** Tenant T: one never submitted, one approved, one archived, one deleted; tenant OTHER: one never submitted. @return array<string,int> */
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
            'deleted' => $make(self::T, 'Removed For Good', 'Approved', now()->toDateTimeString()),
            'other' => $make(self::OTHER, 'Another Organisation', null),
        ];
    }

    private function library(Request $request): array
    {
        $controller = new class(self::T) extends CompetencyLibraryCrudController {
            public function __construct(private int $tenant) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
            }
        };
        $rows = $controller->index($request)->getData(true)['data'];
        $names = array_map(fn ($r) => $r['name'], $rows);
        sort($names);

        return array_values($names);
    }

    public function test_the_library_list_offers_only_approved_competencies_to_a_picker_when_the_gate_is_on_and_the_library_still_sees_everything(): void
    {
        $this->world();

        $this->assertSame(['Secure Software Engineering', 'Stakeholder Management'], $this->library(Request::create('/x', 'GET')), 'gate OFF (the default): as before, archived and deleted left out');

        ApprovalGate::save(self::T, [ApprovalGate::GATE_ON => true]);

        $this->assertSame(['Secure Software Engineering'], $this->library(Request::create('/x', 'GET')), 'gate ON: a picker is offered only the approved one');
        $this->assertSame(['Retired Practice', 'Secure Software Engineering', 'Stakeholder Management'], $this->library(Request::create('/x', 'GET', ['include_archived' => '1'])), 'the Library asks for the whole list and sees it all');
    }

    public function test_a_writer_is_refused_only_for_competencies_it_does_not_already_hold_and_only_while_the_gate_is_on(): void
    {
        $ids = $this->world();
        $wanted = [$ids['never'], $ids['approved'], $ids['archived']];

        $this->assertNull(ApprovalGate::refusalFor(self::T, $wanted, [], 'a course'), 'gate OFF: nothing is refused');

        ApprovalGate::save(self::T, [ApprovalGate::GATE_ON => true]);

        $refusal = ApprovalGate::refusalFor(self::T, $wanted, [], 'a course');
        $this->assertSame(0, $refusal['status']);
        $this->assertStringContainsString('added to a course', $refusal['message']);
        $this->assertStringContainsString('Stakeholder Management (never submitted for approval)', $refusal['message']);
        $this->assertStringContainsString('Retired Practice (archived)', $refusal['message']);
        $this->assertStringNotContainsString('Secure Software Engineering', $refusal['message'], 'the approved one is fine');
        $this->assertSame(['Retired Practice', 'Stakeholder Management'], array_column($refusal['data']['unusable'], 'name'), 'both named, in name order');

        // what the target already holds is not re-judged, so one re-opened competency cannot make the whole list unsaveable
        $this->assertNull(ApprovalGate::refusalFor(self::T, $wanted, [$ids['never'], $ids['archived']], 'a course'));

        // another organisation's id, or one that does not exist here, is not "unusable" (the writer's own existence check answers for it)
        $this->assertNull(ApprovalGate::refusalFor(self::T, [$ids['other'], 999999], [], 'a task'));
    }

    public function test_both_writers_ask_the_gate_before_they_write(): void
    {
        foreach (['JobroleTaskCompetencyMapController' => "'a task'", 'CourseCompetencyMapController' => "'a course'"] as $file => $phrase) {
            $source = (string) file_get_contents(base_path("app/Http/Controllers/Api/Competency/{$file}.php"));

            $this->assertStringContainsString('ApprovalGate::refusalFor($sid, array_keys($seen), $held, ' . $phrase . ')', $source, "{$file}::store asks the gate");
            $asked = strpos($source, 'ApprovalGate::refusalFor');
            $this->assertStringContainsString('return response()->json($refusal, 422);', substr($source, $asked, 200), "{$file}: a refusal answers 422 at once");
            $this->assertNotFalse(strpos($source, 'DB::transaction', $asked), "{$file}: the sync that writes comes AFTER the question");
        }
    }
}
