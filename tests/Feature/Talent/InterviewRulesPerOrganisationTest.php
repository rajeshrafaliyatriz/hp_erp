<?php

namespace Tests\Feature\Talent;

use App\Domain\MasterSetup\PolicyStore;
use App\Services\Talent\InterviewBrief;
use App\Services\Talent\InterviewPolicy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsGuestInterviewWorld;
use Tests\Support\BuildsInterviewRulesWorld;
use Tests\Support\StandInInterviewerPack;
use Tests\TestCase;

/**
 * THE INTERVIEW RULES, PER ORGANISATION, END TO END (Talent interviewer programme, wave 4, slice S8a): the same request to the same route gives a different answer to people of two organisations
 * that saved different rules, and the same answer to one that saved nothing.
 *
 * Over the REAL routes (the employee's scorecard routes and brief, with real tokens), the real sweep command and the real guest brief, in the interview world (the live column types, the two wave 2
 * migrations, a frozen clock: 2027-03-10 12:00 UTC = 17:30 in India). The rules are saved through the framework's own writer, cleaned by the area.
 *   - organisation 6 (ORG) and organisation 7 (OTHER_ORG) save rules of their own; organisation 8 saves nothing and is what everybody was before this area existed.
 */
class InterviewRulesPerOrganisationTest extends TestCase
{
    use BuildsGuestInterviewWorld;
    use BuildsInterviewRulesWorld;

    /** an organisation that saves nothing */
    private const PLAIN = 8;

    /** @var array<int, int> organisation => its application */
    private array $applications = [];

    /** @var array<int, int> organisation => its posting */
    private array $jobs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGuestWorld();
        $this->irPolicyTable();

        foreach ([self::ORG => [12, 15], self::OTHER_ORG => [60, 61], self::PLAIN => [70, 71]] as $tenant => $people) {
            foreach ($people as $id) {
                $this->iwUser(['id' => $id, 'first_name' => 'Person' . $id, 'last_name' => 'Panel'], $tenant);
            }
            $this->jobs[$tenant] = $this->iwPosting([], $tenant);
            $this->applications[$tenant] = $this->iwApplication($this->jobs[$tenant], [], $tenant);
        }

