<?php

namespace App\Domain\Automation\Registry;

use Closure;

/**
 * Something a workflow step may do, as a module declares it.
 *
 * `affects` is the blast radius in one word and decides who may use the action: `targets` (it acts only on the people the step is aimed at through its `to`
 * parameter: a notice, a task, an enrolment; safe in any scope because `to` is limited to the scope's own people) or `records` (it changes shared records of
 * the module: only a role or whole-organisation workflow may use it). A personal, team or department workflow may use only `targets` actions.
 *
 * `runner` receives the ActionContext and the step's validated params and returns an ActionResult. It must be idempotent for `$context->idempotencyKey`.
 */
final class ActionDef
{
    /**
     * @param  'targets'|'records'  $affects
     * @param  list<ParamDef>  $params
     * @param  Closure(ActionContext, array<string, mixed>): ActionResult  $runner
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $module,
        public readonly string $affects,
        public readonly array $params,
        public readonly Closure $runner,
        public readonly string $description = '',
    ) {
    }

    public function param(string $key): ?ParamDef
    {
        foreach ($this->params as $param) {
            if ($param->key === $key) {
                return $param;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'module' => $this->module,
            'affects' => $this->affects,
            'description' => $this->description,
            'params' => array_map(static fn (ParamDef $p) => $p->toArray(), $this->params),
        ];
    }
}
