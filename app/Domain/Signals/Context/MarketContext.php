<?php

namespace App\Domain\Signals\Context;

use App\Domain\Signals\Opportunities\ResearchRunScope;
use App\Domain\Signals\Products\ProductCatalog;
use App\Domain\Signals\Support\RegionInvalid;
use App\Domain\Signals\Support\RegionScope;

/**
 * The Market Context a signal belongs to, in the columns an opportunity already stores it in (the "scope"): organisation = the tenant, product
 * (null = All Products of the organisation), sub-product (offer), customer type (b2b | b2c | b2g) and region (null = All Regions).
 *
 * A context is VALID only with a recognised customer type. Everything else is checked against the tenant's own catalogue, so a product or offer of
 * another organisation is invalid. The three outcomes are kept apart and never silently replaced by a default:
 *   missing  nothing that names a context was sent             -> the signal is saved Unassigned
 *   invalid  something was sent but it does not validate       -> the signal is saved Unassigned, and the problems are reported
 *   valid    a usable context                                  -> its scope columns are stamped on the signal
 *
 * Pure: no writes. The stable reference (`idFor`) is a hash of tenant + product + offer + customer type + region, so the same context always has the
 * same id and a context of another tenant never shares it.
 */
final class MarketContext
{
    public const MODELS = ['b2b', 'b2c', 'b2g'];

    /** @param array{product_key: ?string, offer_id: ?string, customer_model: string, region_scope: ?string}|null $scope */
    private function __construct(
        public readonly string $status,
        public readonly ?array $scope,
        public readonly array $problems,
    ) {
    }

    public function valid(): bool
    {
        return $this->status === 'valid';
    }

    /** The scope the importer stamps on a signal (the `scope` meta), or null when Unassigned. */
    public function scope(): ?array
    {
        return $this->scope;
    }

    public static function missing(): self
    {
        return new self('missing', null, []);
    }

    /**
     * @param  mixed  $input  {product?, offer_id?, customer_model|icp_type, regions?} or null. `product` of null / '' / 'all' = All Products.
     */
    public static function fromInput(int $tenantId, mixed $input): self
    {
        if (! is_array($input) || $input === [] || ! self::namesAContext($input)) {
            return self::missing();
        }

        $problems = [];
        $model = $input['customer_model'] ?? ($input['icp_type'] ?? null);
        $model = is_string($model) ? strtolower(trim($model)) : null;
        if ($model === null || ! in_array($model, self::MODELS, true)) {
            $problems[] = 'customer_model: choose B2B, B2C or B2G';
        }

        $productKey = null;
        $given = $input['product'] ?? ($input['product_key'] ?? null);
        if (is_string($given) && trim($given) !== '' && strtolower(trim($given)) !== 'all') {
            $productKey = ProductCatalog::normalise($given, $tenantId);
            if ($productKey === null) {
                $problems[] = 'product: not a product of this organisation';
            }
        }

        $offerId = null;
        $offer = $input['offer_id'] ?? null;
        if (is_string($offer) && trim($offer) !== '') {
            if ($productKey === null) {
                $problems[] = 'offer_id: a sub-product needs one of this organisation\'s products';
            } else {
                $found = (new ProductCatalog())->subProduct($tenantId, $productKey, trim($offer), $model ?? 'b2b');
                if ($found['offer'] === null) {
                    $problems[] = 'offer_id: not one of this product\'s sub-products';
                } else {
                    $offerId = (string) $found['offer']->offer_id;
                }
            }
        }

        $regionJson = null;
        try {
            $region = RegionScope::fromInput($input['regions'] ?? ($input['region'] ?? null));
            $regionJson = ResearchRunScope::regionJson($region?->selections());
        } catch (RegionInvalid $e) {
            foreach ($e->problems as $p) {
                $problems[] = (string) $p;
            }
        }

        if ($problems !== []) {
            return new self('invalid', null, $problems);
        }

        return new self('valid', [
            'product_key' => $productKey, 'offer_id' => $offerId, 'customer_model' => (string) $model, 'region_scope' => $regionJson,
        ], []);
    }

    /** Does the input say anything at all about a context? (An empty / all-null object is "missing", not "invalid".) */
    private static function namesAContext(array $input): bool
    {
        foreach (['product', 'product_key', 'offer_id', 'customer_model', 'icp_type', 'regions', 'region'] as $k) {
            $v = $input[$k] ?? null;
            if ($v !== null && $v !== '' && $v !== []) {
                return true;
            }
        }

        return false;
    }

    /** The stable reference of a stored scope. Null when the scope is not a context (no customer type). */
    public static function idFor(int $tenantId, ?string $productKey, ?string $offerId, ?string $customerModel, ?string $regionJson): ?string
    {
        if ($customerModel === null || $customerModel === '') {
            return null;
        }

        return substr(hash('sha256', implode('|', [$tenantId, $productKey ?? '*', $offerId ?? '*', $customerModel, $regionJson ?? '*'])), 0, 32);
    }
}
