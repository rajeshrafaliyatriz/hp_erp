<?php

namespace ColdReview;

use App\Http\Controllers\Api\Performance\PerformanceActivityController;
use App\Models\auth\tbluserModel;
use App\Support\RoleKey;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ColdPerfUploadTest extends TestCase
{
    private int $asha;
    private int $review;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_07_30_100000_create_performance_module_tables.php'))->up();
        Schema::create('tbluser', function ($t) {
            $t->increments('id'); $t->string('user_name')->nullable(); $t->string('first_name')->nullable(); $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable(); $t->unsignedInteger('is_admin')->default(0); $t->unsignedInteger('status')->default(1);
            $t->unsignedBigInteger('user_profile_id')->nullable(); $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) { $t->id(); $t->string('name')->nullable(); $t->string('role_key')->nullable(); });
        Schema::create('personal_access_tokens', function ($t) {
            $t->id(); $t->string('tokenable_type'); $t->unsignedBigInteger('tokenable_id'); $t->string('name'); $t->string('token', 64)->unique();
            $t->text('abilities')->nullable(); $t->timestamp('last_used_at')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        RoleKey::flushCache();
        DB::table('tbluserprofilemaster')->insert([['id' => 17, 'name' => 'Employee', 'role_key' => 'employee']]);
        $this->asha = (int) DB::table('tbluser')->insertGetId(['user_name' => 'asha', 'first_name' => 'Asha', 'last_name' => 'T', 'sub_institute_id' => 6, 'user_profile_id' => 17, 'status' => 1]);
        $cycle = DB::table('s_performance_cycles')->insertGetId(['sub_institute_id' => 6, 'name' => 'FY26', 'code' => 'FY26', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->review = (int) DB::table('s_performance_reviews')->insertGetId(['sub_institute_id' => 6, 'cycle_id' => $cycle, 'user_id' => $this->asha, 'stage' => 'self_review', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void { RoleKey::flushCache(); parent::tearDown(); }

    public function test_an_employee_can_put_a_php_file_on_the_public_disk(): void
    {
        Storage::fake('public');
        $request = Request::create('/api/x', 'POST', ['title' => 'My evidence'], [], ['file' => UploadedFile::fake()->createWithContent('evidence.php', '<?php echo "owned"; ?>')]);
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($this->asha)->createToken('t')->plainTextToken);

        $response = app(PerformanceActivityController::class)->storeAttachment($request, $this->review);
        $body = json_decode($response->getContent(), true);
        fwrite(STDERR, "\nUPLOAD status=" . $response->getStatusCode() . ' file_path=' . ($body['data']['file_path'] ?? json_encode($body)) . ' url=' . ($body['data']['url'] ?? '') . "\n");
        $this->assertSame(422, $response->getStatusCode(), 'an executable extension must be refused');
    }
}
