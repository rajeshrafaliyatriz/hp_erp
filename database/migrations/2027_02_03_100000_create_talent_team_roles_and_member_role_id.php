<?php

use App\Domain\EmployeeRecord\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Talent > Administration > Hiring team: the roles a team member can hold become a list in the database (25 Dec 2026, Talent round 2).
 *
 * WHAT IT ADDS, AND NOTHING ELSE
 *
 *   1. A new table `talent_team_roles`: one row per hiring role of an organisation. `role_key` is minted from the first name and never changes (unique per organisation),
 *      `name` is what people read (at most 30 characters, because the label copy on a member row is varchar(30)), `can_recruit` / `can_interview` are the two flags other parts of
 *      the product read ("Assign recruiter", the interview panel picker), `profile_id` is an optional link to a system role of the same organisation, `active` switches a role off
 *      (a role is never deleted). Keys: UNIQUE (sub_institute_id, role_key) and (sub_institute_id, active).
 *   2. A nullable column `talent_team_members.role_id` (and an index on it), ONLY when `talent_team_members` exists on the host and the column is absent. The `role` varchar(30) column
 *      stays as the label copy of the role's name.
 *
 * WHAT IT DOES NOT DO
 *
 *   - It writes no data. The three built-in roles (HR Manager, Recruiter, Interviewer) are added to an organisation the first time its hiring team is opened
 *     (App\Services\Talent\TalentTeamRoles::ensureFor), and a member row that has no `role_id` (every row that exists today) is matched to a role by its label at read time.
 *   - It touches no other table, no menu row and no right. No foreign key (live has none on this table either).
 *
 * LIVE IS MariaDB 10.1.48: raw DDL for MySQL / MariaDB (no JSON column, no CTE, no window function), Blueprint for sqlite (the tests), every probe through RecordSchema
 * (information_schema; Schema::hasTable / hasColumn throw on 10.1). Ids are BIGINT UNSIGNED like the sibling tables, so a join compares them cleanly. A re-run is a no-op.
 * Apply to one host at a time, ON THE OWNER'S WORD, after rehearsing on scratch tables:
 *
 *   php artisan migrate --force --path=database/migrations/2027_02_03_100000_create_talent_team_roles_and_member_role_id.php
 *
 * The code tolerates both being absent: the roster falls back to the three built-in roles, read-only, and answers as before.
 */
return new class extends Migration
{
    private const ROLES = 'talent_team_roles';

    private const TEAM = 'talent_team_members';

    private const TEAM_INDEX = 'ttm_tenant_role_id_idx';

    public function up(): void
    {
        if (! RecordSchema::tableExists(self::ROLES)) {
            $this->createRoles();
        }

        if (RecordSchema::tableExists(self::TEAM)) {
            if (! RecordSchema::columnExists(self::TEAM, 'role_id')) {
                $this->addRoleId();
            }

            if (! RecordSchema::indexExists(self::TEAM, self::TEAM_INDEX)) {
                $this->addRoleIdIndex();
            }
        }
    }

    /** Drops exactly what up() created. The label copy (`role`) is untouched, so every member still has their role word. */
    public function down(): void
    {
        if (RecordSchema::tableExists(self::TEAM)) {
            if (RecordSchema::indexExists(self::TEAM, self::TEAM_INDEX)) {
                if ($this->mysql()) {
                    DB::statement('ALTER TABLE `' . self::TEAM . '` DROP INDEX `' . self::TEAM_INDEX . '`');
                } else {
                    Schema::table(self::TEAM, fn (Blueprint $table) => $table->dropIndex(self::TEAM_INDEX));
                }
            }

            if (RecordSchema::columnExists(self::TEAM, 'role_id')) {
                if ($this->mysql()) {
                    DB::statement('ALTER TABLE `' . self::TEAM . '` DROP COLUMN `role_id`');
                } else {
                    Schema::table(self::TEAM, fn (Blueprint $table) => $table->dropColumn('role_id'));
                }
            }
        }

        if (RecordSchema::tableExists(self::ROLES)) {
            Schema::drop(self::ROLES);
        }
    }

    private function createRoles(): void
    {
        if ($this->mysql()) {
            DB::statement(
                'CREATE TABLE `' . self::ROLES . '` ('
                . ' `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
                . ' `sub_institute_id` BIGINT UNSIGNED NOT NULL,'
                . ' `role_key` VARCHAR(40) NOT NULL,'
                . ' `name` VARCHAR(30) NOT NULL,'
                . ' `can_recruit` TINYINT(1) NOT NULL DEFAULT 0,'
                . ' `can_interview` TINYINT(1) NOT NULL DEFAULT 0,'
                . ' `profile_id` BIGINT UNSIGNED NULL DEFAULT NULL,'
                . ' `sort_order` INT NOT NULL DEFAULT 0,'
                . ' `active` TINYINT(1) NOT NULL DEFAULT 1,'
                . ' `created_at` TIMESTAMP NULL DEFAULT NULL,'
                . ' `updated_at` TIMESTAMP NULL DEFAULT NULL,'
                . ' PRIMARY KEY (`id`),'
                . ' UNIQUE KEY `ttr_tenant_key_uq` (`sub_institute_id`, `role_key`),'
                . ' KEY `ttr_tenant_active_idx` (`sub_institute_id`, `active`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create(self::ROLES, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('role_key', 40);
            $table->string('name', 30);
            $table->boolean('can_recruit')->default(false);
            $table->boolean('can_interview')->default(false);
            $table->unsignedBigInteger('profile_id')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['sub_institute_id', 'role_key'], 'ttr_tenant_key_uq');
            $table->index(['sub_institute_id', 'active'], 'ttr_tenant_active_idx');
        });
    }

    private function addRoleId(): void
    {
        if ($this->mysql()) {
            DB::statement('ALTER TABLE `' . self::TEAM . '` ADD COLUMN `role_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `role`');

            return;
        }

        Schema::table(self::TEAM, fn (Blueprint $table) => $table->unsignedBigInteger('role_id')->nullable());
    }

    private function addRoleIdIndex(): void
    {
        if ($this->mysql()) {
            DB::statement('ALTER TABLE `' . self::TEAM . '` ADD INDEX `' . self::TEAM_INDEX . '` (`sub_institute_id`, `role_id`)');

            return;
        }

        Schema::table(self::TEAM, fn (Blueprint $table) => $table->index(['sub_institute_id', 'role_id'], self::TEAM_INDEX));
    }

    private function mysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
