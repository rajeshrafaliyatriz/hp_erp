<?php

namespace App\Domain\EmployeeRecord;

/**
 * WHO A PERSON REPORTS TO AND WHO REPORTS TO THEM (CONTRACT 4.4): the manager, how the line is run (direct or matrix), the managers above the manager, and the people below.
 *
 * Read only. Everything comes from `tbluser` of the person's own organisation: `reporting_manager_id` (the manager), `reporting_method` (free text; see method()). A manager who is not found
 * in the organisation (deleted, or an id left over from another organisation) is no manager, and nobody else's name appears in their place.
 */
final class ReportingReader
{
    /**
     * WHAT THE MANAGER IS ASKED TO APPROVE FOR THE PEOPLE WHO REPORT TO THEM, as the approval code stands on 23 Dec 2026 (E2 section 4). A constant: nothing in the database says it, so a
     * change in those files must be followed here (the test of this class pins the list).
     *
     *   leave            app/Http/Controllers/Api/Leave/Concerns/ResolvesLeaveAuthority.php, `case 'Team'` (about :199-206): the manager decides the leave of the people whose `reporting_manager_id` is them
     *   expense claims   app/Http/Controllers/HRMS/ExpenseClaimController.php, submitClaim (about :484-488): a submitted claim is routed to the submitter's reporting manager (nobody: the HR queue)
     *   advances         app/Http/Controllers/HRMS/ExpenseAdvanceController.php, store (about :154-156): an advance is routed the same way
     *   travel           app/Http/Controllers/HRMS/TravelVisitController.php, availableScopes and teamIds (about :463-481): the manager gets the "team" list of trips of the people who report
     *                    to them. There is NO approve step in the travel code today: the manager sees the trips, so "travel" means that, until an approval is built there.
     *
     * @var list<string>
     */
    public const MANAGER_RECEIVES = ['leave', 'expense claims', 'advances', 'travel'];

    /** How many managers above the manager are listed. */
    public const CHAIN_LIMIT = 5;

    /** How many of the people who report to the person are listed (the full number is `direct_report_count`). */
    public const DIRECT_REPORTS_LIMIT = 50;

    /** @return array<string, mixed> the `data` of GET api/employee-record/{id}/reporting */
    public function read(Grant $grant): array
    {
        $tenant = $grant->tenantId;
        $person = PersonCards::query($tenant)->addSelect('u.reporting_method')->where('u.id', $grant->personId)->first();

        $managers = $this->managersAbove($tenant, $grant->personId, (int) ($person->reporting_manager_id ?? 0));
        $reports = PersonCards::query($tenant)->where('u.reporting_manager_id', $grant->personId)->where('u.status', 1)->where('u.id', '!=', $grant->personId);
        $count = (clone $reports)->count();

        return [
            'manager' => $managers !== [] ? $managers[0] : null,
            'method' => self::method($person->reporting_method ?? null),
            'chain' => array_slice($managers, 1),
            'direct_reports' => array_map(
                fn (object $row): array => PersonCards::card($row),
                $reports->orderBy('u.first_name')->orderBy('u.last_name')->orderBy('u.id')->limit(self::DIRECT_REPORTS_LIMIT)->get()->all()
            ),
            'direct_report_count' => $count,
            'manager_receives' => self::MANAGER_RECEIVES,
        ];
    }

    /**
     * How the line is run, from the stored text. The list is Direct and Matrix, but the column is free text (the old form offered "Direct" and "Indirect", the seeder wrote "Email"): a value that
     * is not in the list is returned as `other_value` and shown, never blanked. Nothing stored is null.
     *
     * @return array{value: string, label: string, is_listed: bool, other_value: ?string}|null
     */
    public static function method(mixed $stored): ?array
    {
        $text = trim((string) $stored);

        if ($text === '') {
            return null;
        }

        foreach (Options::REPORTING_METHODS as $value => $label) {
            if (strcasecmp($text, $value) === 0) {
                return ['value' => $value, 'label' => $label, 'is_listed' => true, 'other_value' => null];
            }
        }

        return ['value' => $text, 'label' => $text, 'is_listed' => false, 'other_value' => $text];
    }

    /**
     * The manager, then the manager's manager, and so on, as cards: at most the manager and CHAIN_LIMIT above them. The walk stops at somebody who has no manager, is not found, or has been
     * met already (a loop: it can include the person themselves), so a ring of managers ends instead of repeating.
     *
     * @return list<array{id: int, name: string, employee_no: ?string, department: ?string}>
     */
    private function managersAbove(int $tenant, int $personId, int $firstManagerId): array
    {
        $seen = [$personId => true];
        $cards = [];
        $next = $firstManagerId;

        while ($next > 0 && ! isset($seen[$next]) && count($cards) <= self::CHAIN_LIMIT) {
            $seen[$next] = true;
            $row = PersonCards::query($tenant)->where('u.id', $next)->first();

            if ($row === null) {
                break;
            }

            $cards[] = PersonCards::card($row);
            $next = (int) $row->reporting_manager_id;
        }

        return $cards;
    }
}
