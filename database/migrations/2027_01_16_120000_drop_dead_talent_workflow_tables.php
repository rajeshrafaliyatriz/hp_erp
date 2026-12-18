<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the three dead Talent workflow tables: `talent_workflows`, `talent_workflow_stages`, `talent_workflow_approvers`.
 *
 * THE OWNER'S WORD, 15 Dec 2026 ("kadi nakh table": remove them), after the Stage B inventory found what they are: a catalogue nothing writes and nothing runs. Eight rows on
 * each host, all inserted by `TalentWorkflowsSeeder` (which nothing called and which is deleted with this); the Administration screen stopped reading them long ago and reads
 * the real approval chains (`g2g_platform_workflows`, `AdminWorkflowController`). The only readers left were three references in the AI catalogue, removed in the same change.
 * Measured before this was written, on both hosts: no foreign key, no view and no trigger touches them.
 *
 * A DROP cannot be undone by SQL, so the process (DB-RULES.md plus the owner's rule for deleting) is: the structure and every row are saved first
 * (`_evidence/db/talent_workflow_tables.php image`), the drop is rehearsed on scratch tables of the same shape on the oldest host (MariaDB 10.1), and the restore is tested on
 * dev (drop, restore, checksums identical) before db3. `down()` below recreates the STRUCTURE exactly as the original migration made it; the rows come back from the image.
 *
 * RUN ON BOTH DATABASES, ONE AT A TIME (DB-RULES.md):
 *   php artisan migrate --path=database/migrations/2027_01_16_120000_drop_dead_talent_workflow_tables.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_16_120000_drop_dead_talent_workflow_tables.php
 */
return new class extends Migration
{
    public function up(): void
    {
        // Children first, so the order is right on a host that ever gets a foreign key.
        Schema::dropIfExists('talent_workflow_approvers');
        Schema::dropIfExists('talent_workflow_stages');
        Schema::dropIfExists('talent_workflows');
    }

    /** The structure as `2026_07_30_111143_create_talent_workflows_tables` made it, empty. The rows come back from the image, never from here. */
    public function down(): void
    {
        if (! Schema::hasTable('talent_workflows')) {
            Schema::create('talent_workflows', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->index();

                $table->string('name', 191);
                $table->string('module', 50)->index();
                $table->string('status', 20)->default('Draft')->index();
                $table->string('version', 20)->default('1.0');
                $table->text('description')->nullable();

                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->unsignedBigInteger('deleted_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('talent_workflow_stages')) {
            Schema::create('talent_workflow_stages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('workflow_id')->index();
                $table->unsignedInteger('step');
                $table->string('label', 191);

                $table->timestamps();
            });
        }

        if (! Schema::hasTable('talent_workflow_approvers')) {
            Schema::create('talent_workflow_approvers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('workflow_id')->index();

                $table->string('role', 191);
                $table->string('title', 191)->nullable();
                $table->string('approval_type', 50)->default('Mandatory');
                $table->string('escalation', 50)->nullable();
                $table->unsignedInteger('sort_order')->default(0);

                $table->timestamps();
            });
        }
    }
};
