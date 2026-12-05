<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WHICH `tbluser` ROW IS WHOSE DELEGATE IN WHICH BRANCH.
 *
 *   php artisan migrate --path=database/migrations/2026_12_31_090300_create_group_delegates_table.php
 *   php artisan migrate --database=live --path=database/migrations/2026_12_31_090300_create_group_delegates_table.php
 *
 * A delegate is created lazily the first time a group admin enters a branch, then reused. One row per (group admin, branch): the unique key is what makes
 * "enter the same branch twice" return the same delegate instead of minting a second identity.
 *
 * `revoked_at` is set when the branch is detached from the parent or the grant is revoked; the delegate row in `tbluser` is kept (actions it took in the
 * branch stay attributable) but no token can be issued for it any more.
 *
 * Tenant columns: `parent_sub_institute_id` and `child_sub_institute_id`, both BIGINT UNSIGNED NOT NULL, both inside the unique index's reach through
 * home_user_id + child. No foreign keys. No JSON. Guarded on table existence.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->tableExists()) {
            return;
        }

        if ($this->isMariaDb()) {
            DB::statement(
                'CREATE TABLE `group_delegates` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `home_user_id` BIGINT UNSIGNED NOT NULL,
                    `parent_sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `child_sub_institute_id` BIGINT UNSIGNED NOT NULL,
                    `delegate_user_id` BIGINT UNSIGNED NOT NULL,
                    `revoked_at` TIMESTAMP NULL,
                    `created_at` TIMESTAMP NULL,
                    `updated_at` TIMESTAMP NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `group_delegates_home_child_unique` (`home_user_id`, `child_sub_institute_id`),
                    KEY `group_delegates_delegate_idx` (`delegate_user_id`),
                    KEY `group_delegates_parent_child_idx` (`parent_sub_institute_id`, `child_sub_institute_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            return;
        }

        Schema::create('group_delegates', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('home_user_id');
            $table->unsignedBigInteger('parent_sub_institute_id');
            $table->unsignedBigInteger('child_sub_institute_id');
            $table->unsignedBigInteger('delegate_user_id');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['home_user_id', 'child_sub_institute_id'], 'group_delegates_home_child_unique');
            $table->index('delegate_user_id', 'group_delegates_delegate_idx');
            $table->index(['parent_sub_institute_id', 'child_sub_institute_id'], 'group_delegates_parent_child_idx');
        });
    }

    public function down(): void
    {
        if ($this->tableExists()) {
            Schema::dropIfExists('group_delegates');
        }
    }

    private function isMariaDb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function tableExists(): bool
    {
        if (! $this->isMariaDb()) {
            return Schema::hasTable('group_delegates');
        }

        return ! empty(DB::select(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1',
            ['group_delegates']
        ));
    }
};
