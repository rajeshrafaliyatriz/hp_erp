<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Social agent (brief: docs/agentic-crm/briefs/SOCIAL-AGENT-CONTRACT.md): the daily agents, every run of the agent, and the link from a post back to its run.
 * Additive and guarded. Plain column types only: live is MariaDB 10.1 (no JSON type), so structured text is stored as JSON in LONGTEXT.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('g2g_social_agents')) {
            Schema::create('g2g_social_agents', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->string('name', 120);
                $table->string('status', 10)->default('active');
                // Comma lists of product keys / connector ids; empty product list = the agent picks.
                $table->string('product_ids', 500)->nullable();
                $table->string('connector_ids', 500)->nullable();
                // The time the post should go out (local HH:MM); the agent prepares it `lead_minutes` earlier.
                $table->string('run_time', 5)->default('10:00');
                $table->string('timezone', 40)->default('Asia/Kolkata');
                // Monday to Sunday, one character each: 1 = runs that day.
                $table->string('weekdays', 7)->default('1111111');
                $table->string('approval', 10)->default('review');
                $table->string('picture_mode', 10)->default('auto');
                $table->boolean('video')->default(false);
                $table->text('brief')->nullable();
                $table->date('last_run_on')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['sub_institute_id', 'status'], 'g2g_social_agent_tenant');
                $table->index(['status', 'run_time'], 'g2g_social_agent_due');
            });
        }

        if (! Schema::hasTable('g2g_social_agent_runs')) {
            Schema::create('g2g_social_agent_runs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id');
                $table->unsignedBigInteger('agent_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('source', 10)->default('manual');
                $table->string('product_ref', 80)->nullable();
                $table->text('brief')->nullable();
                $table->longText('options')->nullable();
                $table->string('status', 12)->default('writing');
                $table->longText('steps')->nullable();
                $table->longText('draft')->nullable();
                $table->unsignedBigInteger('post_id')->nullable();
                $table->string('llm_provider', 20)->nullable();
                $table->string('image_provider', 20)->nullable();
                $table->string('image_note', 300)->nullable();
                $table->string('error_code', 40)->nullable();
                $table->string('error', 500)->nullable();
                $table->date('run_date')->nullable();
                $table->string('claim_token', 40)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                // A daily agent runs once per local day (a manual run has no agent, and NULLs never collide).
                $table->unique(['agent_id', 'run_date'], 'g2g_social_agent_run_day');
                $table->index(['sub_institute_id', 'id'], 'g2g_social_agent_run_tenant');
                $table->index(['status', 'updated_at'], 'g2g_social_agent_run_stale');
            });
        }

        if (Schema::hasTable('g2g_social_posts') && ! ColumnExists::has('g2g_social_posts', 'agent_run_id')) {
            Schema::table('g2g_social_posts', function (Blueprint $table) {
                $table->unsignedBigInteger('agent_run_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('g2g_social_posts') && ColumnExists::has('g2g_social_posts', 'agent_run_id')) {
            Schema::table('g2g_social_posts', fn (Blueprint $table) => $table->dropColumn('agent_run_id'));
        }
        Schema::dropIfExists('g2g_social_agent_runs');
        Schema::dropIfExists('g2g_social_agents');
    }
};
