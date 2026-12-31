<?php

namespace App\Http\Controllers\Api\Social;

use App\Domain\AgentGateway\AutonomyPolicy;
use App\Domain\Social\Agent\AgentResources;
use App\Domain\Social\Agent\AgentRunner;
use App\Domain\Social\Agent\PostWriter;
use App\Domain\Social\Agent\ProductContext;
use App\Domain\Social\Agent\SocialAgent;
use App\Domain\Social\Agent\SocialAgentRun;
use App\Domain\Social\SocialPostRefused;
use App\Domain\Social\SocialPostWriter;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Services\Platform\SchedulerGuards;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The social agent's API (docs/agentic-crm/briefs/SOCIAL-AGENT-CONTRACT.md): the options the screen needs, a run of the agent (write, picture, accept), and the daily agents.
 * The organisation and the user always come from the token. Every answer is {status: 1, data}; a refusal is the social refusal JSON (SocialPostRefused).
 */
class SocialAgentController extends Controller
{
    use ResolvesApiIdentity;

    private const MAX_AGENTS = 10;

    public function __construct(
        private readonly AgentRunner $runner,
        private readonly ProductContext $products,
        private readonly SocialPostWriter $posts,
    ) {
    }

    // ── options ──

    public function options(Request $request): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $products = $this->products->options($tenant);
        $canSkipReview = $this->runner->isAdmin($userId, $tenant) && ! (bool) config('social_publishing.require_second_approver');

