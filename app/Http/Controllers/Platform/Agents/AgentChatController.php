<?php

namespace App\Http\Controllers\Platform\Agents;

use App\Http\Controllers\Controller;
use App\Support\Agents\Advises;
use App\Support\Agents\Guides;
use App\Support\Agents\Module;
use App\Support\Agents\Modules;
use App\Support\Agents\PeopleTools;
use App\Support\Agents\Scope;
use App\Support\Agents\SmallTalk;
use App\Support\Agents\UserAgents;
use App\Support\Agents\Words;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * POST v1/agents/chat : the Agent workspace. A question that says plainly what it wants is answered from the ERP at once. For
 * anything else the offline model answers in its own words (general questions, drafts, explanations) or asks for one of the
 * tools of the module the question is about; records of the organisation only ever come from those.
 *
 * The reply is a stream of JSON lines: {type: step|text|block|context|error|done}. The browser keeps `context` (the lookup
 * behind an answer) on the message and sends it back, so that "only approved" can repeat it.
 */
class AgentChatController extends Controller
{
    use Advises;

    /** Words that ask for a text to be written, not for the organisation's own records. */
    private const WRITING = '/\b(write|draft|compose|translate|rewrite|letter|e-?mail (?:to|for)|message (?:to|for)|lakh(?:i|o|vi|vo|vu|v|ine|aav\w*)?)\b|લખ|અનુવાદ/iu';

    /** Work given to somebody, though it speaks of a letter: "ask Rahul to write to the bank", "add a task: draft the notice". */
    private const ORDER = '/^\W*(?:(?:please|pls|kindly) )?(?:(?:tell|ask|inform)(?! (?:me|us)\b)|remind|assign|(?:add|create|make|give)\b.*\b(?:tasks?|to-?dos?|kaam)\b)|\b(?:kaam|task) (?:sop\w*|aapo|apo|banavo|umero)\b/iu';

    /** Questions one person can ask in a minute. */
    private const A_MINUTE = 20;

    private Scope $scope;

    /** Answer in Gujarati? */
    private bool $gu = false;

    /** The user's own agent this conversation is with, if any. */
    private ?array $agent = null;

    /** Lookups or actions the person allowed for this one question ("Allow once"). */
    private array $allowed = [];

    /** Id of the employee the conversation is about, taken from the lookups behind the agent's own earlier answers. */
    private int $subject = 0;

    /** The lookup behind the latest answer: {tool, args}; args.ask names what that answer asked the person for. */
    private ?array $context = null;

    /** Everything the person wrote in this conversation, the question last. @var array<int,string> */
    private array $said = [];

    /** How the model begins when it believes it has no records. */
    private const UNABLE = '/^\W*(?:(?:i.?m |i am )?(?:sorry|unfortunately|afraid)\b|i (?:do not|don.?t|cannot|can.?t|could not|am not able|am unable|have no|can only)\b|માફ|દિલગીર|(?:મારી પાસે|હું|મને)[^.!?\n]{0,90}(?:નથી|શકું નહ|શકીશ નહ))/iu';

    /** What the person wrote for the request being completed now, back to where it began. @var array<int,string> */
    private array $request = [];

    /** The person asked for a design, page or code: written in full, without the ERP tools. */
    private bool $authoring = false;

    /** The model the person picked for this question. */
    private string $model = '';

    /** Has any word of the answer gone out? */
    private bool $spoke = false;

    /** The modules used for this question: each keeps the lists it has read. @var array<class-string<Module>,Module> */
    private array $made = [];

