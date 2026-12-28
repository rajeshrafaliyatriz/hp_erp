<?php

namespace App\Domain\AI\ModuleAutomation;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * One call to this application from inside it (no network, so it also works on a single-process server), with the person's
 * own login, so every permission check and validation rule of the screen applies to the agent too.
 */
final class G2gInternalApi
{
    /** @param array<string,mixed> $params */
    public function call(string $method, string $uri, string $token, array $params): Response
    {
        $original = app('request');
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        // Older controllers read the login from a `token` field instead of the Authorization header. The agent may never handle a token, so
        // the person's own token is added here, inside the application, to this one in-process request.
        $params += ['token' => $token];
        $sub = Request::create('/' . $uri, $method, $params, [], [], $server);
        try {
            app('auth')->forgetGuards();

            return app(Kernel::class)->handle($sub);
        } finally {
            app()->instance('request', $original);
            Facade::clearResolvedInstance('request');
        }
    }

    /** A read: whatever it writes on the database is rolled back. @param array<string,mixed> $params */
    public function read(string $uri, string $token, array $params): Response
    {
        $level = DB::transactionLevel();
        try {
            DB::beginTransaction();

            return $this->call('GET', $uri, $token, $params);
        } finally {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
        }
    }
}
