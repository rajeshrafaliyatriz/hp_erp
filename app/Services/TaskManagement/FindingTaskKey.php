<?php

namespace App\Services\TaskManagement;

use DateTimeInterface;

/**
 * The idempotency key of "Create task" on one finding of the "Needs your attention" card (30 Dec 2026).
 *
 *     finding:<24 characters of a keyed hash of tenant, user, week, attempt and fingerprint>:u<user id>:<ISO year>-W<ISO week>[:a<n>]
 *
 * WHY A KEY AT ALL. The create route (`POST /task`, front_desk\taskController::store) already keeps `idempotency_key` in `task_management_idempotency_keys` and, for a key it has
 * seen, answers with the FIRST task instead of making a second one. The card hands this key to the Assign Task form, so the same manager pressing "Create task" twice on the same
 * finding in the same week gets the one task back, and the card can find that task again after a reload by asking for the same key (FindingTaskLookup). `task` has no source column
 * and no new table is needed.
 *
 * WHAT THE PARTS ARE FOR.
 *   - the fingerprint is the finding's own key without its trailing date (`hr.task_workflow:overdue:t6:organization0:`), so it names the finding and not the day;
 *   - the user, so one manager's task is never another manager's "Task created";
 *   - the ISO week, so next week the same finding offers the button again (the key changes);
 *   - `:a<n>` (n >= 2) is the way past a task somebody deleted: the old key still replays its first task, deleted or not (the create route does not look at the task), so a finding whose
 *     task is gone moves on to the next attempt. Attempt 1 has no suffix.
 *
 * THE HASH IS KEYED (HMAC with the application key), not a bare sha1, AND IT COVERS EVERYTHING THAT MAKES A KEY ONE PERSON'S: the user, the week and the attempt are inside it, not only beside it.
 * The key is derived from things a colleague can know (the finding text is on every screen, the user id is in every list, the week is the calendar): with a plain hash anyone in the
 * organisation could post a create with ANOTHER manager's key first, and that manager's card would then show somebody else's task as theirs. With the secret in the hash a key can only be
 * made here; and because the user and the week are in the hash too, a colleague who is handed HIS OWN key for a finding cannot turn it into a manager's by editing the readable `u<id>`
 * or the week (found by the independent review of 30 Dec 2026: with only tenant and fingerprint in the hash, swapping `u29` for `u28` made the other person's real key).
 * The readable parts are for people reading a row, never for trust. The create route does not check who owns a key (it is the product's own, general route): a colleague can still post
 * ANY string, but not the exact key of somebody else.
 *
 * Under 100 characters: the column is a varchar(100) and the create route refuses a longer key (StoreTaskRequest).
 */
final class FindingTaskKey
{
    /** What the create route and the column allow. */
    public const MAX_LENGTH = 100;

    /**
     * @param  int  $attempt  1 for the first key of the week; a higher number only after the task of the earlier one was deleted
     */
    public static function for(int $tenantId, int $userId, string $fingerprint, DateTimeInterface $now, int $attempt = 1): string
    {
        $week = $now->format('o-\WW');
        $attempt = max(1, $attempt);
        $digest = substr(hash_hmac('sha256', implode('|', [$tenantId, $userId, $week, $attempt, $fingerprint]), 'finding-task-key|' . (string) config('app.key')), 0, 24);
        $key = 'finding:' . $digest . ':u' . $userId . ':' . $week;

        return $attempt > 1 ? $key . ':a' . $attempt : $key;
    }
}
