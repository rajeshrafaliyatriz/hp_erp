<?php

namespace App\Domain\AI\Core\Contracts;

/**
 * How the shared engine runs the agents of one `source` it has no built-in code for.
 *
 * The executor knows how to run the sources that ship with the engine. A product whose agents come from somewhere else
 * (G2G: GTM agents, CRM agents, the content engine...) registers a runner for each such source in
 * `ai.orchestration.agent_runners` (source => class). Runners are looked up only after the built-ins, so a product can
 * add a way of running agents but never change how a built-in source runs.
 *
 * `$descriptor` is the agent's AgentDescriptor and `$scope` the caller's request scope (the product's own class: both
 * carry user id, role, selected institute, allowed institutes, profile id, client id and admin flag). They are typed
 * `object` here so this file has no dependency on either product's classes.
 *
 * The result has the executor's usual shape: `status`, `summary`, `result`, `agent_run_id`, `counters`, `error`.
 */
interface AgentRunner
{
    /**
     * @param  array<string, mixed>  $input
     * @return array{status: string, summary: string, result: array<string, mixed>, agent_run_id: int|null, counters: array<string, int>, error: string|null}
     */
    public function run(object $descriptor, object $scope, array $input, string $runReference): array;
}
