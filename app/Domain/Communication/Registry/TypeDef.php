<?php

namespace App\Domain\Communication\Registry;

/**
 * One named kind of message: what it is, which module owns it, whether a person may switch it off, and which channels it may use.
 *
 * `category`: `mandatory` (a person may not switch it off: it asks them to act, or it is about their access) or `optional` (they may).
 * `variables`: the placeholders a template of this type may use, each a key, a plain label and an example value for previews.
 * `defaults`: for the NEW types only, the platform default words per channel (`['email' => ['subject' => ..., 'body' => ...]]`). The 24 existing event notices keep their
 * platform default where it has always been (`g2g_notification_template`), so nothing changes for anyone until an organisation customises one.
 */
final class TypeDef
{
    /**
     * @param  list<string>  $channels
     * @param  list<array{key: string, label: string, example: string}>  $variables
     * @param  array<string, array{subject: ?string, body: string}>  $defaults
     */
    public function __construct(
        public readonly string $key,
        public readonly string $module,
        public readonly string $label,
        public readonly string $category,
        public readonly array $channels,
        public readonly array $variables,
        public readonly array $defaults = [],
        public readonly bool $sendAsMe = false,
        public readonly bool $workflowOk = false,
        public readonly string $origin = 'event',
    ) {
    }

    /** @return list<string> */
    public function variableKeys(): array
    {
        return array_map(static fn (array $v) => $v['key'], $this->variables);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'module' => $this->module,
            'label' => $this->label,
            'category' => $this->category,
            'channels' => $this->channels,
            'variables' => $this->variables,
            'origin' => $this->origin,
            'send_as_me' => $this->sendAsMe,
            'workflow_ok' => $this->workflowOk,
        ];
    }
}