    /** Named "query" because it only reads: the audit log takes every other POST for a change of the ERP. */
    public function query(Request $request)
    {
        $v = Validator::make($request->all(), [
            'messages' => 'required|array|min:1|max:100',
            'messages.*.role' => 'required|in:user,assistant',
            'messages.*.content' => 'required|string|max:20000',
            'messages.*.context' => 'nullable|array:tool,args',
            'agent_id' => 'nullable|string|max:16',
            'model' => ['nullable', Rule::in(AgentController::modelList())],
            'allow' => 'nullable|array|max:12',
            'allow.*' => 'in:'.implode(',', Modules::tools()),
        ]);
        if ($v->fails()) {
            return response()->json(['error' => ['code' => 'validation', 'message' => $v->errors()->has('model') ? 'That model is not available. Choose another one.' : 'The message is empty or too long.']], 422);
        }
        if (! $scope = Scope::current($request)) {
            return response()->json(['error' => ['code' => 'unauthenticated', 'message' => 'Please sign in again.']], 401);
        }
        if ($this->limited($scope->user)) {
            return response()->json(['error' => ['code' => 'throttled', 'message' => 'That was a lot of questions in one minute. Please wait a moment.']], 429);
        }
        $this->scope = $scope;
        $recent = array_slice(array_values($v->validated()['messages']), -6);
        $history = array_map(
            // the request being answered (a design brief can be long) and a page written earlier are kept whole
            fn ($m, $i) => ['role' => $m['role'], 'content' => mb_substr($m['content'], 0, $i === count($recent) - 1 || self::page($m['content']) !== null ? 9000 : 1500)],
            $recent, array_keys($recent)
        );
        $this->said = array_column(array_filter($history, fn ($m) => $m['role'] === 'user'), 'content');
        $last = (string) end($history)['content'];
        $this->remember($recent);
        $this->allowed = $v->validated()['allow'] ?? [];
        $this->model = $v->validated()['model'] ?? AgentController::modelList()[0];
        if ($id = $v->validated()['agent_id'] ?? null) {
            $this->agent = UserAgents::of($scope->user)[$id] ?? null;
            if (! $this->agent) {
                return response()->json(['error' => ['code' => 'agent', 'message' => 'That agent no longer exists.']], 404);
            }
        }
        // a word or two after a Gujarati question stay in Gujarati
        $before = $this->said[count($this->said) - 2] ?? '';
        $this->gu = self::gujarati($last) || (str_word_count($last) <= 3 && $before !== '' && self::gujarati($before));

        return response()->stream(function () use ($history, $last) {
            set_time_limit(0);
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            $this->answer($history, $last);
            $this->advise($last, $this->model, self::script($last), 'the HR and work management system of an organisation');
            $this->send(['type' => 'done']);
        }, 200, ['Content-Type' => 'application/x-ndjson; charset=UTF-8', 'Cache-Control' => 'no-cache', 'X-Accel-Buffering' => 'no']);
    }

    /** Is the message Gujarati, in its own letters or in English ones? Hindi in English letters shares some of the words. */
    private static function gujarati(string $text): bool
    {
        return str_starts_with((string) self::script($text), 'Gujarati') || ! preg_match('/\b(hai|hain|kitn[aie]|kaun|kisk[aie]|mujhe|dikhao)\b/i', $text) && preg_match('/\b(kem|cho|chho|ni|nu|na|ne|mahin[ao]|gay[aeou]|badh[aiu]|hat[aiu]|hase|hashe|levi|kone|kyare|kyan|a?avy[aou]|ketl\w*|che|chhe|batavo|batav|baki|vala|aavi|vigat|thayel\w*|banavi|banavo|chu|chhu|aema|aeni|aenu|mane|mare|mari|maru|mara|aapo|apo|joye|joiye|nathi|kon|raja|hajri|kaam|sopo|karo|kari|aaje|kale)\b/i', $text) === 1;
    }

    /** Counted for each person, in a file: every question comes from the Agent's own server, and the usual cache is the database. */
    protected function limited(int $user): bool
    {
        $limiter = new RateLimiter(Cache::store('file'));
        if ($limiter->tooManyAttempts($key = 'agent-chat:'.$user, self::A_MINUTE)) {
            return true;
        }
        $limiter->hit($key);

        return false;
    }

    protected function send(array $event): void
    {
        echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
        flush();
    }

    private function t(string $en, string $gu): string
    {
        return $this->gu ? $gu : $en;
    }

    private function say(string $text): void
    {
        $this->spoke = $this->spoke || trim($text) !== '';
        $this->send(['type' => 'text', 'delta' => $text]);
    }

    private function step(string $label): void
    {
        $this->send(['type' => 'step', 'label' => $label]);
    }

