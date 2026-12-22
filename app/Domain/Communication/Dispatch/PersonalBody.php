<?php

namespace App\Domain\Communication\Dispatch;

use App\Domain\Communication\Store\Ledger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A message sent from a PERSON's own account (their Google account) keeps metadata only: who, when, which kind, what state, why, but not the words (CONTRACT.md section 3, "personal bodies are
 * not stored"). The words are needed ONLY until the attempt is over, so the body is cleared the moment the message stops waiting: sent, refused, failed, or unknown. An administrator can see
 * that a person's message went and whether Google took it; they can never read it.
 *
 * Never throws: a failure to clear is logged by the database layer's own handling and leaves the body for the next sweep, it never changes what the sender is told.
 */
final class PersonalBody
{
    public static function forget(int $messageId): void
    {
        try {
            $key = (string) DB::table(Ledger::MESSAGE)->where('id', $messageId)->value('account_key');

            if (preg_match('/^google:(\d+)$/', $key, $found) !== 1) {
                return;
            }

            if (DB::table('g2g_comm_account')->where('id', (int) $found[1])->value('owner_kind') === 'person') {
                DB::table(Ledger::MESSAGE)->where('id', $messageId)->update(['body' => null]);
            }
        } catch (Throwable) {
            // see the docblock
        }
    }
}
