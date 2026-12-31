<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Agent\UniversalAgent;
use App\Services\Ai\AiRequestScope;
use App\Services\Ai\Improvement\G2gModelCaller;
use InvalidArgumentException;

/**
 * The task screen, daily runs and personal agents, all done by the shared universal engine. Same methods and same answer
 * shape as G2gTaskAgent, so nothing that calls it changes. Tasks the old agent started are still finished by it.
 */
class G2gUniversalTaskAgent extends G2gTaskAgent
{
    public function start(string $requirement, AiRequestScope $scope, ?string $agentId = null, bool $dataOnly = false, ?string $workedFor = null): array
    {
        $saved = null;
        if ($agentId !== null) {
            foreach ($this->agents($scope->selectedInstituteId) as $a) {
                $saved = $a['id'] === $agentId ? $a : $saved;
            }
            $saved ?? throw new InvalidArgumentException('No such agent in this organisation.');
        }
        // Work that has a published procedure is done by the one ESO runner (as the My Tasks drawer does), not by a plan of its own.
        $eso = $this->procedureFor($requirement, $scope);
        $run = $eso === null ? $this->engine($scope)->start($requirement, $dataOnly) : $this->byProcedure($eso, $requirement, $scope);
        $this->remember($scope, $run['id'], ['for' => $workedFor, 'agent' => $saved === null ? null : ['id' => $saved['id'], 'name' => $saved['name'], 'origin' => 'existing']]);

        return $this->shape($run, $scope);
    }

    public function followsProcedure(string $requirement, AiRequestScope $scope): bool
    {
        return $this->procedureFor($requirement, $scope) !== null;
    }

