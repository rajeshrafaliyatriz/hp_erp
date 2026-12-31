<?php

namespace App\Services\Talent;

use App\Domain\Audit\Audit;
use App\Domain\MasterSetup\TenantClock;
use App\Models\auth\tbluserModel;
use App\Models\talent\OffboardingCase;
use App\Services\Attendance\ShiftSchema;
use App\Services\Group\GroupDelegates;
use App\Services\People\LeavingPolicy;
use App\Support\CurrentEmployee;
use App\Support\LastAdministrator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * THE TWO DOORS OF AN EXIT: close the work access, switch off the login, put both back (S2 / E, 30 Dec 2026).
 *
 *   Door 1  "close work access"   after the LAST WORKING DAY has passed (in the organisation's own time): the person's row gets its leaving date (`terminated_date`, and `relieving_date` when it
 *                                  is empty). From then on the access gate (EnsureCurrentEmployee) lets them open their own payslips and documents and nothing else, every list stops offering them
 *                                  (CurrentEmployee), and a punch is refused.
 *   Door 2  "switch off login"    when the grace window after the last working day is over (30 days unless the organisation chose another number, Master Setup > Leaving the company), or when HR
 *                                  presses the button earlier: `status` 0 and every sign-in token deleted. Nothing is deleted from the person's record, ever (a soft delete would hide their past payslips).
 *   Restore                       for an exit that was WITHDRAWN: the leaving date, relieving date and status go back to exactly what they were before Door 1 wrote to them, and only where the person's row
 *                                  still holds what the doors wrote (a date HR has since changed by hand is left as HR set it).
 *
 * The same code serves the buttons on the exit case and the daily command, so they cannot disagree. Every door is IDEMPOTENT (a second press, or the job and a click at the same moment, changes nothing
 * and says so) because the case row is locked and the state is read again inside the transaction. Every refusal is one plain sentence:
 *   yourself; the last administrator of the organisation (nobody could undo it); a group delegate (an impersonation account that is switched off on purpose); a withdrawn exit; a last working day that is
 *   not set or has not passed; another organisation's case or person (a plain 404).
 *
 * WHAT IS WRITTEN: `tbluser` (leaving date, relieving date when empty, status, and the person's sign-in tokens), and the exit case (six columns: when and by whom each door was closed, when it was restored,
 * and the BEFORE-IMAGE as JSON so a restore is exact), one audit row per door in the Audit Log, one line in the case's own activity log. The exit reason is NOT copied to the person (the Onboarding
 * journey prints `termination_reason`: an exit reason is HR's). The columns come from `2027_02_09_090000_add_access_doors_to_talent_offboarding_cases`; until that has run `available()` is false, the card says
 * so and every action refuses, while the gate (which reads only the person's row) keeps working.
 */
class ExitAccessService
{
    public const WORK = 'work';

    public const LOGIN = 'login';

    public const THE_JOB = 'the daily job';

    private const TABLE = 'talent_offboarding_cases';

    /** Every spelling of "this exit was withdrawn" (HR's own and the Employee's), compared lower-case. */
    private const WITHDRAWN_WORDS = ['withdrawn', 'cancelled'];

    private const NEW_COLUMNS = ['access_closed_at', 'access_closed_by', 'login_closed_at', 'login_closed_by', 'access_restored_at', 'access_before'];

    /** Has this host got the six columns of the exit case and the two dates of the person? */
    public static function available(): bool
    {
        foreach (self::NEW_COLUMNS as $column) {
            if (! ShiftSchema::hasColumn(self::TABLE, $column)) {
                return false;
            }
        }

        return ShiftSchema::hasColumn('tbluser', 'terminated_date') && ShiftSchema::hasColumn('tbluser', 'relieving_date');
    }

    // ─── reading: the card ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What the two doors look like for one exit case, for the card on the exit case (see `Docs/week-2026-12-28/evidence-s2/e-contract.md`, section 1). Null when the case is not in this
     * organisation (a 404). `$viewerId` is the HR person looking: it decides whether "close my own access" is offered (it never is).
     *
     * @return array<string, mixed>|null
     */
    public function card(int $tenant, int $caseId, ?int $viewerId = null): ?array
    {
        $case = $this->caseRow($tenant, $caseId, false);
        if ($case === null) {
            return null;
        }

        $withdrawn = $this->isWithdrawn($case->status);
        $person = self::available() ? $this->personRow($tenant, (int) $case->employee_id, false) : null;
        $name = $person !== null ? $this->nameOf($person) : 'This person';
        $lastDay = $this->lastDay($case);

        $card = [
            'case_id'          => (int) $case->id,
            'available'        => self::available(),
            'person'           => ['id' => (int) $case->employee_id, 'name' => $name],
            'exit_status'      => $withdrawn ? 'Withdrawn' : OffboardingCase::hrStatus($case->status),
            'withdrawn'        => $withdrawn,
            'last_working_day' => $lastDay,
        ];

        if (! self::available() || $person === null) {
            return $card + ['grace_days' => null, 'payroll_note' => null, 'work_access' => null, 'login' => null, 'restored_at' => null, 'can' => ['close_work' => false, 'switch_off_login' => false, 'restore' => false], 'why_not' => []];
        }

        $today = TenantClock::today($tenant);
        $grace = LeavingPolicy::graceDays($tenant, $lastDay ?? $today);
        // when payroll for the last month is generated LATER than the days HR chose, the card says why the login stays on longer (the owner: payroll is monthly, HR decides)
        $rules = app(LeavingPolicy::class)->forOrganisation($tenant, $lastDay ?? $today);
        $payrollDate = $lastDay !== null ? LeavingPolicy::payrollReadyDate($rules, $lastDay) : null;
        $payrollNote = $payrollDate !== null && $grace > (int) $rules['access_grace_days']
            ? 'Payroll for ' . gmdate('F Y', strtotime(substr($lastDay, 0, 7) . '-01 00:00:00 UTC')) . ' is generated by ' . CurrentEmployee::say($payrollDate) . ', so the login stays on until then.'
            : null;
        $door = CurrentEmployee::doorOf($person, $today, $grace);
        $loginUntil = $lastDay !== null ? CurrentEmployee::loginUntil($lastDay, $grace) : null;

        $workClosed = ! empty($case->access_closed_at);
        $loginOff = ! empty($case->login_closed_at) || (int) $person->status !== 1 || ! empty($person->deleted_at);
        $workState = $workClosed ? 'closed' : ($lastDay !== null && ! $withdrawn && $today > $lastDay ? 'due' : 'open');
        $loginState = $loginOff ? 'off' : ($loginUntil !== null && ! $withdrawn && $today > $loginUntil ? 'due' : 'on');

        $refusal = $this->refusal($case, $person, $today, $viewerId, $tenant);
        $can = ['close_work' => false, 'switch_off_login' => false, 'restore' => false];
        $why = [];

        if ($workClosed) {
            $why['close_work'] = 'Work access is already closed.';
        } elseif ($refusal !== null) {
            $why['close_work'] = $refusal;
        } else {
            $can['close_work'] = true;
        }

        if (! empty($case->login_closed_at) || (int) $person->status !== 1) {
            $why['switch_off_login'] = 'The login is already switched off.';
        } elseif ($refusal !== null) {
            $why['switch_off_login'] = $refusal;
        } else {
            $can['switch_off_login'] = true;
        }

        if (! $withdrawn) {
            $why['restore'] = 'The exit has not been withdrawn.';
        } elseif (! $workClosed && empty($case->login_closed_at)) {
            $why['restore'] = 'Nothing was closed for this exit.';
        } else {
            $can['restore'] = true;
        }

        return $card + [
            'grace_days'  => $grace,
            'payroll_note' => $payrollNote,
            'work_access' => [
                'state'        => $workState,
                'enforced'     => $door !== CurrentEmployee::OPEN,
                'closes_after' => $lastDay,
                'closed_at'    => $this->shown($case->access_closed_at ?? null, $tenant),
                'closed_by'    => $workClosed ? $this->closedBy($tenant, $case->access_closed_by ?? null) : null,
            ],
            'login' => [
                'state'              => $loginState,
                'enforced'           => $door === CurrentEmployee::LOGIN_CLOSED,
                'switches_off_after' => $loginUntil,
                'closed_at'          => $this->shown($case->login_closed_at ?? null, $tenant),
                'closed_by'          => ! empty($case->login_closed_at) ? $this->closedBy($tenant, $case->login_closed_by ?? null) : null,
            ],
            'restored_at' => $this->shown($case->access_restored_at ?? null, $tenant),
            'can'         => $can,
            'why_not'     => $why,
        ];
    }

    // ─── acting ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Door 1 for one case. `$actorId` is the HR person who pressed the button, or null for the daily job. `$dry` changes nothing and says what it would do.
     *
     * @return array{ok: bool, status: int, changed: bool, message: string, would?: bool}
     */
    public function closeWork(int $tenant, int $caseId, ?int $actorId, bool $dry = false): array
    {
        return $this->close($tenant, $caseId, $actorId, $dry, self::WORK);
    }

    /**
     * Door 2 for one case (which also closes Door 1 when it is still open: a person whose login is off has left). Same arguments and answer as closeWork().
     *
     * @return array{ok: bool, status: int, changed: bool, message: string, would?: bool}
     */
    public function switchOffLogin(int $tenant, int $caseId, ?int $actorId, bool $dry = false): array
    {
        return $this->close($tenant, $caseId, $actorId, $dry, self::LOGIN);
    }

    /**
     * Put the doors back for a WITHDRAWN exit. `$requireWithdrawn` is false only for the Directory's own "restore access", where HR has already decided.
     *
     * @return array{ok: bool, status: int, changed: bool, message: string, would?: bool}
     */
    public function restore(int $tenant, int $caseId, ?int $actorId, bool $dry = false, bool $requireWithdrawn = true): array
    {
        if (! self::available()) {
            return $this->no(422, 'Closing and restoring access is not set up on this server yet.');
        }

        return DB::transaction(function () use ($tenant, $caseId, $actorId, $dry, $requireWithdrawn): array {
            $case = $this->caseRow($tenant, $caseId, true);
            if ($case === null) {
                return $this->no(404, 'Exit case not found');
            }
            $person = $this->personRow($tenant, (int) $case->employee_id, true);
            if ($person === null) {
                return $this->no(404, 'Employee not found');
            }
            if ($requireWithdrawn && ! $this->isWithdrawn($case->status)) {
                return $this->no(422, 'This exit has not been withdrawn, so access cannot be restored.');
            }
            if (empty($case->access_closed_at) && empty($case->login_closed_at)) {
                return $this->yes(false, 'Nothing was closed for this exit, so there is nothing to restore.');
            }
            if ($dry) {
                return $this->yes(false, 'Would restore the access of ' . $this->nameOf($person) . '.', ['would' => true]);
            }

            $name = $this->nameOf($person);
            $image = $this->imageOf($case);
            $set = [];
            $beforeAudit = [];
            $afterAudit = [];

            foreach (['terminated_date', 'relieving_date', 'status'] as $field) {
                // only what the doors wrote, and only where the row still holds it
                if (! array_key_exists($field, $image['written']) || ! $this->sameValue($person->{$field} ?? null, $image['written'][$field])) {
                    continue;
                }
                $set[$field] = $image['before'][$field] ?? null;
                $key = $field === 'status' ? 'sign_in_allowed' : $field;
                $beforeAudit[$key] = $field === 'status' ? ((int) ($person->status ?? 1) === 1) : ($person->{$field} ?? null);
                $afterAudit[$key] = $field === 'status' ? ((int) ($set['status'] ?? 1) === 1) : $set[$field];
            }

            $now = $this->now();
            if ($set !== []) {
                $this->writePerson($person, $set, $now);
            }

            $caseSet = [
                'access_closed_at'   => null, 'access_closed_by' => null,
                'login_closed_at'    => null, 'login_closed_by' => null,
                'access_restored_at' => $now, 'access_before' => null,
            ];
            $this->writeCase($case, $caseSet, $actorId, $now, 'Access restored', 'The doors of ' . $name . ' were opened again' . ($requireWithdrawn ? ' because the exit was withdrawn.' : '.'));

            Audit::event('offboarding.access_restored')->tenant($tenant)->actor($actorId, $actorId === null ? 'schedule' : null)
                ->subject('offboarding_case', (int) $case->id)->subjectUser((int) $person->id)
                ->change($beforeAudit, $afterAudit)
                ->with(['source' => $requireWithdrawn ? 'withdrawn exit' : 'directory'])
                ->idempotency('exit.access_restored:' . $case->id . ':' . $now)->write();

            return $this->yes(true, 'Access restored for ' . $name . '. They can sign in again.');
        });
    }

    /**
     * HR switched a person back ON in the Directory ("Restore access" after a suspension): a leaving date that is a real date no longer applies, so the gate would keep refusing them and the
     * button would say "restored" while they could not sign in. The date is cleared, and an exit case whose doors were closed is marked restored. Returns the date that was cleared, or null.
     * `$onlyBefore` is for a RE-HIRE (an accepted offer that adopts a person who left): the date is cleared only when it is earlier than the day the new job starts.
     */
    public function reactivated(int $tenant, int $userId, ?int $actorId, ?string $onlyBefore = null): ?string
    {
        if (! ShiftSchema::hasColumn('tbluser', 'terminated_date')
            || CurrentEmployee::leavingDate(DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->value('terminated_date')) === null) {
            return null;   // the common case (nobody who ever left): one cheap read and nothing else
        }

        return DB::transaction(function () use ($tenant, $userId, $actorId, $onlyBefore): ?string {
            $person = $this->personRow($tenant, $userId, true);
            $left = $person !== null ? CurrentEmployee::leavingDate($person->terminated_date ?? null) : null;
            if ($left === null || ($onlyBefore !== null && $left >= substr($onlyBefore, 0, 10))) {
                return null;
            }

            $now = $this->now();
            $this->writePerson($person, ['terminated_date' => null], $now);

            if (self::available()) {
                $cases = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('employee_id', $userId)->whereNull('deleted_at')
                    ->where(fn ($q) => $q->whereNotNull('access_closed_at')->orWhereNotNull('login_closed_at'))->lockForUpdate()->get();

                foreach ($cases as $case) {
                    $this->writeCase($case, [
                        'access_closed_at' => null, 'access_closed_by' => null, 'login_closed_at' => null, 'login_closed_by' => null,
                        'access_restored_at' => $now, 'access_before' => null,
                    ], $actorId, $now, 'Access restored', 'The Directory switched ' . $this->nameOf($person) . ' back on, so the leaving date was cleared.');
                }
            }

            Audit::event('offboarding.access_restored')->tenant($tenant)->actor($actorId)
                ->subject('employee', $userId)->subjectUser($userId)
                ->change(['terminated_date' => $left], ['terminated_date' => null])
                ->with(['source' => 'directory'])
                ->idempotency('exit.access_restored:directory:' . $userId . ':' . $now)->write();

            return $left;
        });
    }

    // ─── the daily command ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Every door that is DUE in one organisation today, applied in order of last working day (Door 1, then Door 2 when its grace window is over as well). A case is looked at only when its last working
     * day has passed, the exit was not withdrawn, and it is the person's newest exit. A person who joined AFTER that last working day, or whose leaving date HR has since cleared or changed, is left
     * alone and listed with the reason. Each case runs in its own transaction and a failure in one never stops the next.
     *
     * @return array{tenant: int, today: string, dry: bool, rows: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function applyDue(int $tenant, bool $dry = false, ?int $limit = null): array
    {
        $today = TenantClock::today($tenant);
        $out = ['tenant' => $tenant, 'today' => $today, 'dry' => $dry, 'rows' => [], 'counts' => ['work_closed' => 0, 'login_closed' => 0, 'skipped' => 0, 'blocked' => 0, 'failed' => 0]];

        if (! self::available()) {
            return $out;
        }

        $cases = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->whereNotNull('last_working_day')->where('last_working_day', '<', $today)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['Withdrawn', 'withdrawn', 'cancelled']))
            ->where(fn ($q) => $q->whereNull('access_closed_at')->orWhereNull('login_closed_at'))
            ->orderBy('last_working_day')->orderBy('id')->get();

        $newest = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('employee_id', $cases->pluck('employee_id')->unique()->all() ?: [0])
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', ['Withdrawn', 'withdrawn', 'cancelled']))
            ->selectRaw('employee_id, MAX(id) AS id')->groupBy('employee_id')->pluck('id', 'employee_id');

        $done = 0;
        foreach ($cases as $case) {
            if ($limit !== null && $done >= $limit) {
                break;
            }
            $row = ['case_id' => (int) $case->id, 'user_id' => (int) $case->employee_id, 'last_working_day' => $this->lastDay($case)];

            if ((int) ($newest[$case->employee_id] ?? $case->id) !== (int) $case->id) {
                $out = $this->record($out, $row + ['door' => '-', 'action' => 'skipped', 'reason' => 'a newer exit case of this person exists'], 'skipped');

                continue;
            }

            $person = $this->personRow($tenant, (int) $case->employee_id, false);
            if ($person === null) {
                $out = $this->record($out, $row + ['door' => '-', 'action' => 'skipped', 'reason' => 'the person is not in this organisation'], 'skipped');

                continue;
            }

            $joined = CurrentEmployee::leavingDate($person->joined_date ?? null);
            if ($joined !== null && $joined > ($row['last_working_day'] ?? '0000-00-00')) {
                $out = $this->record($out, $row + ['door' => '-', 'action' => 'skipped', 'reason' => 'the person joined after this exit\'s last working day'], 'skipped');

                continue;
            }

            $grace = LeavingPolicy::graceDays($tenant, (string) $row['last_working_day']);
            $loginDue = $today > CurrentEmployee::loginUntil((string) $row['last_working_day'], $grace);
            $done++;   // the limit counts CASES taken on in this run: a case gets both its doors, or neither

            $name = $this->nameOf($person);

            try {
                if (empty($case->access_closed_at)) {
                    $result = $this->closeWork($tenant, (int) $case->id, null, $dry);
                    $out = $this->recordResult($out, $row + ['door' => self::WORK], $result, 'work_closed', $name);
                    if (! $result['ok']) {
                        continue;   // a refusal (the last administrator, a group delegate) holds the second door too
                    }
                }

                if ($loginDue && empty($case->login_closed_at)) {
                    // HR cleared or changed the leaving date by hand after Door 1: not ours to switch off
                    $current = CurrentEmployee::leavingDate($person->terminated_date ?? null);
                    if (! empty($case->access_closed_at) && $current !== $row['last_working_day']) {
                        $out = $this->record($out, $row + ['door' => self::LOGIN, 'action' => 'skipped', 'reason' => 'the leaving date on the person was changed after the work access was closed'], 'skipped');

                        continue;
                    }
                    $result = $this->switchOffLogin($tenant, (int) $case->id, null, $dry);
                    $out = $this->recordResult($out, $row + ['door' => self::LOGIN], $result, 'login_closed', $name);
                }
            } catch (Throwable $e) {
                report($e);
                $out = $this->record($out, $row + ['door' => '-', 'action' => 'failed', 'reason' => 'an error (see the log): ' . class_basename($e)], 'failed');
            }
        }

        return $out;
    }

    // ─── internals ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** One door, in one transaction, on the locked case. */
    private function close(int $tenant, int $caseId, ?int $actorId, bool $dry, string $door): array
    {
        if (! self::available()) {
            return $this->no(422, 'Closing and restoring access is not set up on this server yet.');
        }

        return DB::transaction(function () use ($tenant, $caseId, $actorId, $dry, $door): array {
            $case = $this->caseRow($tenant, $caseId, true);
            if ($case === null) {
                return $this->no(404, 'Exit case not found');
            }
            $person = $this->personRow($tenant, (int) $case->employee_id, true);
            if ($person === null) {
                return $this->no(404, 'Employee not found');
            }

            // already done: the state is read AGAIN here, under the lock, so a second press or the job racing a click changes nothing
            if ($door === self::WORK && ! empty($case->access_closed_at)) {
                return $this->yes(false, 'Work access is already closed.');
            }
            if ($door === self::LOGIN && ! empty($case->login_closed_at)) {
                return $this->yes(false, 'The login is already switched off.');
            }

            $today = TenantClock::today($tenant);
            $refusal = $this->refusal($case, $person, $today, $actorId, $tenant);
            if ($refusal !== null) {
                return $this->no(422, $refusal);
            }

            $name = $this->nameOf($person);
            $lastDay = (string) $this->lastDay($case);
            if ($dry) {
                return $this->yes(false, ($door === self::WORK ? 'Would close the work access of ' : 'Would switch off the login of ') . $name . '.', ['would' => true]);
            }

            $now = $this->now();
            $image = $this->imageOf($case);
            $caseSet = [];
            $by = $actorId;

            if (empty($case->access_closed_at)) {
                $before = ['terminated_date' => $this->dateOrNull($person->terminated_date ?? null), 'relieving_date' => $this->dateOrNull($person->relieving_date ?? null)];
                $set = ['terminated_date' => $lastDay];
                if (CurrentEmployee::leavingDate($person->relieving_date ?? null) === null) {
                    $set['relieving_date'] = $lastDay;
                }
                $this->writePerson($person, $set, $now);

                $image['before'] += $before;
                $image['written'] += $set;
                $caseSet += ['access_closed_at' => $now, 'access_closed_by' => $by];

                Audit::event('offboarding.access_closed')->tenant($tenant)->actor($actorId, $actorId === null ? 'schedule' : null)
                    ->subject('offboarding_case', (int) $case->id)->subjectUser((int) $person->id)
                    ->change($before, array_merge($before, $set))
                    ->idempotency('exit.access_closed:' . $case->id . ':' . $now)->write();
            }

            $tokens = 0;
            if ($door === self::LOGIN) {
                $wasOn = (int) $person->status === 1;
                if ($wasOn) {
                    $image['before'] += ['status' => (int) $person->status];
                    $image['written'] += ['status' => 0];
                    $this->writePerson($person, ['status' => 0], $now);
                }
                $tokens = DB::table('personal_access_tokens')->where('tokenable_type', tbluserModel::class)->where('tokenable_id', (int) $person->id)->delete();
                GroupDelegates::revokeWithAccount((int) $person->id);

                $caseSet += ['login_closed_at' => $now, 'login_closed_by' => $by];

                Audit::event('offboarding.login_closed')->tenant($tenant)->actor($actorId, $actorId === null ? 'schedule' : null)
                    ->subject('offboarding_case', (int) $case->id)->subjectUser((int) $person->id)
                    ->change(['sign_in_allowed' => $wasOn], ['sign_in_allowed' => false])
                    ->with(['sign_ins_ended' => $tokens])
                    ->idempotency('exit.login_closed:' . $case->id . ':' . $now)->write();
            }

            $caseSet['access_before'] = json_encode($image);
            $line = $door === self::WORK
                ? ['Work access closed', 'The work access of ' . $name . ' was closed. They keep their own payslips and documents.']
                : ['Login switched off', 'The login of ' . $name . ' was switched off' . ($tokens > 0 ? ' and ' . $tokens . ' sign-in(s) were ended.' : '.')];
            $this->writeCase($case, $caseSet, $actorId, $now, $line[0], $line[1]);

            if ($door === self::WORK) {
                $until = CurrentEmployee::say(CurrentEmployee::loginUntil($lastDay, LeavingPolicy::graceDays($tenant, $lastDay)));

                return $this->yes(true, 'Work access closed for ' . $name . '. They can still open their payslips and documents until ' . $until . '.');
            }

            return $this->yes(true, 'The login of ' . $name . ' is switched off.');
        });
    }

    /**
     * The first reason this person's doors cannot be closed by this actor, or null. The same list serves the buttons, the card ("why not") and the daily job.
     */
    private function refusal(object $case, object $person, string $today, ?int $actorId, int $tenant): ?string
    {
        $name = $this->nameOf($person);

        if ($this->isWithdrawn($case->status)) {
            return 'This exit was withdrawn.';
        }
        if (! empty($person->group_home_user_id)) {
            return $name . '\'s login is a group account and is not closed here.';
        }
        if ($actorId !== null && $actorId === (int) $person->id) {
            return 'You cannot close your own access.';
        }
        if (LastAdministrator::wouldBeLast($tenant, $person, $today)) {
            return $name . ' is the last administrator of this organisation. Make somebody else an administrator first.';
        }

        $lastDay = $this->lastDay($case);
        if ($lastDay === null) {
            return 'Set the last working day on this exit first.';
        }
        if ($today <= $lastDay) {
            return 'The last working day (' . CurrentEmployee::say($lastDay) . ') has not passed yet. Change the last working day if access should close sooner.';
        }

        return null;
    }

    /** The case row of this organisation (not deleted), locked for the rest of the transaction when `$lock`. */
    private function caseRow(int $tenant, int $caseId, bool $lock): ?object
    {
        $query = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('id', $caseId)->whereNull('deleted_at');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /** The person of this organisation with only the columns the doors read, locked when `$lock`. */
    private function personRow(int $tenant, int $userId, bool $lock): ?object
    {
        $columns = ['id', 'sub_institute_id', 'first_name', 'last_name', 'user_profile_id', 'status', 'deleted_at'];
        foreach (['terminated_date', 'relieving_date', 'joined_date', 'group_home_user_id'] as $optional) {
            if (ShiftSchema::hasColumn('tbluser', $optional)) {
                $columns[] = $optional;
            }
        }

        $query = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first($columns);
    }

    /** @param array<string, mixed> $set */
    private function writePerson(object $person, array $set, string $now): void
    {
        if (ShiftSchema::hasColumn('tbluser', 'updated_at')) {
            $set['updated_at'] = $now;
        }

        DB::table('tbluser')->where('id', (int) $person->id)->where('sub_institute_id', (int) $person->sub_institute_id)->update($set);
    }

    /**
     * One update of the case row: the new door columns, `updated_*`, and a line in the case's own activity log (only when the log already exists: a case that has never been opened seeds its
     * own first line on its first read, and writing a log here first would take that away).
     *
     * @param array<string, mixed> $caseSet
     */
    private function writeCase(object $case, array $caseSet, ?int $actorId, string $now, string $action, string $description): void
    {
        $log = ! empty($case->activity_log) ? json_decode((string) $case->activity_log, true) : null;
        if (is_array($log) && $log !== []) {
            $log[] = ['id' => uniqid(), 'action' => $action, 'description' => $description, 'timestamp' => date('d M Y, h:i A'), 'actor' => $this->actorName((int) $case->sub_institute_id, $actorId)];
            $caseSet['activity_log'] = json_encode($log);
        }
        $caseSet['updated_at'] = $now;
        if ($actorId !== null) {
            $caseSet['updated_by'] = $actorId;
        }

        DB::table(self::TABLE)->where('id', (int) $case->id)->where('sub_institute_id', (int) $case->sub_institute_id)->update($caseSet);
    }

    /** @return array{v: int, before: array<string, mixed>, written: array<string, mixed>} the before-image saved on the case, or an empty one */
    private function imageOf(object $case): array
    {
        $image = ! empty($case->access_before) ? json_decode((string) $case->access_before, true) : null;

        return [
            'v'       => 1,
            'before'  => is_array($image['before'] ?? null) ? $image['before'] : [],
            'written' => is_array($image['written'] ?? null) ? $image['written'] : [],
        ];
    }

    private function isWithdrawn(?string $status): bool
    {
        return in_array(strtolower(trim((string) $status)), self::WITHDRAWN_WORDS, true);
    }

    private function lastDay(object $case): ?string
    {
        return CurrentEmployee::leavingDate($case->last_working_day ?? null);
    }

    private function nameOf(object $person): string
    {
        $name = trim(trim((string) ($person->first_name ?? '')) . ' ' . trim((string) ($person->last_name ?? '')));

        return $name !== '' ? $name : 'This person';
    }

    /** "the daily job" for no actor, else the HR person's name. */
    private function closedBy(int $tenant, mixed $userId): string
    {
        return $userId === null || (int) $userId <= 0 ? self::THE_JOB : $this->actorName($tenant, (int) $userId);
    }

    private function actorName(int $tenant, ?int $userId): string
    {
        if ($userId === null || $userId <= 0) {
            return 'Daily job';
        }
        $row = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['first_name', 'last_name']);

        return $row !== null ? $this->nameOf($row) : 'HR';
    }

    /** A stored moment (the application's own time, UTC) as the organisation's time, `Y-m-d H:i:s`; null stays null. */
    private function shown(mixed $stored, int $tenant): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse((string) $stored, 'UTC')->setTimezone(TenantClock::timezone($tenant))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return (string) $stored;
        }
    }

    private function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    private function dateOrNull(mixed $value): ?string
    {
        return CurrentEmployee::leavingDate($value);
    }

    /** Is the value on the person's row the value the doors wrote? Dates by their `Y-m-d`, the status as a number. */
    private function sameValue(mixed $current, mixed $written): bool
    {
        if (is_int($written)) {
            return (int) $current === $written;
        }

        return CurrentEmployee::leavingDate($current) === CurrentEmployee::leavingDate($written);
    }

    /** @param array<string, mixed> $extra @return array{ok: bool, status: int, changed: bool, message: string, would?: bool} */
    private function yes(bool $changed, string $message, array $extra = []): array
    {
        return ['ok' => true, 'status' => 200, 'changed' => $changed, 'message' => $message] + $extra;
    }

    /** @return array{ok: bool, status: int, changed: bool, message: string} */
    private function no(int $status, string $message): array
    {
        return ['ok' => false, 'status' => $status, 'changed' => false, 'message' => $message];
    }

    /**
     * @param array<string, mixed> $out
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function record(array $out, array $row, string $count): array
    {
        $out['rows'][] = $row;
        $out['counts'][$count]++;

        return $out;
    }

    /**
     * @param array<string, mixed> $out
     * @param array<string, mixed> $row
     * @param array{ok: bool, status: int, changed: bool, message: string, would?: bool} $result
     * @return array<string, mixed>
     */
    private function recordResult(array $out, array $row, array $result, string $count, string $name): array
    {
        // the run prints ids only: a person's name in a sentence becomes "this person"
        $reason = $name !== '' && $name !== 'This person' ? str_replace($name, 'this person', $result['message']) : $result['message'];

        if (! $result['ok']) {
            return $this->record($out, $row + ['action' => 'blocked', 'reason' => $reason], 'blocked');
        }
        if (! $result['changed'] && empty($result['would'])) {
            return $this->record($out, $row + ['action' => 'nothing to do', 'reason' => $reason], 'skipped');
        }

        return $this->record($out, $row + ['action' => ! empty($result['would']) ? 'would close' : 'closed', 'reason' => $reason], $count);
    }
}
