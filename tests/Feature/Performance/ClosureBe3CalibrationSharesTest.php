<?php

namespace Tests\Feature\Performance;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * T-B25, the shares of a calibration session (contract C2 of the BE-3 / FE-2 contract, 24 Dec 2026).
 *
 * `distribution_target` of a calibration session was "an array" and nothing more: a target of 10, 20, 50, 15 and 400 was stored and the grid then compared real ratings with it. When a target is
 * given (not null) it is now one number for each share, each from 0 to 100, and the shares add up to 100 (less than 0.01 away is allowed, for shares typed with decimals); otherwise the answer is
 * a 422 with one of two sentences and nothing is written. The keys are the screen's own (the five rating words, '5' down to '1'): none is invented or renamed. No target (null, or none sent) is
 * allowed on a create and on an update, and a session without one still saves.
 *
 * Real requests over the real route table, as HR (who may write a calibration session).
 */
class ClosureBe3CalibrationSharesTest extends TeamScopeWorldTestCase
{
    private const NOT_100 = 'The shares must add up to 100. They add up to %s.';

    private const EACH_SHARE = 'Each share must be a number between 0 and 100.';

    private int $cycle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->cycle = $this->cycle('FY26 calibration');
    }

    /** @param array<string, mixed> $over */
    private function create(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->api($this->hema, 'POST', '/performance/calibration-sessions', $over + ['name' => 'Engineering calibration', 'cycle_id' => $this->cycle]);
    }

    /** A session that exists already, with a target that is stored as the screen stores it. */
    private function sessionWithTarget(?array $target = ['5' => 10, '4' => 20, '3' => 50, '2' => 15, '1' => 5]): int
    {
        return (int) DB::table('s_performance_calibration_sessions')->insertGetId([
            'sub_institute_id' => self::ORG, 'cycle_id' => $this->cycle, 'name' => 'Existing session', 'status' => 'scheduled', 'participant_count' => 0,
            'distribution_target' => $target === null ? null : json_encode($target), 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function update(int $session, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->api($this->hema, 'PUT', '/performance/calibration-sessions/' . $session, $body);
    }

    private function storedTarget(int $session): ?array
    {
        $raw = DB::table('s_performance_calibration_sessions')->where('id', $session)->value('distribution_target');

        return $raw === null ? null : json_decode((string) $raw, true);
    }

    /* ------------------------------------------------------------------ what is accepted */

    /** @return array<string, array{0: array<string|int, mixed>}> */
    public static function targetsThatAreAccepted(): array
    {
        return [
            'exactly 100'                                  => [['5' => 10, '4' => 20, '3' => 40, '2' => 20, '1' => 10]],
            'shares with decimals that add up'             => [['5' => 12.5, '4' => 17.5, '3' => 50, '2' => 15, '1' => 5]],
            '0.005 over (less than 0.01 away)'             => [['5' => 10, '4' => 20, '3' => 40, '2' => 20, '1' => 10.005]],
            '0.005 under (less than 0.01 away)'            => [['5' => 10, '4' => 20, '3' => 40, '2' => 20, '1' => 9.995]],
            'one share holds everything (0 and 100 count)' => [['5' => 0, '4' => 0, '3' => 100, '2' => 0, '1' => 0]],
            'shares typed as numeric text'                 => [['5' => '10', '4' => '20', '3' => '50', '2' => '15', '1' => '5']],
            'other keys than the five words (not renamed)' => [['top' => 50, 'rest' => 50]],
            'the same, with the sum worked out in floats'  => [['5' => 33.33, '4' => 33.33, '3' => 33.34, '2' => 0, '1' => 0]],
        ];
    }

    /** @param array<string|int, mixed> $target */
    #[DataProvider('targetsThatAreAccepted')]
    public function test_a_target_that_adds_up_to_100_is_saved_on_a_create(array $target): void
    {
        $response = $this->create(['distribution_target' => $target]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $session = (int) $response->json('data.id');
        $this->assertEquals($target, $this->storedTarget($session), 'the target is stored exactly as it was sent: no key is invented or renamed');
        $this->assertEquals($target, $response->json('data.distribution_target'));
    }

    /** @param array<string|int, mixed> $target */
    #[DataProvider('targetsThatAreAccepted')]
    public function test_a_target_that_adds_up_to_100_is_saved_on_an_update(array $target): void
    {
        $session = $this->sessionWithTarget();

        $response = $this->update($session, ['distribution_target' => $target]);

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertEquals($target, $this->storedTarget($session));
    }

    public function test_a_session_with_no_target_still_saves_on_a_create_and_on_an_update(): void
    {
        $withNull = $this->create(['distribution_target' => null]);
        $without = $this->create(['name' => 'No target at all']);

        $this->assertSame(201, $withNull->getStatusCode(), $withNull->getContent());
        $this->assertNull($this->storedTarget((int) $withNull->json('data.id')));
        $this->assertSame(201, $without->getStatusCode(), $without->getContent());
        $this->assertNull($this->storedTarget((int) $without->json('data.id')));

        // an update that does not mention the target leaves it alone; one that sends null clears it
        $session = $this->sessionWithTarget();
        $this->assertSame(200, $this->update($session, ['notes' => 'Only the notes'])->getStatusCode());
        $this->assertSame(['5' => 10, '4' => 20, '3' => 50, '2' => 15, '1' => 5], $this->storedTarget($session), 'an update that says nothing about the target keeps it');

        $cleared = $this->update($session, ['distribution_target' => null]);
        $this->assertSame(200, $cleared->getStatusCode(), $cleared->getContent());
        $this->assertNull($this->storedTarget($session), 'null is "no target"');
    }

    /* ------------------------------------------------------------------ what is refused: the sum */

    /** @return array<string, array{0: array<string|int, mixed>, 1: string}> the target and the sum the sentence names */
    public static function targetsThatDoNotAddUp(): array
    {
        return [
            '101'                              => [['5' => 10, '4' => 20, '3' => 51, '2' => 15, '1' => 5], '101'],
            '99'                               => [['5' => 10, '4' => 20, '3' => 49, '2' => 15, '1' => 5], '99'],
            '99.99 is 0.01 away'               => [['5' => 10, '4' => 20, '3' => 39.99, '2' => 20, '1' => 10], '99.99'],
            '100.01 is 0.01 away'              => [['5' => 10, '4' => 20, '3' => 40.01, '2' => 20, '1' => 10], '100.01'],
            'three thirds typed to 2 decimals' => [['5' => 33.33, '4' => 33.33, '3' => 33.33, '2' => 0, '1' => 0], '99.99'],
            // 10001 and 9999 hundredths: added as floats they come to 100.00999999999999 and 99.990000000000009, which are LESS than 0.01 away from 100 until the sum is rounded
            'float error must not let 100.01 through' => [['5' => 19.13, '4' => 53.28, '3' => 11.66, '2' => 14.44, '1' => 1.5], '100.01'],
            'float error must not let 99.99 through'  => [['5' => 84.38, '4' => 6.79, '3' => 3.04, '2' => 5.78], '99.99'],
            'a sum with one decimal'           => [['5' => 50, '4' => 50, '3' => 50.5], '150.5'],
            'an empty object adds up to 0'     => [[], '0'],
            'everything left at 0'             => [['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0], '0'],
        ];
    }

    /** @param array<string|int, mixed> $target */
    #[DataProvider('targetsThatDoNotAddUp')]
    public function test_a_target_that_does_not_add_up_to_100_is_refused_on_a_create_with_the_sentence_and_nothing_is_written(array $target, string $sum): void
    {
        $before = DB::table('s_performance_calibration_sessions')->count();

        $response = $this->create(['distribution_target' => $target]);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertSame(sprintf(self::NOT_100, $sum), $response->json('message'));
        $this->assertSame($before, DB::table('s_performance_calibration_sessions')->count(), 'no session was written');
        $this->assertSame(0, DB::table('s_performance_activity_log')->where('action', 'created_calibration_session')->count());
    }

    /** @param array<string|int, mixed> $target */
    #[DataProvider('targetsThatDoNotAddUp')]
    public function test_a_target_that_does_not_add_up_to_100_is_refused_on_an_update_with_the_sentence_and_nothing_is_written(array $target, string $sum): void
    {
        $session = $this->sessionWithTarget();
        $logged = DB::table('s_performance_activity_log')->count();

        $response = $this->update($session, ['name' => 'Renamed in the same save', 'distribution_target' => $target]);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertSame(sprintf(self::NOT_100, $sum), $response->json('message'));
        $this->assertSame(['5' => 10, '4' => 20, '3' => 50, '2' => 15, '1' => 5], $this->storedTarget($session), 'the target is as it was');
        $this->assertSame('Existing session', DB::table('s_performance_calibration_sessions')->where('id', $session)->value('name'), 'and so is every other field: the save is refused whole');
        $this->assertSame($logged, DB::table('s_performance_activity_log')->count(), 'nothing was recorded');
    }

    /* ------------------------------------------------------------------ what is refused: a share that is not a number from 0 to 100 */

    /** @return array<string, array{0: array<string|int, mixed>}> */
    public static function targetsWithABadShare(): array
    {
        return [
            'a negative share that still adds up to 100' => [['5' => 120, '4' => -20, '3' => 0]],
            'a negative share'                           => [['5' => -10, '4' => 60, '3' => 50]],
            'a share over 100'                           => [['5' => 101, '4' => 0, '3' => 0, '2' => 0, '1' => 0]],
            'a share over 100 that the others cancel'    => [['5' => 150, '4' => -50]],
            'a word'                                     => [['5' => 'ten', '4' => 20, '3' => 70]],
            'a number followed by a word'                => [['5' => '10 percent', '4' => 90]],
            'true'                                       => [['5' => true, '4' => 99]],
            'null in place of a share'                   => [['5' => null, '4' => 100]],
            'a list in place of a share'                 => [['5' => [50], '4' => 50]],
            'an empty text'                              => [['5' => '', '4' => 100]],
        ];
    }

    /** @param array<string|int, mixed> $target */
    #[DataProvider('targetsWithABadShare')]
    public function test_a_share_that_is_not_a_number_from_0_to_100_is_refused_on_a_create_and_on_an_update(array $target): void
    {
        $before = DB::table('s_performance_calibration_sessions')->count();
        $created = $this->create(['distribution_target' => $target]);

        $this->assertSame(422, $created->getStatusCode(), $created->getContent());
        $this->assertSame(self::EACH_SHARE, $created->json('message'));
        $this->assertSame($before, DB::table('s_performance_calibration_sessions')->count());

        $session = $this->sessionWithTarget();
        $updated = $this->update($session, ['distribution_target' => $target]);

        $this->assertSame(422, $updated->getStatusCode(), $updated->getContent());
        $this->assertSame(self::EACH_SHARE, $updated->json('message'));
        $this->assertSame(['5' => 10, '4' => 20, '3' => 50, '2' => 15, '1' => 5], $this->storedTarget($session));
    }

    public function test_an_update_records_a_changed_target_as_a_change_and_an_unchanged_one_as_none(): void
    {
        // the audit diff compares text and the target is an array on both sides: it was a 500 for any update that carried a target (24 Dec 2026)
        $session = $this->sessionWithTarget(['5' => 10, '4' => 20, '3' => 50, '2' => 15, '1' => 5]);

        $same = $this->update($session, ['distribution_target' => ['5' => 10, '4' => 20, '3' => 50, '2' => 15, '1' => 5]]);
        $this->assertSame(200, $same->getStatusCode(), $same->getContent());
        $this->assertSame(0, DB::table('s_performance_activity_log')->where('action', 'updated_calibration_session')->count(), 'the same target is no change');

        $changed = $this->update($session, ['distribution_target' => ['5' => 15, '4' => 25, '3' => 40, '2' => 15, '1' => 5]]);
        $this->assertSame(200, $changed->getStatusCode(), $changed->getContent());

        $entries = DB::table('s_performance_activity_log')->where('action', 'updated_calibration_session')->get();
        $this->assertCount(1, $entries);
        $changes = json_decode((string) $entries[0]->changes, true);
        $this->assertSame(['distribution_target'], array_column($changes, 'field'));
        $this->assertSame('Distribution Target', $changes[0]['label']);
        $this->assertSame(['5' => 15, '4' => 25, '3' => 40, '2' => 15, '1' => 5], json_decode((string) $changes[0]['new'], true));
        $this->assertSame(['5' => 10, '4' => 20, '3' => 50, '2' => 15, '1' => 5], json_decode((string) $changes[0]['old'], true));
    }

    public function test_the_refusal_names_the_field_so_a_screen_can_put_it_beside_the_boxes(): void
    {
        $response = $this->create(['distribution_target' => ['5' => 10]]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame([sprintf(self::NOT_100, '10')], $response->json('errors.distribution_target'));
    }

    public function test_a_locked_session_is_still_refused_as_a_locked_session_before_its_target_is_looked_at(): void
    {
        $session = $this->sessionWithTarget();
        DB::table('s_performance_calibration_sessions')->where('id', $session)->update(['status' => 'locked']);

        $response = $this->update($session, ['distribution_target' => ['5' => 10]]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('A locked session cannot be edited', $response->json('message'));
    }

    public function test_the_grid_still_reads_a_valid_target(): void
    {
        $created = $this->create(['distribution_target' => ['5' => 10, '4' => 20, '3' => 40, '2' => 20, '1' => 10]]);
        $session = (int) $created->json('data.id');

        $grid = $this->api($this->hema, 'GET', '/performance/calibration-sessions/' . $session . '/grid');

        $this->assertSame(200, $grid->getStatusCode(), $grid->getContent());
        $this->assertSame([10.0, 20.0, 40.0, 20.0, 10.0], array_map('floatval', array_column($grid->json('data.distribution'), 'target_pct')), 'bands 5 down to 1 carry the shares');
    }
}
