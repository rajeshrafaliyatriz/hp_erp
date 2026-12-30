<?php

namespace App\Services\Ai\Agent;

use App\Domain\AI\Agent\Tool;
use App\Domain\AI\Agent\ToolProvider;
use App\Domain\AI\ModuleAutomation\G2gDataReader;
use App\Domain\AI\ModuleAutomation\G2gInternalApi;
use App\Domain\AI\ModuleAutomation\G2gToolCatalogue;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use InvalidArgumentException;
use RuntimeException;

/** G2G's tools: its knowledge graph, its own records (read only), and every screen action of the application. */
final class G2gToolProvider implements ToolProvider
{
    public function tools(object $scope): array
    {
        $inst = $scope->selectedInstituteId;
        $graph = static fn (string $method) => static fn (array $args): array => app(GraphIntelligenceService::class)->{$method}($args, $scope);
        $tools = [
            new Tool('graph.search', 'Search the knowledge graph (job roles, skills, competencies, people and how they link).', ['q' => 'text to search', 'limit' => 'number up to 30'], false, $graph('search')),
            new Tool('graph.traverse', 'Follow the links of one knowledge-graph node found by graph.search.', ['entityKey' => 'string', 'id' => 'string', 'depth' => '1 or 2'], false, $graph('traverse')),
            new Tool('graph.root_cause', 'Likely root causes of capability gaps, from the knowledge graph.', [], false, $graph('rootCause')),
            new Tool('graph.risks', 'Capability risk indicators from the knowledge graph.', [], false, $graph('riskIndicators')),
        ];
        if (! $scope->isAdmin && ! $scope->isPlatformOwner) {
            return $tools;
        }
        $data = new G2gDataReader();

        return array_merge($tools, [
            new Tool('data.find_tables', 'Find which tables hold something.', ['words' => 'string'], false, static fn (array $a): array => ['tables' => $data->find((string) ($a['words'] ?? ''))]),
            new Tool('data.describe', 'The columns of a table and how many records this organisation has.', ['table' => 'string'], false, static fn (array $a): array => $data->describe((string) ($a['table'] ?? ''), $inst)),
            new Tool('data.read', 'Read, filter or count this organisation\'s records. People are in tbluser; task.task_allocated_to = tbluser.id.', ['table' => 'string', 'columns' => ['string'], 'where' => [['column' => '', 'op' => '=|!=|>|>=|<|<=|like|empty|not_empty', 'value' => '']], 'group_by' => 'string', 'order_by' => 'string', 'desc' => true], false, static fn (array $a): array => $data->read($a, $inst)),
            new Tool('app.find', 'Find screen actions of the application by words; returns their names and fields. Use before app.get or app.change.', ['words' => 'string'], false, static function (array $a): array {
                $catalogue = app(G2gToolCatalogue::class);
                $keys = $catalogue->candidates(array_keys($catalogue->modules()), (string) ($a['words'] ?? ''), 8);

                return array_map(static fn (string $key) => ['action' => $key, 'fields' => mb_substr($catalogue->fields($key), 0, 500)], $keys);
            }),
            new Tool('app.get', 'Open a GET action found by app.find. "path" fills {placeholders}.', ['action' => 'GET api/...', 'path' => [], 'query' => []], false, fn (array $a): array => $this->call($a, $scope, false)),
            new Tool('app.change', 'Run a POST, PUT, PATCH or DELETE action found by app.find. It changes the application.', ['action' => 'POST api/...', 'path' => [], 'query' => [], 'body' => []], true, fn (array $a): array => $this->call($a, $scope, true)),
        ]);
    }

    private function call(array $a, object $scope, bool $writes): array
    {
        $tool = app(G2gToolCatalogue::class)->all()[(string) ($a['action'] ?? '')] ?? null;
        if ($tool === null || ($tool['method'] !== 'GET') !== $writes) {
            throw new InvalidArgumentException('That is not an available action of this kind. Use app.find.');
        }
        $uri = $tool['uri'];
        foreach ((array) ($a['path'] ?? []) as $name => $value) {
            if (is_scalar($value) && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', (string) $value) === 1) {
                $uri = str_replace(['{' . $name . '}', '{' . $name . '?}'], (string) $value, $uri);
            }
        }
        $uri = preg_replace('#/\{[^}]+\?\}#', '', $uri) ?? $uri;
        if (str_contains($uri, '{')) {
            throw new InvalidArgumentException('Give every {placeholder} a value in "path".');
        }
        $params = $this->asCaller(array_merge((array) ($a['query'] ?? []), $writes ? (array) ($a['body'] ?? []) : []), $scope)
            + ['sub_institute_id' => $scope->selectedInstituteId, 'user_id' => $scope->userId, 'type' => 'API'];
        $token = (string) request()->bearerToken();
        $api = app(G2gInternalApi::class);
        $response = $writes ? $api->call($tool['method'], $uri, $token, $params) : $api->read($uri, $token, $params);
        $body = json_decode((string) $response->getContent(), true);
        if ($response->getStatusCode() >= 300 || (is_array($body) && in_array($body['status'] ?? $body['success'] ?? null, [false, 0, '0'], true))) {
            throw new RuntimeException('The application refused it (HTTP ' . $response->getStatusCode() . '): ' . mb_substr((string) $response->getContent(), 0, 250));
        }

        return is_array($body) ? $body : ['text' => mb_substr(strip_tags((string) $response->getContent()), 0, 600)];
    }

    /** The organisation and login are the caller's, at any depth; the model cannot name another one. */
    private function asCaller(array $params, object $scope): array
    {
        foreach ($params as $k => $v) {
            $key = strtolower((string) $k);
            if (in_array($key, ['token', 'access_token', 'authorization'], true)) {
                unset($params[$k]);
            } elseif (in_array($key, ['sub_institute_id', 'subinstituteid', 'institute_id'], true)) {
                $params[$k] = $scope->selectedInstituteId;
            } elseif (is_array($v)) {
                $params[$k] = $this->asCaller($v, $scope);
            }
        }

        return $params;
    }
}
