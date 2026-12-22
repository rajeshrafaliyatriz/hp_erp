<?php

namespace App\Domain\Automation\Registry;

/**
 * One fact a condition may test, as a trigger declares it. `path` is where the fact lives in the event's payload (dot notation); for schedule and manual
 * triggers the engine supplies `now` and `scheduled_for` itself.
 *
 * `internal` is a fact for an ACTION, not for a person writing a workflow: it reaches the run's facts (so an action such as "start onboarding" can read the offer a
 * hire came from) but it is never offered as a condition, never listed in the builder and never usable as a `{{word}}`. Nobody can be asked to type an offer's
 * number, and a condition on it would be a rule nobody could read.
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
        public readonly bool $internal = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'options' => $this->options];
    }
}