    private function answer(array $history, string $last): void
    {
        $chat = SmallTalk::asksWho($last) ? $this->introduction() : SmallTalk::reply($last, $this->gu);
        if ($chat !== null) {
            $this->say($chat);

            return;
        }
        $named = Modules::named($last);
        if ($this->design($history, $last)) {
            return;
        }
        if (self::advice($last)) {
            $this->ask($history, $last);

            return;
        }
        // "how do I ..." with a written guide needs no model: the steps are exact and instant
        if (Guides::asks($last) && Guides::match($last) && $this->may('erp_help')) {
            $this->help($history, $last);

            return;
        }
        // "don't approve ...": no form is opened for the very change that is not wanted
        if (($named || $this->context) && Words::declined($last)) {
            $this->say($this->t('All right, nothing is changed. I open a form only when you ask for a change, and nothing is saved until you press Confirm.', 'ઠીક છે, કંઈ બદલ્યું નથી. તમે કહો ત્યારે જ હું form બનાવું છું, અને Confirm દબાવો ત્યાં સુધી કંઈ save થતું નથી.')
                .(preg_match('/approv|\bmanjur|(?<!\p{M}|\p{L})મંજ/iu', $last) ? $this->t(' To turn a request down, write «reject» with the name.', ' અરજી નામંજૂર કરવી હોય તો નામ સાથે «નામંજૂર કરો» લખો.') : ''));

            return;
        }
        $this->step($this->t('Reading your question', 'સવાલ વાંચું છું'));
        // a letter or an application to be written is words, whatever it is about
        if (preg_match(self::WRITING, $last) && ! preg_match(self::ORDER, $last) && ! $this->answers($last, $named)) {
            $this->ask($history, $last);

            return;
        }
        $modules = $this->modules($history, $last, $named);
        if ($modules === null) {
            return;
        }
        if (! $modules) {
            foreach ($this->may('erp_help') ? $this->ask($history, $last, [Modules::help()]) : $this->ask($history, $last) as $call) {
                $this->help($history, $last);
                break;
            }

            return;
        }
        foreach ($modules as $i => $class) {
            $module = $this->module($class);
            [$calls, $said, $sure] = $this->calls($module, $history, $last, $named);
            foreach (array_slice($calls, 0, 3) as $call) {
                $name = (string) ($call['function']['name'] ?? '');
                $label = Modules::label($name);
                // the model can name a tool it was not given
                if (! $this->may($name)) {
                    if (! $label) {
                        continue;
                    }
                    $this->say($this->t("{$this->agent['name']} needs your permission for «{$label}».", "{$this->agent['name']} ને «{$label}» માટે તમારી પરવાનગી જોઈએ છે."));
                    $this->send(['type' => 'block', 'block' => ['kind' => 'permission', 'tool' => $name, 'label' => $label, 'agent_id' => $this->agent['id']]]);

                    return;
                }
                if ($name === 'erp_help') {
                    $this->help($history, $last);

                    continue;
                }
                $this->step($this->t("Looking at: {$label}", "{$label} જોઉં છું"));
                try {
                    $result = $module->run($name, (array) $call['function']['arguments'], Words::digits($said), $sure);
                } catch (\Throwable $e) {
                    report($e);
                    $this->send(['type' => 'error', 'message' => 'The ERP could not return this just now. Please ask again in a moment.']);

                    return;
                }
                foreach ($result['steps'] ?? [] as $step) {
                    $this->step($step);
                }
                // two modules in one answer: each under its own name
                $this->say(($i === 0 ? '' : "\n\n").(count($modules) > 1 ? '**'.$class::TITLE."**\n\n" : '').$result['text']);
                foreach ($result['blocks'] ?? [] as $block) {
                    if (! in_array($block['kind'], ['stats', 'bars', 'table'], true) || ($block['items'] ?? $block['rows'] ?? [])) {
                        $this->send(['type' => 'block', 'block' => $block]);
                    }
                }
                $this->noted($class, $result, $result['blocks'] ?? []);
                $name = $result['tool'] ?? $name;
                $ask = $result['ask'] ?? null;
                // a change is not repeated, only completed: "which one?" - "2"
                if (isset($result['args']) && ($ask || ! in_array($name, $class::ACTIONS, true))) {
                    $this->send(['type' => 'context', 'tool' => $name, 'args' => (object) array_filter($result['args'] + ($ask ? ['ask' => $ask] : []), fn ($a) => is_scalar($a) && (string) $a !== '')]);
                }
            }
        }
        if (! $this->spoke) {
            $this->say($this->t('I did not understand that. Could you say it another way?', 'સમજાયું નહીં. બીજી રીતે લખશો?'));
        }
    }

    /** @param  class-string<Module>  $class */
    private function module(string $class): Module
    {
        if (! isset($this->made[$class])) {
            $module = new $class($this->scope, $this->gu);
            [$module->said, $module->subject, $module->known] = [array_map(Words::digits(...), $this->said), $this->subject, $this->context['args'] ?? []];
            $this->made[$class] = $module;
        }

        return $this->made[$class];
    }

    /** The lookup before this one again, when the message says nothing but how to narrow it: "only approved", "department wise". */
    private function again(string $last): ?array
    {
        $class = $this->context ? Modules::of($this->context['tool']) : null;

        return $class ? $this->module($class)->narrowed($this->context['tool'], array_diff_key($this->context['args'], ['ask' => 1, 'among' => 1]), $last) : null;
    }

