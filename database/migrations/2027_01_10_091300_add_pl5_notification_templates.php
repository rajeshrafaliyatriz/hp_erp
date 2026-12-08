<?php

use App\Support\Competency\CredentialExpired;
use App\Support\Competency\PlanOverdue;
use App\Support\Competency\RatingRequested;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PL5 (7 Dec 2026): what the three new notifications say (credential expired, development plan overdue, rating requested).
 *
 * DRAFT. Lives outside database/migrations; the lead copies it there and runs it on dev (live waits for the owner). It sorts after 2027_01_10_090900.
 *
 * `NotificationComposer::compose()` returns null - sending nothing - when no active template exists for (event_type, channel, locale), and `NotificationDispatcher` still marks the
 * event DELIVERED when nothing was sent. So the two sweeps (`certifications:scan-expiry`, `competency:scan-overdue-plans`) and `RatingRequested::announce()` refuse to record an event until the in-app row below
 * exists: run this migration first.
 *
 * IN-APP ONLY, on purpose. No e-mail template is seeded, so the e-mail channel has nothing to send for these events even if somebody turns it on (G2G_NOTIFY_EMAIL or a
 * per-organisation allowance). Adding an e-mail row later is a deliberate, separate decision. `action_path` is NULL for the reason in 2026_08_11_000300_correct_notification_action_paths:
 * the screens are reached through tenant-specific menu ids, and a link that 404s is worse than none.
 *
 * The wording lives in the three App\Support\Competency classes (CredentialExpired, PlanOverdue, RatingRequested), next to the code that writes the payload keys it reads, so the two cannot drift apart (a test pins the placeholders to
 * the payload). Additive and re-runnable: updateOrInsert on the unique key (event_type, channel, locale); no schema change; no JSON; nothing MariaDB 10.1 cannot run.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        foreach ([CredentialExpired::template(), PlanOverdue::template(), RatingRequested::template()] as $row) {
            DB::table('g2g_notification_template')->updateOrInsert(
                ['event_type' => $row['event_type'], 'channel' => $row['channel'], 'locale' => $row['locale']],
                array_merge($row, ['updated_at' => $now, 'created_at' => $now])
            );
        }
    }

    /** Removes only the two rows this added (the notifications already delivered keep their own copy of the words). */
    public function down(): void
    {
        DB::table('g2g_notification_template')
            ->whereIn('event_type', [CredentialExpired::EVENT, PlanOverdue::EVENT, RatingRequested::EVENT])
            ->where('channel', 'inapp')
            ->delete();
    }
};
