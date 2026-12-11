<?php

namespace Tests\Unit;

use App\Support\ApiFailure;
use Tests\TestCase;

class ApiFailureTest extends TestCase
{
    public function test_unexpected_database_details_are_not_in_the_json_response(): void
    {
        config(['app.debug' => false]);

        $response = ApiFailure::response(
            new \RuntimeException('SQLSTATE[HY000] host=192.168.0.2 select * from secret_table'),
            'Failed to load the course',
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame([
            'status' => false,
            'message' => 'Failed to load the course',
        ], $response->getData(true));

        $this->assertStringNotContainsString('192.168.0.2', (string) $response->getContent());
        $this->assertStringNotContainsString('secret_table', (string) $response->getContent());
    }
}
