<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The words of the two in-app notices an interviewer gets (Talent interviewer programme, wave 3, 26 Dec 2026, slice S6). WRITTEN, NOT APPLIED: the lead applies it, with the owner's word, after a
 * rehearsal on a copy. DATA ONLY: two rows in `g2g_notification_template`, no schema change.
 *
 *   talent.interview_panel_notice   an interviewer was put on an interview, it moved, it was cancelled, or they were taken off it.
 *                                   Four different sentences and the notice composer has no "if", so the row is the FRAME `{payload.headline}` / `{payload.message}` and the four sentences are one
 *                                   function (App\Services\Talent\InterviewNotices::words), pinned by a test: the same pattern as the `hr.employee_message` type of the Communication registry.
 *   talent.interview_feedback_due   "Your scorecard for the interview for <job> on <date> is waiting. The interview ended <how long ago>." (the whole sentence lives here, in the table)
 *
 * `NotificationComposer` returns NOTHING when an event type has no active template row, and the dispatcher still marks the event delivered: a notified event with no row is a notice that silently never
 * arrives. So RUN THIS BEFORE, OR WITH, THE CODE THAT LISTS THE TWO EVENTS IN `NotificationDispatcher::NOTIFIES`. Until it runs, an event that is recorded is simply delivered to nobody.
 *
 * IN-APP ONLY, on purpose, like the three hire and review notices of 27 Jan: no e-mail row is seeded, so the e-mail channel has nothing to send for these events even when an organisation's mail is
 * open (an outside guest is e-mailed by a different path, InterviewGuestLinks). `action_path` is the real, static address of "My interviews" (the access link of its menu row, 2027_02_04_080000), which
 * is the one screen both notices are about.
 *
 * The placeholders are all keys of the event's own payload (App\Services\Talent\InterviewNotices): headline, message, job_title, date_label, ended_label. No person's name, no score, no address.
 *
 * MariaDB 10.1 safe: plain rows, no JSON, no schema change. `updateOrInsert` on the unique key (event_type, channel, locale), so a second run changes nothing; `down()` removes only these two rows.
 *
 *   php artisan migrate --path=database/migrations/2027_02_04_140000_add_interview_notice_templates.php --pretend
 *   READ FIRST (live): SELECT event_type, channel FROM g2g_notification_template WHERE event_type LIKE 'talent.interview%';   -- 0 rows
 */
return new class extends Migration
{
    private const EVENTS = ['talent.interview_panel_notice', 'talent.interview_feedback_due'];

    private const MY_INTERVIEWS = '/module/talent-management/my-interviews';

    public function up(): void
    {
        if (! RecordSchema::tableExists('g2g_notification_template')) {
            return;
        }

        $now = now();

        foreach ($this->rows() as $row) {
            // updateOrInsert, not insert: a second run must not make a second template for the same (event_type, channel, locale); the composer takes ->first().
            DB::table('g2g_notification_template')->updateOrInsert(
                ['event_type' => $row['event_type'], 'channel' => $row['channel'], 'locale' => $row['locale']],
                array_merge($row, ['updated_at' => $now, 'created_at' => $now])
            );
        }
    }

    public function down(): void
    {
        if (! RecordSchema::tableExists('g2g_notification_template')) {
            return;
        }

        DB::table('g2g_notification_template')->whereIn('event_type', self::EVENTS)->where('channel', 'inapp')->where('locale', 'en')->delete();
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return [
            [
                'event_type' => 'talent.interview_panel_notice',
                'channel' => 'inapp',
                'locale' => 'en',
                'subject' => '{payload.headline}',
                'body' => '{payload.message}',
                'action_path' => self::MY_INTERVIEWS,
                'is_active' => 1,
            ],
            [
                'event_type' => 'talent.interview_feedback_due',
                'channel' => 'inapp',
                'locale' => 'en',
                'subject' => 'Your scorecard is waiting',
                'body' => "Your scorecard for the interview for {payload.job_title} on {payload.date_label} is waiting. The interview ended {payload.ended_label}.\n\nOpen My interviews to fill it in.",
                'action_path' => self::MY_INTERVIEWS,
                'is_active' => 1,
            ],
        ];
    }
};
