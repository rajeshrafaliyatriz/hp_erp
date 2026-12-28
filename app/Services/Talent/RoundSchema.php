<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;

/**
 * "HAS THIS HOST RUN THE ROUNDS MIGRATION YET?" (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3).
 *
 * `2027_02_04_100000_add_rounds_to_talent_assessments` gives a job role SEVERAL tests (Test 1 of N, Test 2 of N) and gives a sitting its test number, its attempt number, its frozen rule and its own
 * order of questions. The application is deployed before or after that file runs, on every host separately, so EVERY reader and writer of a test or a sitting asks here first:
 *
 *   available() = false   everything behaves exactly as it did before the file existed: one test per job role (the old unique key), one sitting per application, a re-invitation starts the
 *                         sitting over, the pass mark is the template's marks, the engine rows are keyed by the candidate. Nothing of the new columns is selected, written or promised.
 *   available() = true    the plan has rounds, a sitting is one of an application's attempts at one round, the rule is frozen on the sitting, the engine key is the sitting's own id.
 *
 * Asked through RecordSchema (information_schema on MariaDB, never Schema::hasColumn, which throws on live's 10.1). The migration adds the columns of each table in ONE ALTER, so the first and the
 * last column of each are enough to know whether it ran; a partly migrated host (somebody added columns by hand) answers false and is left alone.
 */
final class RoundSchema
{
    public const BLUEPRINTS = 'talent_assessment_blueprints';

    public const SITTINGS = 'talent_candidate_assessments';

    /** The key the migration removes and the key it adds in the same ALTER (blueprints). */
    public const OLD_KEY = 'tab_tenant_jobrole_unique';

    public const NEW_KEY = 'tab_tenant_jobrole_round_unique';

    /** The key the migration adds on the sittings. */
    public const SITTING_KEY = 'tca_round_attempt_uq';

    /** Every column the migration adds to the blueprints, in the order it adds them. */
    public const BLUEPRINT_COLUMNS = ['round_no', 'kind', 'pass_percent', 'weight', 'auto_advance', 'valid_days', 'paper_test_id', 'paper_strategy'];

    /** Every column the migration adds to the sittings, in the order it adds them. */
    public const SITTING_COLUMNS = ['round_no', 'attempt_no', 'superseded_at', 'pass_percent', 'weight', 'time_limit_minutes', 'deadline_at', 'question_order'];

    /** Every column `2027_02_04_130000_add_assessment_integrity` adds to the sittings, in the order it adds them (wave 4, slice S7b). */
    public const INTEGRITY_COLUMNS = ['focus_losses', 'pastes'];

    /** The most tests one job role can have (a plan, not a battery: the screen says so). */
    public const MAX_ROUNDS = 8;

    /** Have both tables got their new columns? */
    public static function available(): bool
    {
        return self::blueprints() && self::sittings();
    }

    /** Do the blueprints have the round columns (first and last one are asked)? */
    public static function blueprints(): bool
    {
        return RecordSchema::hasColumn(self::BLUEPRINTS, 'round_no') && RecordSchema::hasColumn(self::BLUEPRINTS, 'paper_strategy');
    }

    /** Do the sittings have the round columns (first and last one are asked)? */
    public static function sittings(): bool
    {
        return RecordSchema::hasColumn(self::SITTINGS, 'round_no') && RecordSchema::hasColumn(self::SITTINGS, 'question_order');
    }

    /**
     * Do the sittings have the two integrity counters (`focus_losses`, `pastes`; first and last one are asked)? They come from their own file, `2027_02_04_130000_add_assessment_integrity` (wave 4), so
     * a host can have the rounds and not these: until it runs, nothing is counted, nothing is shown, and the candidate's page still works.
     */
    public static function integrity(): bool
    {
        return RecordSchema::hasColumn(self::SITTINGS, self::INTEGRITY_COLUMNS[0]) && RecordSchema::hasColumn(self::SITTINGS, self::INTEGRITY_COLUMNS[count(self::INTEGRITY_COLUMNS) - 1]);
    }
}
