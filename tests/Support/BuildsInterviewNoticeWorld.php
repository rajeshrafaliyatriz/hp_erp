<?php

namespace Tests\Support;

use App\Services\Events\NotificationDispatcher;
use App\Services\Talent\InterviewGuestLinks;
use App\Services\Talent\InterviewNotices;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the interviewer programme's NOTICES AND REMINDERS (wave 3, slice S6: InterviewNotices, InterviewReminders, the sweep command, HR's "Remind", the resolver and the in-app words) are
 * tested in. NOTHING IN IT CAN SEND ANYTHING: the mail gates stay closed, the mailer is `array`, and a test that wants the "sent" branch of a guest's mail binds a recording copy of
 * InterviewGuestLinks whose one seam (`transmit`) records and never reaches a mail server.
 *
 * It is S4's interview world (BuildsInterviewWorld: people of two organisations with real Sanctum tokens, postings, applications, schedules saved through the MODEL so the write-through runs, the two
 * wave 2 migrations, the clock frozen at 2027-03-10 12:00 UTC = 17:30 in India) PLUS what the real notice chain reads and writes, hand-built with the columns of the real tables:
 *   the event store and its delivery ledger, the platform's notification templates (the REAL words of migration 2027_02_04_140000 are run into it), the terminology the composer asks for, the
 *   in-app inbox, the organisation's mail switch (`school_setup`) and the people's preferences. Nothing of it is a copy of a class under test: the dispatcher, the resolver, the composer and the sender
 *   are the real ones.
 *
 * `tearDownInterviewNoticeWorld()` empties the notice queue and releases the clock.
 */
trait BuildsInterviewNoticeWorld
{
    use BuildsInterviewWorld;
    use CreatesEventStore;

