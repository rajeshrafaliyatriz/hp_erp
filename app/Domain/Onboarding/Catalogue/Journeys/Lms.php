<?php

namespace App\Domain\Onboarding\Catalogue\Journeys;

use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;

/**
 * LMS: courses, assignments and each person's own learning.
 *
 * A course is a row of `sub_std_map` (the LMS course controller writes it; `status` 1 means published). The old dashboard step `my_learning` lives on as `lms.finish_course`.
 */
final class Lms
{
    private const COURSE_BUILDER = '/module/lms/administration/course-builder';

    private const ASSIGNMENTS = '/module/lms/training-and-records/assignments';

    private const SESSIONS = '/module/lms/training-and-records/sessions-and-calendar';

    private const MY_LEARNING = '/module/lms/learning/my-learning';

    private const RECORDS = '/module/lms/training-and-records/certifications-and-records';

    private const SIMULATIONS = '/module/lms/simulation-learning';

    public static function journey(): Journey
    {
        $training = ['administrator', 'hr_manager', 'hr_executive'];

        return new Journey('lms', 'LMS', 'Courses, assignments and learning', [
            new Step(
                key: 'lms.course',
                kind: 'setup',
                scope: 'org',
                title: 'Create your first course',
                why: 'People need a course before anything can be assigned or learned.',
                doneWhen: 'At least one course exists',
                gate: Gate::add(self::COURSE_BUILDER),
                actionLabel: 'Open course builder',
                actionLink: self::COURSE_BUILDER,
                audience: $training,
                proof: Proof::rows('sub_std_map', 1, noun: 'course'),
            ),
            new Step(
                key: 'lms.publish',
                kind: 'setup',
                scope: 'org',
                title: 'Publish a course',
                why: 'Learners can only start a course once it is published.',
                doneWhen: 'At least one course is published',
                gate: Gate::edit(self::COURSE_BUILDER),
                actionLabel: 'Open course builder',
                actionLink: self::COURSE_BUILDER,
                audience: $training,
                proof: Proof::rows('sub_std_map', 1, where: [['status', '=', 1]], noun: 'published course'),
                after: ['lms.course'],
            ),
            new Step(
                key: 'lms.assign',
                kind: 'setup',
                scope: 'org',
                title: 'Assign a course to learners',
                why: 'An assignment puts the course on the list of each learner, with a due date.',
                doneWhen: 'At least one assignment exists',
                gate: Gate::add(self::ASSIGNMENTS),
                actionLabel: 'Open assignments',
                actionLink: self::ASSIGNMENTS,
                audience: $training,
                proof: Proof::rows('lms_assignments', 1, noun: 'assignment'),
                after: ['lms.publish'],
            ),
            new Step(
                key: 'lms.session',
                kind: 'setup',
                scope: 'org',
                title: 'Schedule a training session',
                why: 'Sessions put classroom and online events on the calendar with a seat count.',
                doneWhen: 'At least one session is scheduled',
                gate: Gate::add(self::SESSIONS),
                actionLabel: 'Open sessions',
                actionLink: self::SESSIONS,
                audience: $training,
                proof: Proof::rows('lms_virtual_classroom', 1, noun: 'session'),
                skippable: true,
            ),
            new Step(
                key: 'lms.start_learning',
                kind: 'use',
                scope: 'user',
                title: 'Open your first lesson',
                why: 'Your progress is saved from the first lesson you open.',
                doneWhen: 'You have opened at least one lesson',
                gate: Gate::view(self::MY_LEARNING),
                actionLabel: 'Open my learning',
                actionLink: self::MY_LEARNING,
                audience: ['*'],
                proof: Proof::rows('lms_content_progress', 1, userColumn: 'user_id', noun: 'lesson'),
            ),
            new Step(
                key: 'lms.finish_course',
                kind: 'use',
                scope: 'user',
                title: 'Finish your first course',
                why: 'A finished course shows on your record and can lead to a certificate.',
                doneWhen: 'You have completed at least one course',
                gate: Gate::view(self::MY_LEARNING),
                actionLabel: 'Open my learning',
                actionLink: self::MY_LEARNING,
                audience: ['*'],
                proof: Proof::rows('lms_course_enroll', 1, where: [['status', '=', 'completed']], userColumn: 'user_id', noun: 'completed course'),
                after: ['lms.start_learning'],
            ),
            new Step(
                key: 'lms.certificate',
                kind: 'use',
                scope: 'user',
                title: 'Earn your first certificate',
                why: 'Certificates are issued on completion and kept with your records.',
                doneWhen: 'You have earned at least one certificate',
                gate: Gate::view(self::RECORDS),
                actionLabel: 'Open my certificates',
                actionLink: self::RECORDS,
                audience: ['*'],
                proof: Proof::rows('lms_certificates', 1, userColumn: 'user_id', noun: 'certificate'),
                after: ['lms.finish_course'],
                skippable: true,
            ),
            new Step(
                key: 'lms.simulation',
                kind: 'use',
                scope: 'user',
                title: 'Try a simulation',
                why: 'Simulations let you practise a task safely before you do it for real.',
                doneWhen: 'You have started at least one simulation',
                gate: Gate::view(self::SIMULATIONS),
                actionLabel: 'Open simulations',
                actionLink: self::SIMULATIONS,
                audience: ['*'],
                proof: Proof::rows('g2g_simulation_progress', 1, softDelete: null, userColumn: 'user_id', noun: 'simulation'),
                skippable: true,
            ),
        ]);
    }
}
