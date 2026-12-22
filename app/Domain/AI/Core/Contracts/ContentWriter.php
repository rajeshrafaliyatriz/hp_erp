<?php

namespace App\Domain\AI\Core\Contracts;

/**
 * How one product turns a pending item (from its ContentSource) into saved content.
 *
 * K-12 does not use this: its topic flow is the original code and its pack returns no writer. A product whose items are
 * not standard/chapter/topic (G2G: a competency) supplies a writer that builds the content and saves it into that
 * product's own tables, so the shared content agent never learns the product's keys, tables or wording.
 *
 * The result keeps the shape the content agent has always returned, so callers and screens do not change:
 * `status` (completed|failed), `action` (generated_content|verified_existing|none), `content_id`, `message`, and
 * any extra keys the product wants to show.
 */
interface ContentWriter
{
    /**
     * @param  array<string,mixed>  $item  one row returned by this product's ContentSource::pending()
     * @return array<string,mixed>
     */
    public function process(int $tenantId, array $item, bool $forceRecreate = false): array;
}