    /** The published procedure the person's words name, when an agent may follow it. */
    private function procedureFor(string $requirement, AiRequestScope $scope): ?array
    {
        try {
            $esos = app(\App\Services\Competency\EsoRunService::class);
            $eso = $esos->match($scope->selectedInstituteId, $esos::asked($requirement));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $eso !== null && \App\Services\Competency\EsoTaskAgent::refusal($eso, $eso['mode']) === null ? $eso : null;
    }

    /** Runs the procedure and keeps the outcome as a finished run, so the screen, its history and the yes/no feedback work as usual. */
    private function byProcedure(array $eso, string $requirement, AiRequestScope $scope): array
    {
        $esos = app(\App\Services\Competency\EsoRunService::class);
        $asked = $esos::asked($requirement);
        $done = $esos->run($eso, ['id' => 0, 'title' => $eso['title']], [], $asked, $scope->selectedInstituteId, $scope->userId);

        $name = 'ESO #' . $eso['id'] . ' v' . ($eso['version'] ?? 1);
        $list = static fn (string $title, array $items) => $items === [] ? '' : "\n\n" . $title . "\n- " . implode("\n- ", $items);
        $answer = match ($done['status']) {
            'escalated' => 'Stopped by the procedure and passed to a person: ' . $done['escalation'],
            'need_info' => 'The procedure needs information that was not given. Send the request again with it.' . $list('Missing:', $done['missing']),
            default => $done['result'],
        } . $list('Left for a person:', $done['left_for_person']);

        $engine = $this->engine($scope);
        $run = $engine->start($asked, true);
        (new \App\Domain\AI\Improvement\ImprovementStore(config('ai.improvement.directory') . '/_agent'))->update(
            (string) config('ai.orchestration.product', 'people_competency'), $scope->selectedInstituteId, $run['id'],
            static fn (array $stored) => array_merge($stored, [
                'status' => 'done', 'answer' => $answer, 'tools' => [],
                'log' => [['text' => 'Followed the published procedure ' . $name . ': ' . $eso['title'] . '. Nothing was changed.', 'ok' => true]],
                'check' => ['ok' => $done['status'] !== 'needs_person', 'problems' => $done['status'] === 'needs_person' ? (array) ($done['checks']['problems'] ?? []) : []],
            ]),
        );

        return $engine->advance($run['id']);
    }

    public function advance(string $id, AiRequestScope $scope, string $token): array
    {
        return $this->old($id) ? parent::advance($id, $scope, $token) : $this->shape($this->engine($scope)->advance($id), $scope);
    }

    public function answer(string $id, array $answers, AiRequestScope $scope): array
    {
        if ($this->old($id)) {
            return parent::answer($id, $answers, $scope);
        }
        $text = implode("\n", array_map(static fn ($a) => $a['question'] . ': ' . $a['answer'], $answers));

        return $this->shape($this->engine($scope)->answer($id, $text), $scope);
    }

    public function decide(string $id, string $key, bool $approve, AiRequestScope $scope, string $token): array
    {
        return $this->old($id) ? parent::decide($id, $key, $approve, $scope, $token) : $this->shape($this->engine($scope)->decide($id, $key, $approve), $scope);
    }

    public function feedback(string $id, bool $right, string $note, AiRequestScope $scope): array
    {
        return $this->old($id) ? parent::feedback($id, $right, $note, $scope) : $this->shape($this->engine($scope)->feedback($id, $right, $note), $scope);
    }

    public function resume(string $id, AiRequestScope $scope): array
    {
        return $this->old($id) ? parent::resume($id, $scope) : $this->shape($this->engine($scope)->resume($id), $scope);
    }

    protected function engine(AiRequestScope $scope): UniversalAgent
    {
        $product = (string) config('ai.orchestration.product', 'people_competency');
        $classes = (array) (config('ai.agent.providers.' . $product) ?? config('ai.agent.providers.default'));

        return new UniversalAgent(
            (string) config('ai.improvement.directory'),
            new G2gModelCaller(),
            array_map(static fn (string $class) => app($class), $classes),
            $product,
            $scope,
            'People are in table tbluser (id, first_name, last_name, allocated_standards = their job role id); a task\'s owner is task.task_allocated_to = tbluser.id. Name people by name, not id. ' . G2gDataReader::meanings(),
        );
    }

    private function old(string $id): bool
    {
        return str_starts_with($id, 'task-');
    }

    /** The engine's answer in the shape the G2G screens already read. */
    private function shape(array $run, AiRequestScope $scope): array
    {
        $kept = $this->recall($scope, $run['id']);
        $parts = explode("\n\nRequest: ", (string) $run['requirement']);
        $request = (string) array_pop($parts);
        $p = $run['pending'];
        if ($p !== null) {
            $call = strtoupper((string) ($p['values']['action'] ?? $p['tool']));
            $p = ['key' => $p['key'], 'say' => $p['say'], 'call' => (string) ($p['values']['action'] ?? $p['tool']), 'values' => $p['values'],
                'danger' => str_starts_with($call, 'DELETE ') ? 'This deletes.' : (preg_match('/SEND|SMS|WHATSAPP|MAIL|NOTIFY|REMIND/', $call) ? 'This sends a message to people.' : (preg_match('/PAY|SALARY|INVOICE/', $call) ? 'This is about money.' : ''))];
        }

        return array_merge($run, [
            'request' => $request, 'for' => $kept['for'] ?? null, 'agent' => $kept['agent'] ?? null, 'plan' => [],
            'questions' => array_map(static fn ($q) => ['question' => $q, 'options' => []], $run['questions']),
            'pending' => $p,
            'repeats' => preg_match('/\b(daily|every ?day|each day|weekly|pending|overdue|due|today|delayed?|reminders?|follow[- ]?ups?|monitor|track|new (tasks?|leads?|requests?|records?)|roj|darroj)\b/i', $request) === 1,
            'daily_requirement' => mb_substr($request . ($parts === [] ? '' : "\n\nContext: " . implode("\n\n", $parts)), 0, 1400),
        ]);
    }

    private function remember(AiRequestScope $scope, string $id, array $data): void
    {
        $file = $this->metaFile($scope, $id);
        if (! is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    private function recall(AiRequestScope $scope, string $id): array
    {
        $file = $this->metaFile($scope, $id);

        return is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
    }

    private function metaFile(AiRequestScope $scope, string $id): string
    {
        return config('ai.improvement.directory') . '/_agent_screen/' . (int) $scope->selectedInstituteId . '/' . basename($id) . '.json';
    }
}