    /**
     * What to look up in one module, the words the user used for it, and whether they were read from the user's own words:
     * from the conversation where that is plain, else chosen by the model.
     *
     * @return array{0:array<int,array>, 1:string, 2:bool}
     */
    private function calls(Module $module, array $history, string $last, array $named): array
    {
        $class = $module::class;
        $before = $this->context && Modules::of($this->context['tool']) === $class ? $this->context : null;
        if ($before && $this->answers($last, $named) && ($args = $module->answered($before['tool'], $before['args'], $last))) {
            return [[Module::call($before['tool'], $args)], implode("\n", $this->request), true];
        }
        $args = array_diff_key($before['args'] ?? [], ['ask' => 1, 'among' => 1]);
        if ($before && ($again = $this->again($last)) !== null) {
            return [[Module::call($before['tool'], $again)], $last, true];
        }
        $plain = $module->plainly($last);
        if ($plain && in_array($plain[0], $class::ACTIONS, true)) {
            // an order opens its form at once; only words the form needs and nobody can point at are read by the model
            $read = ! $plain[2] && $class::may($this->scope, $plain[0]) && $this->may($plain[0]) && $module->unread($plain[0], $last)
                ? $this->ask([end($history)], $last, array_values(array_filter($class::definitions(), fn ($d) => $d['function']['name'] === $plain[0])), $class, true) : [];
            $read = array_filter(self::plain($read, $class::definitions()), fn ($c) => $c['function']['name'] === $plain[0]);

            return $read ? [array_slice(array_values($read), 0, 1), $last, false] : [[Module::call($plain[0], $plain[1])], $last, true];
        }
        // "how do I create a course?" asks for steps, never for a list
        if ($plain && $plain[2] && ! Guides::asks($last)) {
            return [[Module::call($plain[0], $before && ! $named ? $module->continued($plain[0], $plain[1], $args) : $plain[1])], $last, true];
        }
        $tools = Modules::offered($class, $this->scope);
        // somebody here and records of this module are named
        $ours = $plain && in_array($class, $named, true) && array_intersect_key($plain[1], ['person' => 1, 'people' => 1, 'team' => 1, 'department' => 1, 'all' => 1]);
        $calls = self::plain($this->ask(self::withoutFigures($history, $last), $last, $tools, $class, false, (bool) $plain, (bool) $ours), $tools);

        // the model said nothing, has no records as it believes, or is away: what the words did say is better than no answer
        return $calls || $this->spoke || ! $plain ? [$calls, $last, false] : [[Module::call($plain[0], $plain[1])], $last, true];
    }

    /** Arguments as the tool defines them: the model writes some as text, puts quote marks inside, or adds its own. */
    private static function plain(array $calls, array $tools): array
    {
        $defined = array_column(array_column($tools, 'function'), 'parameters', 'name');

        return array_map(function ($call) use ($defined) {
            $args = $call['function']['arguments'] ?? [];
            $args = is_array($args) ? $args : (json_decode((string) $args, true) ?: []);
            $known = (array) ($defined[$call['function']['name'] ?? '']['properties'] ?? []);
            // gemma sometimes leaves its own quote marker inside a value: <|"|>approved<|"|>
            $call['function']['arguments'] = array_map(fn ($a) => is_string($a) ? str_replace('<|"|>', '', $a) : $a, array_filter(array_intersect_key($args, $known), 'is_scalar'));

            return $call;
        }, $calls);
    }

    /** The last answer asked for something ("Which one?") and this message is the reply to it, not a question of its own. */
    private function answers(string $last, array $named): bool
    {
        $ask = $this->context['args']['ask'] ?? null;

        return $ask !== null && mb_strlen($last) <= 80 && ! str_contains($last, '?')
            && ! preg_match('/\b(how|what|which|who|when|where|why|show|list|give|find|batav\w*|batao|dekhad\w*|ketl\w*|kon|kyare|kya|stop|leave it|nothing|rehva|rahva)\b|બતાવ|દેખાડ|કેટલ|કોણ|ક્યારે/iu', $last)
            && ($ask === 'search' || ! $named || $named === [Modules::of($this->context['tool'])]);
    }

    /**
     * The modules a question is about: by its own words, else the one the conversation is in, else the agent's only one,
     * else the model's choice. Empty when no records are open to this login; null when the question has been answered already.
     *
     * @return array<int,class-string<Module>>|null
     */
    private function modules(array $history, string $last, array $named): ?array
    {
        if ($this->answers($last, $named) || $this->again($last) !== null) {
            return [Modules::of($this->context['tool'])];
        }
        $open = Modules::open($this->scope);
        $named = array_values(array_intersect($named, $open));
        if (count($named) > 1 && ! Words::both($last)) {
            return $this->pick($history, $last, $named);
        }
        if ($named) {
            return array_slice($named, 0, 3);
        }
        // somebody's name and nothing that points to other records
        if (in_array(PeopleTools::class, $open, true) && $this->module(PeopleTools::class)->meant($last)) {
            return [PeopleTools::class];
        }
        foreach (array_reverse(array_slice($history, 0, -1)) as $m) {
            if ($m['role'] === 'user' && ($earlier = array_intersect(Modules::named($m['content']), $open))) {
                return [end($earlier)];
            }
        }
        if ($this->context && in_array(Modules::of($this->context['tool']), $open, true)) {
            return [Modules::of($this->context['tool'])];
        }
        $own = array_values(array_intersect(array_unique(array_filter(array_map(Modules::of(...), $this->agent['tools'] ?? []))), $open)) ?: $open;

        return count($own) > 1 ? $this->pick($history, $last, $own) : $own;
    }

