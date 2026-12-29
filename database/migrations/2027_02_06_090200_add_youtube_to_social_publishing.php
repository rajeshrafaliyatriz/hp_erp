<?php

use App\Support\ColumnExists;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * YouTube video posts: the title, the "made for kids" answer YouTube requires, and the address of an upload that is in progress.
 */
return new class extends Migration
{
    private const COLUMNS = ['g2g_social_posts' => ['title', 'made_for_kids'], 'g2g_social_post_targets' => ['upload_url']];

    public function up(): void
    {
        $add = [
            'title' => fn (Blueprint $t) => $t->string('title', 100)->nullable(),
            'made_for_kids' => fn (Blueprint $t) => $t->boolean('made_for_kids')->default(false),
            'upload_url' => fn (Blueprint $t) => $t->text('upload_url')->nullable(),
        ];
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasTable($table) && ! ColumnExists::has($table, $column)) {
                    Schema::table($table, function (Blueprint $t) use ($add, $column) {
                        $add[$column]($t);
                    });
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasTable($table) && ColumnExists::has($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
