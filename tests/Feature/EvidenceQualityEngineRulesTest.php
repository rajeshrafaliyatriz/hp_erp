<?php

namespace Tests\Feature;

use App\Services\Competency\CommandCenterService;
use App\Services\Competency\EngineRules;
use Tests\Support\BuildsCompetencyEngineWorld;
use Tests\TestCase;

/**
 * THE DASHBOARD'S SECOND COPY OF THE SELF-RATING RULE AGREES WITH EngineRules (FO1d, Dashboard part - Track J, 5 Dec 2026).
 *
 * CommandCenterService::evidenceQuality() counts "self-reported" ratings in SQL (QF29: the source says so, OR the person who gave the rating is the person it is about). EngineRules::isSelfRating
 * is the same rule in PHP for the engine, with ONE difference found in the data: a quiz result (source lms_quiz) is a test and is never "self", even though QuizScoringService stores the learner
 * as the assessor (4 live tenant-6 ratings).
 *
 *   every switch off (or none handed in)   today's SQL, unchanged: the quiz stays counted as self-reported - "keep today's number when off"
 *   a switch on                            the count follows EngineRules::isSelfRating exactly, for every source spelling and every assessor
 *
 * evidenceQuality() is private and reads one table, so it is called through reflection on an instance built without its constructor (as tests/Feature/EvidenceQualityTest.php does).
 */
class EvidenceQualityEngineRulesTest extends TestCase
{
    use BuildsCompetencyEngineWorld;

    private const ON = ['no_target_is_not_met' => false, 'self_rating_is_unverified' => true, 'stale_after_days' => 0];
    private const OFF = ['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 0];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCompetencyEngineWorld();
    }

    /** @param list<int> $userIds */
    private function quality(array $userIds, ?array $switches = null, bool $passSwitches = true): array
    {
        $service = (new \ReflectionClass(CommandCenterService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($service, 'evidenceQuality');

        return $passSwitches ? $method->invoke($service, self::TENANT, $userIds, $switches) : $method->invoke($service, self::TENANT, $userIds);
    }

    /** One rating by `$source`, given by nobody / the person / somebody else, about a person nobody else has rated. @return array{0:int,1:?int} user and assessor */
    private function oneRating(int $item, int $user, string $source, string $assessor): array
    {
        $assessorId = match ($assessor) {
            'nobody' => null,
            'the person' => $user,
            default => 777,
        };
        $this->rate($user, $item, 3, $source, $assessorId);

        return [$user, $assessorId];
    }

    public function test_with_a_switch_on_the_count_follows_engine_rules_for_every_source_and_assessor(): void
    {
        [$item] = $this->competency(1, 'Comp', [1]);
        $user = 2000;
        $checked = 0;

        foreach (['self', 'self_assessment', 'manual', 'assessment', 'lms_quiz', 'hr', 'manager', 'kasba_library', 'SELF', ' self ', 'LMS_QUIZ'] as $source) {
            foreach (['nobody', 'the person', 'somebody else'] as $assessor) {
                $user++;
                [, $assessorId] = $this->oneRating($item, $user, $source, $assessor);

                $q = $this->quality([$user], self::ON);

                $this->assertSame(
                    EngineRules::isSelfRating($source, $assessorId, $user) ? 1 : 0,
                    $q['self_reported'],
                    sprintf("source '%s', assessor %s: the SQL must say what EngineRules::isSelfRating says", $source, $assessor)
                );
                $this->assertSame(1 - $q['self_reported'], $q['assessor_rated']);
                $checked++;
            }
        }

        $this->assertSame(33, $checked);
    }

    public function test_the_quiz_is_the_one_case_where_off_and_on_differ(): void
    {
        [$item] = $this->competency(1, 'Comp', [1]);
        $this->rate(self::PERSON_A, $item, 4, 'lms_quiz', self::PERSON_A);

        $this->assertSame(1, $this->quality([self::PERSON_A], null, false)['self_reported'], 'called the old way (no switches): today\'s number');
        $this->assertSame(1, $this->quality([self::PERSON_A], null)['self_reported'], 'null switches: today\'s number');
        $this->assertSame(1, $this->quality([self::PERSON_A], self::OFF)['self_reported'], 'every switch off: today\'s number');

        // any one switch being on is enough: the three are one engine
        foreach ([['self_rating_is_unverified' => true], ['no_target_is_not_met' => true], ['stale_after_days' => 180]] as $on) {
            $this->assertSame(0, $this->quality([self::PERSON_A], $on + self::OFF)['self_reported'], 'a quiz is a test, never a self-rating: ' . json_encode($on));
        }
    }

    public function test_with_every_switch_off_the_count_is_todays_rule_for_every_canonical_source(): void
    {
        [$item] = $this->competency(1, 'Comp', [1]);
        $user = 3000;

        foreach (['self', 'self_assessment', 'manual', 'assessment', 'lms_quiz', 'hr', 'manager'] as $source) {
            foreach (['nobody', 'the person', 'somebody else'] as $assessor) {
                $user++;
                [, $assessorId] = $this->oneRating($item, $user, $source, $assessor);

                $todays = in_array($source, ['self', 'self_assessment'], true) || ($assessorId !== null && $assessorId === $user);

                $this->assertSame($todays ? 1 : 0, $this->quality([$user], self::OFF)['self_reported'], "off, source '$source', assessor $assessor");
                $this->assertSame($todays ? 1 : 0, $this->quality([$user], null, false)['self_reported'], "old call, source '$source', assessor $assessor");
            }
        }
    }
}