    /** The module the model places the question in, or null when it was answered here because it needs no records. */
    private function pick(array $history, string $last, array $among): ?array
    {
        $part = $this->choose($last, $among);
        foreach ($among as $module) {
            if ($module::KEY === $part) {
                return [$module];
            }
        }
        if ($part === 'help' && $this->may('erp_help')) {
            $this->help($history, $last);
        } else {
            $this->ask($history, $last);
        }

        return null;
    }

    /**
     * Which part of the ERP a message is about. The model answers from a closed list and can write nothing else: asked in
     * words, or with a tool it is free to leave alone, the small model often answers the message instead of placing it.
     */
    private function choose(string $last, array $among): string
    {
        $names = [...array_map(fn ($m) => $m::KEY, $among), 'help', 'none'];
        try {
            $this->unloadOthers();
            $reply = Http::connectTimeout(5)->timeout(300)->post(rtrim(config('services.ollama.url'), '/').'/api/chat', [
                'model' => $this->model,
                'messages' => [['role' => 'system', 'content' => implode("\n", [
                    'You sort the messages people type into an assistant of an HR and work management system. Name the part of the system that has the answer, or that does what the message asks for:',
                    ...array_map(fn ($m) => '- '.$m::KEY.': '.$m::ABOUT.' For example: "'.$m::LIKE.'".', $among),
                    '- help: how to do something in this system, or where one of its screens is.',
                    '- none: needs nothing from this system: general knowledge, laws and meanings, advice, writing, translation, calculation, small talk, and records it does not have (salary, recruitment, training).',
                    'Messages are in English, Gujarati, or Gujarati in English letters: raja = leave, hajri = attendance, kaam = work or task, karmachari = employee, kon = who, ketla = how many.',
                ])], ['role' => 'user', 'content' => mb_substr($last, 0, 1000)]],
                'format' => ['type' => 'object', 'properties' => ['part' => ['type' => 'string', 'enum' => $names]], 'required' => ['part']],
                'stream' => false, 'think' => false, 'keep_alive' => '30m', 'options' => ['num_ctx' => 8192, 'num_predict' => 30, 'temperature' => 0],
            ]);
            $part = (string) (json_decode((string) $reply->json('message.content'), true)['part'] ?? '');
        } catch (\Throwable $e) {
            Log::warning('Agents: '.$e->getMessage());
            $part = '';
        }

        return in_array($part, $names, true) ? $part : 'none';
    }

    /** What "who are you" is answered with: the modules and changes this login can use. */
    private function introduction(): string
    {
        $open = Modules::open($this->scope);
        $names = implode(', ', array_map(fn ($m) => $m::TITLE, $open));
        $changes = array_merge([], ...array_map(fn ($m) => array_filter($m::ACTIONS, fn ($t) => $m::may($this->scope, $t)), $open));
        $changes = implode(', ', array_map(fn ($t) => lcfirst((string) Modules::label($t)), array_slice($changes, 0, 12)));
        $text = $this->t('I am Agent. '.($names ? "I can look up these records: {$names}. " : '').'I can also show how to do a task in the ERP, and help with general questions and drafts.',
            'હું Agent છું. '.($names ? "આ records જોઈ આપું છું: {$names}. " : '').'ERP માં કામ કેવી રીતે કરવું તે કહી શકું છું, અને સામાન્ય સવાલ અને લખાણમાં પણ મદદ કરું છું.');

        return $text.($changes === '' ? '' : "\n\n".$this->t("I can prepare these changes as a form: {$changes}. Nothing is saved until you press Confirm.", "આ કામનું form પણ તૈયાર કરી આપું છું: {$changes}. તમે Confirm કરો ત્યારે જ save થાય."));
    }

