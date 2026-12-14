<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The ONE place a run is created, whichever way it started (a schedule slot, an event, a person pressing Run).
 *
 * ── WHY ONE PLACE ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * "A run happens exactly once" is a property of the database, not of the code: `UNIQUE(sub_institute_id, automation_id, dedupe_key)` refuses a second row for
 * the same slot, the same event or the same click. This class is where that key is written, so the three paths cannot disagree about how a duplicate is
 * handled: it is INSERTed OR IGNOREd, and "someone else already made it" is a normal answer, not an error.
 *
 * ── LIMITS ARE RECORDED, NOT SWALLOWED ──────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Past the daily limit of one workflow or of the whole organisation, the run is still written, with status `skipped` and the limit named in its reason, so a
 * person looking at the history sees WHY nothing happened. The dedupe key still applies, so a repeat does not multiply the skip rows.
 */
final class RunFactory
{
    /**
     * @param  object  $automation  a g2g_automation row
     * @param  array<string, mixed>  $attrs  trigger_kind (required), scheduled_for, event_id, subject_user_id, requested_by, facts, status, reason
     * @return array{id: ?int, created: bool, status: string} `created` is false when the same dedupe key already had a run
     */
    public function create(object $automation, int $versionId, string $dedupeKey, array $attrs): array
    {
        $now = Utc::now();
        $status = (string) ($attrs['status'] ?? Status::RUN_QUEUED);
        $reason = $attrs['reason'] ?? null;

        if ($status === Status::RUN_QUEUED) {
            $limit = $this->limitReached((int) $automation->sub_institute_id, (int) $automation->id, $now);
            if ($limit !== null) {
                $status = Status::RUN_SKIPPED;
                $reason = $limit;
            }
        }

        $context = json_encode(['facts' => $attrs['facts'] ?? []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($context === false || strlen($context) > (int) config('automation.limits.max_context_bytes', 16384)) {
            $context = json_encode(['facts' => []]);
            if ($status === Status::RUN_QUEUED) {
                $status = Status::RUN_SKIPPED;
                $reason = 'The information this run was started with was too large to keep.';
            }
        }

        $terminal = in_array($status, Status::RUN_TERMINAL, true);

        $inserted = DB::table(Tables::RUN)->insertOrIgnore([
            'sub_institute_id' => (int) $automation->sub_institute_id,
            'automation_id' => (int) $automation->id,
            'version_id' => $versionId,
            'trigger_kind' => (string) $attrs['trigger_kind'],
            'dedupe_key' => $dedupeKey,
            'scheduled_for' => isset($attrs['scheduled_for']) ? Utc::str($attrs['scheduled_for']) : null,
            'event_id' => $attrs['event_id'] ?? null,
            'subject_user_id' => $attrs['subject_user_id'] ?? null,
            'requested_by' => $attrs['requested_by'] ?? null,
            'run_as_user_id' => (int) $automation->owner_user_id,
            'status' => $status,
            'reason' => $reason === null ? null : mb_substr((string) $reason, 0, 255),
            'attempt' => 0,
            'context' => $context,
            'summary' => null,
            'records_affected' => 0,
            // A run that was never going to run is finished the moment it is written.
            'started_at' => $terminal ? Utc::ms($now) : null,
            'finished_at' => $terminal ? Utc::ms($now) : null,
            'created_at' => Utc::str($now),
            'updated_at' => Utc::str($now),
        ]);

        $id = (int) DB::table(Tables::RUN)
            ->where('sub_institute_id', $automation->sub_institute_id)->where('automation_id', $automation->id)->where('dedupe_key', $dedupeKey)->value('id');

        return ['id' => $id ?: null, 'created' => $inserted > 0, 'status' => $inserted > 0 ? $status : (string) DB::table(Tables::RUN)->where('id', $id)->value('status')];
    }

    /** A plain sentence when a daily limit has been reached, else null. */
    private function limitReached(int $tenant, int $automationId, CarbonImmutable $now): ?string
    {
        $since = Utc::str($now->startOfDay());
        $perAutomation = (int) config('automation.limits.max_runs_per_day_per_automation', 100);
        $perTenant = (int) config('automation.limits.max_runs_per_day_per_tenant', 2000);

        $today = fn () => DB::table(Tables::RUN)->where('sub_institute_id', $tenant)->where('created_at', '>=', $since)
            ->whereNotIn('status', [Status::RUN_SKIPPED, Status::RUN_MISSED]);

        if ((clone $today())->where('automation_id', $automationId)->count() >= $perAutomation) {
            return 'This workflow has already run ' . $perAutomation . ' times today, which is its daily limit.';
        }
        if ($today()->count() >= $perTenant) {
            return 'This organisation has reached its daily limit of ' . $perTenant . ' workflow runs.';
        }

        return null;
    }
}
