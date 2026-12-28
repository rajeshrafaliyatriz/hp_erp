<?php

namespace App\Domain\AI\ModuleAutomation;

use App\Domain\AI\Orchestration\CentralAgentRegistry;
use App\Services\Ai\AiRequestScope;
use App\Services\DeepSeekService;
use App\Domain\AI\Configuration\ModuleDeepSeekModel;
use InvalidArgumentException;
use RuntimeException;

/**
 * "Tell me what you need" for a module. The AI reads the requirement and decides, from the module's REAL tables and the
 * REAL agents already registered, between:
 *   use_existing  an agent that already does this: use it
 *   need_info     something is missing: ask the person (questions), then call again with the answers
 *   proposal      nothing fits: build a read-only automation from the tables it chose (stored as a proposal, nothing switched on)
 *   cannot        the module has nothing this can be built on
 *
 * The AI never gets to invent anything: it is handed only names that exist (tables, columns, agent keys), and every name in
 * its answer is checked against that same list. A table or column that is not real is dropped; if nothing real is left the
 * answer becomes a question or a refusal, never a made-up automation. No row content is sent to the AI, only names.
 */
final class G2gRequirementRouter
{
    private const MAX_TABLES = 6;
    private const MAX_QUESTIONS = 3;

    /**
     * @param (callable(array<int,array{role:string,content:string}>, int, int):array<string,mixed>)|null $llm  the AI call (a test replaces it)
     * @param (callable(string,int):array<string,mixed>)|null $analyze  the module study (a test replaces it)
     */
    public function __construct(
        private readonly G2gModuleCatalogue $catalogue,
        private readonly G2gAutomationService $service,
        private readonly CentralAgentRegistry $registry,
        private readonly mixed $llm = null,
        private readonly mixed $analyze = null,
    ) {
    }

    /**
     * @param  array<int,array{question:string,answer:string}>  $answers  earlier questions of this same conversation
     * @return array<string,mixed>
     */
    public function route(string $module, string $requirement, array $answers, AiRequestScope $scope, bool $forceBuild = false): array
    {
        $inst = $scope->selectedInstituteId;
        $module = strtolower(trim($module));
        $requirement = trim($requirement);
        if (! $this->catalogue->exists($module, $inst)) {
            throw new InvalidArgumentException("'{$module}' is not a module of this application.");
        }
        $suggest = $requirement === '' && $answers === [];
        if (! $suggest && mb_strlen($requirement) < 10) {
            throw new InvalidArgumentException('Describe what you need (at least 10 characters), or leave it empty and I will suggest what this module can do.');
        }

        $analysis = $this->analyze !== null ? ($this->analyze)($module, $inst) : $this->catalogue->analyzer($inst)->analyze($module);
        $tables = $this->usableTables($analysis);
        $agents = $this->agentsFor($analysis, $inst);

        if ($tables === [] && $agents === []) {
            return ['decision' => 'cannot', 'message' => 'This module has no tables this can safely be built on (they are missing or not separated by organisation).'];
        }

        if ($suggest) {
            return $this->suggestions($module, $tables, $agents, $inst, $scope->userId);
        }

        $ai = $this->ask($this->messages($module, $requirement, $answers, $tables, $agents, $forceBuild), $inst, $scope->userId);
        $decision = (string) ($ai['decision'] ?? '');

        if ($decision === 'use_existing' && ! $forceBuild) {
            $key = (string) ($ai['agent_key'] ?? '');
            if (isset($agents[$key])) {
                return ['decision' => 'use_existing', 'agent' => ['agent_key' => $key, 'name' => $agents[$key]['name'], 'purpose' => $agents[$key]['purpose']], 'message' => $this->text($ai['reason'] ?? '', 'This agent already does what you need.')];
            }
            $decision = 'build';   // it named an agent that is not real: do not trust that answer
        }

        if ($decision === 'need_info' && ! $forceBuild && count($answers) < 2) {
            $qs = [];
            foreach ((array) ($ai['questions'] ?? []) as $q) {
                $text = $this->text(is_array($q) ? ($q['question'] ?? '') : $q, '');
                if ($text !== '') {
                    $qs[] = ['question' => $text, 'why' => $this->text(is_array($q) ? ($q['why'] ?? '') : '', '')];
                }
            }
            if ($qs !== []) {
                return ['decision' => 'need_info', 'questions' => array_slice($qs, 0, self::MAX_QUESTIONS), 'message' => 'I need a little more to build this correctly.'];
            }
        }

        if ($decision === 'cannot') {
            return ['decision' => 'cannot', 'message' => $this->text($ai['reason'] ?? '', 'This cannot be built from what this module holds.')];
        }

        return $this->build($module, $requirement, $answers, $analysis, $tables, $ai, $scope);
    }

