<?php

namespace App\Domain\SharedContext;

use InvalidArgumentException;

/**
 * The refusal half of `ContextAssemblyContract::assemble()`
 * (`CONTEXT_LAYER_DESIGN.md` §5): "`Rejected` carries a reason
 * (`unauthorized`, `ambiguous_scope`, `not_found`) and nothing else — never
 * a partial object."
 *
 * There is no fourth reason and no optional second field. A caller that
 * needs more detail is asking this class to become the thing it exists to
 * prevent — a context assembled partway and handed out anyway.
 */
final class Rejected
{
    public const UNAUTHORIZED = 'unauthorized';
    public const AMBIGUOUS_SCOPE = 'ambiguous_scope';
    public const NOT_FOUND = 'not_found';

    private const REASONS = [self::UNAUTHORIZED, self::AMBIGUOUS_SCOPE, self::NOT_FOUND];

    public function __construct(public readonly string $reason)
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new InvalidArgumentException("Unknown Rejected reason '{$reason}'.");
        }
    }
}
