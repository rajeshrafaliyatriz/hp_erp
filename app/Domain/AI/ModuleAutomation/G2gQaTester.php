<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Ai\AiRequestScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The QA tester agent: it uses the application the way the signed-in person does. It opens the application's own read
 * screens (GET APIs that need no record id) with that person's login, records what really came back, and, after the person
 * says yes, files one support ticket per bug so the development team can pick it up from the Support Queue.
 *
 *  - Only GET routes, and never one whose name suggests it does something (export, send, sync, run, delete ...).
 *  - Every call runs inside a database transaction that is rolled back, so a test leaves no row behind.
 *  - A bug is a server error (5xx). Slow answers are listed separately. "Not allowed" and "needs a filter" are not bugs.
 *  - Nothing is invented: every finding is the real status, time and error of a real call.
 *
 * It does not click buttons in a browser and it does not submit forms; the report says so.
 */
final class G2gQaTester
{
    private const SKIP = '#(^api/(ai|intelligence)(/|$))|export|download|pdf|print|send|sync|run|generate|cron|logout|login|callback|oauth|webhook|seed|migrat|clear|delete|remove|import|stream|payment|otp|password|token|gamma|approve-|sms|whatsapp|mail|notify|remind|refresh|recompute|backfill|publish|upload#i';
    private const BATCH = 40;
    private const BUDGET_SECONDS = 150;
    private const SLOW_MS = 5000;
    private const MAX_TICKETS = 20;
    public const TICKET_URI = 'api/crm/tickets';

    public function __construct(private readonly ?string $root = null)
    {
    }

    public static function isRequirement(string $text): bool
    {
        // "A course for QA testers" or "a test for new employees" is learning work, not testing this application.
        if (preg_match('/\b(course|lesson|quiz|assessment|training|question paper)s?\b/i', $text) === 1) {
            return false;
        }

        return preg_match('/\b(find|report|detect|catch|check for)\b.{0,40}\b(bugs?|defects?)\b|\b(qa|tester|testing)\b.{0,20}\bagent\b|\btest(ing)?\b.{0,40}\b(app|application|system|software|portal|website|screens?|pages?|apis?)\b/i', $text) === 1;
    }

    /**
     * The one module the person asked to have tested, or '' for the whole application. A module counts only when it is named as
     * one ("the leave module", "payroll screens", "module crm"): a word that merely occurs ("act as an employee") does not.
     *
     * @param array<int,string> $routes
     */
    public static function namedModule(string $requirement, array $routes): string
    {
        foreach (array_unique(array_map(static fn ($u) => explode('/', $u)[1] ?? '', $routes)) as $m) {
            $name = preg_quote((string) $m, '/');
            if (strlen($m) >= 3 && preg_match('/\b' . $name . '\s+(module|screens?|pages?|apis?)\b|\bmodule\s+' . $name . '\b/i', $requirement) === 1) {
                return (string) $m;
            }
        }

        return '';
    }

    /** @return array<int,string> every read route that is safe to open, optionally of one module only */
    public function routes(?string $module = null): array
    {
        $out = [];
        foreach (app('router')->getRoutes() as $r) {
            $uri = $r->uri();
            if (! in_array('GET', $r->methods(), true) || $r->getActionName() === 'Closure') {
                continue;
            }
            if (! str_starts_with($uri, 'api/') || str_contains($uri, '{') || preg_match(self::SKIP, $uri) === 1) {
                continue;
            }
            if ($module !== null && $module !== '' && (explode('/', $uri)[1] ?? '') !== $module) {
                continue;
            }
            $out[$uri] = true;
        }
        $out = array_keys($out);
        sort($out);

        return $out;
    }

    /**
     * Tests the next batch of routes (each run continues where the last one stopped, so repeated runs cover everything).
     *
     * @return array<string,mixed> the stored report
     */
    public function run(?string $module, AiRequestScope $scope, Request $caller): array
    {
        $inst = $scope->selectedInstituteId;
        $token = trim((string) ($caller->bearerToken() ?: $caller->input('token')));
        if ($token === '') {
            throw new RuntimeException('I need your login to test the application the way you use it. Sign in again and retry.');
        }
        $all = $this->routes($module);
        if ($all === []) {
            throw new InvalidArgumentException('There is no screen that can be safely opened for this' . ($module ? " module ({$module})." : ' application.'));
        }

        $cursorFile = $this->dir($inst) . '/cursor-' . ($module ?: 'all') . '.txt';
        $from = is_file($cursorFile) ? ((int) file_get_contents($cursorFile)) % count($all) : 0;
        $batch = array_slice(array_merge(array_slice($all, $from), array_slice($all, 0, $from)), 0, self::BATCH);

        $checks = [];
        $started = microtime(true);
        foreach ($batch as $uri) {
            if (microtime(true) - $started > self::BUDGET_SECONDS) {
                break;
            }
            $checks[] = $this->check($uri, $token, $scope);
        }
        file_put_contents($cursorFile, (string) (($from + count($checks)) % count($all)));

        $by = static fn (string $result) => array_values(array_filter($checks, static fn ($c) => $c['result'] === $result));
        $report = [
            'id' => 'qa-' . bin2hex(random_bytes(5)),
            'module' => (string) $module,
            'available' => count($all),
            'tested' => count($checks),
            'passed' => count($by('pass')),
            'bugs' => $by('bug'),
            'slow' => $by('slow'),
            'not_tested' => array_merge($by('no_access'), $by('needs_input')),
            'at' => now()->toIso8601String(),
            'by' => $scope->userId,
            'tickets' => [],
        ];
        $this->save($inst, $report);

        return $report;
    }

