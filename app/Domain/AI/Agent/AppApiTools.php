<?php

namespace App\Domain\AI\Agent;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * The application's own API as agent tools, the same for every product: find an action, read with it, or change with it.
 * A call is made inside the application with the person's own login, so the screen's permission checks and validation
 * apply. A change waits for a yes (the engine does that); a read is rolled back; the organisation is always the caller's.
 * Each product only says which routes may be offered.
 */
final class AppApiTools
{
    /** Sign-in, access rights, secrets, files, mass removal and the AI's own routes are never offered. */
    private const BLOCKED = '#^api/(v1/)?(ai|intelligence)(/|$)|auth|login|logout|token|password|otp|oauth|callback|webhook|impersonat|rights|permission|two-factor|2fa|migrat|seed|cron|api-keys?|secret|credential|export|download|pdf|upload|import|stream|bulk/delete|truncate|purge#i';
    /** A GET that sends something cannot be rolled back, so it is not a "read". */
    private const SENDS = '#send|sms|whatsapp|mail|notify|remind#i';

    /**
     * @param \Closure(\Illuminate\Routing\Route):bool $allowed which routes this product offers
     * @param \Closure():array<string, mixed>          $extra   values every call carries (organisation, user, year)
     * @return list<Tool>
     */
    public static function tools(object $scope, \Closure $allowed, \Closure $extra): array
    {
        $routes = static function () use ($allowed): array {
            $out = [];
            foreach (app('router')->getRoutes() as $route) {
                $uri = $route->uri();
                $method = $route->methods()[0];
                if (str_starts_with($uri, 'api/') && $route->getActionName() !== 'Closure' && in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
                    && preg_match(self::BLOCKED, $uri) !== 1 && ($method !== 'GET' || preg_match(self::SENDS, $uri) !== 1) && $allowed($route)) {
                    $out["{$method} {$uri}"] = $route->getActionName();
                }
            }

            return $out;
        };
        $call = static function (array $a, bool $writes) use ($scope, $routes, $extra): array {
            $key = (string) ($a['action'] ?? '');
            [$method, $uri] = array_pad(explode(' ', $key, 2), 2, '');
            if (! isset($routes()[$key]) || ($method !== 'GET') !== $writes) {
                throw new InvalidArgumentException('That is not an available action of this kind. Use app.find.');
            }
            foreach ((array) ($a['path'] ?? []) as $name => $value) {
                if (is_scalar($value) && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', (string) $value) === 1) {
                    $uri = str_replace(['{' . $name . '}', '{' . $name . '?}'], (string) $value, $uri);
                }
            }
            $uri = preg_replace('#/\{[^}]+\?\}#', '', $uri) ?? $uri;
            if (str_contains($uri, '{')) {
                throw new InvalidArgumentException('Give every {placeholder} a value in "path".');
            }
            $params = self::asCaller(array_merge((array) ($a['query'] ?? []), $writes ? (array) ($a['body'] ?? []) : []), (int) $scope->selectedInstituteId) + $extra();

            return self::send($method, $uri, (string) request()->bearerToken(), $params);
        };

        return [
            new Tool('app.find', 'Find screen actions of the application by words; returns their names and fields. Use before app.get or app.change.', ['words' => 'string, in English'], false,
                static fn (array $a): array => self::find($routes(), (string) ($a['words'] ?? ''))),
            new Tool('app.get', 'Open a GET action found by app.find. "path" fills {placeholders}.', ['action' => 'GET api/...', 'path' => [], 'query' => []], false,
                static fn (array $a): array => $call($a, false)),
            new Tool('app.change', 'Run a POST, PUT, PATCH or DELETE action found by app.find. It changes the application.', ['action' => 'POST api/...', 'path' => [], 'query' => [], 'body' => []], true,
                static fn (array $a): array => $call($a, true)),
        ];
    }

    /** The organisation is the caller's, at any depth; the model cannot name another one or hand over a token. */
    public static function asCaller(array $params, int $institute): array
    {
        foreach ($params as $k => $v) {
            $key = strtolower((string) $k);
            if (in_array($key, ['token', 'access_token', 'authorization'], true)) {
                unset($params[$k]);
            } elseif (in_array($key, ['sub_institute_id', 'subinstituteid', 'institute_id'], true)) {
                $params[$k] = $institute;
            } elseif (is_array($v)) {
                $params[$k] = self::asCaller($v, $institute);
            }
        }

        return $params;
    }

    /** @param array<string, string> $routes "METHOD uri" => controller action */
    private static function find(array $routes, string $words): array
    {
        $tokens = array_filter(preg_split('/[^a-z]+/', strtolower($words)) ?: [], static fn ($w) => strlen($w) > 3);
        $scored = [];
        foreach (array_keys($routes) as $key) {
            $hits = 0;
            $parts = preg_split('/[^a-z]+/', strtolower($key)) ?: [];
            foreach ($tokens as $w) {
                // A whole word of the address counts far more than letters inside another ("fees" is not "feedback").
                $one = rtrim($w, 's');
                $hits += in_array($one, $parts, true) || in_array($one . 's', $parts, true) ? 5 : (str_contains(strtolower($key), $one) ? 1 : 0);
            }
            if ($hits > 0) {
                $scored[$key] = $hits * 1000 - strlen($key);
            }
        }
        arsort($scored);

        return array_map(static fn (string $key) => ['action' => $key, 'fields' => self::fields($routes[$key])], array_slice(array_keys($scored), 0, 8));
    }

    /** The lines of the controller that name an input, so field names are not guessed. */
    private static function fields(string $action): string
    {
        try {
            [$class, $method] = array_pad(explode('@', $action), 2, '__invoke');
            $ref = new ReflectionMethod($class, $method);
            $source = implode('', array_slice(file((string) $ref->getFileName()) ?: [], $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
            preg_match_all('/^.*(?:\$request->|request\(|=>\s*[\'\[].*(?:required|nullable|sometimes|string|integer|numeric|date|boolean|array|in:)).*$/mi', $source, $m);

            return mb_substr(implode("\n", array_map('trim', $m[0])), 0, 500);
        } catch (Throwable) {
            return '';
        }
    }

    private static function send(string $method, string $uri, string $token, array $params): array
    {
        $original = app('request');
        // Older controllers read the login from a `token` field. The model never sees it: it is added here.
        $sub = Request::create('/' . $uri, $method, $params + ['token' => $token], [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        $level = DB::transactionLevel();
        try {
            if ($method === 'GET') {
                DB::beginTransaction();
            }
            app('auth')->forgetGuards();
            $response = app(Kernel::class)->handle($sub);
        } finally {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            app()->instance('request', $original);
            Facade::clearResolvedInstance('request');
        }
        $content = (string) $response->getContent();
        $body = json_decode($content, true);
        if ($response->getStatusCode() >= 300 || (is_array($body) && in_array($body['status'] ?? $body['success'] ?? null, [false, 0, '0'], true))) {
            throw new RuntimeException('The application refused it (HTTP ' . $response->getStatusCode() . '): ' . mb_substr($content, 0, 250));
        }

        return is_array($body) ? $body : ['text' => mb_substr(strip_tags($content), 0, 600)];
    }
}