    /** Which lookup the latest answer came from. It comes back through the browser, so only a known lookup and plain values count. */
    private function remember(array $messages): void
    {
        $asked = fn ($m) => $m['role'] === 'assistant' && isset($m['context']['args']['ask']);
        foreach (array_reverse($messages) as $m) {
            if ($m['role'] === 'user') {
                array_unshift($this->request, $m['content']);
            } elseif (! $asked($m)) {
                break;
            }
        }
        $latest = true;
        foreach (array_reverse($messages) as $m) {
            if ($m['role'] !== 'assistant') {
                continue;
            }
            $tool = $m['context']['tool'] ?? null;
            $module = is_string($tool) ? Modules::of($tool) : null;
            $args = array_slice(array_filter(is_array($m['context']['args'] ?? null) ? $m['context']['args'] : [], fn ($a) => is_scalar($a) && mb_strlen((string) $a) <= 200), 0, 20);
            if (isset($args['person']) && ! $this->works((int) $args['person'])) {
                unset($args['person']);
            }
            if ($latest && $module && (isset($args['ask']) || ! in_array($tool, $module::ACTIONS, true))) {
                $this->context = ['tool' => $tool, 'args' => isset($args['person']) ? ['person' => (int) $args['person']] + $args : $args];
            }
            $latest = false;
            if ($this->subject === 0 && (int) ($args['person'] ?? 0) !== $this->scope->user) {
                $this->subject = (int) ($args['person'] ?? 0);
            }
        }
    }

    private function works(int $person): bool
    {
        return DB::table('tbluser')->where('id', $person)->where('sub_institute_id', $this->scope->org)->exists();
    }

    /**
     * Earlier answers keep their words but lose their figures, so the model has to look them up again instead of repeating
     * one that belongs to another person or month. A message to be written keeps them: it needs the figure.
     */
    private static function withoutFigures(array $history, string $last): array
    {
        $keep = preg_match('/write|draft|message|reminder|letter|sms|mail|lakh|લખ/iu', $last) === 1;

        return array_map(function ($m) use ($keep) {
            if ($m['role'] === 'assistant' && ! $keep) {
                $m['content'] = preg_replace('/\*\*[^*]*\d[^*]*\*\*|(?<![\w-])\d+(?:[.,:]\d+)*%?(?![\w-])/u', '…', $m['content']);
            }

            return $m;
        }, $history);
    }

    /** Designs, pages and code are written by the model, without the ERP's tools; one already written is shown again at once. */
    private function design(array $history, string $last): bool
    {
        // a short question about the ERP, not a design brief that happens to contain "where"
        if (mb_strlen($last) < 160 && (Guides::asks($last) || preg_match('/\bwhere\b|\bkya(n|thi)\b|ક્યાં/iu', $last))) {
            return false;
        }
        $before = array_slice($history, 0, -1);
        $records = preg_match('/\b(leaves?|raja|attendance|h[ae]*jri|absent|present|tasks?|overdue|employees?|pending|baki|balance|ketl\w*)\b|રજા|હાજરી|કર્મચારી|બાકી/iu', $last) === 1;
        // "preview batav": show the page already written, without asking the model again
        if (mb_strlen($last) < 80 && ! $records && preg_match('/preview|batav|batao|dekha|show (me|it)|બતાવ|દેખાડ/iu', $last)) {
            $written = array_values(array_filter(array_map(fn ($m) => $m['role'] === 'assistant' ? self::page($m['content']) : null, $before)));
            if ($written) {
                $this->say($this->t('Here is the preview.', 'આ રહ્યો preview.'));
                $this->send(['type' => 'block', 'block' => ['kind' => 'document', 'title' => 'Design', 'html' => end($written)]]);

                return true;
            }
        }
        $edits = self::page((string) (end($before)['content'] ?? '')) !== null && ! $records;
        $asks = preg_match('/\b(design|template|layout|html|css|poster|certificate|id ?card|banner|web ?page|landing page)\b|ડિઝાઇન|ટેમ્પલેટ|પોસ્ટર/iu', $last) === 1 && ! ($records && Words::question($last));
        if (! $edits && ! $asks) {
            return false;
        }
        $this->authoring = true;
        $this->step($this->t('Designing it as you described', 'તમારા કહ્યા પ્રમાણે design બનાવું છું'));
        $this->ask($history, $last);

        return true;
    }

    /** The HTML page inside a reply, fenced or not. */
    private static function page(string $reply): ?string
    {
        if (preg_match('/```html\s*(.*?)(```|$)/s', $reply, $m)) {
            return trim($m[1]);
        }

        return preg_match('/<(!doctype html|html|style)\b.*>/is', $reply, $m) ? $m[0] : null;
    }

    private function may(string $tool): bool
    {
        return ! $this->agent || in_array($tool, $this->agent['tools'], true) || in_array($tool, $this->allowed, true);
    }

