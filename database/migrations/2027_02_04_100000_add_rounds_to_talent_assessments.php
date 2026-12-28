<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recruitment > Candidate assessments: ROUND-WISE TESTS (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3). A job role gets a PLAN of tests (Test 1 of N, Test 2 of N), each test has
 * its own pass mark in percent, weight and "move on automatically" switch, one fixed paper that every candidate of that test sits, and a sitting becomes one attempt of one application at one test.
 *
 * TWO TABLES, ONE ALTER EACH (so a host is never left with some of the columns), nothing else:
 *
 *   talent_assessment_blueprints   (a row = one TEST of a role's plan; `title` stays the test's name)
 *     round_no        SMALLINT UNSIGNED NOT NULL DEFAULT 1   which test of the role's plan (1 = the first). Every row that exists today is test 1.
 *     kind            VARCHAR(12) NULL                       'simple' (a paper HR writes) or 'competency' (the paper is written from the role's competencies); NULL = made before this file
 *     pass_percent    DECIMAL(5,2) NULL                      THE pass mark, in percent; NULL = the old pass mark in marks (`qualification_marks`)
 *     weight          DECIMAL(5,2) NOT NULL DEFAULT 1        how much the test counts when results are put together (a later slice)
 *     auto_advance    TINYINT(1) NOT NULL DEFAULT 1          "move on automatically": a CLEAR pass (5 points over the bar, no AI-marked answer) starts the next test; nothing is ever rejected by it
 *     valid_days      SMALLINT UNSIGNED NOT NULL DEFAULT 7   how long the candidate's link works
 *     paper_test_id   BIGINT UNSIGNED NULL                   the ONE paper every candidate of this test sits (competency_assessment_test.id); NULL = not written yet
 *     paper_strategy  VARCHAR(16) NULL                       how that paper was written: 'competency', 'catalogue' or 'human'
 *     KEY SWAP        `tab_tenant_jobrole_unique` (tenant, role)  ->  `tab_tenant_jobrole_round_unique` (tenant, role, round_no), in the same ALTER. It ignores `deleted_at`, exactly as the old one did.
 *
 *   talent_candidate_assessments   (a row = one SITTING: one attempt of one application at one test)
 *     round_no        SMALLINT UNSIGNED NULL                 NULL = a sitting made before this file (it keeps the old rules and the old engine key, the candidate's number)
 *     attempt_no      SMALLINT UNSIGNED NOT NULL DEFAULT 1   a retake is a NEW row with the next number; the old row stays as the record
 *     superseded_at   DATETIME NULL                          set on a sitting that a retake replaced; its link is dead
 *     pass_percent    DECIMAL(5,2) NULL                      the rule FROZEN at the invitation: a later edit of the template never moves it
 *     weight          DECIMAL(5,2) NULL                      frozen the same way
 *     time_limit_minutes SMALLINT UNSIGNED NULL              frozen the same way
 *     deadline_at     DATETIME NULL                          for the timer (a later slice); never written here
 *     question_order  TEXT NULL                              this sitting's own order of the paper's questions (a JSON list of question ids); the paper is the same, the order is not
 *     UNIQUE `tca_round_attempt_uq` (tenant, application, round_no, attempt_no): a retake can never overwrite an attempt (a NULL round_no, the old sittings, is never in conflict)
 *
 * BOTH TABLES HOLD 0 ROWS ON LIVE (read-only, 26 Dec), so the key swap moves no data. On any host that has rows, every old row is test 1, attempt 1, with the old rules.
 *
 * ADDITIVE AND RE-RUNNABLE. Live is MariaDB 10.1.48: plain types only (no JSON column, no generated column, no CTE, no window function), no foreign key, the string columns say their character set and
 * collation (utf8mb4 / utf8mb4_unicode_ci), DATETIME and never TIMESTAMP, BIGINT UNSIGNED ids, index names of at most 64 characters and every key far under 767 bytes (the widest, the sitting key, is
 * 8 + 8 + 2 + 2 = 20). Every object is probed first (information_schema through RecordSchema; sqlite for the PHPUnit database), so a second run changes nothing, and a host that already has some of the
 * columns gets the rest. No data is written. `down()` drops exactly what `up()` can add, and REFUSES while any job role has a test above test 1 (the old key would have to hold two rows of one role).
 *
 * Code that reads or writes any of it tolerates its absence (App\Services\Talent\RoundSchema): until this file has run, every role has one test, every application has one sitting, a new
 * invitation starts that sitting over, and the pass mark is the template's marks. The application can be deployed before or after this file.
 *
 *   php artisan migrate --path=database/migrations/2027_02_04_100000_add_rounds_to_talent_assessments.php --pretend
 *   (only the lead applies it, after the owner's go and a zz_probe_ rehearsal of the two ALTERs; a builder never runs it against a real database)
 *
 * WHAT THE LEAD READS FROM THE LIVE DATABASE BEFORE APPLYING:
 *   SHOW CREATE TABLE talent_assessment_blueprints;     -- the key `tab_tenant_jobrole_unique` is there and none of the eight columns; expected 0 rows
 *   SHOW CREATE TABLE talent_candidate_assessments;     -- none of the eight columns and no `tca_round_attempt_uq`; expected 0 rows
 *   SELECT COUNT(*) FROM talent_assessment_blueprints; SELECT COUNT(*) FROM talent_candidate_assessments;
 */
return new class extends Migration
{
    private const BLUEPRINTS = 'talent_assessment_blueprints';

    private const SITTINGS = 'talent_candidate_assessments';

    private const OLD_KEY = 'tab_tenant_jobrole_unique';

    private const NEW_KEY = 'tab_tenant_jobrole_round_unique';

    private const SITTING_KEY = 'tca_round_attempt_uq';

    /** column => the MariaDB definition (the sqlite twin is in addBlueprintColumnsPortable()). */
    private const BLUEPRINT_COLUMNS = [
        'round_no' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 1',
        'kind' => 'VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
        'pass_percent' => 'DECIMAL(5,2) NULL DEFAULT NULL',
        'weight' => 'DECIMAL(5,2) NOT NULL DEFAULT 1.00',
        'auto_advance' => 'TINYINT(1) NOT NULL DEFAULT 1',
        'valid_days' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 7',
        'paper_test_id' => 'BIGINT UNSIGNED NULL DEFAULT NULL',
        'paper_strategy' => 'VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
    ];

    /** column => the MariaDB definition (the sqlite twin is in addSittingColumnsPortable()). */
    private const SITTING_COLUMNS = [
        'round_no' => 'SMALLINT UNSIGNED NULL DEFAULT NULL',
        'attempt_no' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 1',
        'superseded_at' => 'DATETIME NULL DEFAULT NULL',
        'pass_percent' => 'DECIMAL(5,2) NULL DEFAULT NULL',
        'weight' => 'DECIMAL(5,2) NULL DEFAULT NULL',
        'time_limit_minutes' => 'SMALLINT UNSIGNED NULL DEFAULT NULL',
        'deadline_at' => 'DATETIME NULL DEFAULT NULL',
        'question_order' => 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL',
    ];

    public function up(): void
    {
        $this->upBlueprints();
        $this->upSittings();
    }

    public function down(): void
    {
        // the old key would have to hold two rows of one role: refuse before anything is touched
        if ($this->tableThere(self::BLUEPRINTS) && RecordSchema::columnExists(self::BLUEPRINTS, 'round_no')
            && DB::table(self::BLUEPRINTS)->where('round_no', '>', 1)->exists()) {
            throw new RuntimeException('Some job roles have more than one test. Remove every test above Test 1 before rolling this back.');
        }

        $this->downSittings();
        $this->downBlueprints();
    }

    // ─── blueprints ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function upBlueprints(): void
    {
        if (! $this->tableThere(self::BLUEPRINTS)) {
            return;
        }

        $missing = array_values(array_filter(array_keys(self::BLUEPRINT_COLUMNS), fn (string $column): bool => ! RecordSchema::columnExists(self::BLUEPRINTS, $column)));
        $dropOld = RecordSchema::indexExists(self::BLUEPRINTS, self::OLD_KEY);
        $addNew = ! RecordSchema::indexExists(self::BLUEPRINTS, self::NEW_KEY);

        if ($missing === [] && ! $dropOld && ! $addNew) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement($this->addBlueprintsStatement($missing, $dropOld, $addNew));

            return;
        }

        $this->addBlueprintsPortable($missing, $dropOld, $addNew);
    }

    private function downBlueprints(): void
    {
        if (! $this->tableThere(self::BLUEPRINTS)) {
            return;
        }

        $present = array_values(array_filter(array_keys(self::BLUEPRINT_COLUMNS), fn (string $column): bool => RecordSchema::columnExists(self::BLUEPRINTS, $column)));
        $dropNew = RecordSchema::indexExists(self::BLUEPRINTS, self::NEW_KEY);
        $addOld = ! RecordSchema::indexExists(self::BLUEPRINTS, self::OLD_KEY);

        if ($present === [] && ! $dropNew) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement($this->dropBlueprintsStatement($present, $dropNew, $addOld));

            return;
        }

        if ($dropNew) {
            Schema::table(self::BLUEPRINTS, fn (Blueprint $table) => $table->dropUnique(self::NEW_KEY));
        }
        if ($addOld) {
            Schema::table(self::BLUEPRINTS, fn (Blueprint $table) => $table->unique(['sub_institute_id', 'jobrole_id'], self::OLD_KEY));
        }
        if ($present !== []) {
            Schema::table(self::BLUEPRINTS, fn (Blueprint $table) => $table->dropColumn($present));
        }
    }

    /**
     * The ONE ALTER of the blueprints: the missing columns, the old key out and the new key in (a test reads it to prove it holds no JSON, no generated column and no TIMESTAMP).
     *
     * @param  list<string>  $columns
     */
    private function addBlueprintsStatement(array $columns, bool $dropOld, bool $addNew): string
    {
        $clauses = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . self::BLUEPRINT_COLUMNS[$column], $columns);

        if ($dropOld) {
            $clauses[] = 'DROP INDEX `' . self::OLD_KEY . '`';
        }
        if ($addNew) {
            $clauses[] = 'ADD UNIQUE KEY `' . self::NEW_KEY . '` (`sub_institute_id`, `jobrole_id`, `round_no`)';
        }

        return 'ALTER TABLE `' . self::BLUEPRINTS . '` ' . implode(', ', $clauses);
    }

    /** @param list<string> $columns */
    private function dropBlueprintsStatement(array $columns, bool $dropNew, bool $addOld): string
    {
        $clauses = [];

        if ($dropNew) {
            $clauses[] = 'DROP INDEX `' . self::NEW_KEY . '`';
        }
        if ($addOld) {
            $clauses[] = 'ADD UNIQUE KEY `' . self::OLD_KEY . '` (`sub_institute_id`, `jobrole_id`)';
        }
        foreach ($columns as $column) {
            $clauses[] = 'DROP COLUMN `' . $column . '`';
        }

        return 'ALTER TABLE `' . self::BLUEPRINTS . '` ' . implode(', ', $clauses);
    }

    /** @param list<string> $columns */
    private function addBlueprintsPortable(array $columns, bool $dropOld, bool $addNew): void
    {
        if ($columns !== []) {
            Schema::table(self::BLUEPRINTS, function (Blueprint $table) use ($columns) {
                foreach ($columns as $column) {
                    match ($column) {
                        'round_no' => $table->unsignedSmallInteger('round_no')->default(1),
                        'kind' => $table->string('kind', 12)->nullable(),
                        'pass_percent' => $table->decimal('pass_percent', 5, 2)->nullable(),
                        'weight' => $table->decimal('weight', 5, 2)->default(1),
                        'auto_advance' => $table->boolean('auto_advance')->default(true),
                        'valid_days' => $table->unsignedSmallInteger('valid_days')->default(7),
                        'paper_test_id' => $table->unsignedBigInteger('paper_test_id')->nullable(),
                        'paper_strategy' => $table->string('paper_strategy', 16)->nullable(),
                    };
                }
            });
        }

        if ($dropOld) {
            Schema::table(self::BLUEPRINTS, fn (Blueprint $table) => $table->dropUnique(self::OLD_KEY));
        }
        if ($addNew) {
            Schema::table(self::BLUEPRINTS, fn (Blueprint $table) => $table->unique(['sub_institute_id', 'jobrole_id', 'round_no'], self::NEW_KEY));
        }
    }

    // ─── sittings ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function upSittings(): void
    {
        if (! $this->tableThere(self::SITTINGS)) {
            return;
        }

        $missing = array_values(array_filter(array_keys(self::SITTING_COLUMNS), fn (string $column): bool => ! RecordSchema::columnExists(self::SITTINGS, $column)));
        $addKey = ! RecordSchema::indexExists(self::SITTINGS, self::SITTING_KEY);

        if ($missing === [] && ! $addKey) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement($this->addSittingsStatement($missing, $addKey));

            return;
        }

        $this->addSittingsPortable($missing, $addKey);
    }

    private function downSittings(): void
    {
        if (! $this->tableThere(self::SITTINGS)) {
            return;
        }

        $present = array_values(array_filter(array_keys(self::SITTING_COLUMNS), fn (string $column): bool => RecordSchema::columnExists(self::SITTINGS, $column)));
        $dropKey = RecordSchema::indexExists(self::SITTINGS, self::SITTING_KEY);

        if ($present === [] && ! $dropKey) {
            return;
        }

        if ($this->onMariaDb()) {
            DB::statement($this->dropSittingsStatement($present, $dropKey));

            return;
        }

        // sqlite refuses to drop a column an index still names: the key goes first
        if ($dropKey) {
            Schema::table(self::SITTINGS, fn (Blueprint $table) => $table->dropUnique(self::SITTING_KEY));
        }
        if ($present !== []) {
            Schema::table(self::SITTINGS, fn (Blueprint $table) => $table->dropColumn($present));
        }
    }

    /**
     * The ONE ALTER of the sittings: the missing columns and the key of (organisation, application, test, attempt).
     *
     * @param  list<string>  $columns
     */
    private function addSittingsStatement(array $columns, bool $addKey): string
    {
        $clauses = array_map(fn (string $column): string => 'ADD COLUMN `' . $column . '` ' . self::SITTING_COLUMNS[$column], $columns);

        if ($addKey) {
            $clauses[] = 'ADD UNIQUE KEY `' . self::SITTING_KEY . '` (`sub_institute_id`, `application_id`, `round_no`, `attempt_no`)';
        }

        return 'ALTER TABLE `' . self::SITTINGS . '` ' . implode(', ', $clauses);
    }

    /** @param list<string> $columns */
    private function dropSittingsStatement(array $columns, bool $dropKey): string
    {
        $clauses = $dropKey ? ['DROP INDEX `' . self::SITTING_KEY . '`'] : [];

        foreach ($columns as $column) {
            $clauses[] = 'DROP COLUMN `' . $column . '`';
        }

        return 'ALTER TABLE `' . self::SITTINGS . '` ' . implode(', ', $clauses);
    }

    /** @param list<string> $columns */
    private function addSittingsPortable(array $columns, bool $addKey): void
    {
        if ($columns !== []) {
            Schema::table(self::SITTINGS, function (Blueprint $table) use ($columns) {
                foreach ($columns as $column) {
                    match ($column) {
                        'round_no' => $table->unsignedSmallInteger('round_no')->nullable(),
                        'attempt_no' => $table->unsignedSmallInteger('attempt_no')->default(1),
                        'superseded_at' => $table->dateTime('superseded_at')->nullable(),
                        'pass_percent' => $table->decimal('pass_percent', 5, 2)->nullable(),
                        'weight' => $table->decimal('weight', 5, 2)->nullable(),
                        'time_limit_minutes' => $table->unsignedSmallInteger('time_limit_minutes')->nullable(),
                        'deadline_at' => $table->dateTime('deadline_at')->nullable(),
                        'question_order' => $table->text('question_order')->nullable(),
                    };
                }
            });
        }

        if ($addKey) {
            Schema::table(self::SITTINGS, fn (Blueprint $table) => $table->unique(['sub_institute_id', 'application_id', 'round_no', 'attempt_no'], self::SITTING_KEY));
        }
    }

    // ─── shared ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** MariaDB: both tables are legacy tables that exist on every host. sqlite (PHPUnit): a test that has not built one has nothing to change. */
    private function tableThere(string $table): bool
    {
        return $this->onMariaDb() || Schema::hasTable($table);
    }

    private function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
