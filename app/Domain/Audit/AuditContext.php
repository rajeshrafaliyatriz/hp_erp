<?php

namespace App\Domain\Audit;

use Illuminate\Support\Str;

/**
 * WHERE DID THIS COME FROM?
 *
 * The request facts of an event (address, browser, route, request id) are read ONCE here and stored in the event's `metadata`. The ACTOR and the TENANT are never read here: they
 * come from the caller's resolved identity (EventRecorder's own rule), because a request can say anything.
 *
 * One request id per HTTP request (or per console process) is also the correlation id of every event that request writes, so "what did that one click do?" is one query.
 */
final class AuditContext
{
    private static ?string $consoleRequestId = null;

    /** Has an event been written since the current request began? (The coverage floor writes one only for a change that left no event of its own.) */
    private static bool $recorded = false;

    /** Called by AuditEnrichment on EVERY event insert, whoever wrote it. */
    public static function markRecorded(): void
    {
        self::$recorded = true;
    }

    public static function recordedThisRequest(): bool
    {
        return self::$recorded;
    }

    /** The start of a request: a long-lived process (a test run, a queue worker serving HTTP) must not carry the last request's answer into the next. */
    public static function beginRequest(): void
    {
        self::$recorded = false;
    }

    public static function requestId(): string
    {
        if (! app()->runningInConsole() && app()->bound('request')) {
            $request = request();
            $id = $request->attributes->get('audit_request_id');

            if (! is_string($id) || $id === '') {
                $id = (string) Str::uuid();
                $request->attributes->set('audit_request_id', $id);
            }

            return $id;
        }

        return self::$consoleRequestId ??= (string) Str::uuid();
    }

    /** The command a console run is, for example "artisan events:project", or NULL in a web request. */
    public static function command(): ?string
    {
        if (! app()->runningInConsole()) {
            return null;
        }

        $argv = $_SERVER['argv'] ?? [];
        $name = isset($argv[1]) && is_string($argv[1]) ? $argv[1] : null;

        return $name === null ? 'console' : 'artisan ' . $name;
    }

    /** @return array<string,string> */
    public static function capture(): array
    {
        if (app()->runningInConsole()) {
            return array_filter(['cli' => self::command(), 'request_id' => self::requestId()]);
        }

        if (! app()->bound('request')) {
            return [];
        }

        $request = request();

        return array_filter([
            'ip' => (string) $request->ip(),
            'ua' => mb_substr((string) $request->userAgent(), 0, 255),
            'route' => (string) ($request->route()?->uri() ?? ''),
            'method' => (string) $request->method(),
            'request_id' => self::requestId(),
        ], fn ($value) => $value !== '');
    }
}