    /**
     * The person said yes: one ticket per bug, through the application's own "create ticket" API (so its permissions and audit
     * trail apply). A bug that already has an open ticket with the same title is not filed again.
     *
     * @return array<string,mixed> the report with `tickets`
     */
    public function fileTickets(string $id, AiRequestScope $scope, Request $caller): array
    {
        $inst = $scope->selectedInstituteId;
        $report = $this->find($inst, $id) ?? throw new InvalidArgumentException('No such test run in this organisation.');
        $token = trim((string) ($caller->bearerToken() ?: $caller->input('token')));
        $done = array_column($report['tickets'], 'uri');
        $tickets = $report['tickets'];

        foreach (array_slice($report['bugs'], 0, self::MAX_TICKETS) as $bug) {
            if (in_array($bug['uri'], $done, true)) {
                continue;
            }
            $title = mb_substr("[QA] HTTP {$bug['status']} on GET /{$bug['uri']}", 0, 191);
            $open = DB::table('crm_tickets')->where('sub_institute_id', $inst)->where('title', $title)->whereNull('deleted_at')
                ->whereNotIn('status', ['Closed', 'Resolved'])->value('ticket_no');
            if ($open !== null) {
                $tickets[] = ['uri' => $bug['uri'], 'ticket_no' => (string) $open, 'existing' => true];
                continue;
            }
            $response = (new G2gInternalApi())->call('POST', self::TICKET_URI, $token, [
                'title' => $title,
                'priority' => 'High',
                'severity' => 'Major',
                'category' => 'Bug',
                'description' => "Found by the QA tester agent on {$report['at']}.\n\nSteps: sign in, then call GET /{$bug['uri']} with no filters.\n"
                    . "Result: HTTP {$bug['status']} after {$bug['ms']} ms.\n" . ($bug['detail'] !== '' ? "Error: {$bug['detail']}\n" : '') . 'Expected: a normal response or a clear validation message.',
            ]);
            $body = json_decode((string) $response->getContent(), true);
            if ($response->getStatusCode() >= 300) {
                throw new RuntimeException('The ticket could not be created: ' . (string) ($body['message'] ?? ('HTTP ' . $response->getStatusCode())) . ' ' . count($tickets) . ' ticket(s) were filed before this.');
            }
            $data = (array) ($body['data'] ?? []);
            $tickets[] = ['uri' => $bug['uri'], 'ticket_no' => (string) ($data['ticketNo'] ?? $data['ticket_no'] ?? $data['id'] ?? ''), 'existing' => false];
            $report['tickets'] = $tickets;
            $this->save($inst, $report);
        }
        $report['tickets'] = $tickets;
        $this->save($inst, $report);

        return $report;
    }

    /** @return array<string,mixed>|null */
    public function find(int $inst, string $id): ?array
    {
        if (preg_match('/^qa-[a-f0-9]{10}$/', $id) !== 1) {
            return null;
        }
        $f = $this->dir($inst) . "/{$id}.json";

        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: null) : null;
    }

    /** @return array{uri:string,status:int,ms:int,result:string,detail:string} */
    private function check(string $uri, string $token, AiRequestScope $scope): array
    {
        $level = DB::transactionLevel();
        $t = microtime(true);
        try {
            DB::beginTransaction();
            $response = (new G2gInternalApi())->call('GET', $uri, $token, ['sub_institute_id' => $scope->selectedInstituteId, 'user_id' => $scope->userId, 'type' => 'API']);
            $status = $response->getStatusCode();
            $error = $response->exception ?? null;
            $body = json_decode((string) ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? '' : $response->getContent()), true);
            $detail = $error instanceof Throwable
                ? class_basename($error) . ': ' . $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')'
                : (string) (is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : '');
        } catch (Throwable $e) {
            $status = 500;
            $detail = class_basename($e) . ': ' . $e->getMessage();
        } finally {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
        }
        $ms = (int) round((microtime(true) - $t) * 1000);
        $result = match (true) {
            $status >= 500 => 'bug',
            in_array($status, [401, 403, 429], true) => 'no_access',
            $status >= 400 => 'needs_input',
            $ms > self::SLOW_MS => 'slow',
            default => 'pass',
        };

        return ['uri' => $uri, 'status' => $status, 'ms' => $ms, 'result' => $result, 'detail' => $result === 'pass' ? '' : mb_substr($detail, 0, 300)];
    }

    /** @param array<string,mixed> $report */
    private function save(int $inst, array $report): void
    {
        if (file_put_contents($this->dir($inst) . "/{$report['id']}.json", json_encode($report, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)) === false) {
            throw new RuntimeException('The test report could not be saved.');
        }
    }

    private function dir(int $inst): string
    {
        $dir = ($this->root ?? storage_path('app/ai/g2g_qa')) . '/' . $inst;
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('The test report folder could not be created.');
        }

        return $dir;
    }
}
