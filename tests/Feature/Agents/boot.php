<?php

/*
| Shared by the checks in this folder (plain scripts, not PHPUnit: "php tests/Feature/Agents/leave.php"). The configured
| database is the live one, so:
|   - every database connection is opened read only: a write fails,
|   - mail, the task webhook and outgoing HTTP go nowhere; only the local Ollama answers,
|   - logs, cache, sessions and the agents' own files go to a temporary folder,
|   - nobody's login or token is used: the token check is replaced by "signed in as this user", in this process only, and
|     the ERP's own rights rules run as they do for everybody.
| Names of employees must never be printed: print counts, column names and pass / fail only.
*/

namespace App\Support {

    /** Stands in for the token check only. Declared before the real class is asked for, so it is the one that is used. */
    final class PersonalAccessTokenResolver
    {
        public const PROVISIONED_TOKEN_NAME = 'Session Token';

        /** Id of the user who is signed in; null: signed out. */
        public static ?int $as = null;

        private static array $known = [];

        public static function findToken(?string $token): ?\Laravel\Sanctum\PersonalAccessToken
        {
            if (self::$as === null || trim((string) $token) === '') {
                return null;
            }
            $user = self::$known[self::$as] ??= \App\Models\auth\tbluserModel::find(self::$as);
            if (! $user) {
                return null;
            }
            $row = (new \Laravel\Sanctum\PersonalAccessToken)->forceFill(['id' => 0, 'name' => 'agent-check', 'tokenable_id' => $user->id, 'tokenable_type' => $user::class, 'abilities' => ['*'], 'last_used_at' => now(), 'expires_at' => null]);

            return $row->setRelation('tokenable', $user);
        }
    }
}

namespace {

    use App\Support\PersonalAccessTokenResolver;
    use Illuminate\Foundation\Bootstrap\LoadConfiguration;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\DB;

    $root = dirname(__DIR__, 3);
    foreach (['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => getenv('AGENT_LOG') ? 'stderr' : 'null',
        'BROADCAST_CONNECTION' => 'null', 'N8N_TASK_WEBHOOK_URL' => '', 'TELESCOPE_ENABLED' => 'false', 'http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9', 'HTTPS_PROXY' => 'http://127.0.0.1:9',
        'no_proxy' => '127.0.0.1,localhost', 'NO_PROXY' => '127.0.0.1,localhost'] as $key => $value) {
        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    require_once $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';

    $temporary = sys_get_temp_dir().'/g2g-agent-checks-'.getmypid();
    foreach (['app/hyper-agents', 'framework/views', 'framework/cache/data', 'framework/sessions', 'logs'] as $folder) {
        @mkdir("{$temporary}/{$folder}", 0775, true);
    }
    $app->useStoragePath($temporary);
    register_shutdown_function(function () use ($temporary) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($temporary);
    });

