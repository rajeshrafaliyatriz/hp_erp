<?php

namespace App\Domain\Automation\Registry;

/**
 * One input of an action, which the builder draws as a form field and the validator checks before a workflow can be saved.
 *
 * Types: `string` (one line), `text` (several lines), `number`, `bool`, `enum` (one of `options`), `target` (who: owner, subject, a person, a role ...: the
 * builder shows the people pickers allowed in the workflow's scope), `id` (a record picked on another screen, such as a course; kept as a whole number) and
 * `path` (an address inside the product, such as /module/lms; see Support\InternalPath for exactly what is allowed).
 *
 * `pick` tells the builder WHAT an `id` parameter picks (`lms.course`), so it can draw a list of courses and not a box for a number; an `id` with no `pick` is
 * a number the person cannot be helped to choose, so a provider that declares one should declare its `pick`.
 */
final class ParamDef
{
    /** @param  list<string>  $options */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $type = 'string',
        public readonly bool $required = false,
        public readonly array $options = [],
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly mixed $default = null,
        public readonly string $help = '',
        public readonly string $pick = '',
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'required' => $this->required,
            'options' => $this->options, 'min' => $this->min, 'max' => $this->max, 'default' => $this->default, 'help' => $this->help, 'pick' => $this->pick,
        ];
    }
}
