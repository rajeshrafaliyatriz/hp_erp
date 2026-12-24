<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an imported customer list was filed under: the product, sub-product and ICP chosen on the Outreach screen when the file was imported. A company that signals found gets
 * these from its signals; an imported company has none, so this row says it for them. One row per company. MariaDB 10.1-safe: no JSON, no foreign keys, short indexed strings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('g2g_company_scope')) {
            return;
        }
        Schema::create('g2g_company_scope', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('product_master_id')->nullable();
            $table->string('sub_product_value', 100)->nullable();   // a sub-product master id, or "offer:<code>"
            $table->string('customer_model', 30)->nullable();       // b2b, b2c or b2g
            $table->string('source', 30)->default('import');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['sub_institute_id', 'company_id'], 'g2g_company_scope_tenant_company_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_company_scope');
    }
};
