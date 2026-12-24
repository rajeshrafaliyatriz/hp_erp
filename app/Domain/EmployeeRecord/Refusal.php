<?php

namespace App\Domain\EmployeeRecord;

/**
 * A request the Employee record refuses, with the HTTP code and the one plain sentence the person is shown (CONTRACT 3: 404 not found, 409 over a limit or not ready, 422 validation).
 *
 * Thrown by the services inside their transaction (so nothing is half written) and turned into `{status: 0, message}` by the controller. `errors` is the field map of a validation refusal.
 */
final class Refusal extends \RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(string $message, public readonly int $status, public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    public static function notFound(string $what): self
    {
        return new self($what, 404);
    }

    public static function limit(int $max, string $what): self
    {
        return new self("You can keep up to {$max} {$what}.", 409);
    }

    public static function notReady(): self
    {
        return new self('This feature is not ready on this server yet.', 409);
    }

    /** @param array<string, list<string>> $errors */
    public static function invalid(array $errors): self
    {
        $first = '';
        foreach ($errors as $messages) {
            $first = (string) ($messages[0] ?? '');
            if ($first !== '') {
                break;
            }
        }

        return new self($first !== '' ? $first : 'Some of the details are not valid.', 422, $errors);
    }
}