    protected function buildInterviewNoticeWorld(bool $migrated = true): void
    {
        $this->buildInterviewWorld($migrated);
        $this->createEventStoreTable();

        // a guest's passcode is derived from the application key: a key that exists only in this test, so InterviewGuestLinks says it is ready
        config(['app.key' => 'base64:' . base64_encode('a-key-that-exists-only-in-this-test!')]);

        Schema::create('g2g_event_delivery', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('event_id');
            $t->string('consumer', 96);
            $t->string('status', 20)->default('pending');
            $t->integer('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->unique(['event_id', 'consumer'], 'uq_delivery');
        });
        Schema::create('g2g_notification_template', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('locale', 10)->default('en');
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_path', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['event_type', 'channel', 'locale'], 'g2g_tpl_unique');
        });
        Schema::create('g2g_terminology', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->default(0);
            $t->string('term_key', 64);
            $t->string('locale', 10)->default('en');
            $t->string('singular', 191);
            $t->string('plural', 191);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('g2g_notification', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('event_id')->nullable();
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_url', 255)->nullable();
            $t->string('recipient_reason', 64);
            $t->timestamp('read_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['event_id', 'user_id', 'channel'], 'g2g_notif_once');
        });
        // read by MailGate::allowedForTenant() once the global flag is off, and by UserPreferences::wantsEmail() once a tenant is allowed
        Schema::create('school_setup', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->boolean('outbound_email_enabled')->default(false);
        });
        Schema::create('user_preferences', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->string('device_id')->default('');
            $t->string('pref_key');
            $t->string('pref_value')->nullable();
        });

        // The words, exactly as the migration seeds them.
        (require base_path('database/migrations/2027_02_04_140000_add_interview_notice_templates.php'))->up();

        InterviewNotices::forgetQueued();
    }

    protected function tearDownInterviewNoticeWorld(): void
    {
        InterviewNotices::forgetQueued();
        $this->tearDownInterviewWorld();
    }

    // ---- events and the inbox ---------------------------------------------------------------------------------------------------------------------------------------

    /** @return Collection<int, object> the events of these types, oldest first */
    protected function nwEvents(string ...$types): Collection
    {
        return DB::table('g2g_event')->when($types !== [], fn ($q) => $q->whereIn('type', $types))->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    protected function nwPayload(object $event): array
    {
        return (array) json_decode((string) $event->payload, true);
    }

    /** Deliver every recorded event of these types through the REAL dispatcher (resolver, composer, sender): the in-app notices are written. Returns how many events were handed over. */
    protected function nwDeliver(string ...$types): int
    {
        $events = DB::table('g2g_event')->whereIn('type', $types)->orderBy('id')->get();

        foreach ($events as $event) {
            // sqlite refuses a column name inside VALUES, which the dispatcher's ledger writes for a NEW row: the row the dispatcher would make first is made here (what MariaDB makes of it)
            DB::table('g2g_event_delivery')->insertOrIgnore(['event_id' => $event->id, 'consumer' => NotificationDispatcher::CONSUMER, 'status' => 'pending', 'attempts' => 0]);
            app(NotificationDispatcher::class)->dispatch($event);
        }

        return $events->count();
    }

    /** @return Collection<int, object> */
    protected function nwInbox(?string $channel = null): Collection
    {
        return DB::table('g2g_notification')->when($channel !== null, fn ($q) => $q->where('channel', $channel))->orderBy('user_id')->orderBy('id')->get();
    }

    // ---- people and rows --------------------------------------------------------------------------------------------------------------------------------------------

    /** An outside guest on an interview (a roster row with no user). Access lasts until `$expires` (UTC text) unless the test says otherwise. @param array<string, mixed> $over */
    protected function nwGuest(int $interviewId, array $over = [], int $tenant = self::ORG): int
    {
        static $n = 0;
        $n++;

        return (int) DB::table('talent_interview_interviewers')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'interview_id' => $interviewId, 'user_id' => null, 'guest_name' => 'Guest ' . $n, 'guest_email' => 'guest' . $n . '@guest.example.test',
            'access_id' => 'IV-TESTGST' . $n, 'passcode_nonce' => 'nonce-' . $n, 'access_expires_at' => now()->addDays(3)->format('Y-m-d H:i:s'), 'state' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The roster row by its number. */
    protected function nwRow(int $participantId): ?object
    {
        return DB::table('talent_interview_interviewers')->where('id', $participantId)->first() ?: null;
    }

    /** Open the e-mail switch of an organisation (a sentinel one) and give the candidates' links a real-looking origin: the "sent" branch of a guest's mail, still sending nothing. */
    protected function nwOpenMail(int $tenant = self::ORG): void
    {
        DB::table('school_setup')->updateOrInsert(['id' => $tenant], ['outbound_email_enabled' => 1]);
        config(['app.frontend_url' => 'https://careers.example.test']);
    }

    /**
     * Put a recording copy of InterviewGuestLinks in the container: it overrides the one seam that reaches a mail server, so it records what WOULD be sent and sends nothing. Its refusals (a closed gate,
     * an access that has ended, an unreachable link) are the real class's, because only `transmit` is replaced.
     */
    protected function nwRecordingMail(): InterviewGuestLinks
    {
        $links = new class extends InterviewGuestLinks {
            /** @var list<array{0:int, 1:string, 2:string, 3:string}> */
            public array $sent = [];

            public bool $refuse = false;

            protected function transmit(int $tenantId, string $to, string $subject, string $body): void
            {
                if ($this->refuse) {
                    throw new \RuntimeException('the mail server said no');
                }

                $this->sent[] = [$tenantId, $to, $subject, $body];
            }
        };
        $this->app->instance(InterviewGuestLinks::class, $links);

        return $links;
    }

    /** The organisation's own timezone (a row of its settings). */
    protected function nwTimezone(int $tenant, string $zone): void
    {
        if (! Schema::hasTable('tenant_setting')) {
            Schema::create('tenant_setting', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('setting_key', 96);
                $t->text('setting_value')->nullable();
                $t->timestamps();
            });
        }

        DB::table('tenant_setting')->where('sub_institute_id', $tenant)->where('setting_key', 'org.timezone')->delete();
        DB::table('tenant_setting')->insert(['sub_institute_id' => $tenant, 'setting_key' => 'org.timezone', 'setting_value' => $zone, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A submitted scorecard of a participant. */
    protected function nwSubmit(int $participantId, int $interviewId, int $applicationId, int $tenant = self::ORG): void
    {
        DB::table('talent_evaluation_form')->insert([
            'candidate_id' => $applicationId, 'interview_id' => $interviewId, 'participant_id' => $participantId, 'status' => 'submitted', 'submitted_at' => now(), 'sub_institute_id' => $tenant,
            'evaluation_criteria' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
