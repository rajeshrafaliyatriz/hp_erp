<?php

namespace App\Domain\AI\Core;

use App\Domain\AI\Core\Contracts\ProductPack;
use Illuminate\Contracts\Container\Container;

/**
 * Finds the product packs the shared engine serves. The list is `ai.orchestration.packs` (product key => pack class),
 * so a product joins the engine by adding one config line, and a product with no line is simply not served.
 *
 * Packs are built lazily, one at a time, and only the requested one: asking for G2G never loads K-12's pack.
 */
final class ProductPackRegistry
{
    public function __construct(private readonly Container $container)
    {
    }

    /** The pack for a product key, or null when that product is not registered with the engine. */
    public function forProduct(?string $product): ?ProductPack
    {
        $product = $product !== null ? trim($product) : '';
        if ($product === '') {
            return null;
        }

        $class = $this->classes()[$product] ?? null;
        if (! is_string($class) || ! class_exists($class)) {
            return null;
        }

        $pack = $this->container->make($class);

        return $pack instanceof ProductPack ? $pack : null;
    }

    /** The pack of the product this deployment serves (see ProductContext). */
    public function active(): ?ProductPack
    {
        return $this->forProduct(ProductContext::current()->product);
    }

    /** Product keys registered with the engine, for listings. */
    public function keys(): array
    {
        return array_keys($this->classes());
    }

    /** @return array<string, class-string> */
    private function classes(): array
    {
        $packs = config('ai.orchestration.packs', []);

        return is_array($packs) ? $packs : [];
    }
}
