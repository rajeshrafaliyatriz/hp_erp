<?php

namespace App\Domain\Onboarding\Catalogue;

use InvalidArgumentException;

/**
 * The screen a step points at and the right a person needs on it (CONTRACT.md section 1).
 *
 * `link` is the `access_link` of a `tblmenumaster_g2g` row, NEVER a numeric id (ids differ between hosts). The step is returned only to a person whose profile holds
 * `right` on that row, and only while the row is switched on (`status = 1`), not deleted and visible to the organisation. The one exception is a hidden rights anchor
 * (`RightsGate::HIDDEN_ANCHORS`: `/platform-services/...`, `/settings?s=audit`, `/documents`), which is accepted at `status = 0` because it is never in the sidebar.
 */
final readonly class Gate
{
    /** `view` for a step that is about using a screen, `add` or `edit` for one that configures it. */
    public const RIGHTS = ['view', 'add', 'edit'];

    public function __construct(public string $link, public string $right = 'view')
    {
        if ($link === '' || $link[0] !== '/') {
            throw new InvalidArgumentException("A gate link is the access_link of a menu row, starting with '/', got '{$link}'.");
        }
        if (! in_array($right, self::RIGHTS, true)) {
            throw new InvalidArgumentException("A gate right is one of view, add, edit; got '{$right}'.");
        }
    }

    public static function view(string $link): self
    {
        return new self($link, 'view');
    }

    public static function add(string $link): self
    {
        return new self($link, 'add');
    }

    public static function edit(string $link): self
    {
        return new self($link, 'edit');
    }
}
