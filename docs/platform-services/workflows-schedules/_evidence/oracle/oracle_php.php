<?php

declare(strict_types=1);

/*
 * The PHP half of the schedule oracle (see README.md). It knows nothing about what the right answers are: it reads one JSON file of cases written by
 * run_oracle.py, calls the real App\Domain\Automation\Time classes, and prints ONE JSON document with what they answered. run_oracle.py holds the
 * independent answers (python-dateutil rrule + zoneinfo) and does the comparing.
 *
 *   php oracle_php.php <cases.json>
 *
 * Modes (the "mode" key of the JSON file):
 *   between     per case: ScheduleRule::fromArray, ScheduleCalculator::between over the window, next() at each "after" instant, upcoming() from one
 *   simulate    per case: the engine's loop, a clock stepped minute by minute, next() called once per fire to chain the occurrences
 *   local       per [date, time, zone]: ScheduleCalculator::localToUtc (the daylight-saving policy on its own, with no rule around it)
 *   offsets     per [zone, instant]: PHP's UTC offset (for classifying a disagreement as time-zone-data drift)
 *   transitions per zone: PHP's own list of offset changes in a window (for the time-zone-data agreement scan)
 *
 * Read-only: no database, no framework, no network. Every instant is a whole number of epoch seconds.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';

// Only for the oracle's own mutation check (run_oracle.py): ORACLE_CLASS_DIR names a folder with deliberately broken copies of the classes, which are then
// loaded instead of the real ones. Without it, the real classes under app/Domain/Automation/Time are used.
$classDir = (string) getenv('ORACLE_CLASS_DIR');
if ($classDir !== '') {
    spl_autoload_register(static function (string $class) use ($classDir): void {
        $prefix = 'App\\Domain\\Automation\\Time\\';
        if (str_starts_with($class, $prefix) && is_file($file = $classDir . '/' . substr($class, strlen($prefix)) . '.php')) {
            require $file;
        }
    }, true, true);
}

use App\Domain\Automation\Time\InvalidScheduleRule;
use App\Domain\Automation\Time\ScheduleCalculator;
use App\Domain\Automation\Time\ScheduleRule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

if ($argc < 2 || ! is_file($argv[1])) {
    fwrite(STDERR, "usage: php oracle_php.php <cases.json>\n");
    exit(2);
}

$input = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$calculator = new ScheduleCalculator();
$at = static fn (int $epoch): CarbonImmutable => CarbonImmutable::createFromTimestamp($epoch, 'UTC');

/** Is this what the contract promises: an immutable Carbon instant in the UTC zone? */
$isUtcInstant = static fn (mixed $value): bool => $value instanceof CarbonImmutable && $value->getTimezone()->getName() === 'UTC';

$rows = [];

switch ($input['mode']) {
    case 'between':
        foreach ($input['cases'] as $case) {
            $row = ['id' => $case['id']];
            try {
                $rule = ScheduleRule::fromArray($case['rule']);
                // The generator writes rules in normalised form, so normalising must not change them.
                $row['normalised_unchanged'] = $rule->toArray() === $case['rule'];
                // The same rule must also survive its own JSON.
                $row['round_trip'] = ScheduleRule::fromArray(json_decode(json_encode($rule->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR))->toArray() === $rule->toArray();

                $between = $calculator->between($rule, $at($case['after']), $at($case['to']), $case['limit']);
                $row['between'] = array_map(static fn (CarbonInterface $c): int => $c->getTimestamp(), $between);
                $row['shape_ok'] = array_reduce($between, static fn (bool $ok, mixed $c): bool => $ok && $isUtcInstant($c), true);

                $row['next'] = [];
                foreach ($case['afters'] as $after) {
                    $next = $calculator->next($rule, $at($after));
                    $row['shape_ok'] = $row['shape_ok'] && ($next === null || $isUtcInstant($next));
                    $row['next'][] = $next?->getTimestamp();
                }

                // the "next five times" a screen shows
                if (($case['upcoming_after'] ?? null) !== null) {
                    $upcoming = $calculator->upcoming($rule, $at($case['upcoming_after']), 5);
                    $row['shape_ok'] = $row['shape_ok'] && array_reduce($upcoming, static fn (bool $ok, mixed $c): bool => $ok && $isUtcInstant($c), true);
                    $row['upcoming'] = array_map(static fn (CarbonInterface $c): int => $c->getTimestamp(), $upcoming);
                }
            } catch (InvalidScheduleRule $e) {
                $row['error'] = ['invalid', $e->errors()];
            } catch (Throwable $e) {
                $row['error'] = ['exception', get_class($e) . ': ' . $e->getMessage()];
            }
            $rows[] = $row;
        }
        break;

    case 'simulate':
        foreach ($input['cases'] as $case) {
            $rule = ScheduleRule::fromArray($case['rule']);
            // Activation computes the first fire from "now" (nothing is back-filled); then every minute the clock asks "is the next fire due?", and when it
            // is, records it and asks for the first slot after now.
            $nextFire = $calculator->next($rule, $at($case['activated_at']))?->getTimestamp();
            $fires = [];
            $calls = 1;
            $ticks = 0;
            for ($now = $case['first_tick']; $now <= $case['last_tick']; $now += 60) {
                $ticks++;
                if ($nextFire !== null && $nextFire <= $now) {
                    $fires[] = $nextFire;
                    $nextFire = $calculator->next($rule, $at($now))?->getTimestamp();
                    $calls++;
                }
            }
            $rows[] = ['id' => $case['id'], 'fires' => $fires, 'next_calls' => $calls, 'ticks' => $ticks];
        }
        break;

    case 'local':
        foreach ($input['queries'] as $query) { // [date, time, zone]
            try {
                $instant = $calculator->localToUtc($query[0], $query[1], $query[2]);
                $rows[] = $isUtcInstant($instant) ? $instant->getTimestamp() : 'not a UTC CarbonImmutable';
            } catch (Throwable $e) {
                $rows[] = get_class($e) . ': ' . $e->getMessage();
            }
        }
        break;

    case 'offsets':
        foreach ($input['queries'] as $query) {
            try {
                $offset = (new DateTimeZone($query[0]))->getOffset(new DateTimeImmutable('@' . $query[1]));
            } catch (Throwable) {
                $offset = null;
            }
            $rows[] = $offset;
        }
        break;

    case 'transitions':
        foreach ($input['zones'] as $zone) {
            try {
                $list = (new DateTimeZone($zone))->getTransitions($input['begin'], $input['end']);
                $rows[] = ['zone' => $zone, 'transitions' => array_map(static fn (array $t): array => [$t['ts'], $t['offset']], $list)];
            } catch (Throwable $e) {
                $rows[] = ['zone' => $zone, 'error' => $e->getMessage()];
            }
        }
        break;

    default:
        fwrite(STDERR, 'unknown mode ' . ($input['mode'] ?? '(none)') . "\n");
        exit(2);
}

echo json_encode([
    'php' => PHP_VERSION,
    'tzdb' => timezone_version_get(),
    'default_timezone' => date_default_timezone_get(),
    'classes_from' => (new ReflectionClass(ScheduleCalculator::class))->getFileName(),
    'rows' => $rows,
], JSON_THROW_ON_ERROR);
