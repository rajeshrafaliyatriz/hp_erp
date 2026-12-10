<?php

namespace App\Support\Competency;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE TEN COMPETENCY DETAILS - stored in a 1:1 side table, read and written in ONE place (FO3, decision DEC12; gap GAP7 "forms silently throw data away").
 *
 * The Competency form shows ten fields the `competency` table has no column for: department, a proficiency-scale note, business link, learning resources, assessment
 * method, certifications and qualifications, experience and projects, SOP / practice link, related competencies, tags. They were typed, saved, and thrown away. They live in
 * `competency_detail` now (one row per competency; the DRAFT migration is in Docs/capability-intelligence/tracks/2026-12-05/A-fo3/migration-draft/).
 *
 * THE FOUR RULES THIS CLASS EXISTS TO KEEP
 *  1. Back end first. The table may not exist yet (the back end is deployed before the migration runs, and live waits for the owner's go). `available()` asks for the table AND
 *     every column the code uses, so a missing table - or a same-named table of another shape - reads as "not there yet": read() answers null, write() answers null, copy()
 *     does nothing, and the controller behaves exactly as it did before this step. Nothing here ever throws because the table is absent.
 *  2. A key that is not in the request is left alone. An older front end (or any other client) that sends no `details` must not blank what is stored; `given()` returns only
 *     the keys the request carried, and write() touches only those.
 *  3. An explicit empty value clears. '' (what the form sends), null (what Laravel's ConvertEmptyStringsToNull turns it into on the wire) and spaces all clear the field; the
 *     column then holds NULL, never an empty string, so "nothing recorded" has one spelling.
 *  4. Lengths are refused, not cut. Live MariaDB is not strict and would truncate silently, so rules() carries the limits (department 191, proficiency note 255, the rest
 *     2,000 characters) and a longer value is a 422 that names the field.
 *
 * The API keys are the column names. They are nested under `details` on purpose (never flat on the competency): the API already uses the flat names `proficiency_level` (which
 * is the competency's CRITICALITY, the list column) and `department` (null on every list row), and the presence of the `details` block is how the form knows the server stores
 * these fields at all.
 */
final class CompetencyDetails
{
    public const TABLE = 'competency_detail';

    /** The longest value kept for a field that is not named below. */
    private const LONG = 2000;

    /**
     * key (= column) => label and limit. The label is the owner's word, used in the audit row and in the drawer's attachments.
     *
     * @var array<string, array{label: string, max: int}>
     */
    public const FIELDS = [
        'department'           => ['label' => 'Department', 'max' => 191],
        'proficiency_scale'    => ['label' => 'Proficiency scale note', 'max' => 255],
        'business_link'        => ['label' => 'Business link', 'max' => self::LONG],
        'learning_resources'   => ['label' => 'Learning resources', 'max' => self::LONG],
        'assessment_method'    => ['label' => 'Assessment method', 'max' => self::LONG],
        'certifications'       => ['label' => 'Certifications and qualifications', 'max' => self::LONG],
        'experience_projects'  => ['label' => 'Experience and projects', 'max' => self::LONG],
        'sop_link'             => ['label' => 'SOP and practice link', 'max' => self::LONG],
        'related_competencies' => ['label' => 'Related competencies', 'max' => self::LONG],
        'tags'                 => ['label' => 'Tags', 'max' => self::LONG],
    ];

    /** The fields the drawer's Attachments tab is built from, in the order it lists them (department, scale note, related competencies and tags show on the Overview). */
    private const ATTACHMENTS = ['learning_resources', 'assessment_method', 'certifications', 'experience_projects', 'sop_link', 'business_link'];

    /** The longest old / new value kept in an audit row, so one long field cannot bloat the activity feed. */
    private const AUDIT_CLIP = 300;

    /** @return list<string> every column the code reads or writes */
    public static function requiredColumns(): array
    {
        return ['competency_id', 'sub_institute_id', ...array_keys(self::FIELDS)];
    }

    /** Is the side table there, with every column this code uses? Asked through information_schema on MySQL / MariaDB (Schema::hasTable() has thrown on live's 10.1). */
    public static function available(): bool
    {
        $columns = self::requiredColumns();

        try {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $marks = implode(', ', array_fill(0, count($columns), '?'));
                $row = DB::selectOne(
                    "SELECT COUNT(*) AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME IN ({$marks})",
                    [self::TABLE, ...$columns]
                );

                return (int) ($row->c ?? 0) === count($columns);
            }

            return Schema::hasColumns(self::TABLE, $columns);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The validator rules for the optional `details` object (nothing is required: a key that is absent is simply not touched). */
    public static function rules(): array
    {
        $rules = ['details' => 'nullable|array'];
        foreach (self::FIELDS as $key => $field) {
            $rules["details.{$key}"] = 'nullable|string|max:' . $field['max'];
        }

        return $rules;
    }

    /** Readable names for the validator's messages ("The Learning resources field must not be greater than 2000 characters."). */
    public static function attributes(): array
    {
        $names = [];
        foreach (self::FIELDS as $key => $field) {
            $names["details.{$key}"] = $field['label'];
        }

        return $names;
    }

    /**
     * ONLY the keys this request carried, each trimmed; '' and null both become null ("clear it"). A key the request does not mention is not in the answer, so it is not touched.
     *
     * @return array<string, ?string>
     */
    public static function given(Request $request): array
    {
        $sent = $request->input('details');
        if (! is_array($sent)) {
            return [];
        }

        $given = [];
        foreach (array_keys(self::FIELDS) as $key) {
            if (! array_key_exists($key, $sent)) {
                continue;
            }
            $value = is_scalar($sent[$key]) ? trim((string) $sent[$key]) : '';
            $given[$key] = $value === '' ? null : $value;
        }

        return $given;
    }

    /**
     * All ten values of one competency (null where nothing is recorded), or null when the table is not there yet.
     *
     * @return array<string, ?string>|null
     */
    public static function read(int $competencyId, int $subInstituteId): ?array
    {
        if (! self::available()) {
            return null;
        }

        $row = DB::table(self::TABLE)
            ->where('sub_institute_id', $subInstituteId)
            ->where('competency_id', $competencyId)
            ->first(array_keys(self::FIELDS));

        $details = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $value = $row->{$key} ?? null;
            $details[$key] = ($value === null || $value === '') ? null : (string) $value;
        }

        return $details;
    }

    /**
     * Store the keys that were sent. Returns what actually changed (the audit row's "Change Summary"), an empty list when nothing did, or null when the table is not there yet
     * - the caller says so rather than pretending. A value equal to the stored one is not a change, and nothing is inserted for a field that was never stored and is cleared.
     *
     * @param  array<string, ?string>  $given
     * @return list<array{field: string, label: string, old: ?string, new: ?string}>|null
     */
    public static function write(int $competencyId, int $subInstituteId, ?int $userId, array $given): ?array
    {
        if ($given === []) {
            return [];
        }
        if (! self::available()) {
            return null;
        }

        $row = DB::table(self::TABLE)
            ->where('sub_institute_id', $subInstituteId)
            ->where('competency_id', $competencyId)
            ->first();

        $set = [];
        $changes = [];
        foreach ($given as $key => $value) {
            if (! isset(self::FIELDS[$key])) {
                continue;
            }
            $old = $row->{$key} ?? null;
            if ((string) ($old ?? '') === (string) ($value ?? '')) {
                continue;
            }
            $set[$key] = $value;
            $changes[] = ['field' => $key, 'label' => self::FIELDS[$key]['label'], 'old' => self::clip($old), 'new' => self::clip($value)];
        }
        if ($set === []) {
            return [];
        }

        $now = now();
        if ($row) {
            DB::table(self::TABLE)->where('id', $row->id)->update($set + ['updated_by' => $userId, 'updated_at' => $now]);
        } else {
            DB::table(self::TABLE)->insert($set + [
                'sub_institute_id' => $subInstituteId,
                'competency_id'    => $competencyId,
                'created_by'       => $userId,
                'updated_by'       => $userId,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
        }

        return $changes;
    }

    /** A clone keeps the details of the competency it was copied from (a copy that silently dropped them would be the same loss this step closes). Nothing happens without the table. */
    public static function copy(int $fromId, int $toId, int $subInstituteId, ?int $userId): void
    {
        if (! self::available()) {
            return;
        }

        $row = DB::table(self::TABLE)
            ->where('sub_institute_id', $subInstituteId)
            ->where('competency_id', $fromId)
            ->first();
        if (! $row) {
            return;
        }

        $values = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $values[$key] = $row->{$key};
        }

        $now = now();
        DB::table(self::TABLE)->insert($values + [
            'sub_institute_id' => $subInstituteId,
            'competency_id'    => $toId,
            'created_by'       => $userId,
            'updated_by'       => $userId,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
    }

    /**
     * What the detail drawer needs: the block itself (null when the table is not there yet, so the drawer shows no row it cannot vouch for) and the Attachments tab's entries.
     *
     * @return array{details: ?array<string, ?string>, attachments: list<array{type: string, value: string}>}
     */
    public static function forDrawer(int $competencyId, int $subInstituteId): array
    {
        $details = self::read($competencyId, $subInstituteId);

        return ['details' => $details, 'attachments' => $details === null ? [] : self::attachments($details)];
    }

    /**
     * The Attachments tab: learning resources, assessment method, certifications, experience, SOP link and business link - only the ones with a value, in that order.
     *
     * @param  array<string, ?string>  $details
     * @return list<array{type: string, value: string}>
     */
    public static function attachments(array $details): array
    {
        $entries = [];
        foreach (self::ATTACHMENTS as $key) {
            $value = $details[$key] ?? null;
            if ($value !== null && trim((string) $value) !== '') {
                $entries[] = ['type' => self::FIELDS[$key]['label'], 'value' => (string) $value];
            }
        }

        return $entries;
    }

    private static function clip(?string $value): ?string
    {
        if ($value === null || mb_strlen($value) <= self::AUDIT_CLIP) {
            return $value;
        }

        return mb_substr($value, 0, self::AUDIT_CLIP) . '…';
    }
}
