<?php

namespace Tests\Unit\MasterSetup;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The hub rows of Master Setup (`config/master_setup.php` `hubs`): things that already have a good editor of their own. Master Setup lists them and opens that editor; it never copies their data.
 * A row is whole by construction, so what is checked is its shape and that it points at a real front-end path.
 */
class HubRowsTest extends TestCase
{
    /** @return array<string, array{0: array<string, string>}> */
    public static function rows(): array
    {
        $rows = [];
        foreach ((array) require dirname(__DIR__, 3) . '/config/master_setup.php' as $name => $value) {
            if ($name === 'hubs') {
                foreach ($value as $row) {
                    $rows[$row['key']] = [$row];
                }
            }
        }

        return $rows;
    }

    #[DataProvider('rows')]
    public function test_every_hub_row_has_its_five_parts_and_a_path_inside_the_product(array $row): void
    {
        foreach (['key', 'module', 'title', 'purpose', 'href'] as $part) {
            $this->assertIsString($row[$part] ?? null, $part);
            $this->assertNotSame('', trim($row[$part]), $part);
        }
        $this->assertStringStartsWith('/', $row['href'], 'a path of this product, never another site');
        $this->assertStringStartsNotWith('//', $row['href']);
        $this->assertSame($row['module'], explode('.', $row['key'])[0], 'the key starts with its module');
    }

    public function test_the_support_response_times_row_opens_the_sla_tab_of_the_sales_and_marketing_field_settings(): void
    {
        $rows = self::rows();

        $this->assertArrayHasKey('crm.support_times', $rows);
        $this->assertSame('/platform-services/fields-configuration?module=crm&tab=sla-policies', $rows['crm.support_times'][0]['href']);
        $this->assertCount(count($rows), array_unique(array_keys($rows)), 'one row for each key');
    }
}
