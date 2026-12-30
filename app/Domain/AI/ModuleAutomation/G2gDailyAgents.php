<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * "Do this every day": a requirement the person approved once, run each day without being asked again.
 *
 * A daily run reads the organisation's data and writes a result; it has no tool that can change or send anything, so one
 * approval cannot turn into unwatched writes. The agent row in `agentic_agents` is the on/off switch.
 */
class G2gDailyAgents
{
    public const KIND = 'daily_report';
    private const TRIES = 3;

    public function __construct(private readonly ?G2gTaskAgent $tasks = null, private readonly ?string $root = null)
    {
    }

    /** The person's yes to running it every day. @return array<string,mixed> */
    public function add(AiRequestScope $scope, string $requirement): array
    {
        $requirement = trim($requirement);
        if (mb_strlen($requirement) < 10) {
            throw new InvalidArgumentException('Tell me what it should do every day (at least 10 characters).');
        }
        $inst = $scope->selectedInstituteId;
        foreach ($this->rows($inst) as $row) {
            if (mb_strtolower((string) $row->description) === mb_strtolower(mb_substr($requirement, 0, 500))) {
                $this->setOn((int) $row->id, true, $scope);

                return $this->list($scope);
            }
        }
        DB::table('agentic_agents')->insert([
            'sub_institute_id' => $inst, 'origin' => 'tenant', 'name' => 'Daily: ' . G2gRequirementAgent::nameFor($requirement), 'description' => mb_substr($requirement, 0, 500),
            'module' => 'General', 'sub_module' => 'Requirement', 'role' => G2gRequirementAgent::ROLE,
            'model' => (string) config('ai.agent_builder_model', 'gemini-3.1-flash-lite'), 'temperature' => 0.2, 'max_tokens' => 3000,
            'system_prompt' => 'Run the requirement on the organisation\'s data once a day and report the result.',
            'tools' => json_encode(['knowledge_base', 'sql_query']), 'config_schema' => json_encode(['kind' => self::KIND, 'requirement' => mb_substr($requirement, 0, 1400)]),
            'status' => 'deployed', 'created_by' => $scope->userId, 'updated_by' => $scope->userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->list($scope);
    }

    /** @return array{agents:list<array<string,mixed>>} */
    public function list(AiRequestScope $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $state = $this->state($inst);

        return ['agents' => array_values(array_map(static function ($r) use ($state) {
            $s = $state[(int) $r->id] ?? [];

            return ['id' => (int) $r->id, 'name' => (string) $r->name, 'requirement' => (string) $r->description, 'on' => $r->status === 'deployed',
                'last_at' => $s['at'] ?? null, 'last_status' => $s['status'] ?? null, 'answer' => $s['answer'] ?? '', 'tables' => $s['tables'] ?? []];
        }, $this->rows($inst)))];
    }

    public function setOn(int $id, bool $on, AiRequestScope $scope): array
    {
        $n = DB::table('agentic_agents')->where('id', $id)->where('sub_institute_id', $scope->selectedInstituteId)->where('config_schema', 'like', '%"' . self::KIND . '"%')
            ->update(['status' => $on ? 'deployed' : 'paused', 'updated_by' => $scope->userId, 'updated_at' => now()]);
        if ($n === 0) {
            throw new InvalidArgumentException('No such daily agent in this organisation.');
        }

        return $this->list($scope);
    }

    /** @return list<int> */
    public function enabledInstitutes(): array
    {
        return DB::table('agentic_agents')->where('role', G2gRequirementAgent::ROLE)->where('status', 'deployed')->whereNull('deleted_at')
            ->where('config_schema', 'like', '%"' . self::KIND . '"%')->distinct()->pluck('sub_institute_id')->map(static fn ($v) => (int) $v)->all();
    }

    /** Runs what is due: once a day each; a failed run is tried again, at most three times that day. @return int how many ran */
    public function runDue(int $inst, ?int $only = null): int
    {
        $ran = 0;
        $today = now()->toDateString();
        foreach ($this->rows($inst) as $row) {
            $s = $this->state($inst)[(int) $row->id] ?? [];
            $sameDay = ($s['day'] ?? '') === $today;
            if ($only !== null ? (int) $row->id !== $only : ($row->status !== 'deployed' || ($sameDay && (($s['status'] ?? '') !== 'failed' || ($s['tries'] ?? 0) >= self::TRIES)))) {
                continue;
            }
            $scope = new AiRequestScope((int) $row->created_by, 'administrator', $inst, [$inst], null, null, false, false);
            $requirement = (string) (json_decode((string) $row->config_schema, true)['requirement'] ?? $row->description);
            try {
                $agent = $this->tasks ?? app(G2gTaskAgent::class);
                $task = $agent->start($requirement, $scope, null, true);
                for ($i = 0; $i < 4 && $task['status'] === 'working'; $i++) {
                    $task = $agent->advance($task['id'], $scope, '');
                }
                $ok = in_array($task['status'], ['done', 'cannot'], true);
                $last = $task['log'] === [] ? '' : (string) end($task['log'])['text'];
                $result = ['status' => $ok ? $task['status'] : 'failed', 'answer' => $ok ? $task['answer'] : ($last ?: 'It did not finish.'), 'tables' => $task['tables'] ?? []];
            } catch (\Throwable $e) {
                report($e);
                $result = ['status' => 'failed', 'answer' => mb_substr($e->getMessage(), 0, 250)];
            }
            $state = $this->state($inst);
            $state[(int) $row->id] = $result + ['at' => now()->toDateTimeString(), 'day' => $today, 'tries' => $sameDay ? ($s['tries'] ?? 0) + 1 : 1];
            file_put_contents($this->file($inst), json_encode($state, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
            $ran++;
        }

        return $ran;
    }

    /** @return list<object> */
    private function rows(int $inst): array
    {
        return DB::table('agentic_agents')->where('sub_institute_id', $inst)->where('role', G2gRequirementAgent::ROLE)->whereNull('deleted_at')
            ->where('config_schema', 'like', '%"' . self::KIND . '"%')->orderBy('id')->get(['id', 'name', 'description', 'status', 'config_schema', 'created_by'])->all();
    }

    private function file(int $inst): string
    {
        $dir = $this->root ?? storage_path('app/ai/g2g_daily');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('The daily folder could not be created.');
        }

        return "{$dir}/{$inst}.json";
    }

    /** @return array<int,array<string,mixed>> */
    private function state(int $inst): array
    {
        $f = $this->file($inst);

        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }
}
