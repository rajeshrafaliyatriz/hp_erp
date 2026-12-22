<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unified Market Signals: what a signal's SOURCE is, stored as data instead of being inferred from three nullable columns, and the audit of a
 * person classifying an Unassigned signal.
 *
 *   source_type        web_search | llm | connector | ingestion | manual | import
 *   source_provider    tavily | brave | claude | gpt | deepseek | gemini | linkedin | youtube | facebook | instagram | web_page | website | document | user | csv | api
 *   source_ref         the original reference (research run, AI delivery, ingestion source, ...) as "<kind>:<id>"
 *   context_classified_by / _at   who assigned a Market Context to a signal that had none, and when
 *   possible_duplicate_of         another signal of the same organisation that looks alike but was NOT merged (shown for review)
 *
 * The Market Context itself is NOT new: it is the existing scope on the row (product_key, offer_id, customer_model, region_scope). A row with no
 * customer_model is Unassigned.
 *
 * Additive and nullable. Existing rows are NOT backfilled: a NULL source_type means "saved before the source was recorded" and the list falls back
 * to the rule it used before (research_run_id / ingestion_source_id / import_source). Nothing is guessed, deleted or rewritten.
 */
return new class extends Migration
{
    private const TABLE = 'g2g_company_opportunities';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        $added = false;
        foreach ([
            'source_type' => fn (Blueprint $t) => $t->string('source_type', 24)->nullable(),
            'source_provider' => fn (Blueprint $t) => $t->string('source_provider', 40)->nullable(),
            'source_ref' => fn (Blueprint $t) => $t->string('source_ref', 191)->nullable(),
            'context_classified_by' => fn (Blueprint $t) => $t->unsignedBigInteger('context_classified_by')->nullable(),
            'context_classified_at' => fn (Blueprint $t) => $t->timestamp('context_classified_at')->nullable(),
            'possible_duplicate_of' => fn (Blueprint $t) => $t->unsignedBigInteger('possible_duplicate_of')->nullable(),
        ] as $column => $define) {
            if (! ColumnExists::has(self::TABLE, $column)) {
                Schema::table(self::TABLE, fn (Blueprint $t) => $define($t));
                $added = true;
            }
        }
        if ($added) {
            Schema::table(self::TABLE, function (Blueprint $t) {
                $t->index(['sub_institute_id', 'source_type', 'source_provider'], 'g2g_opp_source_idx');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }
        if (ColumnExists::has(self::TABLE, 'source_type')) {
            Schema::table(self::TABLE, fn (Blueprint $t) => $t->dropIndex('g2g_opp_source_idx'));
        }
        foreach (['source_type', 'source_provider', 'source_ref', 'context_classified_by', 'context_classified_at', 'possible_duplicate_of'] as $column) {
            if (ColumnExists::has(self::TABLE, $column)) {
                Schema::table(self::TABLE, fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
