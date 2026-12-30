<?php

namespace Tests\Unit\TaskManagement;

use App\Services\TaskManagement\FindingTaskKey;
use DateTimeImmutable;
use Tests\TestCase;

/**
 * The idempotency key of "Create task" on a finding (30 Dec 2026): what it is made of, and that each part changes it.
 *
 * The create route keeps the key in a varchar(100) and answers a key it has seen with its first task, so the key has to be the same for the same finding, person and week, and
 * different for every other combination, and never longer than the column.
 */
class FindingTaskKeyTest extends TestCase
{
    private const FP = 'hr.task_workflow:overdue:t6:organization0:';

    private function at(string $day): DateTimeImmutable
    {
        return new DateTimeImmutable($day . ' 09:00:00');
    }

    public function test_the_key_is_the_same_all_week_for_the_same_finding_and_person(): void
    {
        // 28 Dec 2026 is the Monday of ISO week 53 and 3 Jan 2027, a Sunday, is still in it.
        $monday = FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-28'));
        $this->assertSame($monday, FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30')));
        $this->assertSame($monday, FindingTaskKey::for(6, 28, self::FP, $this->at('2027-01-03')), 'the ISO year, not the calendar year: 3 Jan 2027 is still 2026 week 53');
        $this->assertStringEndsWith(':u28:2026-W53', $monday);
    }

    public function test_the_key_changes_with_the_week_the_person_the_organisation_and_the_finding(): void
    {
        $base = FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'));

        $this->assertNotSame($base, FindingTaskKey::for(6, 28, self::FP, $this->at('2027-01-04')), 'next week the same finding offers the button again');
        $this->assertStringEndsWith(':u28:2027-W01', FindingTaskKey::for(6, 28, self::FP, $this->at('2027-01-04')));
        $this->assertNotSame($base, FindingTaskKey::for(6, 29, self::FP, $this->at('2026-12-30')), 'another person');
        $this->assertNotSame($base, FindingTaskKey::for(7, 28, self::FP, $this->at('2026-12-30')), 'another organisation');
        $this->assertNotSame($base, FindingTaskKey::for(6, 28, 'hr.task_workflow:blocked:t6:organization0:', $this->at('2026-12-30')), 'another finding');
        $this->assertNotSame($base, FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'), 2), 'the next attempt, after the first task was deleted');
        $this->assertStringEndsWith(':a2', FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'), 2));
        $this->assertSame($base, FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'), 1), 'the first attempt has no suffix');
    }

    public function test_the_key_fits_the_column_even_for_the_longest_inputs(): void
    {
        $long = 'platform.scheduler_reliability:' . str_repeat('x', 120) . ':';
        $key = FindingTaskKey::for(2147483647, 2147483647, $long, $this->at('2026-12-30'), 6);

        $this->assertLessThan(FindingTaskKey::MAX_LENGTH, strlen($key));
        $this->assertLessThan(FindingTaskKey::MAX_LENGTH, strlen(FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'))));
        $this->assertMatchesRegularExpression('/^finding:[0-9a-f]{24}:u\d+:\d{4}-W\d{2}(:a\d+)?$/', $key, 'nothing of the fingerprint itself is in the key');
    }

    public function test_the_key_cannot_be_made_without_the_application_secret(): void
    {
        // The same inputs under another application key give another key: a colleague who knows the finding, the person and the week still cannot post a create under somebody's key.
        config(['app.key' => 'base64:one-key']);
        $one = FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'));
        config(['app.key' => 'base64:another-key']);
        $other = FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'));

        $this->assertNotSame($one, $other);
        $this->assertNotSame('finding:' . substr(sha1('6|' . self::FP), 0, 24) . ':u28:2026-W53', $one, 'not a bare hash of tenant and fingerprint');
    }

    public function test_the_readable_parts_are_not_trusted_the_user_the_week_and_the_attempt_are_inside_the_hash(): void
    {
        // The review of 30 Dec 2026: with only tenant and fingerprint in the hash, a colleague handed HIS key could swap `u29` for `u28` and hold the other person's real key.
        $bob = FindingTaskKey::for(6, 29, self::FP, $this->at('2026-12-30'));
        $ann = FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'));
        $digest = static fn (string $key): string => explode(':', $key)[1];

        $this->assertNotSame($ann, str_replace(':u29:', ':u28:', $bob), 'editing the readable user part does not give the other person\'s key');
        $this->assertNotSame($digest($ann), $digest($bob), 'the hash itself belongs to one person');
        $this->assertNotSame($digest($ann), $digest(FindingTaskKey::for(6, 28, self::FP, $this->at('2027-01-04'))), 'and to one week');
        $this->assertNotSame($digest($ann), $digest(FindingTaskKey::for(6, 28, self::FP, $this->at('2026-12-30'), 2)), 'and to one attempt');
        $this->assertNotSame($ann, str_replace('2026-W53', '2027-W01', $ann), 'a week edited by hand is no key either');
        $this->assertNotSame(FindingTaskKey::for(6, 28, self::FP, $this->at('2027-01-04')), str_replace('2026-W53', '2027-W01', $ann), 'not even next week\'s real key');
    }

    public function test_the_week_turns_on_monday_midnight_and_across_the_new_year(): void
    {
        $utc = new \DateTimeZone('UTC');

        $this->assertStringEndsWith(':u28:2026-W52', FindingTaskKey::for(6, 28, self::FP, new DateTimeImmutable('2026-12-27 23:59:59', $utc)), 'Sunday 27 Dec is the last day of week 52');
        $this->assertStringEndsWith(':u28:2026-W53', FindingTaskKey::for(6, 28, self::FP, new DateTimeImmutable('2026-12-28 00:00:00', $utc)), 'Monday 28 Dec starts week 53');
        $this->assertStringEndsWith(':u28:2026-W53', FindingTaskKey::for(6, 28, self::FP, new DateTimeImmutable('2027-01-03 23:59:59', $utc)), 'Sunday 3 Jan 2027 is still 2026 week 53');
        $this->assertStringEndsWith(':u28:2027-W01', FindingTaskKey::for(6, 28, self::FP, new DateTimeImmutable('2027-01-04 00:00:00', $utc)), 'Monday 4 Jan 2027 starts 2027 week 1');
    }
}
