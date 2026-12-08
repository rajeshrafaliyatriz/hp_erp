<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * The event store (`g2g_event`) on the in-memory test database.
 *
 * Since the knowledge-graph sync (merged from main, 7 Dec 2026) the competency controllers record graph events after a write, so a test world that drives a REAL controller needs this table
 * even when the test is not about events. Same columns and unique key as the real table (the shape the other event tests already use).
 */
trait CreatesEventStore
{
    protected function createEventStoreTable(): void
    {
        if (Schema::hasTable('g2g_event')) {
            return;
        }

        Schema::create('g2g_event', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_uuid');
            $t->string('type');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('acting_for_id')->nullable();
            $t->text('payload');
            $t->text('metadata')->nullable();
            $t->string('correlation_id')->nullable();
            $t->string('causation_id')->nullable();
            $t->string('idempotency_key')->nullable();
            $t->string('occurred_at');
            $t->string('recorded_at');
            $t->unique(['sub_institute_id', 'idempotency_key'], 'uq_event_idem');
        });
    }
}
