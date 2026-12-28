<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Services\Ai\AiRequestScope;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The agent for ANY requirement (not only a job role). When no agent of the organisation fits what a person asks for, one is made from
 * the requirement itself and stored in agent management (`agentic_agents`, status draft) for this institute. It does nothing until the
 * person switches it on; after that it does the work with the application's own APIs, asks before it changes anything, and reports
 * honestly what it could and could not do.
 *
 * Nothing new is added to the database: the agent is one row of the existing table.
 */
final class G2gRequirementAgent
{
    public const ROLE = 'requirement';

    private const STOP = ['the', 'a', 'an', 'to', 'of', 'for', 'and', 'or', 'in', 'on', 'at', 'by', 'with', 'from', 'me', 'my', 'our', 'we', 'i', 'you', 'please', 'can', 'could', 'would',
        'need', 'want', 'make', 'give', 'show', 'do', 'it', 'is', 'are', 'be', 'that', 'this', 'all', 'every', 'each', 'some', 'new', 'agent', 'create', 'build', 'help', 'now', 'which', 'what', 'how'];

    /** @return array<string,mixed> the stored (or already existing) agent; status is draft until the person switches it on */
    public function create(AiRequestScope $scope, string $requirement, string $module = ''): array
    {
        $inst = $scope->selectedInstituteId;
        $requirement = trim($requirement);
        if (mb_strlen($requirement) < 10) {
            throw new InvalidArgumentException('Tell me what the agent should do (at least 10 characters).');
        }
        $name = self::nameFor($requirement);
        $existing = DB::table('agentic_agents')->where('sub_institute_id', $inst)->where('role', self::ROLE)->where('name', $name)->whereNull('deleted_at')->first(['id', 'status']);
        if ($existing !== null) {
            return $this->view((int) $existing->id, $name, $requirement, (string) $existing->status, true);
        }
        $prompt = "You are \"{$name}\", an agent of this organisation. Your job: " . mb_substr($requirement, 0, 1200) . "\n\n"
            . 'Rules: use only the organisation\'s real data that the application gives you; never invent facts, numbers or names; if the data is not there, say so plainly and say what is missing; '
            . 'if something needs a person or another system, say that; ask before you add, change or send anything; never ask anybody for a password, token or key; '
            . 'at the end of every piece of work list what was done, what was partly done and what was not done, with the reason.';
        $id = (int) DB::table('agentic_agents')->insertGetId([
            'sub_institute_id' => $inst, 'origin' => 'tenant', 'name' => $name, 'description' => mb_substr($requirement, 0, 500),
            'module' => $module !== '' ? $module : 'General', 'sub_module' => 'Requirement', 'role' => self::ROLE, 'model' => (string) config('ai.agent_builder_model', 'gemini-3.1-flash-lite'),
            'temperature' => 0.3, 'max_tokens' => 3000, 'system_prompt' => $prompt, 'tools' => json_encode(['knowledge_base', 'sql_query']),
            'config_schema' => json_encode(['requirement' => mb_substr($requirement, 0, 1400)]), 'status' => 'draft',
            'created_by' => $scope->userId, 'updated_by' => $scope->userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->view($id, $name, $requirement, 'draft', false);
    }

    /** A short readable name from the main words of the requirement. */
    public static function nameFor(string $requirement): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($requirement), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $keep = [];
        foreach ($words as $w) {
            if (mb_strlen($w) > 2 && ! in_array($w, self::STOP, true) && ! in_array($w, $keep, true)) {
                $keep[] = $w;
            }
            if (count($keep) === 4) {
                break;
            }
        }
        $title = $keep === [] ? 'General' : implode(' ', array_map(static fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)) . mb_substr($w, 1), $keep));

        return $title . ' Agent';
    }

    /** @return array<string,mixed> */
    private function view(int $id, string $name, string $requirement, string $status, bool $existed): array
    {
        return ['id' => $id, 'key' => 'agentic:' . $id, 'name' => $name, 'purpose' => mb_substr($requirement, 0, 500), 'status' => $status, 'already_existed' => $existed];
    }
}
