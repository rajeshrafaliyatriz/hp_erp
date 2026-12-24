<?php

namespace App\Domain\AI\Core\Contracts;

/**
 * Where a content agent finds the work it has to do: the items that still lack content, read from the product's own
 * real tables for one tenant. The agent never names a table; each product supplies its own source.
 *
 * Items are plain rows whose keys the same product's content builder understands (K-12: topic, chapter, subject and
 * standard ids and names). An empty list means there is nothing to do; a source never invents an item.
 */
interface ContentSource
{
    /**
     * @return list<array<string,mixed>> at most $limit items that still need content
     */
    public function pending(int $tenantId, int $limit): array;

    /** How many items still need content, for the progress shown to the user. */
    public function countPending(int $tenantId): int;
}
