<?php

namespace App\Domain\Automation\Engine;

use App\Domain\Automation\Support\Audit;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;

/**
 * The status changes the ENGINE makes by itself, as opposed to the ones a person asks for through AutomationService.
 *
 * Two things stop a workflow without anyone pressing Pause, and both tell the people who must know:
 *   - its owner no longer has the access it needs (they left, lost the department, lost the module right): running would use access they no longer hold;
 *   - it failed several runs in a row (Temporal's "pause on failure"): a workflow that fails every minute is stopped, not left to fail for ever.
 *
 * Nothing here decides who may do what (ScopeAuthority does) and nothing here needs the schedule calculator: pausing only switches things OFF. Switching on
 * (activate, resume) needs `next_fire_at` computed from now and lives in AutomationService.
 */
final class Lifecycle
{
    /**
     * Pause an ACTIVE workflow and say why. Idempotent: pausing a workflow that is not active changes nothing and tells no one.
     */
    public static function pause(object $automation, string $reason, ?int $actor = null, bool $tellPeople = true): bool
    {
        $now = Utc::now();
        $changed = DB::table(Tables::AUTOMATION)->where('id', $automation->id)->where('sub_institute_id', $automation->sub_institute_id)->where('status', Status::ACTIVE)
            ->update(['status' => Status::PAUSED, 'paused_reason' => mb_substr($reason, 0, 255), 'updated_at' => Utc::str($now)]);
        if ($changed === 0) {
            return false;
        }

        DB::table(Tables::SCHEDULE)->where('automation_id', $automation->id)->where('sub_institute_id', $automation->sub_institute_id)
            ->update(['active' => 0, 'updated_at' => Utc::str($now)]);

        Audit::record('automation.paused', (int) $automation->sub_institute_id, (int) $automation->id, $actor, ['reason' => $reason, 'name' => $automation->name],
            'automation:paused:' . $automation->id . ':' . $now->format('YmdHis'));

        if ($tellPeople) {
            Notices::send(
                (int) $automation->sub_institute_id,
                Notices::ownerAndAdministrators((int) $automation->sub_institute_id, (int) $automation->owner_user_id),
                'automation.paused',
                'The workflow "' . $automation->name . '" was paused',
                $reason . ' Open Workflows to look at it and start it again when it is fixed.',
                'paused:' . $automation->id . ':' . $now->format('YmdHis'),
                '/platform-services/workflow',
                (int) $automation->id,
            );
        }

        return true;
    }

    /**
     * After a run failed: pause the workflow when its last `$limit` finished runs all failed. Skipped, missed and cancelled runs are not finished runs and do not
     * count either way (a run that was never attempted is not a success that breaks the streak, nor a failure that adds to it).
     */
    public static function pauseIfFailingRepeatedly(object $automation, int $limit): bool
    {
        if ($limit <= 0) {
            return false;
        }

        $last = DB::table(Tables::RUN)->where('sub_institute_id', $automation->sub_institute_id)->where('automation_id', $automation->id)
            ->whereIn('status', [Status::RUN_SUCCEEDED, Status::RUN_FAILED])->orderByDesc('id')->limit($limit)->pluck('status')->all();

        if (count($last) < $limit || count(array_unique($last)) !== 1 || $last[0] !== Status::RUN_FAILED) {
            return false;
        }

        return self::pause($automation, 'Paused after ' . $limit . ' failed runs in a row.');
    }
}
