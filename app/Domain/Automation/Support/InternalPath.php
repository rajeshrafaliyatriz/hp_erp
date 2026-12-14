<?php

namespace App\Domain\Automation\Support;

/**
 * An address INSIDE the product, such as `/module/lms`, as a workflow may name it for a notice to open.
 *
 * Why this is strict: the address ends up as the link on a notice in somebody's bell. If a workflow could name `https://elsewhere.example`, `//elsewhere.example`
 * or `javascript:...`, a notice from the product would send a person out of it. A single leading "/" and nothing that browsers read as a host is the whole rule.
 * A backslash is refused outright because browsers treat `/\host` as `//host`.
 *
 * The same rule is applied when the workflow is SAVED (so the person is told at the field) and again when a step RUNS (so a definition written before the rule
 * existed, or by another route, still cannot do it).
 */
final class InternalPath
{
    public const SENTENCE = 'Enter an address inside the product, starting with a single "/", for example /module/lms.';

    public static function valid(string $path): bool
    {
        return $path !== ''
            && mb_strlen($path) <= 255
            && $path[0] === '/'
            && ! str_starts_with($path, '//')
            && ! str_contains($path, '\\')
            && ! str_contains($path, '://')
            && preg_match('/[\x00-\x20\x7f]/', $path) !== 1;
    }
}
