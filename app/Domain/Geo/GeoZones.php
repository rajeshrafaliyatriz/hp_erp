<?php

namespace App\Domain\Geo;

/**
 * The six zones of India and which state or union territory sits in which, as facts in one place.
 *
 * Source: the Ministry of Home Affairs zonal-council page (https://www.mha.gov.in/en/page/zonal-council): five Zonal Councils plus the statutory North Eastern Council.
 *   Northern  Haryana, Himachal Pradesh, Punjab, Rajasthan, Delhi, Chandigarh, Jammu and Kashmir, Ladakh
 *   Central   Chhattisgarh, Uttarakhand, Uttar Pradesh, Madhya Pradesh
 *   Eastern   Bihar, Jharkhand, Odisha, West Bengal
 *   Western   Goa, Gujarat, Maharashtra, Dadra and Nagar Haveli and Daman and Diu
 *   Southern  Andhra Pradesh, Karnataka, Kerala, Tamil Nadu, Telangana, Puducherry
 *   North Eastern Council  Arunachal Pradesh, Assam, Manipur, Meghalaya, Mizoram, Nagaland, Tripura, Sikkim
 *
 * Three placements are NOT a council's own and are marked `assumed` (zone_basis), for the owner to confirm: Andaman and Nicobar Islands and Lakshadweep belong to no council
 * (placed South, the nearest); Sikkim is a North Eastern Council member although the MHA lists it with the Eastern council history. The state codes are the dataset's own.
 */
final class GeoZones
{
    /** zone code => [name, sort order] */
    public const ZONES = [
        'north' => ['North', 1],
        'central' => ['Central', 2],
        'east' => ['East', 3],
        'west' => ['West', 4],
        'south' => ['South', 5],
        'north_east' => ['North-East', 6],
    ];

    /** Indian state / union-territory code (the dataset's) => zone code. */
    public const INDIA = [
        'HR' => 'north', 'HP' => 'north', 'PB' => 'north', 'RJ' => 'north', 'DL' => 'north', 'CH' => 'north', 'JK' => 'north', 'LA' => 'north',
        'CT' => 'central', 'UK' => 'central', 'UP' => 'central', 'MP' => 'central',
        'BR' => 'east', 'JH' => 'east', 'OR' => 'east', 'WB' => 'east',
        'GA' => 'west', 'GJ' => 'west', 'MH' => 'west', 'DH' => 'west',
        'AP' => 'south', 'KA' => 'south', 'KL' => 'south', 'TN' => 'south', 'TG' => 'south', 'PY' => 'south', 'AN' => 'south', 'LD' => 'south',
        'AR' => 'north_east', 'AS' => 'north_east', 'MN' => 'north_east', 'ML' => 'north_east', 'MZ' => 'north_east', 'NL' => 'north_east', 'TR' => 'north_east', 'SK' => 'north_east',
    ];

    /** Placements that are an assumption, not a council's membership. */
    public const ASSUMED = ['AN', 'LD', 'SK'];

    public static function basis(string $stateCode): string
    {
        return in_array($stateCode, self::ASSUMED, true) ? 'assumed' : 'council';
    }
}
