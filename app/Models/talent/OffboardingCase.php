<?php

namespace App\Models\talent;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Concerns\SkipsGuardableColumnCheck;

/**
 * One departing employee's exit, from notice to closure.
 *
 * Backs the dashboard's Offboarding KPI card and the Offboarding Center's exit
 * register.
 *
 * The exit interview lives on this row (exit_interview_done / _date / _notes)
 * rather than in its own table - that is how talent_offboarding_cases is
 * already shaped, and adding a parallel table would give the same fact two
 * homes.
 */
class OffboardingCase extends Model
{
    use HasFactory, SoftDeletes, SkipsGuardableColumnCheck;

    protected $table = 'talent_offboarding_cases';
    protected $guarded = ['id'];

    public const EXIT_TYPES = ['resignation', 'termination', 'retirement', 'end-of-contract', 'absconding'];

    /**
     * The exit workflow. Kept within varchar(20) - the column's real width -
     * so no value is silently truncated on write.
     */
    public const STATUSES = [
        'initiated', 'notice-period', 'clearance',
        'exit-interview', 'awaiting-fnf', 'closed', 'cancelled',
    ];

    /** Still in flight - what the Offboarding KPI counts. */
    public const ACTIVE_STATUSES = [
        'initiated', 'notice-period', 'clearance', 'exit-interview', 'awaiting-fnf',
    ];

    /**
     * Two vocabularies live in `status` (and `exit_type`) of the same table.
     *
     * The HR Offboarding centre has always written its own words ('Notice Period', 'Clearance', 'Closed', exit type 'voluntary'); the model above and the Employee's own resignation
     * (My Talent, 21 Dec 2026) use the lower-case list. The centre must show an Employee's resignation in ITS columns, count it in ITS totals, and must not let a person with an open
     * case (in either spelling) be given a second one. A withdrawn resignation is 'cancelled': over for everyone, hidden from the HR lists.
     */
    public const HR_WORDS = [
        'initiated'      => 'Resignation Submitted',
        'notice-period'  => 'Notice Period',
        'clearance'      => 'Clearance',
        'exit-interview' => 'Exit Interview',
        'awaiting-fnf'   => 'Awaiting F&F',
        'closed'         => 'Closed',
    ];

    /** Every spelling of "this exit is over" (finished, or withdrawn by the Employee ('cancelled') or by HR ('Withdrawn', finish run of 24 Dec 2026)). */
    public const ENDED_STATUSES = ['Closed', 'closed', 'cancelled', 'Withdrawn'];

    /** The word the HR centre shows for a stored status ('' / NULL has always read as a submitted resignation there). */
    public static function hrStatus(?string $status): string
    {
        $status = trim((string) $status);

        return $status === '' ? 'Resignation Submitted' : (self::HR_WORDS[$status] ?? $status);
    }

    /** The exit type in the centre's two words: the Employee's own 'resignation' is a voluntary exit. */
    public static function hrExitType(?string $type): string
    {
        $type = trim((string) $type);

        return $type === '' || $type === 'resignation' ? 'voluntary' : $type;
    }

    /** Every stored spelling of one status word the HR centre uses (the centre's own and the model's). @return list<string> */
    public static function spellings(string $hrWord): array
    {
        return array_values(array_unique(array_merge([$hrWord], array_keys(array_filter(self::HR_WORDS, fn ($word) => $word === $hrWord)))));
    }

    /** Narrow a query (model or builder) to cases that are still open. A NULL status reads as "Resignation Submitted" in the centre, so it is open. */
    public static function whereOpen($query, string $column = 'status')
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, self::ENDED_STATUSES));
    }

    /** Narrow a query to cases that were not withdrawn. */
    public static function whereNotWithdrawn($query, string $column = 'status')
    {
        return $query->where(fn ($q) => $q->whereNull($column)->orWhere($column, '!=', 'cancelled'));
    }

    protected $casts = [
        'sub_institute_id'    => 'integer',
        'employee_id'         => 'integer',
        'department_id'       => 'integer',
        'manager_id'          => 'integer',
        'notice_date'         => 'date',
        'last_working_day'    => 'date',
        'exit_interview_done' => 'boolean',
        'exit_interview_date' => 'date',
        'created_by'          => 'integer',
        'updated_by'          => 'integer',
    ];

    public function clearances()
    {
        return $this->hasMany(OffboardingClearance::class, 'case_id');
    }
}
