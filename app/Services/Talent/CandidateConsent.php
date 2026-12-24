<?php

namespace App\Services\Talent;

use App\Support\ColumnExists;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a candidate's consent to keep their details has been RECORDED, as the recruitment lists show it (talent finish run, 24 Dec 2026, decision D7).
 *
 * READ ONLY, and it never decides anything for anybody: consent is a fact the candidate gave on the careers form (`talent_candidates.consent_to_retain`, raised only by an explicit yes, with
 * `consent_at`), the 216 candidates that existed before the table did were never asked, and a candidate who ticked nothing looks exactly like one who was never asked. So the only honest words are
 * "recorded" (a yes is on file) and "not recorded" (no yes is on file). Nothing is ever written, defaulted, assumed or sent from here; no message goes to anybody.
 *
 * A row of the lists is an APPLICATION (the person is `talent_job_applications.candidate_id` -> `talent_candidates.id`). An application with no candidate row (the three legacy ones) has no consent on
 * file, so it reads "not recorded". A host that has not the candidates table or the link column yet answers "not recorded" for everybody, which is true there.
 */
final class CandidateConsent
{
    public const RECORDED = 'recorded';

    public const NOT_RECORDED = 'not_recorded';

    /** The values of the `consent` filter of the lists. */
    public const FILTERS = [self::NOT_RECORDED, self::RECORDED];

    /**
     * The consent of each application, for one organisation: `[application id => ['status' => 'recorded'|'not_recorded', 'person' => candidate id or null]]`.
     *
     * One query per 500 applications. Only the caller's own organisation's rows and candidates are looked at, so a candidate row of another organisation that an application points at (damaged
     * data) never counts as consent.
     *
     * @param  list<int|string>  $applicationIds
     * @return array<int, array{status: string, person: ?int}>
     */
    public function forApplications(int $tenantId, array $applicationIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $applicationIds)));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['status' => self::NOT_RECORDED, 'person' => null];
        }

        if ($ids === [] || ! self::tableExists('talent_candidates') || ! ColumnExists::has('talent_job_applications', 'candidate_id')) {
            return $out;
        }

        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = DB::table('talent_job_applications as a')
                ->join('talent_candidates as c', function ($join) {
                    $join->on('c.id', '=', 'a.candidate_id')->on('c.sub_institute_id', '=', 'a.sub_institute_id');
                })
                ->where('a.sub_institute_id', $tenantId)
                ->whereIn('a.id', $chunk)
                ->whereNull('c.deleted_at')
                ->get(['a.id as application_id', 'c.id as person_id', 'c.consent_to_retain']);

            foreach ($rows as $row) {
                $out[(int) $row->application_id] = [
                    'status' => (int) $row->consent_to_retain === 1 ? self::RECORDED : self::NOT_RECORDED,
                    'person' => (int) $row->person_id,
                ];
            }
        }

        return $out;
    }

    /**
     * The numbers the list's summary carries, counted over EVERY row of the list (before the consent filter, so the figures do not move when the filter is switched):
     *   consent_not_recorded_count   rows whose candidate has no recorded consent (what `?consent=not_recorded` returns)
     *   consent_recorded_count       rows whose candidate has
     *   consent_not_recorded_people  the same, counted per PERSON (a candidate with three applications is one; an application with no candidate row is one)
     *
     * @param  array<int, array{status: string, person: ?int}>  $consent  `forApplications()`
     * @return array{total: int, consent_not_recorded_count: int, consent_recorded_count: int, consent_not_recorded_people: int}
     */
    public function summary(array $consent): array
    {
        $notRecorded = 0;
        $recorded = 0;
        $people = [];
        $withoutPerson = 0;

        foreach ($consent as $application => $one) {
            if ($one['status'] === self::RECORDED) {
                $recorded++;

                continue;
            }
            $notRecorded++;
            if ($one['person'] === null) {
                $withoutPerson++;
            } else {
                $people[$one['person']] = true;
            }
        }

        return [
            'total'                       => count($consent),
            'consent_not_recorded_count'  => $notRecorded,
            'consent_recorded_count'      => $recorded,
            'consent_not_recorded_people' => count($people) + $withoutPerson,
        ];
    }

    /** Whether a value of the `consent` request parameter is a filter this class knows (an empty one means "no filter"). */
    public static function validFilter(mixed $value): bool
    {
        return $value === null || $value === '' || (is_string($value) && in_array($value, self::FILTERS, true));
    }

    /** Schema::hasTable() is doubted on the live MariaDB 10.1 in this codebase; the catalogue is read directly there. */
    private static function tableExists(string $table): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return (int) (DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$table]
            )->c ?? 0) > 0;
        }

        return Schema::hasTable($table);
    }
}
