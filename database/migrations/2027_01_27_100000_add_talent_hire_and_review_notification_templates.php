<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The words of three in-app notices of Talent Management (closure run of 24 Dec 2026, track BE-2). WRITTEN, NOT APPLIED: the lead applies it, with the owner's word.
 *
 *   employee.hired                     "<name> accepted the offer and joins on <date>", to the new employee's reporting manager and to the recruiter of the application.
 *   performance.self_review_sent       "<name> sent their self-review to you", to the manager named on the review (else the person's reporting manager).
 *   performance.self_review_passed_on  the same review, when somebody else (HR, a department head) moved it from the self-review stage to the manager's.
 *
 * `NotificationComposer` refuses to compose without a template row: an event type that is notified and has no row is a notice that silently never arrives (and the dispatcher marks the
 * event delivered all the same). So RUN THIS BEFORE, OR WITH, THE CODE THAT LISTS THE THREE EVENTS in `NotificationDispatcher::NOTIFIES`.
 *
 * IN-APP ONLY, on purpose: no e-mail row is seeded, so the e-mail channel has nothing to send for these events even when an organisation's mail is open. `action_path` is NULL (the
 * screens have no static route to point at). The placeholders are the ones `NotificationComposer` fills (see its `factsFor()`): person_name, joining_label, moved_by_name.
 *
 * MariaDB 10.1 safe: plain rows, no schema change, no JSON. `updateOrInsert`, so it can run twice; `down()` deletes only these three rows.
 */
return new class extends Migration
{
    private const EVENTS = ['employee.hired', 'performance.self_review_sent', 'performance.self_review_passed_on'];

    public function up(): void
    {
        $now = now();

        foreach ($this->rows() as $row) {
            // updateOrInsert, not insert: a second run must not create a second template for the same (event_type, channel, locale); the composer takes ->first().
            DB::table('g2g_notification_template')->updateOrInsert(
                ['event_type' => $row['event_type'], 'channel' => $row['channel'], 'locale' => $row['locale']],
                array_merge($row, ['updated_at' => $now, 'created_at' => $now])
            );
        }
    }

    public function down(): void
    {
        DB::table('g2g_notification_template')->whereIn('event_type', self::EVENTS)->where('channel', 'inapp')->where('locale', 'en')->delete();
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return [
            [
                'event_type'  => 'employee.hired',
                'channel'     => 'inapp',
                'locale'      => 'en',
                'subject'     => '{payload.person_name} accepted the offer',
                'body'        => '{payload.person_name} accepted the offer and joins on {payload.joining_label}.',
                'action_path' => null,
                'is_active'   => 1,
            ],
            [
                'event_type'  => 'performance.self_review_sent',
                'channel'     => 'inapp',
                'locale'      => 'en',
                'subject'     => '{payload.person_name} sent their self-review to you',
                'body'        => "{payload.person_name} sent their self-review to you.\n\nOpen the review to read it and add your own.",
                'action_path' => null,
                'is_active'   => 1,
            ],
            [
                'event_type'  => 'performance.self_review_passed_on',
                'channel'     => 'inapp',
                'locale'      => 'en',
                'subject'     => "{payload.person_name}'s self-review is with you",
                'body'        => "{payload.moved_by_name} passed {payload.person_name}'s self-review on to you.\n\nOpen the review to read it and add your own.",
                'action_path' => null,
                'is_active'   => 1,
            ],
        ];
    }
};
