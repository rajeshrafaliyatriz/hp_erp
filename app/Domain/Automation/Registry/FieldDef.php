<?php

namespace App\Domain\Automation\Registry;

/**
 * One fact a condition may test, as a trigger declares it. `path` is where the fact lives in the event's payload (dot notation); for schedule and manual
 * triggers the engine supplies `now` and `scheduled_for` itself.
 */
final class FieldDef
{
    /**
     * @param  'string'|'number'|'date'|'bool'|'enum'  $type
     * @param  list<string>  $options  allowed values when $type is 'enum'
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $type = 'string',
        public readonly array $options = [],
        public readonly ?string $path = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'options' => $this->options];
    }
}
