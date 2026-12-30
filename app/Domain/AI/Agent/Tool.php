<?php

namespace App\Domain\AI\Agent;

use Closure;

/**
 * One thing an agent can do, in any product. A tool that writes is never run without the person's yes: `prepare` may
 * first describe the change (nothing is changed), and `run` gets what `prepare` returned.
 */
final class Tool
{
    /**
     * @param  array<string, mixed>  $input  JSON schema, or a short plain description of each argument
     * @param  Closure(array<string,mixed>, array<string,mixed>): mixed  $run
     * @param  (Closure(array<string,mixed>): array<string,mixed>)|null  $prepare
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $input,
        public readonly bool $writes,
        public readonly Closure $run,
        public readonly ?Closure $prepare = null,
    ) {
    }
}
