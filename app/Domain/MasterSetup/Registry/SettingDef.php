<?php

namespace App\Domain\MasterSetup\Registry;

/**
 * One setting of one area, in the words a person sees, and the CODE THAT READS IT.
 *
 * `readers` is the rule that keeps Master Setup honest: every setting names the `Class::method` that changes behaviour because of it. `AreaRegistry` checks that each of those exists, and an
 * area whose readers are missing is not shown to anyone ("whole or absent"). `WiringTest` also sets each setting to two values and asserts the reader's output differs, so a stored but
 * ignored setting (the K12 `carry_forward` flag, our own `org.working_days`) cannot be added without the build going red.
 */
final class SettingDef
{
    /**
     * @param  list<string>  $readers  "Fully\\Qualified\\Class::method"
     * @param  list<array{value: string, label: string}>  $options  for type `choice`
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $type,           // choice | number | whole | whole_list | flag | month | time | text | label_list (an ordered list of `{code, label}`: Loss reasons)
        public readonly array $readers,
        public readonly ?string $unit = null,
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly mixed $default = null,
        public readonly array $options = [],
        public readonly ?string $help = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'unit' => $this->unit,
            'min' => $this->min,
            'max' => $this->max,
            'default' => $this->default,
            'options' => $this->options,
            'help' => $this->help,
        ];
    }
}
