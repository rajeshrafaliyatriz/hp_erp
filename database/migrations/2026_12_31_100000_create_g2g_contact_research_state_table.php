<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Durable state of the contact lookup, so a cache flush, an array/file cache store or a restart can never cause a repeat paid search.
 * One small table, four kinds of row (unique per kind + tenant + scope):
 *   kind 'recheck' scope = company id      : the "already searched" marker (marked_at + payload {at, outcome}); honoured for recheck_days
 *   kind 'attempt' scope = company id      : what the last lookup did (payload JSON), shown on the screen
 *   kind 'budget'  scope = Y-m-d (signals timezone): searches reserved/spent that day; sub_institute_id 0 = the global (provider-wide) counter
 *   kind 'claim'   scope = company id      : an in-flight lookup (marked_at = expiry), a lock that works on any cache store
 * ADDITIVE and idempotent; no foreign keys, no JSON column (MariaDB 10.1). The code falls back to the cache when this table does not exist.
 *
 * RUN ONLY AFTER THE OWNER'S GO, WITH A VERIFIED BACKUP:
 *   php artisan migrate --path=database/migrations/2026_12_31_100000_create_g2g_contact_research_state_table.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('g2g_contact_research_state')) {
            return;
        }
        Schema::create('g2g_contact_research_state', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sub_institute_id')->default(0);
            $table->string('kind', 16);
            $table->string('scope_key', 64);
            $table->unsignedInteger('used')->default(0);
            $table->text('payload')->nullable();
            $table->dateTime('marked_at')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'sub_institute_id', 'scope_key'], 'g2g_crs_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_contact_research_state');
    }
};
