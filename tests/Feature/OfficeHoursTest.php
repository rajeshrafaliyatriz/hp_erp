<?php

namespace Tests\Feature;

use App\Domain\Gtm\Booking\BookingLinks;
use App\Domain\Gtm\Booking\OfficeHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The days and hours a call can be booked, read from what HR set up (31 Dec 2026): the most common weekly pattern of the organisation's active people, hours from the pattern, else from the people,
 * else from the shift master, else 09:00 to 18:00; nobody recorded: Monday to Friday, said to be a default. Reads only.
 */
class OfficeHoursTest extends TestCase
{
    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
            foreach (self::DAYS as $day) {
                $t->tinyInteger($day)->nullable();
                $t->string($day.'_in_date')->nullable();
                $t->string($day.'_out_date')->nullable();
            }
        });
    }

    /** @param array<string, array{0: ?string, 1: ?string}> $week weekday => [in, out] for each working day */
    private function people(array $week, int $count, int $tenant = 6, int $status = 1, ?string $deleted = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            $row = ['sub_institute_id' => $tenant, 'status' => $status, 'deleted_at' => $deleted];
            foreach ($week as $day => [$in, $out]) {
                $row[$day] = 1;
                $row[$day.'_in_date'] = $in;
                $row[$day.'_out_date'] = $out;
            }
            DB::table('tbluser')->insert($row);
        }
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    private function days(array $names, ?string $in, ?string $out): array
    {
        return array_fill_keys($names, [$in, $out]);
    }

    private const MON_FRI = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'];

    public function test_the_most_common_pattern_of_the_active_people_wins(): void
    {
        $this->people($this->days(self::MON_FRI, '09:00:00', '18:00:00'), 5);
        $this->people($this->days([...self::MON_FRI, 'saturday'], '10:00:00', '19:00:00'), 2);

        $o = OfficeHours::for(6);

        $this->assertSame(['hr', 'Monday to Friday, 09:00 to 18:00', 'Asia/Kolkata'], [$o['source'], $o['summary'], $o['timezone']]);
        $this->assertSame([1, 2, 3, 4, 5], array_keys($o['days']));
    }

    public function test_a_shorter_saturday_is_its_own_run_and_business_hours_group_equal_days(): void
    {
        $this->people($this->days(self::MON_FRI, '09:00:00', '18:00:00') + ['saturday' => ['09:00:00', '14:00:00']], 4);

        $o = OfficeHours::for(6);

        $this->assertSame('Monday to Friday, 09:00 to 18:00; Saturday, 09:00 to 14:00', $o['summary']);
        $this->assertSame([
            ['days_of_week' => [1, 2, 3, 4, 5], 'start_time' => '09:00', 'end_time' => '18:00'],
            ['days_of_week' => [6], 'start_time' => '09:00', 'end_time' => '14:00'],
        ], $o['business_hours']);
    }

    public function test_monday_to_sunday_is_followed_and_sunday_is_zero_for_the_calendar(): void
    {
        $this->people($this->days([...self::MON_FRI, 'saturday', 'sunday'], '10:00:00', '19:00:00'), 2);

        $o = OfficeHours::for(6);

        $this->assertSame('Monday to Sunday, 10:00 to 19:00', $o['summary']);
        $this->assertSame([1, 2, 3, 4, 5, 6, 0], $o['business_hours'][0]['days_of_week']);
    }

    public function test_a_pattern_with_no_hours_takes_the_most_common_hours_of_the_other_people_of_that_weekday(): void
    {
        $this->people($this->days(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], null, null), 9);
        $this->people($this->days(['monday', 'tuesday'], '10:30:00', '19:30:00'), 2);

        $o = OfficeHours::for(6);

        $this->assertSame('Monday to Tuesday, 10:30 to 19:30; Wednesday to Saturday, 09:00 to 18:00', $o['summary'], 'Monday and Tuesday have real hours somewhere, the other days fall back to the default');
    }

    public function test_hours_nobody_recorded_come_from_the_first_active_shift_master_that_stays_within_a_day(): void
    {
        Schema::create('hrms_shifts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->time('start_time');
            $t->time('end_time');
            $t->tinyInteger('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('hrms_shifts')->insert([
            ['sub_institute_id' => 6, 'name' => 'Night', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'status' => 1],
            ['sub_institute_id' => 6, 'name' => 'Old', 'start_time' => '07:00:00', 'end_time' => '15:00:00', 'status' => 0],
            ['sub_institute_id' => 6, 'name' => 'General', 'start_time' => '09:30:00', 'end_time' => '18:30:00', 'status' => 1],
        ]);
        $this->people($this->days(self::MON_FRI, null, null), 3);

        $this->assertSame('Monday to Friday, 09:30 to 18:30', OfficeHours::for(6)['summary']);
    }

    public function test_an_overnight_pattern_is_not_a_calling_hour_and_falls_back(): void
    {
        $this->people($this->days(self::MON_FRI, '22:00:00', '06:00:00'), 3);

        $this->assertSame('Monday to Friday, 09:00 to 18:00', OfficeHours::for(6)['summary']);
    }

    public function test_only_active_people_of_this_organisation_count(): void
    {
        $this->people($this->days(['monday', 'tuesday'], '08:00:00', '16:00:00'), 20, 7);
        $this->people($this->days(['monday', 'tuesday'], '08:00:00', '16:00:00'), 20, 6, 0);
        $this->people($this->days(['monday', 'tuesday'], '08:00:00', '16:00:00'), 20, 6, 1, '2026-12-01 00:00:00');
        $this->people($this->days(self::MON_FRI, '09:00:00', '18:00:00'), 1);

        $this->assertSame('Monday to Friday, 09:00 to 18:00', OfficeHours::for(6)['summary']);
    }

    public function test_nobody_recorded_is_monday_to_friday_and_says_it_is_a_default(): void
    {
        $o = OfficeHours::for(6);

        $this->assertSame(['default', 'Monday to Friday, 09:00 to 18:00'], [$o['source'], $o['summary']]);
    }

    public function test_a_host_without_the_roster_columns_answers_the_default_instead_of_failing(): void
    {
        Schema::drop('tbluser');

        $this->assertSame('default', OfficeHours::for(6)['source']);
    }

    // ── the link ────────────────────────────────────────────────────────────

    public function test_a_booking_token_round_trips_and_every_change_or_expiry_kills_it(): void
    {
        $token = BookingLinks::token(6, 172);

        $this->assertSame(['tenant' => 6, 'contact' => 172], BookingLinks::parse($token));
        $parts = explode('.', $token);
        foreach ([
            $parts[0].'.173.'.$parts[2].'.'.$parts[3], '7.'.$parts[1].'.'.$parts[2].'.'.$parts[3], $parts[0].'.'.$parts[1].'.'.($parts[2] + 1).'.'.$parts[3],
            $parts[0].'.'.$parts[1].'.'.$parts[2].'.'.str_repeat('a', 32), $token.'x', '', 'a.b.c.d', strtoupper($token),
        ] as $bad) {
            $this->assertNull(BookingLinks::parse($bad), $bad);
        }
        $this->assertNull(BookingLinks::parse($token, CarbonImmutable::now()->addDays(BookingLinks::DAYS_VALID + 1)), 'it ends after 45 days');
        $this->assertNotNull(BookingLinks::parse($token, CarbonImmutable::now()->addDays(BookingLinks::DAYS_VALID - 1)));
    }

    public function test_the_booking_link_is_the_front_end_page_and_the_calendar_file_is_the_api(): void
    {
        config(['app.frontend_url' => 'https://app.example.org/', 'app.url' => 'https://api.example.org']);
        $token = BookingLinks::token(6, 172);

        $this->assertSame('https://app.example.org/book/'.$token, BookingLinks::pageUrl($token));
        $this->assertSame('https://api.example.org/api/gtm/booking/'.$token.'/calendar.ics', BookingLinks::icsUrl($token));
        $text = 'Book a 15-minute call | '.BookingLinks::TOKEN."\nThanks";
        $expanded = BookingLinks::expand($text, 6, 172);
        $this->assertStringNotContainsString('{{', $expanded);
        $this->assertSame(1, preg_match('~\| https://app\.example\.org/book/([^\s]+)~', $expanded, $m));
        $this->assertSame(['tenant' => 6, 'contact' => 172], BookingLinks::parse($m[1]));
        $this->assertSame('No token here', BookingLinks::expand('No token here', 6, 172));
    }
}
