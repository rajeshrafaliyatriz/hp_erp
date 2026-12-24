<?php

namespace App\Domain\OrgProfile;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * THE SISTER COMPANIES OF AN ORGANISATION (`org_sister_details`), by id.
 *
 * Until now a sister company could only be written as part of the whole profile: every save deleted every sister row and inserted the list again, so each save minted new ids and
 * (unless the logo was uploaded again) erased the logo, GSTIN, PAN, phone, e-mail and website of every sister. The three routes behind `SisterCompanyController` add, change and
 * remove ONE sister by its id, and this class holds what they and the old whole-list save share: the validation, the row to write, the delete guard and the old list's matching.
 *
 * The delete guard is `dependencies()`. The table has no soft delete, so a delete is final, and the day something stores a sister's id it must be able to say so before the row goes.
 */
class SisterCompanies
{
    public const TABLE = 'org_sister_details';

    /** The columns a person fills in. `logo` is not one of them: it is a file, and it has its own rules. */
    public const FIELDS = [
        'legal_name', 'cin', 'gstin', 'pan', 'registered_address', 'industry', 'employee_count', 'work_week', 'mobile_no', 'country_code', 'email', 'website',
    ];

    /** What a stored value is when an old client names a sister but does not send it. */
    private const DEFAULT_DIAL_CODE = '+91';

    /**
     * The validation of one sister: the rules `OrganizationProfileController::save` applies to each entry of `sister_companies`, plus the logo file. `legal_name` is required when
     * a sister is added; on a change every key is optional, but a key that is sent keeps its rule (a name that is sent cannot be empty).
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $change = false): array
    {
        $rules = [
            'legal_name' => ['required', 'string', 'max:191'],
            'cin' => ['nullable', 'string', 'max:191'],
            'gstin' => ['nullable', 'string', 'max:191'],
            'pan' => ['nullable', 'string', 'max:191'],
            'registered_address' => ['nullable', 'string'],
            'industry' => ['nullable', 'string', 'max:191'],
            'employee_count' => ['nullable', 'string', 'max:191'],
            'work_week' => ['nullable', 'string', 'max:191'],
            'mobile_no' => ['nullable', 'string', 'max:20'],
            'country_code' => ['nullable', 'string', 'max:5'],
            'email' => ['nullable', 'email', 'max:255'],
            'website' => ['nullable', 'url', 'max:500'],
        ];

        if ($change) {
            $rules = array_map(fn (array $rule): array => ['sometimes', ...$rule], $rules);
        }

        // A picture, not any file: this is stored under a public name. SVG is left out on purpose (it can carry script).
        $rules['logo'] = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'];
        $rules['remove_logo'] = ['sometimes', 'nullable', 'boolean'];

        return $rules;
    }

    /**
     * The words a person reads in a refusal, instead of the key names.
     *
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'legal_name' => 'company name',
            'cin' => 'registration number',
            'gstin' => 'GST number',
            'pan' => 'PAN',
            'registered_address' => 'registered address',
            'industry' => 'industry',
            'employee_count' => 'employee count',
            'work_week' => 'work week',
            'mobile_no' => 'phone number',
            'country_code' => 'country code',
            'email' => 'email address',
            'website' => 'website',
            'logo' => 'logo',
            'remove_logo' => 'logo',
        ];
    }

    /**
     * The sentences for the refusals a person is most likely to meet on the logo, in plain words.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'logo.file' => 'The logo could not be uploaded. Try again.',
            'logo.mimes' => 'The logo must be a JPG, PNG, WebP or GIF picture.',
            'logo.max' => 'The logo must be smaller than 5 MB.',
        ];
    }

    /**
     * The names of the things that still refer to this sister company, so a delete can say what stands in the way. EMPTY TODAY: nothing stores a sister's id (no `sister_company_id`
     * or `sister_id` column anywhere; the AI examples source only shows the id for the length of one answer; docs/organization-management/_evidence/E2-backend-crosswalk.md section 10).
     * A feature that starts to keep that id adds its question here and the route answers 409 with those names without any other change.
     *
     * @return list<string>
     */
    public function dependencies(int $id): array
    {
        return [];
    }

