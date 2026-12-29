<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Social publishing (Facebook Page, Instagram). The publish token lives in its own columns on the connector, so the read token and the
 * connection status used by signal sync are never touched.
 */
return new class extends Migration
{
    private const CONNECTOR_COLUMNS = ['publish_credentials', 'publish_status', 'publish_account_id', 'publish_error', 'publish_connected_at', 'publish_connected_by'];

    public function up(): void
    {
        if (Schema::hasTable('g2g_data_connectors') && ! ColumnExists::has('g2g_data_connectors', 'publish_credentials')) {
            Schema::table('g2g_data_connectors', function (Blueprint $table) {
                $table->longText('publish_credentials')->nullable();
                $table->string('publish_status', 20)->nullable();
                $table->string('publish_account_id', 191)->nullable();
                $table->string('publish_error', 500)->nullable();
                $table->timestamp('publish_connected_at')->nullable();
                $table->unsignedBigInteger('publish_connected_by')->nullable();
            });
        }

        if (! Schema::hasTable('g2g_social_posts')) {
            Schema::create('g2g_social_posts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->text('message');
                $table->string('link_url', 2000)->nullable();
                $table->string('media_path', 500)->nullable();
                $table->string('media_url', 1000)->nullable();
                $table->string('media_mime', 60)->nullable();
                $table->string('media_hash', 64)->nullable();
                $table->string('status', 20)->default('draft');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('submitted_by')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->string('approved_hash', 64)->nullable();
                $table->string('decision_note', 500)->nullable();
                $table->timestamp('scheduled_for')->nullable();
                $table->timestamps();

                $table->index(['sub_institute_id', 'status'], 'g2g_social_post_tenant_status');
                $table->index(['status', 'scheduled_for'], 'g2g_social_post_due');
            });
        }

        if (! Schema::hasTable('g2g_social_post_targets')) {
            Schema::create('g2g_social_post_targets', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('post_id');
                $table->unsignedBigInteger('connector_id');
                $table->string('platform', 40);
                $table->string('external_account_id', 191);
                $table->string('account_name', 191)->nullable();
                $table->string('status', 20)->default('pending');
                $table->string('claim_token', 40)->nullable();
                $table->timestamp('claimed_at')->nullable();
                $table->string('container_id', 100)->nullable();
                $table->timestamp('publish_started_at')->nullable();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('next_attempt_at')->nullable();
                $table->string('external_post_id', 191)->nullable();
                $table->string('permalink', 1000)->nullable();
                $table->timestamp('published_at')->nullable();
                $table->string('error', 500)->nullable();
                $table->timestamps();

                // One post reaches one account once, whichever connector names it.
                $table->unique(['post_id', 'platform', 'external_account_id'], 'g2g_social_target_once');
                $table->index(['status', 'claimed_at'], 'g2g_social_target_stale');
            });
        }

        if (! Schema::hasTable('g2g_social_post_events')) {
            Schema::create('g2g_social_post_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('post_id');
                $table->unsignedBigInteger('target_id')->nullable();
                $table->string('action', 40);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('detail', 1000)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['sub_institute_id', 'post_id', 'id'], 'g2g_social_event_post');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_social_post_events');
        Schema::dropIfExists('g2g_social_post_targets');
        Schema::dropIfExists('g2g_social_posts');
        if (Schema::hasTable('g2g_data_connectors') && ColumnExists::has('g2g_data_connectors', 'publish_credentials')) {
            Schema::table('g2g_data_connectors', fn (Blueprint $table) => $table->dropColumn(self::CONNECTOR_COLUMNS));
        }
    }
};
