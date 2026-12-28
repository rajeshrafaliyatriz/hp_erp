<?php

namespace App\Domain\AI\ModuleAutomation;

use ReflectionMethod;
use Throwable;

/**
 * The application's own API routes, offered to the task agent as tools. Nothing is typed in by hand: whatever a screen can
 * call, the agent can propose to call, and the call goes through the same login, permission checks and validation.
 *
 * Left out on purpose: sign-in, passwords, tokens, access rights, anything that moves files, bulk delete and the AI's own routes.
 */
final class G2gToolCatalogue
{
    private const BLOCKED = '#^api/(v1/)?(ai|intelligence)(/|$)|auth|login|logout|token|password|otp|oauth|callback|webhook|impersonat|rights|permission|two-factor|2fa|migrat|seed|cron|api-keys?|secret|credential|export|download|pdf|upload|import|stream|bulk/delete|truncate|purge#i';
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** @return array<string,array{method:string,uri:string,action:string}> keyed by "METHOD uri" */
    public function all(): array
    {
        $out = [];
        foreach (app('router')->getRoutes() as $r) {
            $uri = $r->uri();
            $method = $r->methods()[0];
            if (! str_starts_with($uri, 'api/') || $r->getActionName() === 'Closure' || ! in_array($method, self::METHODS, true) || preg_match(self::BLOCKED, $uri) === 1) {
                continue;
            }
            $out["{$method} {$uri}"] = ['method' => $method, 'uri' => $uri, 'action' => $r->getActionName()];
        }

        return $out;
    }

    /** @return array<string,int> module (first segment after api/) => number of tools */
    public function modules(): array
    {
        $out = [];
        foreach ($this->all() as $t) {
            $m = explode('/', $t['uri'])[1] ?? '';
            $out[$m] = ($out[$m] ?? 0) + 1;
        }
        ksort($out);

        return $out;
    }

    /**
     * The tools of the chosen modules, the ones sharing words with the requirement first.
     *
     * @param  array<int,string>  $modules
     * @return array<int,string> tool keys
     */
    public function candidates(array $modules, string $words, int $limit = 260): array
    {
        $tokens = array_filter(preg_split('/[^a-z]+/', strtolower($words)) ?: [], static fn ($w) => strlen($w) > 3);
        $scored = [];
        foreach ($this->all() as $key => $t) {
            if (! in_array(explode('/', $t['uri'])[1] ?? '', $modules, true)) {
                continue;
            }
            $score = 0;
            foreach ($tokens as $w) {
                $score += str_contains($t['uri'], rtrim($w, 's')) ? 2 : 0;
            }
            $scored[$key] = $score * 1000 - strlen($t['uri']);
        }
        arsort($scored);

        return array_slice(array_keys($scored), 0, $limit);
    }

    /** What a tool accepts, taken from the controller's own validation code, so the field names are not guessed. */
    public function fields(string $key): string
    {
        $t = $this->all()[$key] ?? null;
        if ($t === null) {
            return '';
        }
        try {
            [$class, $method] = array_pad(explode('@', $t['action']), 2, '__invoke');
            $ref = new ReflectionMethod($class, $method);
            $source = $this->source($ref);
            foreach ($ref->getParameters() as $p) {
                $type = $p->getType() instanceof \ReflectionNamedType ? $p->getType()->getName() : '';
                if (is_subclass_of($type, \Illuminate\Foundation\Http\FormRequest::class) && method_exists($type, 'rules')) {
                    $source = $this->source(new ReflectionMethod($type, 'rules')) . "\n" . $source;
                }
            }
            // Keep the lines that name an input; the rest of the method is noise to the model.
            preg_match_all('/^.*(?:\$request->|request\(|\$v\[|\$data\[|=>\s*[\'\[].*(?:required|nullable|sometimes|string|integer|numeric|date|boolean|array|in:)).*$/mi', $source, $m);

            return mb_substr(implode("\n", array_map('trim', $m[0])), 0, 900);
        } catch (Throwable) {
            return '';
        }
    }

    private function source(ReflectionMethod $m): string
    {
        $file = $m->getFileName();
        if ($file === false) {
            return '';
        }

        return implode('', array_slice(file($file) ?: [], $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }
}