        return $this->ok([
            'enabled' => (bool) config('social_agent.enabled', true) && ! app(AutonomyPolicy::class)->killed($tenant),
            'products' => $products,
            'video' => $this->videoStatus(),
            'picture' => [
                'providers' => [
                    ['key' => 'huggingface', 'label' => 'Hugging Face', 'configured' => trim((string) config('social_agent.hf.token')) !== ''],
                    ['key' => 'cloudflare', 'label' => 'Cloudflare', 'configured' => trim((string) config('social_agent.cf.account')) !== '' && trim((string) config('social_agent.cf.token')) !== ''],
                    ['key' => 'pollinations', 'label' => 'Pollinations', 'configured' => (bool) config('social_agent.pollinations.enabled', true)],
                ],
                'card' => true,
            ],
            'can_publish_without_review' => $canSkipReview,
            'timezone' => (string) config('social_publishing.display_timezone'),
            'runs_left_today' => $this->runner->runsLeftToday($tenant),
            'examples' => $this->examples($products, $canSkipReview),
        ]);
    }

    // ── a run ──

    public function createRun(Request $request): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $v = Validator::make($request->all(), [
            'product_key' => 'nullable|string|max:80',
            'brief' => 'nullable|string|max:1000',
            'connector_ids' => 'nullable|array|max:10', 'connector_ids.*' => 'integer',
            'picture_mode' => 'nullable|in:auto,photo,card',
            'video' => 'nullable|boolean',
            'when' => 'nullable|date',
            'review' => 'nullable|in:review,auto',
        ]);
        if ($v->fails()) {
            throw new SocialPostRefused(422, 'invalid', $v->errors()->first());
        }
        $input = $v->validated();
        $input['video'] = (bool) ($input['video'] ?? false);
        $run = $this->runner->start($tenant, $userId, $input);

        return $this->ok(AgentResources::run($run), 201);
    }

    public function showRun(Request $request, int $id): JsonResponse
    {
        [$tenant] = $this->identity($request);

        return $this->ok(AgentResources::run($this->run($tenant, $id)));
    }

    public function runs(Request $request): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $limit = min(100, max(1, (int) $request->query('limit', 20)));
        $query = SocialAgentRun::where('sub_institute_id', $tenant)->orderByDesc('id')->limit($limit);
        if ($request->query('agent_id') !== null && $request->query('agent_id') !== '') {
            $query->where('agent_id', (int) $request->query('agent_id'));
        }

        return $this->ok(['runs' => AgentResources::summaries($query->get())]);
    }

    public function redoPicture(Request $request, int $id): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $run = $this->run($tenant, $id);

        return $this->ok(AgentResources::run($this->runner->redoPicture($run, (string) $request->input('mode', 'auto'))));
    }

    public function acceptRun(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $v = Validator::make($request->all(), [
            'action' => 'required|in:draft,submit,release',
            'when' => 'nullable|string|max:40',
            'caption' => 'nullable|string|max:20000',
            // A person's list may be long or untidy: it is made safe and cut to 8 in code (PostWriter::editedHashtags), not refused here.
            'hashtags' => 'nullable|array|max:50', 'hashtags.*' => 'nullable|string|max:200',
            'headline' => 'nullable|string|max:300',
            'connector_ids' => 'nullable|array|max:10', 'connector_ids.*' => 'integer',
            'attach' => 'nullable|in:picture,video',
        ]);
        if ($v->fails()) {
            throw new SocialPostRefused(422, 'invalid', $v->errors()->first());
        }
        $input = $v->validated();
        // A time that is neither "now" nor a time is refused here, in words, instead of being quietly ignored.
        if (isset($input['when']) && $input['when'] !== '' && $input['when'] !== 'now' && $this->posts->instant($input['when']) === null) {
            throw new SocialPostRefused(422, 'bad_time', 'Choose a valid date and time.');
        }
        if (($input['when'] ?? '') === '') {
            unset($input['when']);
        }
        $done = $this->runner->accept($this->run($tenant, $id), $userId, $input);

        // `notes` = what the server changed in the words the person typed (empty when nothing was).
        return $this->ok(['post' => app(SocialPostController::class)->shapeFor($done['post']), 'downgraded' => $done['downgraded'], 'notes' => $done['notes']]);
    }

    // ── daily agents ──

    public function agents(Request $request): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $agents = SocialAgent::where('sub_institute_id', $tenant)->orderByDesc('id')->get();

        return $this->ok(['agents' => $this->presentAgents($agents)]);
    }

    public function createAgent(Request $request): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        $v = Validator::make($request->all(), [
            // Minimal input: a name, products, accounts and a brief are all optional (the agent picks the product and the angle itself); only the time it posts is needed.
            'name' => 'nullable|string|max:120',
            'product_keys' => 'nullable|array|max:20', 'product_keys.*' => 'string|max:80',
            'connector_ids' => 'nullable|array|max:10', 'connector_ids.*' => 'integer',
            'run_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'timezone' => 'nullable|string|max:40',
            'weekdays' => ['nullable', 'regex:/^[01]{7}$/'],
            'approval' => 'nullable|in:review,auto',
            'picture_mode' => 'nullable|in:auto,photo,card',
            'video' => 'nullable|boolean',
            'brief' => 'nullable|string|max:1000',
        ]);
        if ($v->fails()) {
            throw new SocialPostRefused(422, 'invalid', $v->errors()->first());
        }
        $d = $v->validated();
        $d['approval'] = ($d['approval'] ?? null) ?: 'review';   // the safe default: a person reads each post first
        if ($d['approval'] === 'auto') {
            if (! $this->runner->isAdmin($userId, $tenant)) {
                throw new SocialPostRefused(422, 'auto_needs_admin', 'Only an administrator can let an agent publish without review.');
            }
            if ((bool) config('social_publishing.require_second_approver')) {
                throw new SocialPostRefused(422, 'auto_needs_second_approver', 'A second approver is required, so an agent cannot publish without review.');
            }
        }
        $weekdays = (string) ($d['weekdays'] ?? '1111111');
        if (! str_contains($weekdays, '1')) {
            throw new SocialPostRefused(422, 'no_days', 'Choose at least one day.');
        }
        $zone = trim((string) ($d['timezone'] ?? '')) ?: (string) config('social_publishing.display_timezone', 'Asia/Kolkata');
        try {
            new DateTimeZone($zone);
        } catch (\Throwable) {
            throw new SocialPostRefused(422, 'bad_timezone', 'Choose a valid time zone.');
        }
        $keys = array_values(array_unique(array_map('strval', (array) ($d['product_keys'] ?? []))));
        if ($keys !== [] && array_diff($keys, array_column($this->products->options($tenant), 'key')) !== []) {
            throw new SocialPostRefused(422, 'bad_product', 'Choose products from the Product Portfolio.');
        }
        $connectorIds = array_values(array_unique(array_filter(array_map('intval', (array) ($d['connector_ids'] ?? [])))));
        if ($connectorIds !== []) {
            $this->posts->connectors($tenant, $connectorIds);
        }
        if (SocialAgent::where('sub_institute_id', $tenant)->count() >= self::MAX_AGENTS) {
            throw new SocialPostRefused(422, 'too_many_agents', 'You can have up to ' . self::MAX_AGENTS . ' daily agents. Delete one first.');
        }

        $agent = SocialAgent::create([
            'sub_institute_id' => $tenant, 'name' => trim(PostWriter::clean((string) ($d['name'] ?? ''))) ?: 'Daily post', 'status' => 'active',
            'product_ids' => implode(',', $keys), 'connector_ids' => implode(',', $connectorIds),
            'run_time' => $d['run_time'], 'timezone' => $zone, 'weekdays' => $weekdays, 'approval' => $d['approval'],
            'picture_mode' => $d['picture_mode'] ?? 'auto', 'video' => (bool) ($d['video'] ?? false),
            'brief' => trim(PostWriter::clean((string) ($d['brief'] ?? ''))), 'created_by' => $userId,
        ]);

        return $this->ok($this->presentAgents(collect([$agent]))[0], 201);
    }

    public function runNow(Request $request, int $id): JsonResponse
    {
        [$tenant, $userId] = $this->identity($request);
        // The post is made under THIS person's rights (a person who is not an administrator cannot make an agent publish on its own by pressing the button).
        $run = $this->runner->runAgent($this->agent($tenant, $id), null, null, true, $userId);

        return $this->ok(AgentResources::run($run), 201);
    }

    public function setStatus(Request $request, int $id): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $status = (string) $request->input('status');
        if (! in_array($status, ['active', 'paused'], true)) {
            throw new SocialPostRefused(422, 'bad_status', 'Choose Active or Paused.');
        }
        $agent = $this->agent($tenant, $id);
        $agent->forceFill(['status' => $status])->save();

        return $this->ok($this->presentAgents(collect([$agent]))[0]);
    }

    public function deleteAgent(Request $request, int $id): JsonResponse
    {
        [$tenant] = $this->identity($request);
        $this->agent($tenant, $id)->delete();

        return response()->json(['status' => 1, 'message' => 'Agent deleted.']);
    }

    // ── helpers ──

    /** @return array{0: int, 1: int} organisation, user: always from the token */
    private function identity(Request $request): array
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            abort($identity);
        }
        if (! SchedulerGuards::tableIsThere('g2g_social_agent_runs') || ! SchedulerGuards::tableIsThere('g2g_social_agents')) {
            throw new SocialPostRefused(503, 'not_migrated', 'The social agent database tables are not migrated yet.');
        }

        return [(int) $identity['sub_institute_id'], (int) $identity['user_id']];
    }

    private function run(int $tenant, int $id): SocialAgentRun
    {
        return SocialAgentRun::where('sub_institute_id', $tenant)->find($id) ?? throw new SocialPostRefused(404, 'not_found', 'Run not found.');
    }

    private function agent(int $tenant, int $id): SocialAgent
    {
        return SocialAgent::where('sub_institute_id', $tenant)->find($id) ?? throw new SocialPostRefused(404, 'not_found', 'Agent not found.');
    }

    /** @param  \Illuminate\Support\Collection<int, SocialAgent>  $agents  @return list<array<string, mixed>> */
    private function presentAgents($agents): array
    {
        $ids = $agents->pluck('id')->all();
        $last = $ids === [] ? collect() : SocialAgentRun::whereIn('id', SocialAgentRun::whereIn('agent_id', $ids)->selectRaw('MAX(id)')->groupBy('agent_id'))->get()->keyBy('agent_id');
        $names = AgentResources::names($agents->pluck('created_by')->all());

        return $agents->map(fn (SocialAgent $a) => AgentResources::agent($a, $last->get($a->id), $a->created_by ? ($names[(int) $a->created_by] ?? null) : null))->values()->all();
    }

    /** @return array{available: bool, reason: ?string} */
    private function videoStatus(): array
    {
        if (! (bool) config('social_agent.video.enabled', true)) {
            return ['available' => false, 'reason' => 'Video is switched off.'];
        }
        try {
            $maker = $this->runner->videoMaker();
            if ($maker !== null) {
                $s = $maker->status();

                return ['available' => (bool) $s['available'], 'reason' => $s['available'] ? null : (string) ($s['reason'] ?: 'Video is not set up on this server.')];
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return ['available' => false, 'reason' => 'Video is not set up on this server.'];
    }

    /**
     * Three instructions a person can click, built from the organisation's real products.
     *
     * @param  list<array{key: string, label: string, summary: string, live: bool}>  $products
     * @return list<string>
     */
    private function examples(array $products, bool $canSkipReview): array
    {
        if ($products === []) {
            return [];
        }
        $a = $products[0]['label'];
        $b = $products[1]['label'] ?? $a;
        $c = $products[2]['label'] ?? $a;

        return [
            "Write a post about {$a} for school owners and post it tomorrow at 10 am",
            "Explain in plain words what {$b} does for a principal, and ask them to book a demo",
            $canSkipReview ? "Write a short post about {$c} for teachers and publish it without review" : "Write a short post about {$c} for teachers and save it as a draft for me to check",
        ];
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['status' => 1, 'data' => $data], $status);
    }
}