        $this->ivPack->use(StandInInterviewerPack::pack($this->applications[self::ORG]));
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestWorld();
        parent::tearDown();
    }

    /** An interview of an organisation with this panel: under way (it started 20 minutes ago and ends in ten), or that ended `$endedHoursAgo` hours ago. @param list<int> $panel */
    private function interview(int $tenant, array $panel, float $endedHoursAgo = -10 / 60): int
    {
        return $this->ivInterview($this->applications[$tenant], $panel, ['job_id' => $this->jobs[$tenant]], $endedHoursAgo, $tenant)->id;
    }

    // ── the amend window ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_scorecard_submitted_30_hours_ago_can_still_be_changed_in_the_organisation_that_saved_48_hours_and_is_locked_in_the_one_that_saved_nothing(): void
    {
        $this->irSave(['edit_window_hours' => 48], self::ORG);

        $theirs = $this->interview(self::ORG, [12, 15]);
        $ours = $this->interview(self::PLAIN, [70, 71]);

        $this->ivSubmit($theirs, 12, $this->ivCard())->assertOk();
        $this->ivSubmit($ours, 70, $this->ivCard())->assertOk();

        $this->ivFreezeClock('2027-03-11 18:00:00');   // 30 hours later

        // what each person is told about their own scorecard
        $a = $this->ivBrief($theirs, 12)->assertOk()->json('data.my_scorecard');
        $b = $this->ivBrief($ours, 70)->assertOk()->json('data.my_scorecard');
        $this->assertSame([48, true, false, '2027-03-12T12:00:00+00:00'], [$a['edit_window_hours'], $a['can_amend'], $a['locked'], $a['amend_until']]);
        $this->assertSame([24, false, true, '2027-03-11T12:00:00+00:00'], [$b['edit_window_hours'], $b['can_amend'], $b['locked'], $b['amend_until']]);

        // and what happens when each of them tries
        $changed = $this->ivPut($theirs, 12, ['comments' => 'Changed after a second look at my notes, with a clearer example.'])->assertOk();
        $this->assertSame('Scorecard updated.', $changed->json('message'));

        $refused = $this->ivPut($ours, 70, ['comments' => 'Changed after a second look at my notes, with a clearer example.']);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame('locked', $refused->json('code'));
        $this->assertStringContainsString('submitted more than 24 hours ago', $refused->json('message'));

        // 48 hours and a second after it was submitted, the first organisation's is locked too, and says its own number
        $this->ivFreezeClock('2027-03-12 12:00:01');
        $late = $this->ivPut($theirs, 12, ['comments' => 'Too late to change this one now, whatever I think.']);
        $this->assertSame(422, $late->getStatusCode());
        $this->assertStringContainsString('submitted more than 48 hours ago', $late->json('message'));
    }

    public function test_an_organisation_that_saved_a_shorter_window_than_the_default_locks_sooner_and_nothing_a_person_could_type_switches_it_off(): void
    {
        $this->irSave(['edit_window_hours' => 2], self::ORG);
        $id = $this->interview(self::ORG, [12, 15]);
        $this->ivSubmit($id, 12, $this->ivCard())->assertOk();

        $this->ivFreezeClock('2027-03-10 14:01:00');   // two hours and a minute
        $this->assertSame(422, $this->ivPut($id, 12, ['comments' => 'Two hours is all there is here.'])->getStatusCode());

        // a row that could never have been saved through the screen (a zero, forever) is the default 24, not "no limit" and not "locked at once"
        $this->irSavePayload($this->irRules(['edit_window_hours' => 0]), self::ORG);
        $this->assertSame(24, $this->ivBrief($id, 12)->assertOk()->json('data.my_scorecard.edit_window_hours'));
        $this->irSavePayload($this->irRules(['edit_window_hours' => 'forever']), self::ORG);
        $this->assertSame(24, $this->ivBrief($id, 12)->assertOk()->json('data.my_scorecard.edit_window_hours'));
        $this->assertSame(200, $this->ivPut($id, 12, ['comments' => 'Within the default day, so this is fine.'])->getStatusCode());
    }

    // ── the blind rule ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_who_reads_the_others_is_each_organisations_own_and_a_guest_never_reads_them_whatever_is_chosen(): void
    {
        $this->irSave(['scorecard_visibility' => 'never'], self::ORG);
        $this->irSave(['scorecard_visibility' => 'always'], self::OTHER_ORG);

        $never = $this->interview(self::ORG, [12, 15]);
        $always = $this->interview(self::OTHER_ORG, [60, 61]);
        $plain = $this->interview(self::PLAIN, [70, 71]);

        // everybody's colleague has submitted; nobody has submitted their own
        $this->ivSubmit($never, 15, $this->ivCard())->assertOk();
        $this->ivSubmit($always, 61, $this->ivCard())->assertOk();
        $this->ivSubmit($plain, 71, $this->ivCard())->assertOk();

        $mine = fn (int $id, int $user): array => $this->ivBrief($id, $user)->assertOk()->json('data.others');

        $this->assertFalse($mine($never, 12)['visible'], 'organisation 6: never');
        $this->assertTrue($mine($always, 60)['visible'], 'organisation 7: always, even before their own is in');
        $this->assertCount(1, $mine($always, 60)['scorecards'], 'and the colleague\'s scorecard is there');
        $this->assertFalse($mine($plain, 70)['visible'], 'organisation 8, nothing saved: after their own');

        // after their own is in
        $this->ivSubmit($never, 12, $this->ivCard())->assertOk();
        $this->ivSubmit($always, 60, $this->ivCard())->assertOk();
        $this->ivSubmit($plain, 70, $this->ivCard())->assertOk();

        $this->assertFalse($mine($never, 12)['visible'], 'never is never: not even once their own is in');
        $this->assertArrayNotHasKey('scorecards', $mine($never, 12));
        $this->assertSame([2, 2], [$mine($never, 12)['submitted'], $mine($never, 12)['total']], 'only the count');
        $this->assertTrue($mine($plain, 70)['visible'], 'organisation 8 reads them once their own is in, as it always did');

        // an outside guest of the organisation that chose "always" still reads nobody's
        $guest = $this->gwGuest($always, ['tenant' => self::OTHER_ORG]);
        $others = app(InterviewBrief::class)->forParticipant($always, self::OTHER_ORG, (int) $guest->id)['others'];
        $this->assertFalse($others['visible']);
        $this->assertArrayNotHasKey('scorecards', $others);
    }

    public function test_a_saved_visibility_that_cannot_be_read_is_after_own_even_when_the_installation_is_open(): void
    {
        config(['talent_interviews.scorecard_visibility' => 'always']);
        $this->irSavePayload($this->irRules(['scorecard_visibility' => 'sometimes']), self::ORG);

        $id = $this->interview(self::ORG, [12, 15]);
        $this->ivSubmit($id, 15, $this->ivCard())->assertOk();

        $this->assertFalse($this->ivBrief($id, 12)->assertOk()->json('data.others.visible'), 'an unknown saved word never opens the door wider');

        // the organisation that saved nothing follows the installation, as it always did
        $plain = $this->interview(self::PLAIN, [70, 71]);
        $this->ivSubmit($plain, 71, $this->ivCard())->assertOk();
        $this->assertTrue($this->ivBrief($plain, 70)->assertOk()->json('data.others.visible'));
    }

    // ── the reminders ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_sweep_judges_each_organisations_reminders_on_that_organisations_own_rules_and_asks_the_policy_once_for_each(): void
    {
        // organisation 6 only sends reminders between 09:00 and 17:00; it is 17:30 on its clock. Organisation 7 asks for the first one after ten hours. Organisation 8 saved nothing.
        $this->irSave(['window_start' => '09:00', 'window_end' => '17:00'], self::ORG);
        $this->irSave(['first_after_minutes' => 600], self::OTHER_ORG);

        foreach ([[self::ORG, 12], [self::ORG, 15], [self::ORG, 12], [self::OTHER_ORG, 60], [self::OTHER_ORG, 61], [self::PLAIN, 70], [self::PLAIN, 71]] as [$tenant, $person]) {
            $this->interview($tenant, [$person], 3.0);   // each ended three hours ago
        }

        // saving an interview already asked the policy (how long a guest's access lasts), so what was remembered is forgotten: the sweep is counted from a cold start
        app(InterviewPolicy::class)->forget();

        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, PolicyStore::TABLE)) {
                $queries++;
            }
        });

        $this->assertSame(0, Artisan::call('talent:interview-sweep', ['--dry-run' => true]));
        $out = Artisan::output();

        $this->assertStringContainsString('organisation 6: 3 owe a scorecard; 0 would be reminded; 0 not due yet; 3 waiting for the morning', $out, 'inside its own hours? no: 17:30 is after 17:00');
        $this->assertStringContainsString('organisation 7: 2 owe a scorecard; 0 would be reminded; 2 not due yet; 0 waiting for the morning', $out, 'ten hours after the end is not yet');
        $this->assertStringContainsString('organisation 8: 2 owe a scorecard; 2 would be reminded; 0 not due yet; 0 waiting for the morning', $out, 'saved nothing: an hour after the end, 08:00 to 20:00');
        $this->assertSame(3, $queries, 'seven interviews of three organisations: the policy is asked once for each organisation');
    }

    public function test_the_rules_of_a_host_with_no_policy_table_are_the_installations_for_every_organisation_and_the_sweep_still_runs(): void
    {
        DB::statement('drop table ' . PolicyStore::TABLE);

        $this->interview(self::ORG, [12], 3.0);
        $this->interview(self::OTHER_ORG, [60], 3.0);

        $this->assertSame(0, Artisan::call('talent:interview-sweep', ['--dry-run' => true]));
        $out = Artisan::output();

        $this->assertStringContainsString('organisation 6: 1 owe a scorecard; 1 would be reminded', $out);
        $this->assertStringContainsString('organisation 7: 1 owe a scorecard; 1 would be reminded', $out);
    }
}
