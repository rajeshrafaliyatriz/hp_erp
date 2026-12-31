<?php

namespace Tests\Feature;

use App\Domain\Gtm\Booking\BookingLinks;
use App\Domain\Gtm\Booking\BookingSlots;
use App\Domain\Gtm\Outreach\Suppressions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mime\Email;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsOutreachWorld;
use Tests\TestCase;

/**
 * "Book a call" from the Outreach e-mail (31 Dec 2026, docs/agentic-crm/briefs/OUTREACH-BOOKING-CONTRACT.md): the public page's API, the Calls view's API, the rules (tomorrow at the earliest, the
 * organisation's HR days and hours, holidays, one call per slot, one per person), and the confirmation e-mail.
 *
 * NOTHING HERE CAN DELIVER MAIL: the mailer is the in-memory capture transport of BuildsOutreachWorld::sendingOn(). The clock is fixed at Monday 4 January 2027, 11:30 in India.
 */
class OutreachBookingTest extends TestCase
{
    use BuildsLeadsWorld;
    use BuildsOutreachWorld;

    private array $admin;

    private int $contact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLeadsWorld();
        $this->buildSignalsWorld();
        foreach (['2026_12_28_100000_create_g2g_signal_contacts_table', '2026_12_29_090000_add_outreach_fields_to_signal_contacts_and_companies'] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->boolean('outbound_email_enabled')->default(false);
            $t->string('SchoolName')->nullable();
            $t->string('Logo')->nullable();
        });
        Schema::create('institute_detail', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('organization_name')->nullable();
        });
        Schema::create('smtp_details', function ($t) {
            $t->id();
            $t->string('gmail')->nullable();
            $t->string('password')->nullable();
            $t->string('server_address')->nullable();
            $t->string('port')->nullable();
            $t->string('module_key')->nullable();
            $t->string('from_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        foreach (self::GATE_MIGRATIONS as $migration) {
            if (is_file(base_path("database/migrations/{$migration}.php"))) {
                (require base_path("database/migrations/{$migration}.php"))->up();
            }
        }
        (require base_path('database/migrations/2027_02_12_090000_create_gtm_outreach_bookings.php'))->up();
        $this->sendingOn();
        config(['outreach_gate.unmapped_gtm_recipient' => 'gtm_only', 'gtm.outreach.allow_local_unsubscribe' => true]);
        DB::table('school_setup')->where('id', self::T)->update(['SchoolName' => 'Scholar Clone']);
        DB::table('institute_detail')->insert(['sub_institute_id' => self::T, 'organization_name' => 'Scholar Clone Pvt. Ltd.']);
        $this->admin = $this->signalsAdmin();

        // HR: the weekly pattern of the active people (the roster columns of tbluser): Monday to Saturday, 10:00 to 19:00.
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            Schema::table('tbluser', function ($t) use ($day) {
                if (! Schema::hasColumn('tbluser', $day)) {
                    $t->tinyInteger($day)->nullable();
                    $t->string($day.'_in_date')->nullable();
                    $t->string($day.'_out_date')->nullable();
                }
            });
        }
        if (! Schema::hasColumn('tbluser', 'deleted_at')) {
            Schema::table('tbluser', fn ($t) => $t->timestamp('deleted_at')->nullable());
        }
        $this->roster(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], '10:00:00', '19:00:00', 3);

        $this->travelTo(CarbonImmutable::parse('2027-01-04 06:00:00', 'UTC'));
        $this->contact = $this->makeGtmContact(self::T, ['full_name' => 'Meera Shah', 'email' => 'meera@school.example', 'phone' => '+91 98000 11111']);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    /** @param list<string> $days */
    private function roster(array $days, ?string $in, ?string $out, int $people, int $tenant = self::T, int $status = 1): void
    {
        for ($i = 0; $i < $people; $i++) {
            $row = ['user_name' => 'r'.uniqid(), 'first_name' => 'Staff', 'last_name' => (string) $i, 'sub_institute_id' => $tenant, 'status' => $status];
            foreach ($days as $day) {
                $row[$day] = 1;
                $row[$day.'_in_date'] = $in;
                $row[$day.'_out_date'] = $out;
            }
            DB::table('tbluser')->insert($row);
        }
    }

    private function token(?int $contact = null, int $tenant = self::T): string
    {
        return BookingLinks::token($tenant, $contact ?? $this->contact);
    }

    private function show(?string $token = null)
    {
        return $this->getJson('/api/gtm/booking/'.($token ?? $this->token()));
    }

    private function book(string $start, ?string $token = null, array $extra = [])
    {
        return $this->postJson('/api/gtm/booking/'.($token ?? $this->token()).'/book', ['start' => $start] + $extra);
    }

    /** @return list<Email> */
    private function mails(): array
    {
        return array_values(array_map(fn ($m) => $m->getOriginalMessage(), $this->captureTransport()->messages()->all()));
    }

    // ── the times that are offered ──────────────────────────────────────────

    public function test_the_earliest_day_is_tomorrow_never_today_and_the_days_and_hours_are_the_organisations_from_hr(): void
    {
        $r = $this->show()->assertOk();

        $this->assertTrue($r->json('success'));
        $this->assertSame('Meera', $r->json('data.contact.first_name'));
        $this->assertSame('Scholar Clone Pvt. Ltd.', $r->json('data.organisation.name'));
        $this->assertSame(15, $r->json('data.minutes'));
        $this->assertSame('Asia/Kolkata', $r->json('data.timezone'));
        $this->assertSame('IST (UTC+05:30)', $r->json('data.timezone_label'));
        $this->assertSame('Monday to Saturday, 10:00 to 19:00', $r->json('data.office.summary'));
        $this->assertSame('hr', $r->json('data.office.source'));
        $this->assertSame('2027-01-05', $r->json('data.earliest_date'));

        $days = collect($r->json('data.days'));
        $this->assertSame('2027-01-05', $days->first()['date'], 'it is Monday 4 January: today is not offered, tomorrow is');
        $this->assertNotContains('2027-01-04', $days->pluck('date')->all());
        $this->assertNotContains('2027-01-10', $days->pluck('date')->all(), 'Sunday is not a working day');
        $this->assertContains('2027-01-09', $days->pluck('date')->all(), 'Saturday is');
        $this->assertLessThanOrEqual('2027-01-18', $days->last()['date'], '14 days after today at most');

        $slots = collect($days->first()['slots']);
        $this->assertSame(36, $slots->count(), '10:00 to 19:00 in 15-minute steps');
        $this->assertSame(['10:00', '10:15'], $slots->take(2)->pluck('label')->all());
        $this->assertSame('18:45', $slots->last()['label'], 'the last call ends at closing time');
        $this->assertSame('2027-01-05T10:00:00+05:30', $slots->first()['start']);
    }

    public function test_the_organisations_logo_from_its_profile_comes_inside_the_answer_when_the_file_can_be_read_else_as_its_address(): void
    {
        $root = storage_path('framework/testing/disks/digitalocean');
        config(['filesystems.disks.digitalocean' => ['driver' => 'local', 'root' => $root, 'url' => 'https://cdn.example.test']]);
        \Illuminate\Support\Facades\Storage::forgetDisk('digitalocean');
        DB::table('school_setup')->where('id', self::T)->update(['Logo' => 'My Logo.png']);
        $file = $root.'/public/hp_logo/My Logo.png';
        @mkdir(dirname($file), 0777, true);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        try {
            file_put_contents($file, $png);
            $this->assertSame('data:image/png;base64,'.base64_encode($png), $this->show()->json('data.organisation.logo_url'));
            $this->assertSame('Scholar Clone Pvt. Ltd.', $this->show()->json('data.organisation.name'));

            file_put_contents($file, $png.str_repeat('x', 200000)); // too large for a page: the address is used
            $this->assertSame('https://cdn.example.test/public/hp_logo/My Logo.png', $this->show()->json('data.organisation.logo_url'));

            @unlink($file); // not readable: the address
            $this->assertSame('https://cdn.example.test/public/hp_logo/My Logo.png', $this->show()->json('data.organisation.logo_url'));
        } finally {
            @unlink($file);
            \Illuminate\Support\Facades\Storage::forgetDisk('digitalocean');
        }
    }

    public function test_at_any_time_of_today_even_before_opening_nothing_of_today_is_offered(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04 02:00:00', 'UTC')); // 07:30 in India, before the office opens

        $this->assertSame('2027-01-05', $this->show()->json('data.days.0.date'));
    }

    public function test_a_hr_pattern_of_monday_to_sunday_nine_to_six_is_followed(): void
    {
        DB::table('tbluser')->where('sub_institute_id', self::T)->delete();
        $this->roster(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], '09:00:00', '18:00:00', 2);

        $r = $this->show()->assertOk();

        $this->assertSame('Monday to Sunday, 09:00 to 18:00', $r->json('data.office.summary'));
        $this->assertContains('2027-01-10', collect($r->json('data.days'))->pluck('date')->all(), 'Sunday is a working day here');
        $this->assertSame('09:00', $r->json('data.days.0.slots.0.label'));
    }

    public function test_an_organisation_with_no_hr_pattern_gets_monday_to_friday_nine_to_six_and_the_page_says_it_is_a_default(): void
    {
        DB::table('tbluser')->where('sub_institute_id', self::T)->delete();

        $r = $this->show()->assertOk();

        $this->assertSame(['default', 'Monday to Friday, 09:00 to 18:00'], [$r->json('data.office.source'), $r->json('data.office.summary')]);
    }

    public function test_an_organisation_wide_holiday_is_not_offered_but_a_department_one_is_ignored(): void
    {
        Schema::create('hrms_holidays', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('holiday_name')->nullable();
            $t->string('department')->nullable();
            $t->date('from_date');
            $t->date('to_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('hrms_holidays')->insert([
            ['sub_institute_id' => self::T, 'holiday_name' => 'Whole organisation', 'department' => null, 'from_date' => '2027-01-06', 'to_date' => '2027-01-07'],
            ['sub_institute_id' => self::T, 'holiday_name' => 'One department', 'department' => '5', 'from_date' => '2027-01-08', 'to_date' => '2027-01-08'],
            ['sub_institute_id' => self::T + 1, 'holiday_name' => 'Another organisation', 'department' => null, 'from_date' => '2027-01-11', 'to_date' => '2027-01-11'],
        ]);

        $dates = collect($this->show()->json('data.days'))->pluck('date')->all();

        $this->assertNotContains('2027-01-06', $dates);
        $this->assertNotContains('2027-01-07', $dates);
        $this->assertContains('2027-01-08', $dates, 'a holiday of one department does not close the organisation');
        $this->assertContains('2027-01-11', $dates);
    }

    // ── booking ─────────────────────────────────────────────────────────────

    public function test_a_person_books_a_time_and_everything_follows(): void
    {
        $message = $this->makeGtmMessage(self::T, $this->contact, ['status' => 'approved']);

        $r = $this->book('2027-01-05T10:15:00+05:30', null, ['note' => '  Please call after   the exam week  '])->assertCreated();

        $this->assertTrue($r->json('success'));
        $this->assertSame('sent', $r->json('data.confirmation'));
        $this->assertSame('booked', $r->json('data.booking.status'));
        $this->assertSame('2027-01-05T10:15:00+05:30', $r->json('data.booking.starts_at'));
        $this->assertSame('Tuesday 5 January 2027, 10:15 to 10:30 (IST)', $r->json('data.booking.label'));

        $row = DB::table('gtm_outreach_bookings')->first();
        $this->assertSame([self::T, $this->contact, 'booked', '2027-01-05 04:45', 15, 'Meera Shah', 'Please call after the exam week'], [(int) $row->sub_institute_id, (int) $row->contact_id, $row->status, $row->active_slot, (int) $row->minutes, $row->contact_name, $row->note]);
        $this->assertSame('2027-01-05 04:45:00', $row->starts_at, 'stored in the application time zone (UTC)');
        $this->assertSame('sent', $row->confirmation_status);

        $this->assertSame(1, DB::table('gtm_activities')->where('contact_id', $this->contact)->where('type', 'meeting')->where('direction', 'inbound')->count(), 'recorded in the CRM, as the person\'s answer');
        $this->assertSame('cancelled', DB::table('gtm_outreach_messages')->where('id', $message->id)->value('status'), 'what was still waiting for this person is cancelled');

        $this->assertSame(1, $this->captured());
        $mail = $this->mails()[0];
        $this->assertSame('meera@school.example', $mail->getTo()[0]->getAddress());
        $this->assertSame('Your call is booked: Tue 5 Jan, 10:15', $mail->getSubject());
        $html = (string) $mail->getHtmlBody();
        $this->assertStringContainsString('Scholar Clone Pvt. Ltd.', $html);
        $this->assertStringContainsString('Tuesday, 5 January 2027', $html);
        $this->assertStringContainsString('10:15 to 10:30 (IST)', $html);
        $this->assertStringContainsString('Add to calendar', $html);
        $this->assertStringContainsString('Change or cancel this call', $html);
        $this->assertStringContainsString('+91 98000 11111', $html);
        $this->assertStringContainsString('Unsubscribe</a>', $html);
        $ics = collect($mail->getAttachments())->first(fn ($a) => $a->getFilename() === 'call.ics');
        $this->assertNotNull($ics, 'the calendar file is attached');
        $this->assertStringContainsString('DTSTART:20270105T044500Z', $ics->getBody());
        $this->assertStringContainsString('SUMMARY:15-minute call with Scholar Clone Pvt. Ltd.', str_replace("\r\n ", '', $ics->getBody()));
    }

    public function test_a_time_that_was_never_offered_is_refused_in_every_way_it_can_be_wrong(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach ([
            '2027-01-04T15:00:00+05:30' => 'today',
            '2027-01-10T10:00:00+05:30' => 'a Sunday',
            '2027-01-05T09:45:00+05:30' => 'before opening',
            '2027-01-05T19:00:00+05:30' => 'at closing time (the call would end after it)',
            '2027-01-05T10:07:00+05:30' => 'not on a 15-minute step',
            '2027-02-20T10:00:00+05:30' => 'beyond 14 days',
            'not a date' => 'not a date',
        ] as $start => $why) {
            $this->book($start)->assertStatus(422)->assertJsonPath('code', 'slot_unavailable');
            $this->assertSame(0, DB::table('gtm_outreach_bookings')->count(), $why);
        }
        $this->postJson('/api/gtm/booking/'.$this->token().'/book', [])->assertStatus(422);
        $this->assertSame(0, $this->captured(), 'nothing was sent');
    }

    public function test_one_call_per_slot_and_a_cancelled_call_gives_its_slot_back(): void
    {
        $other = $this->makeGtmContact(self::T, ['full_name' => 'Ravi Joshi', 'email' => 'ravi@school.example']);
        $this->book('2027-01-05T10:15:00+05:30')->assertCreated();

        $this->book('2027-01-05T10:15:00+05:30', $this->token($other))->assertStatus(409)->assertJsonPath('code', 'slot_taken');
        $this->assertNotContains('10:15', collect($this->show($this->token($other))->json('data.days.0.slots'))->pluck('label')->all(), 'the page no longer offers it');

        $this->postJson('/api/gtm/booking/'.$this->token().'/cancel')->assertOk()->assertJsonPath('data.booking', null);
        $this->book('2027-01-05T10:15:00+05:30', $this->token($other))->assertCreated();
        $this->assertSame(1, DB::table('gtm_outreach_bookings')->where('status', 'booked')->count());
    }

    public function test_booking_again_replaces_the_persons_earlier_call(): void
    {
        $this->book('2027-01-05T10:15:00+05:30')->assertCreated();
        $this->book('2027-01-06T11:00:00+05:30')->assertCreated();

        $rows = DB::table('gtm_outreach_bookings')->orderBy('id')->get();
        $this->assertSame(['cancelled', 'booked'], $rows->pluck('status')->all());
        $this->assertNull($rows[0]->active_slot);
        $this->assertSame('Replaced by a new time', $rows[0]->cancel_reason);
        $this->assertSame('2027-01-06T11:00:00+05:30', $this->show()->json('data.booking.starts_at'));
        $this->assertContains('10:15', collect($this->show()->json('data.days.0.slots'))->pluck('label')->all(), 'the first time is free again');
    }

    public function test_the_person_cancelling_is_not_e_mailed_but_the_staff_cancelling_is_and_both_free_the_slot(): void
    {
        $this->book('2027-01-05T10:15:00+05:30')->assertCreated();
        $this->assertSame(1, $this->captured());

        $this->postJson('/api/gtm/booking/'.$this->token().'/cancel')->assertOk();
        $this->assertSame(1, $this->captured(), 'no extra mail when the person cancels');
        $this->postJson('/api/gtm/booking/'.$this->token().'/cancel')->assertStatus(404)->assertJsonPath('code', 'link_invalid');

        $this->book('2027-01-05T11:00:00+05:30')->assertCreated();
        $id = (int) DB::table('gtm_outreach_bookings')->where('status', 'booked')->value('id');
        $r = $this->postJson("/api/signals/outreach/calls/{$id}/cancel", ['reason' => 'The team is in a meeting'], $this->admin['h'])->assertOk();

        $this->assertSame(1, $r->json('status'));
        $this->assertSame('cancelled', $r->json('data.call.status'));
        $this->assertSame('staff', $r->json('data.call.cancelled_by'));
        $this->assertSame(3, $this->captured(), 'confirmation, confirmation, and the cancellation notice');
        $notice = $this->mails()[2];
        $this->assertStringContainsString('was cancelled', (string) $notice->getSubject());
        $this->assertStringContainsString('The team is in a meeting', (string) $notice->getHtmlBody());
        $this->assertStringContainsString('Choose another time', (string) $notice->getHtmlBody());
        $this->assertSame(0, DB::table('gtm_outreach_bookings')->whereNotNull('active_slot')->count());
    }

    public function test_the_confirmation_is_skipped_in_words_when_the_organisation_has_e_mail_switched_off_and_the_call_is_still_booked(): void
    {
        DB::table('school_setup')->where('id', self::T)->update(['outbound_email_enabled' => 0]);

        $r = $this->book('2027-01-05T10:15:00+05:30')->assertCreated();

        $this->assertSame('skipped', $r->json('data.confirmation'));
        $row = DB::table('gtm_outreach_bookings')->first();
        $this->assertSame('skipped', $row->confirmation_status);
        $this->assertNotEmpty($row->confirmation_note);
        $this->assertSame(0, $this->captured());
        $this->assertSame('booked', $row->status);
    }

    public function test_booking_and_cancelling_are_rate_limited_for_one_caller(): void
    {
        $codes = [];
        for ($i = 0; $i < 14; $i++) {
            $codes[] = $this->postJson('/api/gtm/booking/garbage.token/book', ['start' => '2027-01-05T10:15:00+05:30'])->getStatusCode();
        }

        $this->assertSame(404, $codes[0]);
        $held = $this->postJson('/api/gtm/booking/garbage.token/book', ['start' => '2027-01-05T10:15:00+05:30']);
        $this->assertSame(['success' => false, 'code' => 'rate_limited'], ['success' => $held->json('success'), 'code' => $held->json('code')], 'in the booking page envelope');
        $this->assertSame(429, $codes[13], 'the thirteenth try in a minute is held back');
        $this->assertSame(12, count(array_filter($codes, fn ($c) => $c === 404)), 'twelve were answered');
    }

    // ── the link is the only key ────────────────────────────────────────────

    public function test_every_kind_of_bad_link_gets_the_same_answer(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $good = $this->token();
        $parts = explode('.', $good);
        $expired = BookingLinks::token(self::T, $this->contact, CarbonImmutable::now()->subDay());
        $elsewhere = BookingLinks::token(self::T + 1, $this->contact);
        $unsub = $this->makeGtmContact(self::T, ['status' => 'unsubscribed', 'email' => 'gone@school.example']);
        $suppressed = $this->makeGtmContact(self::T, ['email' => 'blocked@school.example']);
        app(Suppressions::class)->add(self::T, 'email', 'blocked@school.example', 'unsubscribed', 'test');

        $bad = [
            'garbage' => 'garbage',
            'a changed signature' => $parts[0].'.'.$parts[1].'.'.$parts[2].'.'.str_repeat('0', 32),
            'a changed person' => $parts[0].'.'.($this->contact + 1).'.'.$parts[2].'.'.$parts[3],
            'a changed organisation' => ($parts[0] + 1).'.'.$parts[1].'.'.$parts[2].'.'.$parts[3],
            'an expired link' => $expired,
            "another organisation's link" => $elsewhere,
            'an unsubscribed person' => $this->token($unsub),
            'a suppressed address' => $this->token($suppressed),
            'a person who is not there' => $this->token(999999),
        ];
        foreach ($bad as $why => $token) {
            foreach ([$this->getJson('/api/gtm/booking/'.$token), $this->postJson('/api/gtm/booking/'.$token.'/book', ['start' => '2027-01-05T10:15:00+05:30']), $this->postJson('/api/gtm/booking/'.$token.'/cancel'), $this->get('/api/gtm/booking/'.$token.'/calendar.ics')] as $response) {
                $response->assertStatus(404);
                $this->assertSame(['success' => false, 'code' => 'link_invalid'], ['success' => $response->json('success'), 'code' => $response->json('code')], $why);
            }
        }
        $this->assertSame(0, DB::table('gtm_outreach_bookings')->count());
    }

    public function test_the_calendar_file_is_the_persons_call_and_only_theirs(): void
    {
        $this->get('/api/gtm/booking/'.$this->token().'/calendar.ics')->assertStatus(404);
        $this->book('2027-01-05T10:15:00+05:30')->assertCreated();

        $r = $this->get('/api/gtm/booking/'.$this->token().'/calendar.ics')->assertOk();

        $this->assertStringContainsString('text/calendar', (string) $r->headers->get('Content-Type'));
        $body = $r->getContent();
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\n", $body);
        $this->assertStringContainsString("DTSTART:20270105T044500Z\r\nDTEND:20270105T050000Z\r\n", $body);
        foreach (explode("\r\n", $body) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), 'lines are folded at 75 bytes');
        }
    }

    // ── the Calls view ───────────────────────────────────────────────────────

    public function test_the_calls_view_lists_this_organisations_calls_with_the_office_hours_and_nobody_elses(): void
    {
        $this->book('2027-01-05T10:15:00+05:30', null, ['note' => 'After the exams'])->assertCreated();
        $foreign = $this->makeGtmContact(self::T + 1, ['full_name' => 'Someone Else']);
        DB::table('gtm_outreach_bookings')->insert(['sub_institute_id' => self::T + 1, 'contact_id' => $foreign, 'starts_at' => '2027-01-05 05:00:00', 'ends_at' => '2027-01-05 05:15:00', 'minutes' => 15, 'timezone' => 'Asia/Kolkata', 'status' => 'booked', 'active_slot' => '2027-01-05 05:00', 'active_contact' => $foreign, 'contact_name' => 'Someone Else', 'created_at' => now(), 'updated_at' => now()]);

        $r = $this->getJson('/api/signals/outreach/calls?from=2027-01-01&to=2027-01-31', $this->admin['h'])->assertOk();

        $this->assertSame(1, $r->json('status'));
        $this->assertCount(1, $r->json('data.calls'));
        $call = $r->json('data.calls.0');
        $this->assertSame(['booked', '2027-01-05T10:15:00+05:30', '2027-01-05T10:30:00+05:30', 15, 'After the exams'], [$call['status'], $call['starts_at'], $call['ends_at'], $call['minutes'], $call['note']]);
        $this->assertSame(['name' => 'Meera Shah', 'email' => 'meera@school.example', 'phone' => '+91 98000 11111'], array_intersect_key($call['contact'], array_flip(['name', 'email', 'phone'])));
        $this->assertSame('sent', $call['confirmation']);
        $this->assertSame('Monday to Saturday, 10:00 to 19:00', $r->json('data.office.summary'));
        $this->assertSame([['days_of_week' => [1, 2, 3, 4, 5, 6], 'start_time' => '10:00', 'end_time' => '19:00']], $r->json('data.office.business_hours'));
        $this->assertSame([15, '2027-01-05'], [$r->json('data.minutes'), $r->json('data.earliest_date')]);

        $this->getJson('/api/signals/outreach/calls?from=2027-02-01&to=2027-02-28', $this->admin['h'])->assertOk()->assertJsonCount(0, 'data.calls');
        $this->getJson('/api/signals/outreach/calls?from=2027-01-31&to=2027-01-01', $this->admin['h'])->assertStatus(422);
        $this->getJson('/api/signals/outreach/calls?from=2027-01-01&to=2028-01-01', $this->admin['h'])->assertStatus(422);
        $this->getJson('/api/signals/outreach/calls?from=nope', $this->admin['h'])->assertStatus(422);
    }

    public function test_another_organisation_cannot_see_or_cancel_a_call_and_a_stranger_gets_401(): void
    {
        $this->book('2027-01-05T10:15:00+05:30')->assertCreated();
        $id = (int) DB::table('gtm_outreach_bookings')->value('id');
        $otherAdmin = $this->signalsAdmin(self::T + 1);

        $this->getJson('/api/signals/outreach/calls?from=2027-01-01&to=2027-01-31', $otherAdmin['h'])->assertOk()->assertJsonCount(0, 'data.calls');
        $this->postJson("/api/signals/outreach/calls/{$id}/cancel", [], $otherAdmin['h'])->assertStatus(404);
        $this->assertSame('booked', DB::table('gtm_outreach_bookings')->where('id', $id)->value('status'));

        $this->getJson('/api/signals/outreach/calls')->assertStatus(401);
        $this->postJson("/api/signals/outreach/calls/{$id}/cancel")->assertStatus(401);
    }

    // ── the two unique keys decide a race ────────────────────────────────────

    public function test_the_database_itself_refuses_a_second_call_in_one_slot_and_a_second_active_call_for_one_person(): void
    {
        $this->book('2027-01-05T10:15:00+05:30')->assertCreated();
        $row = (array) DB::table('gtm_outreach_bookings')->first();
        unset($row['id']);

        foreach ([['contact_id' => 777, 'active_contact' => 777], ['active_slot' => '2027-01-05 05:30']] as $change) {
            try {
                DB::table('gtm_outreach_bookings')->insert($change + $row);
                $this->fail('the unique key did not hold');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertSame('23000', $e->getCode());
            }
        }
        $this->assertSame(1, DB::table('gtm_outreach_bookings')->count());
        $this->assertTrue(BookingSlots::isOffered(self::T, CarbonImmutable::parse('2027-01-05T10:30:00+05:30')));
        $this->assertFalse(BookingSlots::isOffered(self::T, CarbonImmutable::parse('2027-01-05T10:15:00+05:30')));
    }
}
