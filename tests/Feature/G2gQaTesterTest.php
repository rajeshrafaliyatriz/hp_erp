<?php

namespace Tests\Feature;

use App\Domain\AI\ModuleAutomation\G2gQaTester;
use App\Services\Ai\AiRequestScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The QA tester on made-up routes. In-memory sqlite and a temp folder only; no real screen, ticket or token is touched. */
class G2gQaTesterTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', (string) DB::connection()->getDatabaseName(), 'Refusing to run: not the in-memory test database.');
        $this->root = sys_get_temp_dir() . '/g2g_qa_' . bin2hex(random_bytes(4));
        Schema::create('qa_probe', fn ($t) => $t->increments('id'));
        Route::get('api/qademo/broken', [QaDemoController::class, 'broken']);
        Route::get('api/qademo/writes', [QaDemoController::class, 'writes']);
        Route::get('api/qademo/forbidden', [QaDemoController::class, 'forbidden']);
        Route::get('api/qademo/export', [QaDemoController::class, 'broken']);
        Route::get('api/qademo/ok-too', [QaDemoController::class, 'writes']);
        Route::get('api/qademo/{id}', [QaDemoController::class, 'broken']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*/*') ?: [] as $f) {
            unlink($f);
        }
        array_map('rmdir', glob($this->root . '/*') ?: []);
        @rmdir($this->root);
        parent::tearDown();
    }

    public function test_it_reports_only_real_failures_and_leaves_no_row_behind(): void
    {
        $tester = new G2gQaTester($this->root);
        $scope = new AiRequestScope(5, 'admin', 1, [1], null, null, true, false);
        $caller = Request::create('/x', 'POST');
        $caller->headers->set('Authorization', 'Bearer test-token');
        $this->app->instance('request', $caller);

        $r = $tester->run('qademo', $scope, $caller);

        $this->assertSame(4, $r['tested'], 'the export and the {id} route are never opened');
        $this->assertSame(['api/qademo/broken'], array_column($r['bugs'], 'uri'));
        $this->assertSame(500, $r['bugs'][0]['status']);
        $this->assertStringContainsString('kaboom', $r['bugs'][0]['detail']);
        $this->assertSame(2, $r['passed']);
        $this->assertSame(['api/qademo/forbidden'], array_column($r['not_tested'], 'uri'));
        $this->assertSame(0, DB::table('qa_probe')->count(), 'what a screen wrote during a test is rolled back');
        $this->assertSame($caller, app('request'), 'the caller\'s own request is put back');
        $this->assertSame($r['bugs'], $tester->find(1, $r['id'])['bugs']);
        $this->assertNull($tester->find(2, $r['id']), 'another organisation cannot read it');
    }

    public function test_requirement_detection(): void
    {
        $this->assertTrue(G2gQaTester::isRequirement('Create an AI QA tester agent that acts as an employee to test and report any bugs or issues to the development team.'));
        $this->assertTrue(G2gQaTester::isRequirement('test the application and find bugs'));
        $this->assertFalse(G2gQaTester::isRequirement('Create a course for QA testers'));
        $this->assertFalse(G2gQaTester::isRequirement('Show pending leave requests by status'));
        $this->assertFalse(G2gQaTester::isRequirement('Which employees have the Software Tester jobrole?'));

        $routes = ['api/employee/list', 'api/leave/list'];
        $this->assertSame('', G2gQaTester::namedModule('Create a QA agent that acts as an employee to test the application', $routes));
        $this->assertSame('leave', G2gQaTester::namedModule('test the leave module and report bugs', $routes));
        $this->assertSame('employee', G2gQaTester::namedModule('find bugs in the employee screens', $routes));
    }
}

class QaDemoController
{
    public function broken(): void
    {
        throw new \RuntimeException('kaboom');
    }

    public function writes()
    {
        DB::table('qa_probe')->insert(['id' => random_int(1, 999999)]);

        return response()->json(['status' => 1]);
    }

    public function forbidden()
    {
        return response()->json(['message' => 'No access'], 403);
    }
}
