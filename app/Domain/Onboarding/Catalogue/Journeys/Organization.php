<?php

namespace App\Domain\Onboarding\Catalogue\Journeys;

use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Custom\StandardRolesProof;
use App\Domain\Onboarding\Proof\Proof;

/**
 * ORGANISATION: the company, its departments and its people (the first hour of a new organisation).
 *
 * Every gate link below was copied from `tblmenumaster_g2g.access_link` on dev (Docs/platform-services/onboarding/_evidence/c/menu-rows-active.txt); CATALOGUE.md says why each proof can be trusted.
 * The old dashboard checklist (App\Services\Onboarding\NextStepsService) lives on here: org_profile, standard_roles, centers, departments, people and reporting_line.
 * (`enable_modules` has no step: it only fires for somebody who can open no screen at all, and a step is always tied to a screen the person can open. See CATALOGUE.md, "Rejected".)
 */
final class Organization
{
    private const PROFILE = '/module/organizational-management/organization-setup/organization-profile';

    private const CENTERS = '/module/organizational-management/organization-setup/centers';

    private const DEPARTMENTS = '/module/organizational-management/organization-setup/department-management';

    private const DIRECTORY = '/module/organizational-management/user-management/employee-directory';

    private const ROLES = '/module/organizational-management/user-management/role-and-permissions';

    public static function journey(): Journey
    {
        return new Journey('organization', 'Organisation', 'Company details, departments and people', [
            new Step(
                key: 'organization.profile',
                kind: 'setup',
                scope: 'org',
                title: 'Complete your organisation profile',
                why: 'Your legal name, address and industry are recorded once for the whole organisation.',
                doneWhen: 'Legal name, address and industry are filled in',
                gate: Gate::edit(self::PROFILE),
                actionLabel: 'Open organisation profile',
                actionLink: self::PROFILE,
                audience: ['administrator', 'hr_manager'],
                // The name, industry, email and mobile are filled in when the organisation is created; the address is not. Only a row with all three filled counts.
                proof: Proof::fields('org_details', ['legal_name', 'registered_address', 'industry'], 'sub_institute_id', null),
            ),
            new Step(
                key: 'organization.centers',
                kind: 'setup',
                scope: 'org',
                title: 'Add your centers',
                why: 'Centers are the branches or sites that your departments and people belong to.',
                doneWhen: 'At least one center exists',
                gate: Gate::add(self::CENTERS),
                actionLabel: 'Open centers',
                actionLink: self::CENTERS,
                audience: ['administrator', 'hr_manager', 'hr_executive'],
                proof: Proof::rows('org_locations', 1, noun: 'center'),
                skippable: true,
            ),
            new Step(
                key: 'organization.departments',
                kind: 'setup',
                scope: 'org',
                title: 'Set up your departments',
                why: 'People, leave and reporting all hang off departments.',
                doneWhen: 'At least one department exists',
                gate: Gate::add(self::DEPARTMENTS),
                actionLabel: 'Open departments',
                actionLink: self::DEPARTMENTS,
                audience: ['administrator', 'hr_manager', 'hr_executive'],
                proof: Proof::rows('hrms_departments', 1, noun: 'department'),
            ),
            new Step(
                key: 'organization.people',
                kind: 'setup',
                scope: 'org',
                title: 'Add your people',
                why: 'Leave, tasks, learning and approvals all start from the people in your directory.',
                doneWhen: 'At least two people are in the directory',
                gate: Gate::add(self::DIRECTORY),
                actionLabel: 'Open employee directory',
                actionLink: self::DIRECTORY,
                audience: ['administrator', 'hr_manager', 'hr_executive'],
                // Two, not one: the administrator who created the organisation is already person number one.
                proof: Proof::people(2),
            ),
            new Step(
                key: 'organization.reporting_line',
                kind: 'setup',
                scope: 'org',
                title: 'Record who reports to whom',
                why: 'Approvals and team views need to know who each person reports to.',
                doneWhen: 'At least one person has a manager',
                gate: Gate::edit(self::DIRECTORY),
                actionLabel: 'Open employee directory',
                actionLink: self::DIRECTORY,
                audience: ['administrator', 'hr_manager'],
                proof: Proof::peopleWithManager(1),
                after: ['organization.people'],
            ),
            new Step(
                key: 'organization.roles',
                kind: 'setup',
                scope: 'org',
                title: 'Check your nine standard roles',
                why: 'Permissions and approvals depend on all nine standard roles being in place.',
                doneWhen: 'All nine standard roles exist',
                gate: Gate::view(self::ROLES),
                actionLabel: 'Open roles and permissions',
                actionLink: self::ROLES,
                audience: ['administrator'],
                // Seeded by provisioning, so a new organisation already passes this. It is carried over from the old checklist because older organisations
                // were created before the roles were seeded and still lack some (see CATALOGUE.md).
                proof: Proof::custom(StandardRolesProof::class),
            ),
        ]);
    }
}