    /** One plain sentence for the refusal: who cannot be removed, and what holds them. At most five names are listed; the rest are counted. */
    public static function inUseSentence(string $legalName, array $names): string
    {
        $names = array_values(array_filter(array_map(fn ($name): string => trim((string) $name), $names), fn (string $name): bool => $name !== ''));
        $shown = array_slice($names, 0, 5);
        $more = count($names) - count($shown);

        $list = match (true) {
            $shown === [] => 'other records',
            count($shown) === 1 && $more === 0 => $shown[0],
            $more > 0 => implode(', ', $shown).' and '.$more.' more',
            default => implode(', ', array_slice($shown, 0, -1)).' and '.end($shown),
        };

        return trim($legalName).' is still used by '.$list.', so it cannot be removed.';
    }

    /**
     * The stored row of the caller's organisation, or null (another organisation's row is "not found", never "not yours").
     */
    public function find(int $tenant, int $id): ?object
    {
        return DB::table(self::TABLE)->where('id', $id)->where('sub_institute_id', $tenant)->first();
    }

    /**
     * The OLD whole-list save, kept for clients that still send `sister_companies` with the profile.
     *
     * The list IS the state for such a client: a sister left out of it is removed. But it is matched to the stored rows by legal name (case does not matter) and a matched row is
     * CHANGED IN PLACE, not deleted and inserted again, so
     *   - the id stays (the id-based routes keep working beside an old client),
     *   - every column the list does not carry stays as it is: the old screen sends six fields per sister and no logo, and used to erase GSTIN, PAN, phone, e-mail, website and logo,
     *   - a logo file that comes with the entry replaces the stored one; none leaves it.
     * An entry that matches nothing is added. Runs inside the caller's transaction.
     *
     * Nothing here asks `dependencies()` before a row goes: nothing refers to a sister row today, and this path is the bridge for old clients, not a place for new rules.
     *
     * @param  list<array<string, mixed>>  $entries  the validated `sister_companies`
     * @param  Closure(int|string): ?string  $logoFor  stores the logo file that came with the entry under that key and returns its name, or null when there was none
     */
    public function replaceAll(int $orgId, int $tenant, int $actor, array $entries, Closure $logoFor): void
    {
        $stored = DB::table(self::TABLE)->where('org_id', $orgId)->where('sub_institute_id', $tenant)->orderBy('id')->get();

        /** @var array<string, list<object>> $unmatched */
        $unmatched = [];
        foreach ($stored as $row) {
            $unmatched[self::nameKey($row->legal_name)][] = $row;
        }

        $kept = [];

        foreach ($entries as $index => $entry) {
            $logo = $logoFor($index);
            $key = self::nameKey($entry['legal_name'] ?? '');
            $match = isset($unmatched[$key]) ? array_shift($unmatched[$key]) : null;

            if ($match !== null) {
                $write = ['updated_by' => $actor, 'updated_at' => now()];

                foreach (self::FIELDS as $field) {
                    if (array_key_exists($field, $entry)) {
                        $write[$field] = $field === 'country_code' ? ($entry[$field] ?? self::DEFAULT_DIAL_CODE) : $entry[$field];
                    }
                }

                if ($logo !== null) {
                    $write['logo'] = $logo;
                }

                DB::table(self::TABLE)->where('id', $match->id)->update($write);
                $kept[] = (int) $match->id;

                continue;
            }

            $row = ['org_id' => $orgId, 'sub_institute_id' => $tenant, 'logo' => $logo, 'created_by' => $actor, 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now()];
            foreach (self::FIELDS as $field) {
                $row[$field] = $entry[$field] ?? ($field === 'country_code' ? self::DEFAULT_DIAL_CODE : null);
            }

            $kept[] = (int) DB::table(self::TABLE)->insertGetId($row);
        }

        $gone = array_values(array_diff($stored->pluck('id')->map(fn ($id): int => (int) $id)->all(), $kept));

        if ($gone !== []) {
            DB::table(self::TABLE)->whereIn('id', $gone)->where('org_id', $orgId)->where('sub_institute_id', $tenant)->delete();
        }
    }

    /** A legal name as the matching sees it: case and surrounding space do not count. */
    private static function nameKey(mixed $legalName): string
    {
        return mb_strtolower(trim((string) $legalName));
    }
}
