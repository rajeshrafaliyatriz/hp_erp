<?php

namespace App\Support\Agents;

/** The ERP's own AI agents: which there are and how their runs went. Read only; nothing is run from here. */
final class AgenticTools extends Module
{
    public const KEY = 'agentic';

    public const TITLE = 'Agentic AI';

    public const ABOUT = 'The AI agents set up in the ERP (Agentic AI) and their run log: how many runs, how many failed.';

    public const LIKE = 'did the automatic bots work last night';

    public const RECORDS = 'the ERP\'s AI agents or their runs';

    public const WORDS = 'agentic|ai agents?|bots?(?![a-z])|agent (?:list|runs?|library|run ?log)|(?:list|number) of agents|how many agents|run ?logs?|failed runs?|એજન્ટ[\p{L}\p{M}]*';

    public const LABELS = ['agent_list' => 'AI agents', 'agent_runs' => 'Agent run log'];

    public const PAGES = ['/module/agentic-ai/agentic-library' => 'Agentic Library', '/module/agentic-ai/run-log' => 'Run Log', '/module/agentic-ai/agent-dashboard' => 'Agent Dashboard'];

    protected const ASKS = [
        'agent_runs' => 'runs?|run ?logs?|fail\w*|worked',
        'agent_list' => 'agents?|agentic|bots?|એજન્ટ',
    ];

    protected const STATES = ['failed' => 'failed|fail|error\w*|નિષ્ફળ'];

    protected const ASIDE = 'did|any|fail|failed|batavo|ai|list|log|agent|agents|run|runs|erp|library|latest|which|number|yadi|યાદી|na';

    public static function may(Scope $scope, string $tool): bool
    {
        return self::others($scope);
    }

    public static function definitions(): array
    {
        return [
            self::tool('agent_list', 'AI agents of the ERP with their number of runs.'),
            self::tool('agent_runs', 'Latest runs of those agents.', ['status' => ['type' => 'string', 'enum' => ['failed']]]),
        ];
    }

    public static function guidance(): array
    {
        return ['Which AI agents there are: agent_list. What ran or failed: agent_runs.'];
    }

    public static function agents(Scope $scope): array
    {
        return self::others($scope) ? [['name' => 'Automation Desk', 'role' => 'AI agents of the ERP', 'blurb' => 'Shows the ERP\'s AI agents and what ran or failed.', 'can' => ['Agents and their runs', 'Failed runs'], 'prompts' => ['List of AI agents', 'Failed agent runs']]] : [];
    }

    public static function chips(Scope $scope): array
    {
        return self::others($scope) ? [['label' => 'Agent runs', 'text' => 'Agent run log']] : [];
    }

    protected function agentList(array $args, string $question): array
    {
        $found = $this->pages('agentic/agents', [], 'data', 'pagination.last_page', 100);
        if (! isset($found['rows'])) {
            return $this->denied($found);
        }
        $rows = $found['rows'];
        $n = count($rows);
        if (! $n) {
            return $this->reply([], 'No AI agent is set up.', 'કોઈ AI agent નથી.');
        }
        usort($rows, fn ($a, $b) => (int) $b['total_runs'] <=> (int) $a['total_runs']);
        $ran = count(array_filter($rows, fn ($r) => (int) $r['total_runs'] > 0));

        // prompts, tools and settings of an agent stay on its own screen
        return $this->reply([], '**'.self::many($n, 'agent').'**, '.$ran.' of them have run.'.$this->shown($n), "**{$n} agent**, તેમાંથી {$ran} ચાલ્યા છે.".$this->shown($n), [
            self::table('AI agents', ['Agent' => 'name', 'Module' => 'module', 'Status' => 'status', 'Runs' => 'total_runs', 'Last run' => fn ($r) => self::day(substr((string) ($r['last_run_at'] ?? ''), 0, 10))], $rows)]);
    }

    protected function agentRuns(array $args, string $question): array
    {
        [$status, $body] = $this->scope->get('agentic/runs', ['per_page' => 200]);
        if ($status !== 200) {
            return $this->denied(['status' => $status, 'says' => $body['message'] ?? '']);
        }
        $rows = $body['data'] ?? [];
        $total = (int) ($body['pagination']['total'] ?? count($rows));
        $labels = [$total > count($rows) ? $this->t('latest '.count($rows).' of '.$total.' runs', $total.' માંથી છેલ્લા '.count($rows)) : ''];
        if (($args['status'] ?? '') === 'failed') {
            $rows = array_values(array_filter($rows, fn ($r) => in_array(strtolower((string) $r['status']), ['failed', 'error'], true)));
            $labels[] = $this->t('failed', 'નિષ્ફળ');
        }
        $n = count($rows);
        if (! $n) {
            return $this->reply($labels, 'No run matches this.', 'આવો કોઈ run નથી.');
        }
        $states = self::tally($rows, 'status');
        $split = implode(', ', array_map(fn ($s, $c) => $c.' '.mb_strtolower($s), array_keys($states), $states));

        return $this->reply($labels, '**'.self::many($n, 'run').'**: '.$split.'.'.$this->shown($n), "**{$n} run**: {$split}.".$this->shown($n), [
            self::table('Runs', ['Agent' => 'agent_name', 'Started' => fn ($r) => self::day(substr((string) ($r['started_at'] ?: $r['created_at']), 0, 10)).' '.self::clock((string) ($r['started_at'] ?: $r['created_at'])), 'Status' => 'status', 'Started by' => 'trigger', 'Error' => fn ($r) => mb_strimwidth((string) ($r['error_message'] ?? ''), 0, 100, '…')], $rows)]);
    }
}
