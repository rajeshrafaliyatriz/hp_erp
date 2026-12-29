<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Social publishing, round 2 (LinkedIn, video, content calendar). ADDITIVE ONLY: every new column is nullable, nothing that exists is touched or retyped, and each step checks
 * whether it is already there, so the file is safe to run on a host that has some of it. Plain column types only (the live MariaDB is 10.1: no JSON type).
 *
 *   g2g_social_posts          media_kind, media_size, media_width, media_height, media_duration_ms  what the one attached file is (NULL kind + a media_path = an old image post)
 *                             planned_for                                                           the day and time the author WANTS it out (calendar placement before a
 *                                                                                                    post is scheduled); scheduled_for stays the approved, binding time
 *                             two indexes for the calendar and list queries
 *   g2g_social_post_targets   error_code                                                            why a target failed, as a word the screen can act on (token_expired ...)
 *   g2g_data_connectors       publish_expires_at                                                    when the publish token stops working (LinkedIn tokens last about 60 days)
 */
return new class extends Migration
{
    private const POST_COLUMNS = ['media_kind', 'media_size', 'media_width', 'media_height', 'media_duration_ms', 'planned_for'];

    private const POST_INDEXES = [
        'g2g_social_post_tenant_sched' => ['sub_institute_id', 'scheduled_for'],
        'g2g_social_post_tenant_plan' => ['sub_institute_id', 'planned_for'],
    ];

    public function up(): void
    {
        if (Schema::hasTable('g2g_social_posts')) {
            $missing = array_values(array_filter(self::POST_COLUMNS, fn (string $column) => ! ColumnExists::has('g2g_social_posts', $column)));
            if ($missing !== []) {
                Schema::table('g2g_social_posts', function (Blueprint $table) use ($missing) {
                    in_array('media_kind', $missing, true) && $table->string('media_kind', 10)->nullable();
                    in_array('media_size', $missing, true) && $table->unsignedBigInteger('media_size')->nullable();
                    in_array('media_width', $missing, true) && $table->unsignedInteger('media_width')->nullable();
                    in_array('media_height', $missing, true) && $table->unsignedInteger('media_height')->nullable();
                    in_array('media_duration_ms', $missing, true) && $table->unsignedInteger('media_duration_ms')->nullable();
                    in_array('planned_for', $missing, true) && $table->timestamp('planned_for')->nullable();
                });
            }
            foreach (self::POST_INDEXES as $name => $columns) {
                if (! $this->hasIndex('g2g_social_posts', $name)) {
                    Schema::table('g2g_social_posts', fn (Blueprint $table) => $table->index($columns, $name));
                }
            }
        }

        if (Schema::hasTable('g2g_social_post_targets') && ! ColumnExists::has('g2g_social_post_targets', 'error_code')) {
            Schema::table('g2g_social_post_targets', fn (Blueprint $table) => $table->string('error_code', 40)->nullable());
        }

        if (Schema::hasTable('g2g_data_connectors') && ! ColumnExists::has('g2g_data_connectors', 'publish_expires_at')) {
            Schema::table('g2g_data_connectors', fn (Blueprint $table) => $table->timestamp('publish_expires_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('g2g_social_posts')) {
            foreach (array_keys(self::POST_INDEXES) as $name) {
                if ($this->hasIndex('g2g_social_posts', $name)) {
                    Schema::table('g2g_social_posts', fn (Blueprint $table) => $table->dropIndex($name));
                }
            }
            $present = array_values(array_filter(self::POST_COLUMNS, fn (string $column) => ColumnExists::has('g2g_social_posts', $column)));
            if ($present !== []) {
                Schema::table('g2g_social_posts', fn (Blueprint $table) => $table->dropColumn($present));
            }
        }
        if (Schema::hasTable('g2g_social_post_targets') && ColumnExists::has('g2g_social_post_targets', 'error_code')) {
            Schema::table('g2g_social_post_targets', fn (Blueprint $table) => $table->dropColumn('error_code'));
        }
        if (Schema::hasTable('g2g_data_connectors') && ColumnExists::has('g2g_data_connectors', 'publish_expires_at')) {
            Schema::table('g2g_data_connectors', fn (Blueprint $table) => $table->dropColumn('publish_expires_at'));
        }
    }

    /** SHOW INDEX with a quoted literal works on the live MariaDB 10.1 (a bound "?" in SHOW ... LIKE does not); other drivers use Laravel's own check. */
    private function hasIndex(string $table, string $name): bool
    {
        $connection = DB::connection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return count($connection->select('SHOW INDEX FROM `' . str_replace('`', '', $table) . '` WHERE Key_name = ' . $connection->getPdo()->quote($name))) > 0;
        }

        return Schema::hasIndex($table, $name);
    }
};