    /** Steps of a screen from the written guides; without one, the pages of this login's menu that fit, or the model's own words. */
    private function help(array $history, string $last): void
    {
        $paths = $this->scope->paths();
        if ($guides = Guides::match($last)) {
            $guide = current(array_filter($guides, fn ($g) => isset($paths[Scope::link($g['link'])]))) ?: $guides[0];
            $this->say(Guides::text($guide, $paths[Scope::link($guide['link'])] ?? null, $this->gu));

            return;
        }
        if ($pages = Guides::pages($paths, $last)) {
            $this->say($this->t("I do not have written steps for this yet. These pages of your ERP menu fit it best:\n\n", "આના step by step પગલાં હજી મારી પાસે નથી. તમારા ERP menu માં આ page સૌથી નજીક લાગે છે:\n\n")
                .implode("\n", array_map(fn ($p) => "- **{$p}**", $pages)));

            return;
        }
        $this->ask($history, $last);
    }

    /**
     * One model turn. Words are passed on as they are written; the tools it asks for are returned.
     *
     * @param  array  $tools  the tools it is shown
     * @param  class-string<Module>|null  $module  whose tools they are
     * @param  bool  $quiet  only its tool call is wanted: words and failures are kept back
     * @param  bool  $spare  the caller has another answer if the model is away
     * @param  bool  $ours  the message is about somebody's records here: a model that says it has none is not believed
     * @return array<int,array>
     */
    private function ask(array $history, string $last, array $tools = [], ?string $module = null, bool $quiet = false, bool $spare = false, bool $ours = false): array
    {
        $names = implode('|', array_map(fn ($d) => mb_substr($d['function']['name'], 0, 16), $tools));
        $calls = [];
        // the first words are held back until it is clear they are not a tool call written out as text
        $held = '';
        $open = false;
        $cut = false;
        try {
            $this->unloadOthers();
            $upstream = Http::withOptions(['stream' => true, 'connect_timeout' => 5])->timeout(600)
                ->post(rtrim(config('services.ollama.url'), '/').'/api/chat', array_filter([
                    'model' => $this->model,
                    'messages' => array_merge([['role' => 'system', 'content' => $this->system($last, $module)]], $history),
                    'tools' => $tools,
                    'stream' => true,
                    'keep_alive' => '30m',
                    'options' => ['num_ctx' => 8192, 'num_predict' => $quiet ? 200 : ($this->authoring ? 5000 : 3000), 'temperature' => 0.2],
                ]) + ['think' => false]);
            if (! $upstream->successful()) {
                throw new \RuntimeException('Ollama answered '.$upstream->status().' '.mb_substr($upstream->body(), 0, 300));
            }
            $body = $upstream->toPsrResponse()->getBody();
            $buffer = '';
            while (! $body->eof() && ! connection_aborted()) {
                $buffer .= $body->read(64);
                while (($end = strpos($buffer, "\n")) !== false) {
                    $part = json_decode(substr($buffer, 0, $end), true);
                    $buffer = substr($buffer, $end + 1);
                    $calls = array_merge($calls, $part['message']['tool_calls'] ?? []);
                    $cut = $cut || ($part['done_reason'] ?? '') === 'length';
                    $text = $part['message']['content'] ?? '';
                    if ($open && $text !== '') {
                        $this->say($text);
                    } elseif (! $open) {
                        $held .= $text;
                        $start = ltrim($held, " \n`*");
                        if (! $quiet && mb_strlen($start) >= ($ours ? 90 : 16) && ! preg_match('/^(call:'.($names ? '|'.$names : '').')/', $start) && ! ($ours && preg_match(self::UNABLE, $start))) {
                            $open = true;
                            $this->say($held);
                        }
                    }
                }
            }
            $body->close();
            if ($cut && ! $quiet) {
                $this->send(['type' => 'error', 'message' => 'The answer was longer than the model can write at once, so it is cut off. Ask for something simpler or shorter.']);
            }
            if (! $open && $held !== '') {
                if ($tools && ($written = Modules::written($held, $tools))) {
                    $calls = array_merge($calls, $written);
                } elseif (! $quiet && ! ($ours && preg_match(self::UNABLE, $held) && ! preg_match('/connected|payroll|salary|recruit|training|જોડાયેલ|પગાર/iu', $held))) {
                    $this->say($held);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Agents: '.$e->getMessage());
            if (! $quiet && ! $spare) {
                $this->spoke = true;
                $this->send(['type' => 'error', 'message' => 'The offline model did not answer. Check that Ollama is running and this model is installed.']);
            }
        }

        return $calls;
    }

    /** The server has RAM for one of these models only, so the others are unloaded before this one is used. */
    private function unloadOthers(): void
    {
        $url = rtrim(config('services.ollama.url'), '/');
        $loaded = array_column((array) Http::connectTimeout(5)->timeout(10)->get($url.'/api/ps')->json('models'), 'name');
        foreach (array_diff(array_intersect($loaded, AgentController::modelList()), [$this->model]) as $other) {
            Http::timeout(30)->post($url.'/api/generate', ['model' => $other, 'keep_alive' => 0]);
        }
    }

    private function system(string $last, ?string $module): string
    {
        $script = self::script($last);
        if ($this->authoring) {
            return implode("\n", array_filter([
                'You write designs, pages and code for the user of an HR and work management system. Always do what is asked; never say you cannot.',
                'For any visual design or page, reply with one short sentence and then ONE complete, compact HTML document inside a ```html code fence, with all CSS in a <style> tag, no scripts and no external files or images.',
                'Keep the CSS short, under 60 rules: what is inside <body> matters most and must always be written.',
                "The organisation is called {$this->scope->orgName}. Use [placeholders] for names and figures you were not given. When asked to change an earlier design, send the whole changed document.",
                'Follow every instruction of the request exactly: layout, colours, fields, wording, language and page size.',
                $script ? "Write the sentence outside the code in {$script}." : 'Write the sentence outside the code in the language of the last message.',
            ]));
        }
        $who = $this->subject ? (new PeopleTools($this->scope, $this->gu))->nameOf($this->subject) : '';

        return implode("\n", array_filter([
            'You are '.($this->agent['name'] ?? 'Agent').', an assistant inside the HR and work management system (ERP) of '.$this->scope->orgName.', running offline. Today is '.now('Asia/Kolkata')->format('l, Y-m-d').'. The user is '.$this->scope->userName.' ('.$this->scope->profileName.').',
            $this->agent ? "Your job, as your user described it (the rules below still apply):\n".$this->agent['instructions'] : null,
            'Answer any question the user asks: general knowledge, explanations, writing, calculations and messages. Never refuse something only because it is not about '.($module ? mb_strtolower($module::TITLE) : 'work').'.',
            $module ? "For anything about this organisation's own ".$module::RECORDS.' you MUST call a tool. Never state such a figure or name yourself. For "how do I ..." or "where is ..." about the ERP, call erp_help.' : null,
            $module ? 'Gujarati words written in English letters: ketli / ketla = how many, baki = remaining, karmachari = employee, aaje = today, mahina = month, mari / maru = my'.$module::GLOSSARY.'. These are never a person\'s name.' : null,
            $who !== '' ? "The employee being talked about is {$who}: that is who \"him\", \"her\", \"aenu\" or \"this employee\" means." : null,
            ...($module ? $module::guidance() : []),
            $module && $module::ACTIONS ? null : 'You cannot add, change, cancel or send anything.',
            $this->connected(),
            $module ? null : 'You have no written steps for the screens of the ERP: never make up a menu, a page or a button of it.',
            $module ? 'Be short and practical. Plain text, no headings and no tables. Never name your tools to the person.'
                : 'Answer like a knowledgeable colleague: the direct answer first, then what helps the person understand or decide, and where it is useful two or three practical suggestions. About 80 to 200 words unless the person asks for more or for less. Plain text with short "- " lists; no headings and no tables.',
            'This app shows HTML pages as a preview: never say you cannot make or preview a design. For one, write a complete HTML page inside a ```html code fence.',
            $script ? "Write your whole reply in {$script}." : 'Reply in the language of the last message.',
        ]));
    }

    /** What the agent can look up for this login, so that it does not promise more. */
    private function connected(): string
    {
        $names = implode(', ', array_map(fn ($m) => mb_strtolower($m::TITLE), Modules::open($this->scope)));

        return $names === ''
            ? 'You have no records of this organisation. If a question needs one of its figures or names, say that this login cannot see them here; never make one up.'
            : "ERP records connected so far: {$names}. For payroll, recruitment, training or any other ERP records say they are not connected yet; never make a figure up.";
    }

    /** The language and letters to reply in, when the message shows it. */
    private static function script(string $last): ?string
    {
        return match (true) {
            (bool) preg_match('/\p{Gujarati}/u', $last) => 'Gujarati, in Gujarati script',
            (bool) preg_match('/\p{Devanagari}/u', $last) => 'Hindi, in Devanagari script',
            // Gujarati typed in English letters: two or more everyday words
            preg_match_all('/\b(che|chhe|nathi|mare|mane|mari|maru|mara|kevi|rite|kyan|kya|thi|aapo|apo|aapi|aapish|apish|karvu|karvi|karo|jovu|jovo|joye|joiye|ketl[aio]|ketal[aio]|bhai|ben|vada|hajri|raja|kaam|puri|shu|su|ne|ni|nu|karmachari|chhodi|chodi|kare|karvo|lo|baki|mate|aaje|kale|kon|batavo|batao)\b/i', $last) >= 2 => 'Gujarati, in Gujarati script',
            default => null,
        };
    }
}
