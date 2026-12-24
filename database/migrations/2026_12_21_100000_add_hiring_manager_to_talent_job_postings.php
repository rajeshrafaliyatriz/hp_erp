<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The person a requisition's hire will report to, chosen ONCE, on the requisition.
 *
 * `talent_job_postings` had no manager at all (the offer form even said so in a comment: "talent_job_postings has no hiring-manager column"), so the reporting line was typed
 * again on the offer and, if HR forgot, a hired employee's profile said "Reports to: Not recorded". The id is a `tbluser.id` of the same organisation; the hire
 * (OfferAcceptanceService) copies it into `tbluser.reporting_manager_id` when the offer itself names nobody.
 *
 * Additive and nullable: every existing posting simply has no manager. No foreign key (the codebase keeps references by id and re-checks the tenant when it uses them).
 * Guarded with SHOW COLUMNS, not Schema::hasColumn(), which throws error 1054 on the live MariaDB 10.1 host.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::select("SHOW COLUMNS FROM `talent_job_postings` LIKE 'hiring_manager_id'")) {
            return;
        }

        Schema::table('talent_job_postings', function (Blueprint $table) {
            $table->unsignedBigInteger('hiring_manager_id')->nullable()->after('jobrole_id');
            $table->index('hiring_manager_id', 'tjp_hiring_manager_idx');
        });
    }

    public function down(): void
    {
        if (! DB::select("SHOW COLUMNS FROM `talent_job_postings` LIKE 'hiring_manager_id'")) {
            return;
        }

        Schema::table('talent_job_postings', function (Blueprint $table) {
            $table->dropIndex('tjp_hiring_manager_idx');
            $table->dropColumn('hiring_manager_id');
        });
    }
};
