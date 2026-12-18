<?php

namespace App\Domain\Process\Engine;

use Illuminate\Support\Facades\DB;

/**
 * Who is a step for? (Docs/platform-services/process-builder/CONTRACT.md section 2: the assignee kinds, and section 4: "check the assignee is an active member of the tenant".)
 *
 *   specific_user     the person whose id the step holds
 *   role              nobody yet: whoever holds the role takes it (a claim); a step for a role raises no task until somebody does
 *   department_head   the head of the run's department (nobody for a run that belongs to no department)
 *   dynamic_field     the person whose id the run's context holds under that key
 *   run_starter       the person who started the run
 *   previous_doer     the person whose action made this step start
 *   subject_manager   the manager of the person the run is about (`tbluser.employee_id` is the manager link, as in every task reader)
 *   anything else     nobody yet
 *
 * A person is only trusted once they are an ACTIVE member of THIS organisation: a step that names somebody who left, was disabled or belongs to another organisation is
 * not given to them. It stays open for somebody to take, and the second return value says why so the engine can flag it.
 */
class AssigneeResolver
{
    /** The kinds of subject a run can be about that are a person of the organisation (`subject_id` is then a `tbluser.id`). */
    private const PERSON_SUBJECTS = ['user', 'employee'];

    /**
     * @param  array<string, mixed>  $step  a snapshot step
     * @return array{0: int|null, 1: string|null, 2: int|null}  [the person, or null], [why a named person was refused, or null] and [the id of the person who was refused, or null]
     */
    public function resolve(object $run, array $step, ?int $previousDoer): array
    {
        $tenant = (int) $run->sub_institute_id;
        $value = trim((string) ($step['assignee_value'] ?? ''));

        $candidate = match ((string) ($step['assignee_type'] ?? '')) {
            'specific_user' => ctype_digit($value) ? (int) $value : null,
            'department_head' => $this->headOf((int) ($run->department_id ?? 0), $tenant),
            'dynamic_field' => $this->fromContext($run, $value),
            'run_starter' => (int) ($run->started_by ?? 0) ?: null,
            'previous_doer' => $previousDoer ?: null,
            'subject_manager' => $this->managerOfSubject($run, $tenant),
            default => null,
        };

        if ($candidate === null || $candidate <= 0) {
            return [null, null, null];
        }

        return $this->isActiveMember($candidate, $tenant) ? [$candidate, null, null] : [null, 'assignee_not_active', $candidate];
    }

    public function isActiveMember(int $userId, int $tenant): bool
    {
        // tbluser.status is 1 / 0 (never the word "active"), and a person can also be soft-deleted.
        return $userId > 0 && DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->exists();
    }

    private function headOf(int $departmentId, int $tenant): ?int
    {
        if ($departmentId <= 0) {
            return null;
        }

        return ((int) DB::table('hrms_departments')->where('id', $departmentId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->value('head_user_id')) ?: null;
    }

    private function fromContext(object $run, string $key): ?int
    {
        if ($key === '') {
            return null;
        }
        $context = json_decode((string) ($run->context ?? ''), true);
        $value = is_array($context) ? ($context[$key] ?? null) : null;

        return is_numeric($value) ? (int) $value : null;
    }

    private function managerOfSubject(object $run, int $tenant): ?int
    {
        if (! in_array((string) ($run->subject_type ?? ''), self::PERSON_SUBJECTS, true) || (int) ($run->subject_id ?? 0) <= 0) {
            return null;
        }

        return ((int) DB::table('tbluser')->where('id', (int) $run->subject_id)->where('sub_institute_id', $tenant)->value('employee_id')) ?: null;
    }
}
