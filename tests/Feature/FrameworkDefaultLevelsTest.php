<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFrameworkWorld;
use Tests\TestCase;

/**
 * THE DEFAULT LEVEL OF EACH MEMBER OF A FRAMEWORK IS SAVED, AND READ BACK, THROUGH THE EXISTING `POST /competency/frameworks/{id}/items` (P1, owner decision 4 of 7 Dec 2026).
 *
 * The screen sets one member's default level (1-5, or "no default") per save. Pinned: POST THEN READ (the item row, and the adoption preview, which is what a default is FOR: a member with a saved
 * level is proposed at that level, a member whose default was cleared is flagged "no default" again); a second save of the same member updates the same row (never a second one); a request that
 * leaves the level out does not wipe the saved one; an out-of-range or unreadable level is refused (422) and changes nothing - it used to be silently stored as "no default"; a competency that is
 * not filed under THIS framework of THIS organisation is refused, whatever its id; another organisation's framework is a 404; and a person without the add right (the route's lock) is refused
 * before the controller runs. Every change leaves one audit row and one graph event.
 *
 * The REAL controller behind the REAL matrix lock, REAL Sanctum tokens, in-memory tables (tests/Support/BuildsFrameworkWorld.php). Tenants 9831 / 9832 are sentinels.
 */
