<?php

namespace App\Domain\Releases;

use App\Domain\Releases\Errors\ReleaseInvalid;

/**
 * Everything wrong with one request, collected so the screen can show all of it at once instead of one refusal per try. A path is the one the request used (`title`,
 * `items.2.module_link`, `docs.0.body`).
 */
final class ReleaseProblems
{
    /** @var array<string, list<string>> */
    private array $errors = [];

    public function add(string $path, string $message): void
    {
        $this->errors[$path][] = $message;
    }

    public function any(): bool
    {
        return $this->errors !== [];
    }

    /** @return array<string, list<string>> */
    public function all(): array
    {
        return $this->errors;
    }

    /** @throws ReleaseInvalid when anything was added */
    public function throwIfAny(): void
    {
        if ($this->errors !== []) {
            throw ReleaseInvalid::many($this->errors);
        }
    }
}
