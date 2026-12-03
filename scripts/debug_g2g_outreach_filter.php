<?php

use App\Domain\Signals\Outreach\OutreachDirectory;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$filters = [
    'search' => '', 'reach' => 'all', 'source' => 'all', 'mine' => false, 'company_id' => null,
    'product' => '3', 'sub_product' => null, 'icp' => 'b2b', 'region' => null,
    'zone' => null, 'state' => null, 'city' => null, 'geo_facets' => true,
    'region_country' => 'india', 'region_state' => 'gujarat', 'region_city' => 'ahmedabad',
    'sort' => 'name', 'dir' => 'asc', 'page' => 1, 'per_page' => 200,
];

$variants = [
    'no_filters' => [],
    'product_and_icp' => ['product' => '3', 'icp' => 'b2b'],
    'place_only' => ['region_country' => 'india', 'region_state' => 'gujarat', 'region_city' => 'ahmedabad'],
    'all_filters' => [],
];

foreach ($variants as $label => $overrides) {
    $current = $label === 'all_filters'
        ? $filters
        : array_replace($filters, [
            'product' => null, 'icp' => null,
            'region_country' => null, 'region_state' => null, 'region_city' => null,
        ], $overrides);
    $result = app(OutreachDirectory::class)->companies(6, 28, $current);
    echo json_encode([
        'variant' => $label,
        'summary' => $result['summary'] ?? null,
        'company_count' => count($result['data'] ?? []),
        'includes_adroit_hr_services' => in_array('ADROIT HR Services', array_column($result['data'] ?? [], 'name'), true),
        'companies' => array_map(fn ($row) => array_intersect_key($row, array_flip(['id', 'name', 'signals_count', 'place', 'state_id', 'city_id'])), array_slice($result['data'] ?? [], 0, 5)),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}