class FrameworkDefaultLevelsTest extends TestCase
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

    private function levelOf(int $framework, int $competency): ?int
    {
        $row = DB::table('s_competency_framework_items')->where('framework_id', $framework)->where('competency_id', $competency)->first();

        return $row === null || $row->required_proficiency === null ? null : (int) $row->required_proficiency;
    }

    /** What the adoption preview proposes for one member of the ACTIVE framework: [status, level]. */
    private function proposed(int $competency): array
    {
        $answer = $this->preview('admin', $this->id['ACTIVE'], $this->id['analyst']);
        $this->assertSame(200, $answer['status'], json_encode($answer['body']));
        foreach ($answer['body']['data']['proposals'] as $p) {
            if ((int) $p['competency_id'] === $competency) {
                return [$p['status'], $p['proposed_level']];
            }
        }
        $this->fail('the member is not in the preview');
    }

    public function test_a_level_is_saved_read_back_and_is_what_adoption_proposes(): void
    {
        $member = $this->id['ACTIVE_none'];
        $this->assertSame(['no_default', null], $this->proposed($member), 'before: no default');

        $saved = $this->saveLevel('hr', $this->id['ACTIVE'], ['competency_id' => $member, 'required_proficiency' => 4]);

        $this->assertSame(201, $saved['status'], json_encode($saved['body']));
        $this->assertSame(4, $saved['body']['data']['required_proficiency'], 'the answer says what was kept');
        $this->assertSame(4, $this->levelOf($this->id['ACTIVE'], $member), 'the row holds it');
        $this->assertSame(['ready', 4], $this->proposed($member), 'and the adoption preview now proposes it');
        $this->assertCount(1, $this->audit('added_framework_item'));
        $this->assertSame('framework_item.changed', $this->events[0]['type']);
        $this->assertSame(4, $this->events[0]['payload']['required_proficiency']);
    }

    public function test_changing_a_level_updates_the_same_row_and_clearing_it_returns_the_member_to_no_default(): void
    {
        $member = $this->id['ACTIVE_with'];
        $rowId = (int) DB::table('s_competency_framework_items')->where('framework_id', $this->id['ACTIVE'])->where('competency_id', $member)->value('id');
        $this->assertSame(3, $this->levelOf($this->id['ACTIVE'], $member));

        $this->assertSame(201, $this->saveLevel('admin', $this->id['ACTIVE'], ['competency_id' => $member, 'required_proficiency' => 5])['status']);
        $this->assertSame(5, $this->levelOf($this->id['ACTIVE'], $member));
        $this->assertSame(1, DB::table('s_competency_framework_items')->where('framework_id', $this->id['ACTIVE'])->where('competency_id', $member)->count(), 'never a second row');
        $this->assertSame($rowId, (int) DB::table('s_competency_framework_items')->where('framework_id', $this->id['ACTIVE'])->where('competency_id', $member)->value('id'));
        $this->assertCount(1, $this->audit('updated_framework_item'));

        $cleared = $this->saveLevel('admin', $this->id['ACTIVE'], ['competency_id' => $member, 'required_proficiency' => null]);
        $this->assertSame(201, $cleared['status'], json_encode($cleared['body']));
        $this->assertNull($cleared['body']['data']['required_proficiency']);
        $this->assertNull($this->levelOf($this->id['ACTIVE'], $member), 'no default again');
        $this->assertSame(['no_default', null], $this->proposed($member));
    }

    public function test_a_request_that_leaves_the_level_out_does_not_wipe_the_saved_one(): void
    {
        $member = $this->id['ACTIVE_with'];

        $answer = $this->saveLevel('admin', $this->id['ACTIVE'], ['competency_id' => $member]);

        $this->assertSame(201, $answer['status'], json_encode($answer['body']));
        $this->assertSame(3, $this->levelOf($this->id['ACTIVE'], $member), 'the level that was there is still there');
        $this->assertSame(3, $answer['body']['data']['required_proficiency']);
    }

    public function test_an_older_client_that_sends_level_text_still_works(): void
    {
        $member = $this->id['ACTIVE_none'];

        $this->assertSame(201, $this->saveLevel('admin', $this->id['ACTIVE'], ['competency_id' => $member, 'required_proficiency' => 'Level 2'])['status']);
        $this->assertSame(2, $this->levelOf($this->id['ACTIVE'], $member));
    }

    public static function badLevels(): array
    {
        return ['zero' => [0], 'six' => [6], 'text' => ['high'], 'decimal' => ['2.5'], 'negative' => [-1], 'ninety nine' => [99]];
    }

    #[DataProvider('badLevels')]
    public function test_a_level_that_is_not_1_to_5_is_refused_and_changes_nothing(mixed $bad): void
    {
        $member = $this->id['ACTIVE_with'];
        $before = $this->itemRows($this->id['ACTIVE']);

        $answer = $this->saveLevel('admin', $this->id['ACTIVE'], ['competency_id' => $member, 'required_proficiency' => $bad]);

        $this->assertSame(422, $answer['status'], json_encode($answer['body']));
        $this->assertStringContainsString('1 to 5', (string) $answer['body']['message']);
        $this->assertSame($before, $this->itemRows($this->id['ACTIVE']), 'not one row changed: the saved 3 is still 3');
        $this->assertSame([], $this->audit('updated_framework_item'));
        $this->assertSame([], $this->events);
    }

    public function test_only_a_member_of_this_framework_in_this_organisation_can_have_a_default(): void
    {
        $before = $this->itemRows($this->id['ACTIVE']);

        foreach ([
            'filed under another framework' => $this->id['DRAFT_with'],
            'filed under no framework'      => $this->id['loose'],
            'another organisation\'s'       => $this->id['foreign'],
            'not a competency at all'       => 999999,
        ] as $why => $competency) {
            $answer = $this->saveLevel('admin', $this->id['ACTIVE'], ['competency_id' => $competency, 'required_proficiency' => 3]);

            $this->assertSame(422, $answer['status'], $why . ': ' . json_encode($answer['body']));
            $this->assertStringContainsString('not filed under this framework', (string) $answer['body']['message'], $why);
        }

        DB::table('competency')->where('id', $this->id['ACTIVE_none'])->update(['deleted_at' => now()]);
        $this->assertSame(422, $this->saveLevel('admin', $this->id['ACTIVE'], ['competency_id' => $this->id['ACTIVE_none'], 'required_proficiency' => 3])['status'], 'a deleted competency');

        $this->assertSame($before, $this->itemRows($this->id['ACTIVE']), 'nothing was written by any of them');
    }

    public function test_another_organisations_framework_is_not_found_and_nothing_is_written(): void
    {
        $theirs = $this->saveLevel('other_hr', $this->id['ACTIVE'], ['competency_id' => $this->id['ACTIVE_none'], 'required_proficiency' => 3]);
        $this->assertSame(404, $theirs['status'], json_encode($theirs['body']));
        $this->assertNull($this->levelOf($this->id['ACTIVE'], $this->id['ACTIVE_none']));

        // and this organisation's administrator cannot write into theirs
        $mine = $this->saveLevel('admin', $this->id['FOA'], ['competency_id' => $this->id['foreign'], 'required_proficiency' => 3]);
        $this->assertSame(404, $mine['status']);
        $this->assertNull($this->levelOf($this->id['FOA'], $this->id['foreign']));
    }

    public function test_a_person_without_the_add_right_is_refused_by_the_lock_and_nothing_is_written(): void
    {
        $before = $this->itemRows($this->id['ACTIVE']);

        foreach (['hr_view', 'employee'] as $who) {
            $answer = $this->saveLevel($who, $this->id['ACTIVE'], ['competency_id' => $this->id['ACTIVE_none'], 'required_proficiency' => 4]);

            $this->assertSame(403, $answer['status'], $who . ': ' . json_encode($answer['body']));
            $this->assertStringContainsString('Role & Permissions', (string) $answer['body']['message']);
        }

        $this->assertSame($before, $this->itemRows($this->id['ACTIVE']));
        $this->assertSame([], $this->events);
    }
}
