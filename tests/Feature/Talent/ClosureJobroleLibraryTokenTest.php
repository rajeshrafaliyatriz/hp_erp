<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\libraries\jobroleLibraryController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE JOB-ROLE LIBRARY ACCEPTS THE TOKEN IN THE AUTHORIZATION HEADER AS WELL (closure run of 24 Dec 2026, found by the lead's real-route check).
 *
 * The job posting form asks `GET /jobrole_library/create?type=API&...&formType=skills` for the skills of the chosen role, with the token in the address. An address is written into
 * server logs, so the front end track FE-1 moved the token to the Authorization header, and the real route answered `401 Token not provided`: `create()` read the token from the request
 * INPUT only, although the middleware in front of it (authMiddleware) takes either. The front end change was taken back (the skills would have vanished), and the controller now takes
 * either too, so the move to the header can follow in the next release without a window in which it breaks.
 *
 * The controller is called as the route calls it, with a real Sanctum token on in-memory sqlite. The organisation type is left out on purpose: a 400 about it proves the caller got past
 * the token check without needing the skill tables.
 */
class ClosureJobroleLibraryTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->string('tokenable_type');
            $t->unsignedBigInteger('tokenable_id');
            $t->string('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->increments('id');
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->unsignedInteger('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('tbluser')->insert(['id' => 1, 'user_name' => 'hema', 'sub_institute_id' => 6, 'status' => 1]);
    }

    private function token(): string
    {
        return tbluserModel::findOrFail(1)->createToken('test')->plainTextToken;
    }

    /** @param array<string,mixed> $input */
    private function ask(array $input, ?string $bearer = null): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/jobrole_library/create', 'GET', $input + ['type' => 'API', 'sub_institute_id' => 6, 'formType' => 'skills']);
        $request->headers->set('Accept', 'application/json');
        if ($bearer !== null) {
            $request->headers->set('Authorization', 'Bearer ' . $bearer);
        }

        return app(jobroleLibraryController::class)->create($request);
    }

    public function test_a_valid_token_in_the_authorization_header_alone_gets_past_the_token_check(): void
    {
        $response = $this->ask([], $this->token());

        $this->assertSame(400, $response->getStatusCode(), 'it reached the field validation, so the bearer was accepted');
        $this->assertStringContainsString('org type', (string) $response->getData(true)['message']);
    }

    public function test_a_valid_token_in_the_request_still_gets_past_the_token_check(): void
    {
        $response = $this->ask(['token' => $this->token()]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('org type', (string) $response->getData(true)['message']);
    }

    public function test_no_token_at_all_is_refused(): void
    {
        $response = $this->ask([]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Token not provided', $response->getData(true)['message']);
    }

    public function test_a_token_that_does_not_exist_is_refused_whether_it_comes_in_the_header_or_the_request(): void
    {
        $bad = str_repeat('x', 40);

        $header = $this->ask([], $bad);
        $input = $this->ask(['token' => $bad]);

        $this->assertSame(401, $header->getStatusCode());
        $this->assertSame('Invalid token', $header->getData(true)['message']);
        $this->assertSame(401, $input->getStatusCode());
        $this->assertSame('Invalid token', $input->getData(true)['message']);
    }
}
