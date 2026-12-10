<?php

namespace App\Support\Competency;

use DateTimeImmutable;

/**
 * WHAT THE EMPLOYEE PROFILE CARD MAY SAY ABOUT A PERSON (QF9, 5 Dec 2026; owner point 21; decision DEC10 = "the Directory is the master").
 *
 * The card printed "N/A" for anything missing, a hard-coded "Full Time" for everyone (nothing stores an employment type), "Reports To" from an OLD manager field
 * (`supervisor_opt`) that disagrees with the Directory's `reporting_manager_id` for 4 of the 9 people with a manager on tenant 6, and "<n> Years" glued to whatever was stored
 * (so "5+ yrs" read "5+ yrs Years"). On tenant 6 (dev = live) of 11 active people one has an Employee ID and none has a joining date, experience or Center.
 *
 * Every fact is now a value or an honest NULL; the screen says "Not recorded" and, for HR, where to add it. Sources, in order: the Directory (`tbluser`) first; for the joining
 * date of a new hire the Directory has no date for yet, the onboarding journey's; for the location the Center, then the city. Experience is shown as years when it is a number
 * and exactly as typed when it is not - it is never read as text.
 *
 * Pure - the caller looks the manager, Center and journey up - so every case is tested without a database.
 */
final class EmployeeCardFacts
{
    /**
     * @param  object  $user  needs employee_no, joined_date, total_experience, city
     * @return array{employee_no:?string, joined_date:?string, joined_source:?string, tenure:?string, experience:?string, reports_to:?string, reports_to_id:?int, location:?string, location_source:?string}
     */
    public static function build(object $user, ?string $managerName, ?int $managerId, ?string $centerName, ?string $journeyJoined, string $today): array
    {
        $directoryJoined = self::date($user->joined_date ?? null);
        $onboardingJoined = $directoryJoined === null ? self::date($journeyJoined) : null;
        $joined = $directoryJoined ?? $onboardingJoined;

        $city = self::text($user->city ?? null);
        $center = self::text($centerName);
        $manager = self::text($managerName);

        return [
            'employee_no'     => self::text($user->employee_no ?? null),
            'joined_date'     => $joined,
            'joined_source'   => $directoryJoined !== null ? 'directory' : ($onboardingJoined !== null ? 'onboarding' : null),
            'tenure'          => $joined !== null ? self::tenure($joined, $today) : null,
            'experience'      => self::experience($user->total_experience ?? null),
            'reports_to'      => $manager,
            'reports_to_id'   => $manager !== null ? $managerId : null,
            'location'        => $center ?? $city,
            'location_source' => $center !== null ? 'center' : ($city !== null ? 'city' : null),
        ];
    }

    /**
     * The strings the OLDER front end reads (`employee.emp_id` ...): the same facts, "N/A" only where nothing is recorded, and no invented employment type.
     *
     * @param  array<string, mixed>  $facts  the result of build()
     * @return array{emp_id:string, joined:string, reports_to:string, experience:string, location:string, type:string}
     */
    public static function legacy(array $facts): array
    {
        return [
            'emp_id'     => $facts['employee_no'] ?? 'N/A',
            'joined'     => $facts['joined_date'] !== null ? date('d M Y', strtotime((string) $facts['joined_date'])) : 'N/A',
            'reports_to' => $facts['reports_to'] ?? 'N/A',
            'experience' => $facts['experience'] ?? 'N/A',
            'location'   => $facts['location'] ?? 'N/A',
            'type'       => 'N/A',
        ];
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /** A real calendar date from 1900 on, as Y-m-d; null for "0000-00-00", nonsense and blanks. */
    private static function date(mixed $value): ?string
    {
        $text = substr(trim((string) ($value ?? '')), 0, 10);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        if ($date === false || $date->format('Y-m-d') !== $text || (int) $date->format('Y') < 1900) {
            return null;
        }

        return $text;
    }

    /** Whole years and months with the organisation; null for someone who has not joined yet. */
    private static function tenure(string $joined, string $today): ?string
    {
        $start = new DateTimeImmutable($joined);
        $end = new DateTimeImmutable($today);

        if ($start > $end) {
            return null;
        }

        $diff = $start->diff($end);
        $parts = [];
        if ($diff->y > 0) {
            $parts[] = $diff->y . ($diff->y === 1 ? ' year' : ' years');
        }
        if ($diff->m > 0) {
            $parts[] = $diff->m . ($diff->m === 1 ? ' month' : ' months');
        }

        return $parts === [] ? 'Less than a month' : implode(' ', $parts);
    }

    private static function experience(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        if (! is_numeric($text)) {
            return $text;   // free text, exactly as typed
        }

        $number = (float) $text;
        $shown = rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');

        return $shown . ($number === 1.0 ? ' year' : ' years');
    }
}
