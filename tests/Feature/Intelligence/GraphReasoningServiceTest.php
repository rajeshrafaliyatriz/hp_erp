<?php

namespace Tests\Feature\Intelligence;

use App\Domain\GraphReason\GraphReasoningService;
use App\Domain\Intelligence\Access\IntelligenceDenied;
use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * GraphReasoningService's own authorization checks, exercised directly rather
 * than through HTTP — AiAuth/AiContextHydrator already refuse an inactive or
 * tenant-less caller before this class is ever reached on the one HTTP route
 * that calls it today (see GraphIntelligenceEndpointsTest's own note), so this
 * is the only place that actually proves GraphReasoningService::callerFor()'s
 * defense-in-depth checks work, independent of whatever is in front of it.
 */
class GraphReasoningServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('client_id')->nullable();
            $t->integer('is_admin')->default(0);
            $t->integer('status')->default(1);
            $t->string('terminated_date')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
    }

    private function scopeFor(int $userId, int $institute = 51): AiRequestScope
    {
        return new AiRequestScope($userId, 'staff', $institute, [$institute], null, null, false, false);
    }

    public function test_reason_is_refused_for_a_user_row_that_does_not_exist(): void
    {
        $this->expectException(IntelligenceDenied::class);

        app(GraphReasoningService::class)->reason([], $this->scopeFor(999999));
    }

    public function test_reason_is_refused_for_an_inactive_employee(): void
    {
        $id = DB::table('tbluser')->insertGetId(['sub_institute_id' => 51, 'status' => 0]);

        $this->expectException(IntelligenceDenied::class);

        app(GraphReasoningService::class)->reason([], $this->scopeFor($id));
    }

    public function test_reason_is_refused_for_a_terminated_employee(): void
    {
        $id = DB::table('tbluser')->insertGetId(['sub_institute_id' => 51, 'status' => 1, 'terminated_date' => '2026-01-01']);

        $this->expectException(IntelligenceDenied::class);

        app(GraphReasoningService::class)->reason([], $this->scopeFor($id));
    }

    public function test_reason_runs_for_an_active_employee_and_returns_the_shared_contract_shape(): void
    {
        $id = DB::table('tbluser')->insertGetId(['sub_institute_id' => 51, 'status' => 1]);

        $result = app(GraphReasoningService::class)->reason([], $this->scopeFor($id));

        $this->assertArrayHasKey('findings', $result);
        $this->assertArrayHasKey('restricted', $result);
        $this->assertArrayHasKey('reason', $result);
        $this->assertFalse($result['restricted']);
        $this->assertNull($result['reason']);
        $this->assertIsArray($result['findings']);
    }
}
