<?php

namespace App\Domain\Releases\Errors;

use RuntimeException;

/**
 * Something the person sent cannot be saved. Answered 422 with `errors: {field: [message]}`; every message is plain words a screen may show as it stands.
 *
 * A field path is the one the request used: `title`, `release_date`, `items.2.title`, `docs.0.body`. A refusal that belongs to no field (a status change that is not possible
 * from here) is filed under the field that carried it (`to`, `reason`) or, failing that, under `release`.
 */
final class ReleaseInvalid extends RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(string $message, private readonly array $errors = [])
    {
        parent::__construct($message);
    }

    /** One refusal about one field. */
    public static function field(string $field, string $message): self
    {
        return new self($message, [$field => [$message]]);
    }

    /**
     * Several refusals at once. The message is the refusal itself when there is exactly one, and a plain sentence when there are several, so a screen that shows only the message
     * is still truthful.
     *
     * @param array<string, list<string>> $errors
     */
    public static function many(array $errors): self
    {
        $first = null;
        $count = 0;

        foreach ($errors as $messages) {
            foreach ($messages as $message) {
                $first ??= $message;
                $count++;
            }
        }

        return new self($count === 1 ? (string) $first : 'Some details need your attention', $errors);
    }

    /** @return array<string, list<string>> */
    public function errors(): array
    {
        return $this->errors !== [] ? $this->errors : ['release' => [$this->getMessage()]];
    }
}
