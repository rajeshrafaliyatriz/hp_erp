<?php

namespace App\Domain\Automation\Service;

use App\Domain\Automation\Registry\ProviderRegistry;

/**
 * Ready-made workflows a person starts from, so the first workflow is a few edits and not a blank page.
 *
 * A template is NOT a hidden feature: it is a complete, valid draft definition (the same document the builder saves) with a plain title and a sentence on what
 * it is for. Choosing one pre-fills the builder; nothing is created until the person saves. A template is offered only when everything it uses exists in this
 * installation (a template that names a step no provider offers is left out, never shown broken).
 */
final class Templates
{
    public function __construct(private readonly ProviderRegistry $registry)
    {
    }

    /**
     * @return list<array<string, mixed>> key, title, for (who it suits), about, scope_type, module, name, definition
     */
    public function all(string $zone): array
    {
        $all = [
            [
                'key' => 'personal.reminder',
                'title' => 'A reminder for me',
                'for' => 'Anyone',
                'about' => 'Gives you a notice on the days and time you choose, such as "send the weekly report" every Friday.',
                'scope_type' => 'personal', 'module' => 'platform', 'name' => 'My weekly reminder',
                'definition' => [
                    'trigger' => ['kind' => 'schedule', 'rule' => ['freq' => 'weekly', 'interval' => 1, 'byweekday' => ['FR'], 'time' => '16:00', 'tz' => $zone, 'start' => $this->today($zone)]],
                    'conditions' => [],
                    'steps' => [['key' => 'remind', 'type' => 'notify', 'when' => [], 'params' => ['to' => 'owner', 'title' => 'Send the weekly report', 'body' => 'It is Friday afternoon: time to send this week\'s report.']]],
                ],
            ],
            [
                'key' => 'personal.recurring_task',
                'title' => 'A task I repeat',
                'for' => 'Anyone',
                'about' => 'Puts the same task on your list every time, such as a monthly check.',
                'scope_type' => 'personal', 'module' => 'platform', 'name' => 'My monthly task',
                'definition' => [
                    'trigger' => ['kind' => 'schedule', 'rule' => ['freq' => 'monthly', 'interval' => 1, 'bymonthday' => [1], 'time' => '09:00', 'tz' => $zone, 'start' => $this->today($zone)]],
                    'conditions' => [],
                    'steps' => [['key' => 'task', 'type' => 'create_task', 'when' => [], 'params' => ['to' => 'owner', 'title' => 'Monthly check', 'description' => 'The monthly check for {{today}}.', 'due_in_days' => 5, 'priority' => 'Medium']]],
                ],
            ],
            [
                'key' => 'department.weekly_review',
                'title' => 'A weekly review for my department',
                'for' => 'Department heads and HR',
                'about' => 'Every week, gives each person in the department a task to update their status, and tells you it was done.',
                'scope_type' => 'department', 'module' => 'platform', 'name' => 'Weekly department review',
                'definition' => [
                    'trigger' => ['kind' => 'schedule', 'rule' => ['freq' => 'weekly', 'interval' => 1, 'byweekday' => ['MO'], 'time' => '10:00', 'tz' => $zone, 'start' => $this->today($zone)]],
                    'conditions' => [],
                    'steps' => [
                        ['key' => 'tasks', 'type' => 'create_task', 'when' => [], 'params' => ['to' => 'department', 'title' => 'Update your weekly status', 'description' => 'Weekly department review for {{today}}.', 'due_in_days' => 2, 'priority' => 'Medium']],
                        ['key' => 'told', 'type' => 'notify', 'when' => [], 'params' => ['to' => 'owner', 'title' => 'Weekly review tasks created', 'body' => 'Everyone in the department has this week\'s status task.']],
                    ],
                ],
            ],
        ];

        return array_values(array_filter($all, fn (array $t) => $this->usable($t['definition'])));
    }

    /** @return array<string, mixed>|null */
    public function find(string $key, string $zone): ?array
    {
        foreach ($this->all($zone) as $template) {
            if ($template['key'] === $key) {
                return $template;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $definition */
    private function usable(array $definition): bool
    {
        foreach ((array) ($definition['steps'] ?? []) as $step) {
            $type = (string) ($step['type'] ?? '');
            if ($type !== 'wait' && $this->registry->action($type) === null) {
                return false;
            }
        }
        $event = $definition['trigger']['event'] ?? null;

        return $event === null || $this->registry->trigger((string) $event) !== null;
    }

    private function today(string $zone): string
    {
        try {
            return now($zone)->format('Y-m-d');
        } catch (\Throwable) {
            return now()->format('Y-m-d');
        }
    }
}
