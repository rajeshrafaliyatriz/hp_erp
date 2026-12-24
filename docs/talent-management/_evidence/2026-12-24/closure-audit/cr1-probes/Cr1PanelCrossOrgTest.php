<?php

namespace Cr1Probes;

use App\Http\Controllers\talent\interview_panel\talent_interviewpanelController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * CR1-4: PUT /interview-panel/update/{id} and DELETE /interview-panel/delete/{id} find the panel by id only: HR of organisation 6 changes and deletes
 * a panel of organisation 7. (Pre-existing; seen by BE-2 and left; BE-2's new audit declaration does not close it.)
 *
 * Run: php vendor/phpunit/phpunit/phpunit -c phpunit.xml <this file> --no-coverage      (from D:\dev\push-review-be)
 */
class Cr1PanelCrossOrgTest extends TestCase
{
    use BuildsClosureBe1World;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
        Schema::dropIfExists('talent_interview_panel');
        Schema::create('talent_interview_panel', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('panel_name')->nullable();
            $t->string('target_positions')->nullable();
            $t->text('description')->nullable();
            $t->text('available_interviewers')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    private function panelOf(int $tenant, string $name): int
    {
        return (int) DB::table('talent_interview_panel')->insertGetId([
            'sub_institute_id' => $tenant, 'panel_name' => $name, 'target_positions' => '1', 'description' => 'private notes', 'available_interviewers' => '[1]', 'status' => 'available',
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
    }

    public function test_hr_of_organisation_six_changes_the_panel_of_organisation_seven(): void
    {
        $theirs = $this->panelOf(self::OTHER_ORG, 'Their panel');

        $request = Request::create('/api/interview-panel/update/' . $theirs, 'PUT', [
            'type' => 'API', 'token' => $this->otToken($this->hr), 'panel_name' => 'Renamed by a stranger', 'status' => 'inactive',
        ]);
        $request->headers->set('Accept', 'application/json');
        $response = app(talent_interviewpanelController::class)->update($request, $theirs);

        fwrite(STDERR, "\n[CR1-4 update] HTTP " . $response->getStatusCode() . ' -> row now: ' . json_encode(DB::table('talent_interview_panel')->where('id', $theirs)->first(['sub_institute_id', 'panel_name', 'status'])) . "\n");
        $this->assertSame(404, $response->getStatusCode(), 'a panel of another organisation must be not found');
    }

    public function test_hr_of_organisation_six_deletes_the_panel_of_organisation_seven(): void
    {
        $theirs = $this->panelOf(self::OTHER_ORG, 'Their panel');

        $request = Request::create('/api/interview-panel/delete/' . $theirs, 'DELETE', ['type' => 'API', 'token' => $this->otToken($this->hr)]);
        $request->headers->set('Accept', 'application/json');
        $response = app(talent_interviewpanelController::class)->destroy($request, $theirs);

        fwrite(STDERR, "\n[CR1-4 delete] HTTP " . $response->getStatusCode() . ' -> row now: ' . json_encode(DB::table('talent_interview_panel')->where('id', $theirs)->first(['sub_institute_id', 'panel_name', 'deleted_at', 'deleted_by'])) . "\n");
        $this->assertSame(404, $response->getStatusCode(), 'a panel of another organisation must be not found');
    }
}
