<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Monthly, scalar capability-score snapshots; no JSON or MariaDB-new syntax. */
return new class extends Migration
{
    public function up(): void
    {
        if (!$this->tableExists('competency_capability_score_snapshots')) {
            Schema::create('competency_capability_score_snapshots', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->unsignedBigInteger('user_id')->index();
                $table->date('snapshot_month');
                $table->decimal('score', 6, 2)->nullable();
                $table->dateTime('measured_at')->nullable();
                $table->timestamps();
                $table->unique(['sub_institute_id', 'user_id', 'snapshot_month'], 'uq_capability_score_month');
            });
        }
        if (!$this->tableExists('competency_capability_score_items')) {
            Schema::create('competency_capability_score_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('snapshot_id')->index();
                $table->unsignedBigInteger('sub_institute_id')->index();
                $table->unsignedBigInteger('competency_id')->index();
                $table->unsignedTinyInteger('required_level');
                $table->decimal('measured_level', 6, 2)->nullable();
                $table->decimal('attainment', 6, 4)->default(0);
                $table->decimal('confidence_factor', 4, 2)->default(1);
                $table->decimal('weight', 8, 2)->default(1);
                $table->string('state', 30)->nullable();
                $table->timestamps();
                $table->unique(['snapshot_id', 'competency_id'], 'uq_capability_score_item');
            });
        }
    }

    public function down(): void
    {
        if ($this->tableExists('competency_capability_score_items')) Schema::drop('competency_capability_score_items');
        if ($this->tableExists('competency_capability_score_snapshots')) Schema::drop('competency_capability_score_snapshots');
    }

    private function tableExists(string $table): bool
    {
        if (DB::connection()->getDriverName() === 'sqlite') return Schema::hasTable($table);
        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
