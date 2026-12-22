<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFrameworkWorld;
use Tests\TestCase;

/**
 * A ROLE MAY ADOPT AN ACTIVE FRAMEWORK ONLY (P1, owner decision 4 of 7 Dec 2026; it replaces FO9's "draft and active both expect it").
 *
 * The preview and the apply both refuse a framework whose status is draft, archived or not set, with a sentence that says what to do (make it active first); an active framework adopts exactly as
 * before, and the apply is read back (the rows exist at the framework's own level). The order of refusals still leaks nothing: another organisation's framework is a 404 before its status is looked
 * at, and the lock (403) comes before everything. A framework that is made active afterwards can then be adopted.
 *
 * The REAL controller behind the REAL matrix lock, with REAL Sanctum tokens on in-memory tables (tests/Support/BuildsFrameworkWorld.php). Tenants 9831 / 9832 are sentinels.
 */
class FrameworkAdoptActiveOnlyTest extends TestCase
{
    use BuildsFrameworkWorld;

    /** @var array<string,string> who => plain token */
    private array $tokens = [];

    /** @var array<string,int> */
    private array $id = [];

    /** @var list<array{type:string,payload:array}> */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFrameworkWorld();
    }

    public function test_an_active_framework_is_previewed_and_adopted_and_read_back(): void
    {
        $preview = $this->preview('admin', $this->id['ACTIVE'], $this->id['analyst']);
        $this->assertSame(200, $preview['status'], json_encode($preview['body']));
        $this->assertTrue($preview['body']['data']['adoptable']);
        $this->assertNull($preview['body']['data']['message']);
        $this->assertSame(1, $preview['body']['data']['counts']['ready'], 'the member with a default level is on offer');

        $applied = $this->apply('admin', $this->id['ACTIVE'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['ACTIVE_with']]]);
        $this->assertSame(201, $applied['status'], json_encode($applied['body']));

        $rows = $this->requirements($this->id['analyst']);
        $this->assertCount(1, $rows, 'the requirement exists');
        $this->assertSame($this->id['ACTIVE_with'], (int) $rows[0]['competency_id']);
        $this->assertSame(3, (int) $rows[0]['required_proficiency'], 'at the framework\'s own level');
        $this->assertCount(1, $this->audit('adopted_framework'));
    }

    public function test_a_draft_framework_is_refused_in_the_preview_with_a_sentence_and_no_table(): void
    {
        $answer = $this->preview('admin', $this->id['DRAFT'], $this->id['analyst']);

        $this->assertSame(200, $answer['status'], json_encode($answer['body']));
        $data = $answer['body']['data'];
        $this->assertFalse($data['adoptable']);
        $this->assertStringContainsString('draft', strtolower((string) $data['message']));
        $this->assertStringContainsString('active', strtolower((string) $data['message']), 'it says what to do');
        $this->assertSame([], $data['proposals'], 'a sentence, not a table');
        $this->assertSame(0, $data['counts']['ready']);
        $this->assertSame('draft', $data['framework']['status'], 'the dialog still learns the framework\'s state');
    }

    public function test_an_archived_framework_and_a_framework_with_no_status_are_refused_too(): void
    {
        $archived = $this->preview('admin', $this->id['ARCHIVED'], $this->id['analyst']);
        $this->assertFalse($archived['body']['data']['adoptable']);
        $this->assertStringContainsString('archived', strtolower((string) $archived['body']['data']['message']));
        $this->assertStringContainsString('active', strtolower((string) $archived['body']['data']['message']));
        $this->assertSame([], $archived['body']['data']['proposals']);

        $none = $this->preview('admin', $this->id['NOSTATUS'], $this->id['analyst']);
        $this->assertFalse($none['body']['data']['adoptable'], 'a status nobody set is not "active"');
        $this->assertSame([], $none['body']['data']['proposals']);
    }

    public function test_applying_a_draft_archived_or_unset_framework_is_refused_and_writes_nothing(): void
    {
        foreach (['DRAFT' => 'draft', 'ARCHIVED' => 'archived', 'NOSTATUS' => 'active'] as $key => $word) {
            $answer = $this->apply('admin', $this->id[$key], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id[$key . '_with']]]);

            $this->assertSame(422, $answer['status'], $key . ': ' . json_encode($answer['body']));
            $this->assertStringContainsString($word, strtolower((string) $answer['body']['message']), $key);
        }

        $this->assertSame([], $this->requirements($this->id['analyst']), 'not one requirement was written');
        $this->assertSame([], $this->audit('adopted_framework'));
        $this->assertSame([], $this->events);
    }

    public function test_a_framework_made_active_afterwards_can_then_be_adopted(): void
    {
        $this->assertSame(422, $this->apply('admin', $this->id['DRAFT'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['DRAFT_with']]])['status']);

        DB::table('s_competency_frameworks')->where('id', $this->id['DRAFT'])->update(['status' => 'active']);

        $answer = $this->apply('admin', $this->id['DRAFT'], ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['DRAFT_with']]]);
        $this->assertSame(201, $answer['status'], json_encode($answer['body']));
        $this->assertCount(1, $this->requirements($this->id['analyst']));
    }

    public function test_another_organisations_framework_is_not_found_before_its_status_is_looked_at_and_the_lock_comes_first(): void
    {
        $body = ['jobrole_id' => $this->id['analyst'], 'competency_ids' => [$this->id['ACTIVE_with']]];

        // a draft framework of ANOTHER organisation: 404, not the draft sentence (that would confirm it exists and what state it is in)
        $this->assertSame(404, $this->preview('admin', $this->id['FO'], $this->id['analyst'])['status']);
        $this->assertSame(404, $this->apply('admin', $this->id['FO'], $body)['status']);

        // a person without the add right is refused by the lock whatever the framework's state
        $this->assertSame(403, $this->preview('hr_view', $this->id['DRAFT'], $this->id['analyst'])['status']);
        $this->assertSame(403, $this->apply('hr_view', $this->id['DRAFT'], $body)['status']);
        $this->assertSame(403, $this->apply('employee', $this->id['ACTIVE'], $body)['status']);
        $this->assertSame([], $this->requirements($this->id['analyst']));
    }
}
