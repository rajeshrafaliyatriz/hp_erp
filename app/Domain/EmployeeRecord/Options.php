<?php

namespace App\Domain\EmployeeRecord;

use App\Domain\Signals\Locations\LocationCatalog;

/**
 * The fixed lists the Employee record screens choose from (docs/organization-management/CONTRACT.md, sections 2.5 and 4.1).
 *
 * Fixed in code on purpose: they are not an organisation's own master data (no tenant column, nothing to edit), and a list that lives in the database would need a table on every host
 * before the screen could open. Nothing here reads the database.
 *
 *   relationships       how an emergency contact is related to the employee (a code is stored; the label is shown)
 *   reporting methods   the stored text of `tbluser.reporting_method`. A stored value outside the list ("Indirect", "Email", free text) is not blanked: see ReportingReader
 *   dial codes          `resources/data/locations/dial-codes.json` (ISO 2 letters -> calling code) joined to the country names of `countries.json`: India first, then A to Z by name
 *   limits              how many emergency contacts and responsibilities one person may keep
 */
final class Options
{
    /** code => label. The order is the order of the picker. */
    public const RELATIONSHIPS = [
        'mother' => 'Mother',
        'father' => 'Father',
        'spouse' => 'Spouse',
        'brother' => 'Brother',
        'sister' => 'Sister',
        'son' => 'Son',
        'daughter' => 'Daughter',
        'guardian' => 'Guardian',
        'friend' => 'Friend',
        'relative' => 'Other relative',
        'other' => 'Other',
    ];

    /** stored text => label. */
    public const REPORTING_METHODS = [
        'Direct' => 'Direct',
        'Matrix' => 'Matrix',
    ];

    public const MAX_EMERGENCY_CONTACTS = 5;

    public const MAX_RESPONSIBILITIES = 20;

    /** The ISO code that leads the list of calling codes. */
    public const FIRST_COUNTRY = 'IN';

    /** @var list<array{country_code: string, dial_code: string, name: string}>|null */
    private static ?array $dialCodes = null;

    /** @var array<string, true>|null */
    private static ?array $dialSet = null;

    /** @var array<string, true>|null */
    private static ?array $countrySet = null;

    /** @return list<array{code: string, label: string}> */
    public static function relationships(): array
    {
        $out = [];
        foreach (self::RELATIONSHIPS as $code => $label) {
            $out[] = ['code' => $code, 'label' => $label];
        }

        return $out;
    }

    public static function isRelationship(?string $code): bool
    {
        return $code !== null && isset(self::RELATIONSHIPS[$code]);
    }

    /** The label of a relationship code, or null for a code that is not in the list. */
    public static function relationshipLabel(?string $code): ?string
    {
        return $code !== null ? (self::RELATIONSHIPS[$code] ?? null) : null;
    }

    /** @return list<array{value: string, label: string}> */
    public static function reportingMethods(): array
    {
        $out = [];
        foreach (self::REPORTING_METHODS as $value => $label) {
            $out[] = ['value' => $value, 'label' => $label];
        }

        return $out;
    }

    /**
     * Every country that has both a name and a calling code, India first and then A to Z by name. A country with a name but no calling code (an uninhabited territory) is not offered.
     *
     * @return list<array{country_code: string, dial_code: string, name: string}>
     */
    public static function dialCodes(): array
    {
        if (self::$dialCodes !== null) {
            return self::$dialCodes;
        }

        $calling = self::readJson(self::dialCodesPath());
        $rows = [];

        foreach (LocationCatalog::shared()->countries() as $country) {
            $dial = $calling[$country['code']] ?? null;

            if (is_string($dial) && preg_match('/^\+\d{1,5}$/', $dial) === 1) {
                $rows[] = ['country_code' => (string) $country['code'], 'dial_code' => $dial, 'name' => (string) $country['name']];
            }
        }

        usort($rows, function (array $a, array $b): int {
            $aFirst = $a['country_code'] === self::FIRST_COUNTRY;
            $bFirst = $b['country_code'] === self::FIRST_COUNTRY;

            if ($aFirst !== $bFirst) {
                return $aFirst ? -1 : 1;
            }

            return strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])) ?: strcmp($a['country_code'], $b['country_code']);
        });

        return self::$dialCodes = $rows;
    }

    /** Is this one of the calling codes of the list ("+91")? Exact text: no spaces, no missing plus. */
    public static function isDialCode(?string $dialCode): bool
    {
        if ($dialCode === null || $dialCode === '') {
            return false;
        }

        if (self::$dialSet === null) {
            self::$dialSet = [];
            foreach (self::dialCodes() as $row) {
                self::$dialSet[$row['dial_code']] = true;
            }
        }

        return isset(self::$dialSet[$dialCode]);
    }

    /** Is this the two-letter ISO code of a country in `countries.json` ("IN")? Upper case only; a name, a three-letter code or an alias is not a code. */
    public static function isCountryCode(?string $code): bool
    {
        if ($code === null || preg_match('/^[A-Z]{2}$/', $code) !== 1) {
            return false;
        }

        if (self::$countrySet === null) {
            self::$countrySet = [];
            foreach (LocationCatalog::shared()->countries() as $country) {
                self::$countrySet[(string) $country['code']] = true;
            }
        }

        return isset(self::$countrySet[$code]);
    }

    /** @return array{emergency_contacts: int, responsibilities: int} */
    public static function limits(): array
    {
        return ['emergency_contacts' => self::MAX_EMERGENCY_CONTACTS, 'responsibilities' => self::MAX_RESPONSIBILITIES];
    }

    /** The `data` of GET api/employee-record/options. */
    public static function all(): array
    {
        return [
            'relationships' => self::relationships(),
            'dial_codes' => self::dialCodes(),
            'reporting_methods' => self::reportingMethods(),
            'limits' => self::limits(),
        ];
    }

    /** Only tests: forget what was read. */
    public static function flush(): void
    {
        self::$dialCodes = null;
        self::$dialSet = null;
        self::$countrySet = null;
    }

    private static function dialCodesPath(): string
    {
        return dirname(__DIR__, 3) . '/resources/data/locations/dial-codes.json';
    }

    /** @return array<string, mixed> */
    private static function readJson(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }
}
