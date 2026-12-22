<?php

namespace App\Domain\AI\Core\Contracts;

/**
 * Everything one product (K-12, G2G, Enterprise Brain...) plugs into the shared engine. The engine never names a
 * product's tables, prompts or screens; it asks the product's pack.
 *
 * A pack only describes and supplies. It holds no data of its own and writes nothing: whatever it returns is read from
 * the product's real tables when called. Add a method here only when a second product needs it.
 */
interface ProductPack
{
    /** The product key written on agents and runs, e.g. `k12`, `g2g`. */
    public function key(): string;

    /** A short name a person can read, shown on the engine screen. */
    public function label(): string;

    /** Where this product's content agent finds the work to do, or null when the product has no content agent yet. */
    public function contentSource(): ?ContentSource;

    /**
     * How this product saves content for an item its source returned, or null to use the content agent's own flow
     * (K-12's). A product whose items are not standard/chapter/topic supplies a writer here.
     */
    public function contentWriter(): ?ContentWriter;
}
