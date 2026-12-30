<?php

namespace Tests\Feature;

use App\Http\Controllers\CkeditorFileUploadController;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * S1 (30 Dec 2026): the editor's image upload used to take ANY file from an anonymous caller into a public folder, under the client's own file name (a `.php` file arrived runnable).
 * Now: only a signed-in session reaches it (routes/web.php), only a real image by extension AND content is kept, and the name is made here.
 */
class CkeditorUploadTest extends TestCase
{
    private string $publicDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->publicDir = sys_get_temp_dir() . '/ckpub-' . bin2hex(random_bytes(4));
        mkdir($this->publicDir, 0777, true);
        $this->app->usePublicPath($this->publicDir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->publicDir . '/lms_editor_upload/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->publicDir . '/lms_editor_upload');
        @rmdir($this->publicDir);
        parent::tearDown();
    }

    /** @return list<string> the files that reached the public folder */
    private function stored(): array
    {
        return array_map('basename', glob($this->publicDir . '/lms_editor_upload/*') ?: []);
    }

    private function upload(UploadedFile $file): string
    {
        $request = Request::create('/ckeditor', 'POST', ['CKEditorFuncNum' => '7; alert(1)']);
        $request->files->set('upload', $file);

        return (new CkeditorFileUploadController())->store($request);
    }

    public function test_both_editor_routes_need_a_signed_in_session(): void
    {
        foreach (['ckeditor.create', 'uploadimage'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth', $middleware, "{$name} is behind auth");
            $this->assertContains('session', $middleware, "{$name} is behind the session check");
        }
    }

    public function test_a_signed_out_call_never_reaches_the_upload(): void
    {
        $response = $this->post('/ckeditor', ['upload' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json']);

        $this->assertContains($response->getStatusCode(), [401, 302, 403], 'refused, not served');
        $this->assertSame([], $this->stored());
    }

    public function test_a_php_file_and_a_disguised_one_are_refused_and_nothing_is_kept(): void
    {
        $script = UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;');
        $disguised = UploadedFile::fake()->createWithContent('photo.png', '<?php echo 1;');   // an image name, not an image
        $html = UploadedFile::fake()->createWithContent('page.html', '<script>alert(1)</script>');

        foreach ([$script, $disguised, $html] as $file) {
            $answer = $this->upload($file);
            $this->assertStringContainsString('Only image files', $answer, $file->getClientOriginalName());
        }
        $this->assertSame([], $this->stored());
    }

    public function test_a_real_image_is_kept_under_a_safe_generated_name_and_the_answer_is_safe_to_embed(): void
    {
        $answer = $this->upload(UploadedFile::fake()->image('my photo (1).PNG', 20, 20));

        $stored = $this->stored();
        $this->assertCount(1, $stored);
        $this->assertMatchesRegularExpression('/^\d{4}[A-Za-z0-9_-]+\.png$/', $stored[0], 'no spaces, brackets or dots in the name; a lower-case extension');
        $this->assertStringContainsString('callFunction(7,', $answer, 'the function number is a number, whatever was sent');
        $this->assertStringNotContainsString('alert(1)', $answer);
        $this->assertStringContainsString(json_encode(url('lms_editor_upload/' . $stored[0])), $answer);
    }
}