    /**
     * The person gave no requirement: say what this module could do, from its real tables and real agents. Each suggestion is
     * either an agent that already exists (its key is checked against the real list) or something that could be built.
     *
     * @param  array<string,array<string,mixed>>  $tables
     * @param  array<string,array{name:string,purpose:string}>  $agents
     * @return array<string,mixed>
     */
    private function suggestions(string $module, array $tables, array $agents, int $inst, int $userId): array
    {
        $t = [];
        foreach ($tables as $name => $def) {
            $t[] = $name . ' (' . implode(', ', array_slice($def['columns'], 0, 30)) . ')';
        }
        $a = [];
        foreach ($agents as $key => $def) {
            $a[] = "{$key}: {$def['name']} - {$def['purpose']}";
        }
        $system = 'You suggest useful things a business user could ask for in the "' . $module . '" module. You are given ONLY real tables (with columns) and the agents that already exist. '
            . 'Return only JSON: {"suggestions":[{"title":"","description":"","agent_key":""}]} with 3 to 5 suggestions. Put an agent_key only when an existing agent already does it; '
            . 'otherwise leave it empty and describe a read-only report or summary that the listed tables can support. Never mention a table or agent that is not listed. Write titles and descriptions in the language of the module name or, if unknown, English.';
        $user = "Tables:\n- " . ($t === [] ? '(none)' : implode("\n- ", $t)) . "\n\nExisting agents:\n- " . ($a === [] ? '(none)' : implode("\n- ", $a));

        $ai = $this->ask([['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]], $inst, $userId);
        $out = [];
        foreach (array_slice((array) ($ai['suggestions'] ?? []), 0, 5) as $s) {
            $title = $this->text(is_array($s) ? ($s['title'] ?? '') : '', '');
            if ($title === '') {
                continue;
            }
            $key = (string) ($s['agent_key'] ?? '');
            $out[] = ['title' => $title, 'description' => $this->text($s['description'] ?? '', ''), 'agent_key' => isset($agents[$key]) ? $key : null];
        }

        return $out === []
            ? ['decision' => 'cannot', 'message' => 'I could not find anything to suggest from what this module holds. Describe what you need instead.']
            : ['decision' => 'suggest', 'suggestions' => $out, 'message' => 'Here is what this module can do. Pick one, or describe your own.'];
    }

    /**
     * @param  array<string,mixed>  $analysis
     * @param  array<string,array<string,mixed>>  $tables
     * @param  array<string,mixed>  $ai
     * @return array<string,mixed>
     */
    private function build(string $module, string $requirement, array $answers, array $analysis, array $tables, array $ai, AiRequestScope $scope): array
    {
        $chosen = [];
        $hints = [];
        foreach ((array) ($ai['tables'] ?? []) as $t) {
            $name = (string) (is_array($t) ? ($t['name'] ?? '') : $t);
            if (! isset($tables[$name]) || isset($chosen[$name])) {
                continue;     // not a real, tenant-separated table of this module
            }
            $chosen[$name] = $tables[$name];
            $focus = is_array($t) ? (string) ($t['focus_column'] ?? '') : '';
            if ($focus !== '' && in_array($focus, $tables[$name]['columns'], true)) {
                $hints[] = $focus;
            }
            if (count($chosen) >= self::MAX_TABLES) {
                break;
            }
        }
        if ($chosen === []) {
            return ['decision' => 'cannot', 'message' => 'None of the tables the AI named exist in this module, so nothing was built. Try describing the requirement with the words used on the module\'s screens.'];
        }

        $analysis['tables'] = array_values($chosen);
        $instruction = $requirement;
        foreach ($answers as $a) {
            $instruction .= '. ' . trim((string) ($a['question'] ?? '')) . ' ' . trim((string) ($a['answer'] ?? ''));
        }
        if ($hints !== []) {
            $instruction .= ' (by ' . implode(', ', array_unique($hints)) . ')';
        }

        $proposal = $this->service->proposeFromAnalysis($module, mb_substr($instruction, 0, 1900), $analysis, $scope);

        $out = ['decision' => 'proposal', 'proposal_id' => $proposal['id'], 'tables' => array_keys($chosen), 'message' => $this->text($ai['summary'] ?? '', 'Here is what I would build. Try it on your data before switching it on.')];
        $c = is_array($ai['change'] ?? null) ? $ai['change'] : [];
        $t = (string) ($c['table'] ?? '');
        if (isset($chosen[$t]) && ($chosen[$t]['access'] ?? '') === 'read_write' && in_array((string) ($c['column'] ?? ''), $chosen[$t]['columns'], true)
            && is_scalar($c['value'] ?? null) && is_array($c['where'] ?? null) && $c['where'] !== []) {
            $out['change'] = ['table' => $t, 'column' => (string) $c['column'], 'value' => $c['value'], 'where' => array_values($c['where'])];
        }

        return $out;
    }

    /** @param array<string,mixed> $analysis @return array<string,array<string,mixed>> real tables that are separated by organisation and readable */
    private function usableTables(array $analysis): array
    {
        $out = [];
        foreach ((array) ($analysis['tables'] ?? []) as $t) {
            if (($t['tenant_column'] ?? null) !== null && in_array($t['access'] ?? '', ['read', 'read_write'], true)) {
                $out[(string) $t['name']] = $t;
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $analysis @return array<string,array{name:string,purpose:string}> */
    private function agentsFor(array $analysis, int $inst): array
    {
        $keys = array_flip(array_map(static fn ($a) => (string) $a['agent_key'], (array) ($analysis['existing_agents'] ?? [])));
        $out = [];
        foreach ($this->registry->all($inst) as $d) {
            if (isset($keys[$d->key])) {
                $out[$d->key] = ['name' => $d->name, 'purpose' => $d->purpose];
            }
        }

        return $out;
    }

    /** @return array<int,array{role:string,content:string}> */
    private function messages(string $module, string $requirement, array $answers, array $tables, array $agents, bool $forceBuild): array
    {
        $t = [];
        foreach ($tables as $name => $def) {
            $t[] = $name . ' (' . implode(', ', array_slice($def['columns'], 0, 40)) . ')' . (($def['access'] ?? '') === 'read_write' ? ' [writable]' : '');
        }
        $a = [];
        foreach ($agents as $key => $def) {
            $a[] = "{$key}: {$def['name']} - {$def['purpose']}";
        }
        $qa = '';
        foreach ($answers as $x) {
            $qa .= 'Q: ' . trim((string) ($x['question'] ?? '')) . "\nA: " . trim((string) ($x['answer'] ?? '')) . "\n";
        }

        $system = 'You decide how to handle a request for the "' . $module . '" module of a business application. You are given ONLY real names: '
            . 'tables with their columns, and agents that already exist. Never use a name that is not in the lists. Return only JSON: '
            . '{"decision":"use_existing|need_info|build|cannot","reason":"","agent_key":"","questions":[{"question":"","why":""}],"tables":[{"name":"","focus_column":""}],"change":null,"summary":""}. '
            . 'use_existing: an existing agent already does the request (give its agent_key). need_info: the request is too vague to choose tables (max 3 short questions; '
            . 'never ask what the lists already tell you). build: choose up to 6 tables from the list and, for each, one column to break the counts down by (focus_column, may be empty). '
            . 'cannot: nothing in the lists can serve the request. '
            . 'change: keep it null for a report. ONLY when the request asks to set or fill a value on records, set it to {"table":"","column":"","value":"","where":[{"column":"","op":"empty|eq","value":""}]} using a [writable] table that is also in "tables"; "where" says which records (never empty) and "value" must be given by the person (ask with need_info when it is not). '
            . 'The request may be in any language: write reason, questions and summary in the language of the request, but keep every table, column and agent name exactly as listed.'
            . ($forceBuild || $answers !== [] ? ' Do not answer use_existing or ask again: decide build or cannot.' : '');

        $user = "Request: {$requirement}\n" . ($qa !== '' ? "Earlier questions and answers:\n{$qa}" : '')
            . "\nTables:\n- " . ($t === [] ? '(none)' : implode("\n- ", $t))
            . "\n\nExisting agents:\n- " . ($a === [] ? '(none)' : implode("\n- ", $a));

        return [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]];
    }

    /** @param array<int,array{role:string,content:string}> $messages @return array<string,mixed> */
    private function ask(array $messages, int $inst, int $userId): array
    {
        if ($this->llm !== null) {
            return (array) ($this->llm)($messages, $inst, $userId);
        }
        return app(\App\Domain\AI\ModuleAutomation\G2gAgentAi::class)->json($messages, $inst, $userId, ['module' => 'agent_builder', 'related_type' => 'requirement_router', 'deepseek_tables' => ['talent_recruitment', 'capability_library']]);
    }

    private function text(mixed $v, string $fallback): string
    {
        $s = trim(strip_tags((string) $v));

        return $s === '' ? $fallback : mb_substr($s, 0, 400);
    }
}