    // before anything connects, and again on every reconnect; AGENT_DB points the saving checks at a scratch server of their own
    $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
        $scratch = defined('AGENT_DB') ? constant('AGENT_DB') : null;
        foreach ($app['config']['database.connections'] as $name => $connection) {
            if (in_array($connection['driver'] ?? '', ['mysql', 'mariadb'], true)) {
                $app['config']["database.connections.{$name}"] = $scratch
                    ? $scratch + ['options' => []] + $connection
                    : ['options' => [Pdo\Mysql::ATTR_INIT_COMMAND => 'SET SESSION TRANSACTION READ ONLY'] + ($connection['options'] ?? [])] + $connection;
            }
        }
    });
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (! defined('AGENT_DB') && (int) DB::selectOne('SELECT @@session.tx_read_only AS ro')->ro !== 1) {
        fwrite(STDERR, "The database session is not read only. Stopped.\n");
        exit(1);
    }

    /** Sign in as this user; null signs out. */
    function actAs(?int $user): void
    {
        PersonalAccessTokenResolver::$as = $user;
        // some controllers remember who asked; a real request is a process of its own, a check is not
        foreach (app('router')->getRoutes() as $route) {
            $route->controller = null;
        }
    }

    /** An active user of an organisation with this role: the first one, or the one that fits best. */
    function someone(int $org, string $role, string $where = '1=1', int $skip = 0): ?int
    {
        $id = DB::table('tbluser as u')->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')->where('u.sub_institute_id', $org)->where('u.status', 1)->whereNull('u.deleted_at')
            ->where('p.role_key', $role)->whereRaw($where)->orderBy('u.id')->skip($skip)->value('u.id');

        return $id === null ? null : (int) $id;
    }

    function scope(int $year = 0): App\Support\Agents\Scope
    {
        $request = Request::create('/api/v1/agents', 'GET');
        $request->headers->set('Authorization', 'Bearer check');
        $request->headers->set('X-Academic-Year', (string) $year);

        return App\Support\Agents\Scope::current($request);
    }

    /** One request through the router, sign-in and rights checks. @return array{0:int,1:mixed} status and the whole JSON body */
    function erp(string $path, string $method = 'GET', array $body = [], array $headers = []): array
    {
        $before = app('request');
        $request = Request::create('/api/'.$path, $method, $method === 'GET' ? $body : [], [], [], ['CONTENT_TYPE' => 'application/json'], $method === 'GET' ? null : json_encode($body));
        foreach (['Accept' => 'application/json', 'Authorization' => 'Bearer check'] + $headers as $name => $value) {
            $request->headers->set($name, (string) $value);
        }
        app()->instance('request', $request);
        Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
        $level = ob_get_level();
        ob_start();
        try {
            $response = app('router')->dispatch($request);
            $text = trim((string) $response->getContent());

            return [$response->getStatusCode(), json_decode($text, true) ?? (object) ['type' => $response->headers->get('content-type'), 'size' => strlen($text), 'error' => isset($response->exception) ? get_class($response->exception).': '.mb_substr($response->exception->getMessage(), 0, 220) : '']];
        } catch (Throwable $e) {
            return [500, (object) ['error' => get_class($e).': '.mb_substr($e->getMessage(), 0, 220)]];
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            app()->instance('request', $before);
            Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
        }
    }

    /** The model's side of a conversation: scripted turns, or the real one when `turns` is null. */
    final class TestModel
    {
        /** @var array<int,array{tool?:string, args?:array, says?:string}>|null */
        public static ?array $turns = null;

        /** @var array<int,array>  every request made to the model */
        public static array $asked = [];
    }
    config(['services.ollama.advise' => false]);
    Illuminate\Support\Facades\Http::fake(function ($request) {
        $chat = str_ends_with($request->url(), '/api/chat');
        if ($chat) {
            TestModel::$asked[] = $request->data();
        }
        if (! str_contains($request->url(), ':11434/')) {
            return Illuminate\Support\Facades\Http::response('', 503);
        }
        if (TestModel::$turns === null) {
            return null;
        }
        if (! $chat) {
            return Illuminate\Support\Facades\Http::response(['models' => []]);
        }
        // asked only to place the question, a script that says nothing about that places it nowhere
        if (isset($request->data()['format']) && ! str_starts_with(TestModel::$turns[0]['says'] ?? '', '{"part"')) {
            return Illuminate\Support\Facades\Http::response(['message' => ['role' => 'assistant', 'content' => '{"part":"none"}'], 'done' => true]);
        }
        $turn = array_shift(TestModel::$turns) ?? ['says' => 'The script has no more turns.'];
        $message = ['role' => 'assistant', 'content' => $turn['says'] ?? ''] + (isset($turn['tool']) ? ['tool_calls' => [['function' => ['name' => $turn['tool'], 'arguments' => (object) ($turn['args'] ?? [])]]]] : []);

        return Illuminate\Support\Facades\Http::response(json_encode(['message' => $message, 'done' => true, 'done_reason' => 'stop'])."\n");
    });

    /**
     * One question to agents/chat, through the router, sign-in and rights checks.
     *
     * @param  string|array  $messages  the question, or the whole conversation
     * @param  array|null  $turns  what the model answers, in order; null asks the real model
     * @return array{status:int, events:array, text:string, blocks:array, body:mixed}
     */
    function chat(string|array $messages, ?array $turns = [], array $more = [], array $headers = []): array
    {
        $controller = new class extends App\Http\Controllers\Platform\Agents\AgentChatController
        {
            public array $events = [];

            protected function send(array $event): void
            {
                $this->events[] = $event;
            }

            protected function limited(int $user): bool
            {
                return false; // the limit of questions a minute is not what is being checked
            }
        };
        TestModel::$turns = $turns;
        TestModel::$asked = [];
        $messages = is_string($messages) ? [['role' => 'user', 'content' => $messages]] : $messages;
        $before = app('request');
        $request = Request::create('/api/v1/agents/chat', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['messages' => $messages] + $more));
        foreach (['Accept' => 'application/json', 'Authorization' => 'Bearer check'] + $headers as $name => $value) {
            $request->headers->set($name, (string) $value);
        }
        app()->instance('request', $request);
        app()->bind(App\Http\Controllers\Platform\Agents\AgentChatController::class, fn () => $controller);
        app('router')->getRoutes()->match(Request::create('/api/v1/agents/chat', 'POST'))->flushController();
        $response = app('router')->dispatch($request);
        $stream = $response instanceof Symfony\Component\HttpFoundation\StreamedResponse;
        if ($stream) {
            $response->sendContent();
        }
        app()->instance('request', $before);
        $events = $controller->events;
        if ($events && ($folder = getenv('AGENT_SAMPLES'))) {
            require_once __DIR__.'/samples.php';
            sample($folder, (string) end($messages)['content'], $events);
        }
        $of = fn (string $type, string $key) => array_values(array_column(array_filter($events, fn ($e) => $e['type'] === $type), $key));

        return ['status' => $response->getStatusCode(), 'events' => $events, 'text' => implode('', $of('text', 'delta')), 'blocks' => $of('block', 'block'), 'body' => $stream ? null : json_decode((string) $response->getContent(), true)];
    }

    /** The conversation so far with one more question: the way the browser sends it back. */
    function then(array $answer, string|array $before, string $next): array
    {
        $before = is_string($before) ? [['role' => 'user', 'content' => $before]] : $before;
        $context = current(array_filter(array_reverse($answer['events']), fn ($e) => $e['type'] === 'context')) ?: null;

        return [...$before, ['role' => 'assistant', 'content' => $answer['text'] ?: '-'] + ($context ? ['context' => ['tool' => $context['tool'], 'args' => (array) $context['args']]] : []), ['role' => 'user', 'content' => $next]];
    }

    /** The first block of a kind in an answer. */
    function block(array $answer, string $kind, ?string $title = null): ?array
    {
        return current(array_filter($answer['blocks'] ?? [], fn ($b) => $b['kind'] === $kind && ($title === null || ($b['title'] ?? '') === $title))) ?: null;
    }

    /** A figure of the stats block, as a number. */
    function figure(array $answer, string $label): ?float
    {
        foreach (block($answer, 'stats')['items'] ?? [] as $i) {
            if ($i['label'] === $label) {
                return (float) str_replace([',', '%'], '', $i['value']);
            }
        }

        return null;
    }

    /**
     * A colleague for questions about somebody: a plain name of two words that nobody shares and that says nothing else.
     *
     * @return array{0:int,1:string}  id and name; do not print the name
     */
    function colleague(int $org, int $me): array
    {
        $all = DB::table('tbluser')->where('sub_institute_id', $org)->where('status', 1)->whereNull('deleted_at')->orderBy('id')->get(['id', 'first_name', 'last_name']);
        $firsts = $all->countBy(fn ($u) => mb_strtolower(trim((string) $u->first_name)));
        foreach ($all as $u) {
            $name = trim((string) preg_replace('/\s+/', ' ', "{$u->first_name} {$u->last_name}"));
            if ((int) $u->id !== $me && preg_match('/^\p{L}{4,} \p{L}{4,}$/u', $name) && $firsts[mb_strtolower(trim((string) $u->first_name))] === 1 && ! App\Support\Agents\Modules::named($name) && ! array_filter(explode(' ', $name), fn ($w) => App\Support\Agents\Words::nothing($w))) {
                return [(int) $u->id, $name];
            }
        }
        exit("No colleague with a plain name in organisation {$org}\n");
    }

    /** What an answer was made with: the lookup, else the form, with its arguments; "words" when it is only text. @return array{0:string,1:array} */
    function made(array $answer): array
    {
        $found = [];
        foreach ($answer['events'] as $e) {
            if ($e['type'] === 'context') {
                $found[] = [$e['tool'], (array) $e['args']];
            } elseif ($e['type'] === 'block' && $e['block']['kind'] === 'action') {
                $found[] = [$e['block']['action'], values($e['block'])];
            }
        }

        return $found[0] ?? [trim($answer['text']) === '(model)' ? '(model)' : 'words', []];
    }

    /** The arguments that did not come out as wanted. @param  array<string,int>  $ids  what "@me" and "@name" stand for */
    function wrong(array $args, array $want, array $ids): array
    {
        return array_keys(array_filter($want, function ($value, $key) use ($args, $ids) {
            $value = is_string($value) ? ($ids[$value] ?? $value) : $value;

            return $value === null ? isset($args[$key]) : strcasecmp((string) ($args[$key] ?? ''), (string) $value) !== 0;
        }, ARRAY_FILTER_USE_BOTH));
    }

    /** One scripted answer of the model: the question is about this module. */
    function places(string $module): array
    {
        return [['says' => json_encode(['part' => $module])]];
    }

    /** One scripted answer of the model: it calls this tool. */
    function calls(string $tool, array $args = []): array
    {
        return [['tool' => $tool, 'args' => $args]];
    }

    /** Values of a form by field name. */
    function values(?array $form): array
    {
        return array_column($form['fields'] ?? [], 'value', 'name');
    }

    /** What the browser sends for a form (components/action.tsx), with what the person typed into it. */
    function payload(array $form, array $typed = []): array
    {
        $out = (array) $form['fixed'];
        $now = $typed + values($form);
        foreach ($form['fields'] as $f) {
            if (isset($f['when']) && ! in_array($now[$f['on'] ?? 'payment_mode'] ?? '', $f['when'], true)) {
                continue;
            }
            $raw = trim((string) ($now[$f['name']] ?? ''));
            if ($raw === '') {
                continue;
            }
            data_set($out, $f['name'], $f['type'] === 'number' ? $raw + 0 : $raw);
        }

        return $out;
    }

    /** A script can be run in parts at the same time: "php leave.php figures forms". Without a name every part runs. */
    function part(string $name): bool
    {
        global $argv;

        return ! isset($argv[1]) || in_array($name, array_slice($argv, 1), true);
    }

    $passed = $failed = 0;
    function check(string $what, bool $ok, string $note = ''): bool
    {
        global $passed, $failed;
        $ok ? $passed++ : $failed++;
        echo ($ok ? 'PASS' : 'FAIL')."  {$what}".($note !== '' ? "  ({$note})" : '')."\n";

        return $ok;
    }
    function finish(string $name): never
    {
        global $passed, $failed;
        echo "{$name}: {$passed}/".($passed + $failed)."\n";
        exit($failed ? 1 : 0);
    }
}
