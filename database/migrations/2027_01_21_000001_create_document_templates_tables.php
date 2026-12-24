<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Design templates (Craft.js documents) for G2G — the same schema LMS K-12 uses
 * in `document_templates`, so the one designer and gallery code runs on both
 * products and each reads its own organisation's rows.
 *
 * `content` is the serialized Craft.js document (JSON string).
 * Purely additive: two new tables, nothing existing is altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_templates')) {
            Schema::create('document_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->string('name', 255);
                $table->string('category', 60)->default('general');
                $table->string('description', 500)->nullable();
                $table->longText('content');
                $table->unsignedInteger('version')->default(1);
                $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
                $table->string('syear', 20)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->index(['sub_institute_id', 'category'], 'doc_tpl_tenant_category_idx');
                $table->index(['sub_institute_id', 'status'], 'doc_tpl_tenant_status_idx');
            });
        }

        if (! Schema::hasTable('document_template_versions')) {
            Schema::create('document_template_versions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('document_template_id');
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->string('name', 255);
                $table->longText('content');
                $table->unsignedInteger('version');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->foreign('document_template_id', 'doc_tpl_version_template_fk')
                    ->references('id')->on('document_templates')->onDelete('cascade');
                $table->index(['document_template_id', 'version'], 'doc_tpl_version_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_template_versions');
        Schema::dropIfExists('document_templates');
    }
};
