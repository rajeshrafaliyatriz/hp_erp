<?php

namespace App\Http\Controllers\Platform\Agents;

use App\Http\Controllers\Controller;
use App\Support\Agents\Modules;
use App\Support\Agents\Scope;
use App\Support\Agents\UserAgents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The Agent workspace (a separate frontend) beside its chat: who is signed in, what the login may ask, and the agents a user
 * has made. A form that is confirmed there goes straight to the ERP's own endpoint, not through here.
 */
class AgentController extends Controller
{
    private const KEEP = 30;

    /** Who is signed in, for which organisation, and the years to choose from. */
    public function session()
    {
        $scope = $this->scope();

        return response()->json([
            'user' => ['name' => $scope->userName, 'profile' => $scope->profileName],
            'institutes' => [['id' => $scope->org, 'name' => $scope->orgName]],
            'instituteId' => $scope->org,
            'years' => $scope->years,
            'syear' => $scope->syear,
            'terms' => [],
            'termId' => null,
        ]);
    }

    /** The user's agents, and the modules (with their lookups, changes and ready-made agents) this login may open. */
    public function index()
    {
        $scope = $this->scope();

        return response()->json(['data' => array_values(UserAgents::of($scope->user)), 'modules' => Modules::list($scope)]);
    }

    /** The models to choose from. The first is used when none is picked. */
    public function models()
    {
        return response()->json(['data' => self::modelList()]);
    }

    /** @return array<int,string> */
    public static function modelList(): array
    {
        $listed = array_map('trim', explode(',', (string) config('services.ollama.agent_models')));

        return array_values(array_unique(array_filter(array_merge([(string) config('services.ollama.model')], $listed))));
    }

    public function store(Request $request)
    {
        return $this->save($request, bin2hex(random_bytes(4)), true);
    }

    public function update(Request $request, string $id)
    {
        return $this->save($request, $id, false);
    }

    public function destroy(string $id)
    {
        UserAgents::change($this->scope()->user, fn (array $agents) => array_diff_key($agents, [$id => 1]));

        return response()->json(['message' => 'Deleted.']);
    }

    private function save(Request $request, string $id, bool $new)
    {
        $v = Validator::make($request->all(), [
            'name' => 'required|string|max:40',
            'role' => 'nullable|string|max:60',
            'instructions' => 'required|string|max:1500',
            'tools' => 'present|array',
            'tools.*' => 'in:'.implode(',', Modules::tools()),
            'prompts' => 'present|array|max:3',
            'prompts.*' => 'required|string|max:200',
        ]);
        if ($v->fails()) {
            return response()->json(['error' => ['code' => 'validation', 'message' => $v->errors()->first()]], 422);
        }
        $data = $v->validated();
        $agent = ['id' => $id, 'name' => trim($data['name']), 'role' => trim((string) ($data['role'] ?? '')), 'instructions' => trim($data['instructions']),
            'tools' => array_values(array_unique($data['tools'])), 'prompts' => array_values($data['prompts'])];
        $problem = null;
        UserAgents::change($this->scope()->user, function (array $agents) use ($id, $new, $agent, &$problem) {
            $problem = match (true) {
                ! $new && ! isset($agents[$id]) => [404, 'That agent no longer exists.'],
                $new && count($agents) >= self::KEEP => [422, 'You already have '.self::KEEP.' agents. Delete one first.'],
                default => null,
            };

            return $problem ? $agents : [$id => $agent] + $agents;
        });

        return $problem
            ? response()->json(['error' => ['code' => 'agent', 'message' => $problem[1]]], $problem[0])
            : response()->json(['data' => $agent], $new ? 201 : 200);
    }

    private function scope(): Scope
    {
        return Scope::current(request()) ?? abort(response()->json(['message' => 'Please sign in again.'], 401));
    }
}
