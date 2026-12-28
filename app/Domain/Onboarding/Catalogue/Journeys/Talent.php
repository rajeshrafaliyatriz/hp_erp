<?php

namespace App\Domain\Onboarding\Catalogue\Journeys;

use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;

/**
 * TALENT: hiring, joining and internal moves.
 *
 * The hiring steps are `use` steps shared by the whole organisation (scope `org`): the first application, the first interview and the first offer are things that
 * happen to the organisation, not to one person. Offboarding is left out on purpose (an exit is an event, not something to set up; see CATALOGUE.md, "Rejected").
 */
final class Talent
{
    private const RECRUITMENT = '/module/talent-management/recruitment';

    private const ADMINISTRATION = '/module/talent-management/administration';

    private const ONBOARDING = '/module/talent-management/onboarding';

    private const MOBILITY = '/module/talent-management/mobility-and-succession';

    public static function journey(): Journey
    {
        $hiring = ['administrator', 'hr_manager', 'hr_executive', 'recruiter'];

        return new Journey('talent', 'Talent', 'Hiring, joining and internal moves', [
            new Step(
                key: 'talent.hiring_team',
                kind: 'setup',
                scope: 'org',
                title: 'Name your hiring team',
                why: 'The roster records who in your organisation recruits, screens and interviews.',
                doneWhen: 'At least one active team member is named',
                gate: Gate::edit(self::ADMINISTRATION),
                actionLabel: 'Open hiring team',
                actionLink: self::ADMINISTRATION . '?tab=hiring-team',
                audience: ['administrator', 'hr_manager'],
                proof: Proof::rows('talent_team_members', 1, where: [['active', '=', 1]], noun: 'team member'),
            ),
            new Step(
                key: 'talent.interview_panel',
                kind: 'setup',
                scope: 'org',
                title: 'Create an interview panel',
                why: 'A panel is a ready group of interviewers you can pick for any interview.',
                doneWhen: 'At least one interview panel exists',
                gate: Gate::add(self::RECRUITMENT),
                actionLabel: 'Open interviews',
                actionLink: self::RECRUITMENT,
                audience: $hiring,
                proof: Proof::rows('talent_interview_panel', 1, noun: 'interview panel'),
                skippable: true,
            ),
            new Step(
                key: 'talent.offer_template',
                kind: 'setup',
                scope: 'org',
                title: 'Write an offer letter template',
                why: 'Offer letters start from a template, so every candidate gets the same wording.',
                doneWhen: 'At least one offer letter template exists',
                gate: Gate::edit(self::ADMINISTRATION),
                actionLabel: 'Open templates',
                actionLink: self::ADMINISTRATION . '?tab=templates',
                audience: ['administrator', 'hr_manager', 'recruiter'],
                proof: Proof::rows('talent_offer_templates', 1, softDelete: null, noun: 'offer template'),
            ),
            new Step(
                key: 'talent.open_role',
                kind: 'setup',
                scope: 'org',
                title: 'Post your first opening',
                why: 'Nothing is advertised on your careers page until a role is active.',
                doneWhen: 'At least one opening is active',
                gate: Gate::add(self::RECRUITMENT),
                actionLabel: 'Open recruitment',
                actionLink: self::RECRUITMENT,
                audience: $hiring,
                proof: Proof::rows('talent_job_postings', 1, where: [['status', '=', 'Active']], noun: 'open role'),
            ),
            new Step(
                key: 'talent.first_application',
                kind: 'use',
                scope: 'org',
                title: 'Receive your first application',
                why: 'Applications arrive once an opening is active and shared with candidates.',
                doneWhen: 'At least one application has been received',
                gate: Gate::view(self::RECRUITMENT),
                actionLabel: 'Open candidates',
                actionLink: self::RECRUITMENT,
                audience: $hiring,
                proof: Proof::rows('talent_job_applications', 1, noun: 'application'),
                after: ['talent.open_role'],
            ),
            new Step(
                key: 'talent.interview',
                kind: 'use',
                scope: 'org',
                title: 'Schedule an interview',
                why: 'Interviews record feedback and ratings against each candidate.',
                doneWhen: 'At least one interview is scheduled',
                gate: Gate::add(self::RECRUITMENT),
                actionLabel: 'Open interviews',
                actionLink: self::RECRUITMENT,
                audience: $hiring,
                proof: Proof::rows('talent_interview_schedules', 1, noun: 'interview'),
                after: ['talent.first_application'],
            ),
            new Step(
                key: 'talent.offer',
                kind: 'use',
                scope: 'org',
                title: 'Make your first offer',
                why: 'An offer is the step between a successful interview and a new joiner.',
                doneWhen: 'At least one offer has been made',
                gate: Gate::add(self::RECRUITMENT),
                actionLabel: 'Open offers',
                actionLink: self::RECRUITMENT,
                audience: $hiring,
                proof: Proof::rows('talent_offers', 1, softDelete: null, noun: 'offer'),
                after: ['talent.interview'],
            ),
            new Step(
                key: 'talent.joiner_onboarding',
                kind: 'use',
                scope: 'org',
                title: 'Start onboarding for a new joiner',
                why: 'A joining plan gives each new person a checklist for their first weeks.',
                doneWhen: 'At least one joining plan has been started',
                gate: Gate::add(self::ONBOARDING),
                actionLabel: 'Open joiner onboarding',
                actionLink: self::ONBOARDING,
                audience: ['administrator', 'hr_manager', 'hr_executive'],
                proof: Proof::rows('talent_onboarding_journeys', 1, noun: 'joining plan'),
            ),
            new Step(
                key: 'talent.internal_job',
                kind: 'use',
                scope: 'user',
                title: 'Apply for an internal job',
                why: 'Internal jobs let you move to a new role without leaving the organisation.',
                doneWhen: 'You have applied for an internal job',
                gate: Gate::view(self::MOBILITY),
                actionLabel: 'Open internal jobs',
                actionLink: self::MOBILITY,
                audience: ['*'],
                proof: Proof::rows('s_mobility_applications', 1, userColumn: 'user_id', noun: 'application'),
                skippable: true,
            ),
        ]);
    }
}
