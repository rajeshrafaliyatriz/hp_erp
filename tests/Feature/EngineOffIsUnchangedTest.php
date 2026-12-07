<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * THE PROOF THAT ADDING THE SWITCHES CHANGED NOTHING (FO1a-c): with every switch off, the real gap trait answers byte for byte what it answered before the switches existed.
 *
 * "Before" is a frozen copy of the trait as it stood in commit f9c59715 (tests/Support/TodaysCompetencyGap.php; it differs from that commit only in its banner, namespace and trait
 * name). Both are run on the same rich in-memory world - NULL and 0 targets, self-ratings, the HR panel rating the person themselves, quiz results, ratings years old, a mean above
 * the bar with an item below it, an optional requirement, a competency with no items, two organisations - for three people and four roles, through BOTH methods the trait offers
 * (the per-person gap and the "who is below" audience), and the two JSON strings must be identical.
 *
 * "Every switch off" is checked in the four ways it can be true: the settings table does not exist (a database that has not been migrated), it exists and is empty (today on dev
 * and live), it holds explicit off values, and ANOTHER organisation has all three on (the switches of one organisation never reach another).
 */
class EngineOffIsUnchangedTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const ROLE_ENGINEER = 900;
    private const ROLE_ANALYST = 901;
    private const ROLE_EMPTY = 902;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Carbon::setTestNow('2026-12-05 12:00:00');
        $this->richWorld();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Tenant 6102 gets the same shape with competency ids + 100 (the competency table's id is global), so a leak between organisations would show. */
    private function richWorld(): void
    {
        $this->role(self::ROLE_ENGINEER, 'Engineer');
        $this->role(self::ROLE_ANALYST, 'Analyst');
        $this->role(self::ROLE_EMPTY, 'Nobody needs this');
        $this->person(self::PERSON_A, self::ROLE_ENGINEER);
        $this->person(self::PERSON_B, self::ROLE_ENGINEER);
        $this->person(self::PERSON_C, self::ROLE_ANALYST);

        foreach ([self::TENANT => 0, self::OTHER_TENANT => 100] as $tenant => $o) {
            $c1 = $this->competency($o + 1, 'Back-End Design', [1, 3], $tenant);
            $c2 = $this->competency($o + 2, 'Negotiation', [1], $tenant);
            $c3 = $this->competency($o + 3, 'Testing', [1], $tenant);
            $c4 = $this->competency($o + 4, 'Cloud', [1, 1], $tenant);
            $c5 = $this->competency($o + 5, 'Security', [2], $tenant);
            $this->competency($o + 6, 'No items at all', [], $tenant);
            $c7 = $this->competency($o + 7, 'Unrated', [1], $tenant);

            $this->needsLevel($o + 1, 3, true, self::ROLE_ENGINEER, $tenant);
            $this->needsLevel($o + 2, null, true, self::ROLE_ENGINEER, $tenant);       // no level
            $this->needsLevel($o + 3, 0, true, self::ROLE_ENGINEER, $tenant);          // a level of 0
            $this->needsLevel($o + 4, 3, true, self::ROLE_ENGINEER, $tenant);
            $this->needsLevel($o + 5, 4, false, self::ROLE_ENGINEER, $tenant);         // optional
            $this->needsLevel($o + 6, 2, true, self::ROLE_ENGINEER, $tenant);
            $this->needsLevel($o + 7, 2, true, self::ROLE_ENGINEER, $tenant);
            $this->needsLevel($o + 1, 5, true, self::ROLE_ANALYST, $tenant);
            $this->needsLevel($o + 2, null, false, self::ROLE_ANALYST, $tenant);

            // A: a real assessor, a person rating themselves, the HR panel about themselves, a quiz, a bulk script
            $this->rate(self::PERSON_A, $c1[0], 2, 'manual', 999, '2026-12-01 10:00:00', $tenant);
            $this->rate(self::PERSON_A, $c1[1], 3, 'manual', 999, '2026-12-01 10:00:00', $tenant);
            $this->rate(self::PERSON_A, $c2[0], 1, 'self', self::PERSON_A, '2026-11-01 10:00:00', $tenant);
            $this->rate(self::PERSON_A, $c3[0], 2, 'manual', self::PERSON_A, '2026-10-01 10:00:00', $tenant);
            $this->rate(self::PERSON_A, $c4[0], 5, 'lms_quiz', self::PERSON_A, '2026-12-02 10:00:00', $tenant);
            $this->rate(self::PERSON_A, $c4[1], 2, 'lms_quiz', self::PERSON_A, '2026-12-02 10:00:00', $tenant);
            $this->rate(self::PERSON_A, $c5[0], 3, 'self_assessment', self::PERSON_A, '2026-09-01 10:00:00', $tenant);
            // B: ratings years old, everything verified
            $this->rate(self::PERSON_B, $c1[0], 4, 'manual', 999, '2020-01-01 10:00:00', $tenant);
            $this->rate(self::PERSON_B, $c1[1], 4, 'manual', 999, '2020-01-01 10:00:00', $tenant);
            $this->rate(self::PERSON_B, $c2[0], 3, 'manual', 999, '2020-01-01 10:00:00', $tenant);
            $this->rate(self::PERSON_B, $c4[0], 3, 'manual', 998, '2021-06-01 10:00:00', $tenant);
            $this->rate(self::PERSON_B, $c4[1], 3, 'manual', 998, '2021-06-01 10:00:00', $tenant);
            $this->rate(self::PERSON_B, $c5[0], 5, 'manual', 999, '2026-12-03 10:00:00', $tenant);
            $this->rate(self::PERSON_B, $c7[0], 1, 'self', self::PERSON_B, '2026-12-03 10:00:00', $tenant);
            // C: nobody has rated them
        }
    }

    /** The two engines' answers for every person and role, plus the audience, as one JSON string each. @return array{0:string,1:string} */
    private function bothAnswers(): array
    {
        $real = $this->realEngine();
        $frozen = $this->todaysEngine();
        $mine = [];
        $theirs = [];

        foreach ([self::TENANT, self::OTHER_TENANT] as $tenant) {
            foreach ([self::PERSON_A, self::PERSON_B, self::PERSON_C] as $person) {
                foreach ([self::ROLE_ENGINEER, self::ROLE_ANALYST, self::ROLE_EMPTY] as $role) {
                    $mine[] = $real->gap($tenant, $person, $role);
                    $theirs[] = $frozen->gap($tenant, $person, $role);
                }
            }
            $o = $tenant === self::TENANT ? 0 : 100;
            foreach ([[1, 2, 3, 4, 5, 6, 7], [1], [2], [6, 7]] as $ids) {
                $ids = array_map(fn ($id) => $o + $id, $ids);
                $mine[] = $real->below($tenant, $ids);
                $theirs[] = $frozen->below($tenant, $ids);
            }
        }

        return [json_encode($mine), json_encode($theirs)];
    }

    private function assertIdenticalToToday(string $when): void
    {
        [$mine, $theirs] = $this->bothAnswers();

        $this->assertGreaterThan(2000, strlen($theirs), 'the world must produce real answers, or this proves nothing');
        $this->assertSame($theirs, $mine, "with every switch off ({$when}) the engine must answer exactly as it did before the switches existed");
    }

    public function test_the_settings_table_does_not_exist(): void
    {
        Schema::drop('s_competency_settings');

        $this->assertIdenticalToToday('no settings table');
    }

    public function test_the_settings_table_is_empty_as_it_is_on_dev_and_live_today(): void
    {
        $this->assertSame(0, DB::table('s_competency_settings')->count());

        $this->assertIdenticalToToday('no engine rows');
    }

    public function test_the_three_switches_are_stored_as_off(): void
    {
        foreach ([self::TENANT, self::OTHER_TENANT] as $tenant) {
            $this->setSwitch('no_target_is_not_met', false, $tenant);
            $this->setSwitch('self_rating_is_unverified', false, $tenant);
            $this->setSwitch('stale_after_days', 0, $tenant);
        }

        $this->assertIdenticalToToday('explicit off values');
    }

    public function test_another_organisation_having_every_switch_on_changes_nothing_here(): void
    {
        $this->setSwitch('no_target_is_not_met', true, self::OTHER_TENANT);
        $this->setSwitch('self_rating_is_unverified', true, self::OTHER_TENANT);
        $this->setSwitch('stale_after_days', 30, self::OTHER_TENANT);

        $real = $this->realEngine();
        $frozen = $this->todaysEngine();

        foreach ([self::PERSON_A, self::PERSON_B, self::PERSON_C] as $person) {
            foreach ([self::ROLE_ENGINEER, self::ROLE_ANALYST] as $role) {
                $this->assertSame(
                    json_encode($frozen->gap(self::TENANT, $person, $role)),
                    json_encode($real->gap(self::TENANT, $person, $role)),
                    "organisation " . self::TENANT . " must not feel organisation " . self::OTHER_TENANT . "'s switches"
                );
            }
        }
        $this->assertSame(json_encode($frozen->below(self::TENANT, [1, 2, 3, 4, 5, 6, 7])), json_encode($real->below(self::TENANT, [1, 2, 3, 4, 5, 6, 7])));

        // and the other organisation really does feel them (so this test cannot pass because the switches do nothing)
        $other = $real->gap(self::OTHER_TENANT, self::PERSON_A, self::ROLE_ENGINEER);
        $this->assertArrayHasKey('engine', $other);
        $this->assertNotSame(json_encode($frozen->gap(self::OTHER_TENANT, self::PERSON_A, self::ROLE_ENGINEER)), json_encode($other));
    }
}
