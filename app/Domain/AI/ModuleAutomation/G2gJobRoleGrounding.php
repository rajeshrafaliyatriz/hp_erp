<?php

namespace App\Domain\AI\ModuleAutomation;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A person says "do the tasks of the job role X" in plain words. They do not know an id and must never be asked for a token: the role is
 * found here, from this organisation's own job roles, and its record and tasks are written into the requirement the task agent receives.
 * Nothing is changed and nothing is invented: a role that is not found leaves the requirement exactly as it was.
 */
final class G2gJobRoleGrounding
{
    private const MAX_TASKS = 8;

    /** "make an agent from a job role" / "which job roles are ready for an agent". */
    public static function wantsRoleAgent(string $text): bool
    {
        // The job role must be what the agent is made FROM, not just a word somewhere in the requirement.
        return preg_match('/\b(make|create|build|generate|design|develop|list|ready|which)\b/i', $text) === 1
            && preg_match('/\bagents?\s+(from|for|of|out\s+of|based\s+on)\b[^.]{0,40}\broles?\b|\broles?[\s-]+(based\s+)?agents?\b|\b(job\s*)?roles?\b[^.]{0,40}\b(ready|become|into)\b[^.]{0,20}\bagents?\b/i', $text) === 1;
    }

    /** "do / complete / carry out the tasks of ..."  as opposed to "make a course", "list" or "show". */
    public static function wantsTasksDone(string $text): bool
    {
        return preg_match('/\b(do|complete|perform|finish|carry\s+out|execute|handle|work\s+on)\b.{0,60}\btasks?\b/i', $text) === 1;
    }

    /** @return array{requirement:string, role:?array{id:int,name:string}} */
    public static function ground(string $requirement, int $inst): array
    {
        $none = ['requirement' => $requirement, 'role' => null];
        if (preg_match('/job\s*role|\brole\b|\btasks?\b/i', $requirement) !== 1 || stripos($requirement, 'job role id') !== false) {
            return $none;
        }
        try {
            $roles = DB::table('s_user_jobrole')->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('jobrole')->where('jobrole', '<>', '')->get(['id', 'jobrole', 'department_id']);
            $text = mb_strtolower($requirement);
            $best = null;
            foreach ($roles as $r) {
                $name = mb_strtolower(trim((string) $r->jobrole));
                if (mb_strlen($name) >= 6 && str_contains($text, $name) && ($best === null || mb_strlen($name) > mb_strlen(mb_strtolower((string) $best->jobrole)))) {
                    $best = $r;
                }
            }
            if ($best === null) {
                return $none;
            }
            $dept = $best->department_id ? DB::table('hrms_departments')->where('id', $best->department_id)->where('sub_institute_id', $inst)->value('department') : null;
            $base = DB::table('s_user_jobrole_task')->where('jobrole_id', $best->id)->where('sub_institute_id', $inst)->whereNull('deleted_at')->whereNotNull('task')->where('task', '<>', '');
            $total = (clone $base)->count();
            $tasks = $base->orderBy('id')->limit(self::MAX_TASKS)->pluck('task')->map(static fn ($t) => mb_substr(trim((string) $t), 0, 140))->all();
        } catch (Throwable) {
            return $none;
        }
        $lines = ["The job role is \"" . trim((string) $best->jobrole) . "\" (job role id {$best->id}" . ($dept ? ", department {$dept}" : '') . ') in this organisation. Do not ask for its id, a token or a password.'];
        if ($tasks !== []) {
            $lines[] = "Its tasks ({$total} in all" . ($total > count($tasks) ? ', the first ' . count($tasks) . ' are listed' : '') . '):';
            foreach ($tasks as $i => $t) {
                $lines[] = ($i + 1) . ". {$t}";
            }
        }
        if ($tasks !== []) {
            $lines[] = 'These tasks are already given here: do not fetch the role or its tasks again.';
        }
        $lines[] = 'At the end list each task as completed, partly done, or not done, with the reason.';

        return ['requirement' => mb_substr(trim($requirement) . "\n" . implode("\n", $lines), 0, 2000), 'role' => ['id' => (int) $best->id, 'name' => trim((string) $best->jobrole)]];
    }
}
