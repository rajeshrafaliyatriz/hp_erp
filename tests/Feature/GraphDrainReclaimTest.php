<?php

namespace Tests\Feature;

use App\Services\Graph\G2gGraphProjector;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/** Rows a dead drain left "processing" are taken again; rows another run is working on are not. In-memory, no Neo4j. */
class GraphDrainReclaimTest extends TestCase
{
    public function test_abandoned_rows_are_returned_and_fresh_ones_left_alone(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('g2g_graph_outbox', function (Blueprint $t) {
            $t->increments('id');
            foreach (['source_table', 'operation', 'status'] as $c) {
                $t->string($c);
            }
            $t->integer('record_id');
            $t->integer('sub_institute_id')->nullable();
            $t->integer('attempts')->default(0);
            $t->timestamp('next_retry_at')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->text('last_error')->nullable();
        });
        $row = fn (int $id, int $attempts, $taken) => ['id' => $id, 'source_table' => 't', 'operation' => 'UPDATE', 'status' => 'processing', 'record_id' => $id, 'attempts' => $attempts, 'next_retry_at' => $taken];
        DB::table('g2g_graph_outbox')->insert([$row(1, 0, null), $row(2, 0, now()->subHour()), $row(3, 0, now()), $row(4, 4, null)]);

        $projector = Mockery::mock(G2gGraphProjector::class);
        $projector->shouldReceive('syncRecord')->twice();
        $this->app->instance(G2gGraphProjector::class, $projector);

        Artisan::call('g2g:graph-drain');

        $this->assertSame(
            [1 => 'done', 2 => 'done', 3 => 'processing', 4 => 'dead_letter'],
            DB::table('g2g_graph_outbox')->orderBy('id')->pluck('status', 'id')->all(),
        );
    }
}
