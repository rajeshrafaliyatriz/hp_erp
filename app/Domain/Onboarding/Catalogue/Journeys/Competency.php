<?php

namespace App\Domain\Onboarding\Catalogue\Journeys;

use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Custom\MyUsableRatingsProof;
use App\Domain\Onboarding\Proof\Custom\ReadinessGatesProof;
use App\Domain\Onboarding\Proof\Custom\UsableRatingsProof;
use App\Domain\Onboarding\Proof\Proof;

/**
 * CAPABILITY (module key `competency`): what good looks like, how people measure up, and how they grow.
 *
 * The old dashboard steps live on here: capability_framework (`competency.good_looks_like`), measure_capability (`competency.measure`), readiness (`competency.readiness`)
 * and my_capability (`competency.my_ratings`). A rating counts only while it is not marked as test data, which is what the custom proofs from the engine check.
 * Careful with two screens that live in other module trees: Competency Assessments is `/module/lms/assessments` and Capability Progress is `/module/talent-management/capability-progress`
 * (the links are copied from the menu rows, not guessed from the module name).
 */
final class Competency
{
    private const LIBRARY = '/module/capability-intelligence/competency-library';

    private const FRAMEWORKS = '/module/capability-intelligence/competency-framework';

    private const ASSESSMENTS = '/module/lms/assessments';

    private const PROGRESS = '/module/talent-management/capability-progress';

    private const READINESS = '/module/organizational-management/readiness-gates';

    private const DEVELOPMENT = '/module/talent-management/development-and-career-paths';

    private const MY_CAPABILITY = '/module/talent-management/my-capability';

    private const MY_CERTIFICATIONS = '/module/talent-management/my-certifications';

    public static function journey(): Journey
    {
        return new Journey('competency', 'Capability', 'Competencies, ratings and development', [
            new Step(
                key: 'competency.competencies',
                kind: 'setup',
                scope: 'org',
                title: 'Add your competencies',
                why: 'Competencies are the skills and behaviours your organisation wants to measure.',
                doneWhen: 'At least one competency exists',
                gate: Gate::add(self::LIBRARY),
                actionLabel: 'Open competency library',
                actionLink: self::LIBRARY,
                audience: ['administrator', 'hr_manager'],
                proof: Proof::rows('competency', 1, noun: 'competency/competencies'),
            ),
            new Step(
                key: 'competency.good_looks_like',
                kind: 'setup',
                scope: 'org',
                title: 'Describe what good looks like',
                why: 'Without this there is nothing to measure people against.',
                doneWhen: 'At least one competency has items to rate',
                gate: Gate::edit(self::LIBRARY),
                actionLabel: 'Open competency library',
                actionLink: self::LIBRARY,
                audience: ['administrator', 'hr_manager'],
                proof: Proof::rows('competency_kasba_item', 1, softDelete: null, noun: 'item to rate'),
                after: ['competency.competencies'],
            ),
            new Step(
                key: 'competency.framework',
                kind: 'setup',
                scope: 'org',
                title: 'Build a framework for a role',
                why: 'A framework lists the competencies a role needs and the level expected of each.',
                doneWhen: 'At least one framework exists',
                gate: Gate::add(self::FRAMEWORKS),
                actionLabel: 'Open frameworks',
                actionLink: self::FRAMEWORKS,
                audience: ['administrator', 'hr_manager'],
                proof: Proof::rows('s_competency_frameworks', 1, noun: 'framework'),
                after: ['competency.competencies'],
            ),
            new Step(
                key: 'competency.assessment_round',
                kind: 'setup',
                scope: 'org',
                title: 'Plan an assessment round',
                why: 'A round gives everyone a window in which to be assessed against a framework.',
                doneWhen: 'At least one assessment round exists',
                gate: Gate::add(self::ASSESSMENTS),
                actionLabel: 'Open assessments',
                actionLink: self::ASSESSMENTS,
                audience: ['administrator', 'hr_manager', 'hr_executive'],
                proof: Proof::rows('s_competency_assessment_cycles', 1, noun: 'assessment round'),
                after: ['competency.framework'],
            ),
            new Step(
                key: 'competency.measure',
                kind: 'setup',
                scope: 'org',
                title: 'Measure your people',
                why: 'Gaps and course recommendations start from the first ratings.',
                doneWhen: 'At least one person has a capability rating',
                gate: Gate::view(self::PROGRESS),
                actionLabel: 'Open capability progress',
                actionLink: self::PROGRESS,
                audience: ['administrator', 'hr_manager', 'hr_executive', 'department_head'],
                // Counts only ratings that are not marked as test data. (The old checklist showed this to HR and department heads only; the administrator is added so a
                // one-person organisation, where the administrator is everybody, still sees it.)
                proof: Proof::custom(UsableRatingsProof::class),
                after: ['organization.people', 'competency.good_looks_like'],
            ),
            new Step(
                key: 'competency.development_plan',
                kind: 'setup',
                scope: 'org',
                title: 'Create a development plan',
                why: 'A plan turns a gap into dated actions that a person and their manager can follow.',
                doneWhen: 'At least one development plan exists',
                gate: Gate::add(self::DEVELOPMENT),
                actionLabel: 'Open development plans',
                actionLink: self::DEVELOPMENT,
                audience: ['administrator', 'hr_manager', 'hr_executive', 'department_head'],
                proof: Proof::rows('s_competency_development_plans', 1, noun: 'development plan'),
                after: ['competency.measure'],
            ),
            new Step(
                key: 'competency.readiness',
                kind: 'setup',
                scope: 'org',
                title: 'Check which capabilities are switched on',
                why: 'Some features stay off until your data is good enough to trust them.',
                doneWhen: 'No capability is being held back',
                gate: Gate::view(self::READINESS),
                actionLabel: 'Open readiness gates',
                actionLink: self::READINESS,
                audience: ['administrator', 'hr_manager'],
                proof: Proof::custom(ReadinessGatesProof::class),
                after: ['competency.measure'],
            ),
            new Step(
                key: 'competency.my_ratings',
                kind: 'use',
                scope: 'user',
                title: 'Rate your own capabilities',
                why: 'Your gaps and course recommendations start from this.',
                doneWhen: 'You have recorded at least one rating',
                gate: Gate::view(self::MY_CAPABILITY),
                actionLabel: 'Open my capability',
                actionLink: self::MY_CAPABILITY,
                audience: ['*'],
                proof: Proof::custom(MyUsableRatingsProof::class),
            ),
            new Step(
                key: 'competency.my_certifications',
                kind: 'use',
                scope: 'user',
                title: 'Add a certification you hold',
                why: 'Certifications you hold count towards the requirements of your role.',
                doneWhen: 'You have added at least one certification',
                gate: Gate::view(self::MY_CERTIFICATIONS),
                actionLabel: 'Open my certifications',
                actionLink: self::MY_CERTIFICATIONS,
                audience: ['*'],
                proof: Proof::rows('s_competency_certifications', 1, userColumn: 'user_id', noun: 'certification'),
                skippable: true,
            ),
        ]);
    }
}
