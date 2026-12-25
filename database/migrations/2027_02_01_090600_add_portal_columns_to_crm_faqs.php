<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer Portal, 7 of 8 (docs/customer-portal/CONTRACT.md): the existing FAQ serves customers too, but only rows somebody ticks
 * (portal_visible = 0 for everything already there). `product_master_id` scopes a question to a product (crm_faqs.product_id
 * points at the retired crm_products). Additive: two nullable or defaulted columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('crm_faqs') || Schema::hasColumn('crm_faqs', 'portal_visible')) {
            return;
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE `crm_faqs`
                    ADD COLUMN `product_master_id` BIGINT UNSIGNED NULL DEFAULT NULL,
                    ADD COLUMN `portal_visible` TINYINT(1) NOT NULL DEFAULT 0,
                    ADD KEY `crm_faqs_portal_idx` (`sub_institute_id`, `portal_visible`)'
            );

            return;
        }

        Schema::table('crm_faqs', function (Blueprint $table) {
            $table->unsignedBigInteger('product_master_id')->nullable();
            $table->boolean('portal_visible')->default(0);
            $table->index(['sub_institute_id', 'portal_visible'], 'crm_faqs_portal_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('crm_faqs') && Schema::hasColumn('crm_faqs', 'portal_visible')) {
            Schema::table('crm_faqs', function (Blueprint $table) {
                $table->dropIndex('crm_faqs_portal_idx');
                $table->dropColumn(['product_master_id', 'portal_visible']);
            });
        }
    }
};
