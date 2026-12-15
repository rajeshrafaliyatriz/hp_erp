<?php

namespace App\Domain\Automation\Registry;

use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use InvalidArgumentException;

/**
 * Every trigger and action the installed modules offer, indexed.
 *
 * Built from `config('automation.providers')` once per process (`shared()`), so adding a module is one line in that config and nothing else is edited. Tests swap
 * in a fake with `useProviders()` and put the real one back with `flush()`.
 */
final class ProviderRegistry
{
    private static ?self $shared = null;

    /** @var array<string, TriggerDef> */
    private array $triggers = [];

    /** @var array<string, ActionDef> */
    private array $actions = [];

    /** @var array<string, string> module key => label */
    private array $modules = [];

    /** @param  list<AutomationModuleProvider>  $providers */
    public function __construct(array $providers)
    {
        foreach ($providers as $provider) {
            $this->modules[$provider->module()] = $provider->module();
            foreach ($provider->triggers() as $trigger) {
                if (isset($this->triggers[$trigger->type])) {
                    throw new InvalidArgumentException('Two providers declare the trigger "' . $trigger->type . '".');
                }
                $this->triggers[$trigger->type] = $trigger;
            }
            foreach ($provider->actions() as $action) {
                if (isset($this->actions[$action->key])) {
                    throw new InvalidArgumentException('Two providers declare the action "' . $action->key . '".');
                }
                $this->actions[$action->key] = $action;
            }
        }
    }

    public static function shared(): self
    {
        return self::$shared ??= new self(array_map(
            static fn (string $class) => app($class),
            (array) config('automation.providers', [])
        ));
    }

    /** @param  list<AutomationModuleProvider>  $providers */
    public static function useProviders(array $providers): void
    {
        self::$shared = new self($providers);
    }

    public static function flush(): void
    {
        self::$shared = null;
    }

    public function trigger(string $type): ?TriggerDef
    {
        return $this->triggers[$type] ?? null;
    }

    public function action(string $key): ?ActionDef
    {
        return $this->actions[$key] ?? null;
    }

    /** @return array<string, TriggerDef> */
    public function triggers(): array
    {
        return $this->triggers;
    }

    /** @return array<string, ActionDef> */
    public function actions(): array
    {
        return $this->actions;
    }

    /** Every event type some module can start a workflow from (the intake only ever scans these). @return list<string> */
    public function eventTypes(): array
    {
        return array_keys($this->triggers);
    }

    /** What the builder needs, in one structure. @return array<string, mixed> */
    public function catalogue(): array
    {
        return [
            'modules' => array_values($this->modules),
            'triggers' => array_values(array_map(static fn (TriggerDef $t) => $t->toArray(), $this->triggers)),
            'actions' => array_values(array_map(static fn (ActionDef $a) => $a->toArray(), $this->actions)),
        ];
    }
}
