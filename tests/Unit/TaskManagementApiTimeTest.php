<?php

namespace Tests\Unit;

use App\Support\TaskManagement\ApiTime;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * Every timestamp the task module sends is ISO-8601 with an offset (Track A6, 8 Dec 2026).
 *
 * Task times are stored as the app's wall clock with no zone attached ("2026-12-08 07:54:49"), and comments, the activity feed, audit rows, extension rows and backlog rows
 * were sent that way, so each browser guessed the zone: a phone in Kolkata read UTC times as local and showed a task created a moment ago as "6 h ago". `ApiTime::iso`
 * reads a zone-less value in the app's own zone and prints the offset, so the client no longer has to guess.
 */
class TaskManagementApiTimeTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_zone_less_string_is_read_in_a_utc_app_and_the_offset_is_printed(): void
    {
        config(['app.timezone' => 'UTC']);

        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso('2026-12-08 07:54:49'));
        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso('2026-12-08 07:54:49.393'), 'a datetime(3) value keeps its second, drops the fraction');
        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso('2026-12-08 07:54:49.393000'), 'a datetime(6) value too');
        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso('2026-12-08T07:54:49'), 'a T with no offset is still zone-less');
        $this->assertSame('2026-12-08T07:54:00+00:00', ApiTime::iso('2026-12-08 07:54'));
    }

    public function test_a_zone_less_string_is_read_in_the_app_zone_when_that_is_not_utc(): void
    {
        config(['app.timezone' => 'Asia/Kolkata']);

        $this->assertSame('2026-12-08T07:54:49+05:30', ApiTime::iso('2026-12-08 07:54:49'));
        $this->assertSame('2026-12-08T07:54:49+05:30', ApiTime::iso('2026-12-08 07:54:49.393'));
    }

    public function test_a_string_that_already_carries_an_offset_keeps_its_moment_and_its_offset(): void
    {
        config(['app.timezone' => 'Asia/Kolkata']);

        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso('2026-12-08T07:54:49+00:00'), 'not shifted into the app zone');
        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso('2026-12-08T07:54:49Z'));
        $this->assertSame('2026-12-08T13:24:49+05:30', ApiTime::iso('2026-12-08T13:24:49+05:30'));
        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso('2026-12-08T07:54:49.393000+00:00'));
    }

    public function test_a_carbon_or_a_datetime_prints_its_own_offset(): void
    {
        config(['app.timezone' => 'UTC']);

        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso(Carbon::parse('2026-12-08 07:54:49', 'UTC')));
        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso(CarbonImmutable::parse('2026-12-08 07:54:49', 'UTC')));
        $this->assertSame('2026-12-08T13:24:49+05:30', ApiTime::iso(new \DateTime('2026-12-08 13:24:49', new \DateTimeZone('Asia/Kolkata'))));
    }

    public function test_now_in_the_app_zone_reads_back_as_the_same_moment(): void
    {
        config(['app.timezone' => 'UTC']);
        Carbon::setTestNow('2026-12-08 07:54:49');

        $this->assertSame('2026-12-08T07:54:49+00:00', ApiTime::iso(now()));
    }

    public function test_nothing_in_nothing_out_and_no_moment_is_invented_for_text_that_is_not_a_time(): void
    {
        config(['app.timezone' => 'UTC']);

        $this->assertNull(ApiTime::iso(null));
        $this->assertNull(ApiTime::iso(''));
        $this->assertNull(ApiTime::iso('   '));
        $this->assertNull(ApiTime::iso('not a time'));
        $this->assertNull(ApiTime::iso('0000-00-00 00:00:00'), 'the zero date a loose MariaDB column can hold is no moment');
    }
}
