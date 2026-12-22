<?php

namespace Tests\Unit\MasterSetup;

use App\Services\Leave\Policy\AccrualPolicy;
use App\Services\Leave\Policy\LeaveAccrual;
use App\Services\Leave\Policy\LeaveRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The PHP leave engine against the independent reference calculator: the SAME 71 hand-worked cases (`ms_oracle_cases.json`, produced and proven by `ms_oracle.py`, a Python file that
 * shares no code with the application) are fed to `LeaveAccrual::compute` (58 `cycle_summary`) and `LeaveRules::splitForRequest` (13 `apply_request`), and EVERY key of `expected` must
 * match exactly. One data-provider row per case, so a failure names the case (YR-01, JN-12 ...).
 *
 * A case that disagrees means one side is wrong: re-work the case's `workings` by hand before touching either; never edit an expectation to make this pass.
 *
 * The same discipline for an ENGINE START with an opening balance (the engine turned on part-way through a year): `data/engine_start_cases.json` holds hand-worked cases with their
 * workings; the Python oracle does not model a start, so those expectations were worked out on paper.
 */
class LeaveAccrualOracleTest extends TestCase
{
    // This repository tracks documents under BOTH "Docs/" and "docs/" (two folders on a Linux checkout, one on Windows), and this file is tracked under the capital-D spelling. The test looks
    // under whichever spelling exists, so moving the file between the two never makes it fail on CI only.
    private const FILE = 'platform-services/master-setup/_evidence/oracle/ms_oracle_cases.json';

    private const START_FILE = 'tests/Unit/MasterSetup/data/engine_start_cases.json';

    /** @return array<string, mixed> */
    private static function document(): array
    {
        $path = dirname(__DIR__, 3) . '/Docs/' . self::FILE;
        foreach (['Docs', 'docs'] as $folder) {
            if (is_file(dirname(__DIR__, 3) . '/' . $folder . '/' . self::FILE)) {
                $path = dirname(__DIR__, 3) . '/' . $folder . '/' . self::FILE;
                break;
            }
        }
        self::assertFileExists($path);
        $doc = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);

        return $doc;
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function cases(): iterable
    {
        foreach (self::document()['cases'] as $case) {
            yield $case['id'] => [$case];
        }
    }

    /** @return array<string, mixed> */
    private static function startDocument(): array
    {
        $path = dirname(__DIR__, 3) . '/' . self::START_FILE;
        self::assertFileExists($path);
        $doc = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);

        return $doc;
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function startCases(): iterable
    {
        foreach (self::startDocument()['cases'] as $case) {
            yield $case['id'] => [$case];
        }
    }

    public function test_the_file_holds_all_71_cases(): void
    {
        $cases = self::document()['cases'];
        $kinds = array_count_values(array_column($cases, 'kind'));

        $this->assertCount(71, $cases, 'the oracle file must hold the 71 cases; a smaller file would make this suite pass vacuously');
        $this->assertSame(58, $kinds['cycle_summary'] ?? 0);
        $this->assertSame(13, $kinds['apply_request'] ?? 0);
        $this->assertCount(71, array_unique(array_column($cases, 'id')), 'case ids must be unique');
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function test_php_gives_the_oracle_answer(array $case): void
    {
        $in = $case['inputs'];
        $expected = $case['expected'];

        if ($case['kind'] === 'cycle_summary') {
            $actual = LeaveAccrual::compute(
                AccrualPolicy::fromOracle($in['policy']),
                $in['employee']['join_date'],
                $in['employee']['exit_date'] ?? null,
                $in['usage'],
                $in['as_of'],
                $in['fy_start_month'] ?? 4,
            );
        } else {
            $this->assertSame('apply_request', $case['kind']);
            $actual = LeaveRules::splitForRequest(AccrualPolicy::fromOracle($in['policy']), $in['state']['balance'], $in['request_days']);
        }

        $this->assertSame([], array_values(array_diff(array_keys($expected), array_keys($actual))), $case['id'] . ': a key of `expected` is missing from the result');
        $this->assertSame([], array_values(array_diff(array_keys($actual), array_keys($expected))), $case['id'] . ': the result has a key the oracle does not');
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $actual[$key], $case['id'] . ' [' . $case['description'] . '] key `' . $key . '`: ' . $case['workings']);
        }
    }

    public function test_the_start_file_holds_its_hand_worked_cases(): void
    {
        $cases = self::startDocument()['cases'];
        $ids = array_column($cases, 'id');

        $this->assertGreaterThanOrEqual(17, count($cases), 'the engine-start cases must not shrink: a smaller file would make this suite pass vacuously');
        $this->assertSame($ids, array_values(array_unique($ids)), 'case ids must be unique');
        foreach ($cases as $case) {
            $this->assertNotSame('', trim((string) $case['workings']), $case['id'] . ' needs its workings written out');
            $this->assertSame('cycle_summary_with_start', $case['kind']);
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('startCases')]
    public function test_php_gives_the_hand_worked_answer_for_an_engine_start(array $case): void
    {
        $in = $case['inputs'];
        $expected = $case['expected'];

        $actual = LeaveAccrual::compute(
            AccrualPolicy::fromOracle($in['policy']),
            $in['employee']['join_date'],
            $in['employee']['exit_date'] ?? null,
            $in['usage'],
            $in['as_of'],
            $in['fy_start_month'],
            $in['start'],
        );

        $this->assertSame([], array_values(array_diff(array_keys($expected), array_keys($actual))), $case['id'] . ': a key of `expected` is missing from the result');
        $this->assertSame([], array_values(array_diff(array_keys($actual), array_keys($expected))), $case['id'] . ': the result has a key that was not expected');
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $actual[$key], $case['id'] . ' [' . $case['description'] . '] key `' . $key . '`: ' . $case['workings']);
        }
        $this->assertSame(
            $actual['carried_in'] + $actual['opening'] + $actual['entitlement_to_date'] - $actual['expired_so_far'] - $actual['used'],
            $actual['balance'],
            $case['id'] . ': balance = carried_in + opening + entitlement - expired - used',
        );
    }
}
