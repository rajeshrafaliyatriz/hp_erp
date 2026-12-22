<?php
$f = __DIR__ . '/../../../../../app/Domain/Onboarding/Visibility/RightsGate.php';
$s = file_get_contents($f);
$pairs = [
[" * A step passes the gate only if its link resolves to a menu row that is switched on (`status = 1`), not soft-deleted and visible to the organisation
 * (`scopeVisibleToTenant`, never hand-written SQL: the column holds NULL, '' and comma lists), AND the person's profile holds the step's right on that row by the
 * precedence `MenuRight::can` uses (`MenuRight::allowed` is the same decision for many rows at once).
 *",
" * A step passes the gate only if its link resolves to a menu row that is switched on (`status = 1`), not soft-deleted and visible to the organisation
 * (`scopeVisibleToTenant`, never hand-written SQL: the column holds NULL, '' and comma lists), AND the person's profile holds the step's right on that row by the
 * precedence `MenuRight::can` uses (`MenuRight::allowed` is the same decision for many rows at once).
 *
 * ONE EXCEPTION, decided by the lead on 21 Dec 2026 (CONTRACT.md section 2, rule 1): a link in `HIDDEN_ANCHORS` is accepted at `status = 0`. Those rows are hidden from
 * the sidebar on purpose and exist only to anchor a right (`platformright:` reads them by link and right, never by status), so a `status = 1` rule would hide the whole
 * `platform` journey. Everything else is still required of them: the row exists, is not soft-deleted, is visible to the organisation, and the person holds the right.
 * No other link gets the exception.
 *"],
["final class RightsGate
{
",
"final class RightsGate
{
    /**
     * THE HIDDEN RIGHTS ANCHORS: the links accepted at `status = 0`. This is exactly the set `RoleRightsService::editableMenus()` already treats as \"hidden from the sidebar on
     * purpose but still a rights anchor\" (`app/Services/Rbac/RoleRightsService.php`, the `orWhere` list on `access_link`). Its `/ai/%` branch is NOT here: no onboarding step
     * points at an AI row. Change this list and that method together, or the Roles and Permissions matrix and this guide will disagree about which rows a person can hold.
     *
     *   prefix   a link that starts with one of these (`LIKE 'prefix%'`)
     *   exact    a link that is one of these, character for character
     *
     * @var array{prefix: list<string>, exact: list<string>}
     */
    public const HIDDEN_ANCHORS = [
        'prefix' => ['/platform-services/'],
        'exact' => ['/platform-services', '/settings?s=audit', '/documents'],
    ];

"],
["            ->whereIn('access_link', \$this->links)
            ->where('status', 1)
            ->visibleToTenant(\$this->tenant)",
"            ->whereIn('access_link', \$this->links)
            // The parentheses are load-bearing: without the group the OR would escape it and swallow every other condition on the query.
            ->where(function (\$query) {
                \$query->where('status', 1)->orWhereIn('access_link', self::HIDDEN_ANCHORS['exact']);

                foreach (self::HIDDEN_ANCHORS['prefix'] as \$prefix) {
                    \$query->orWhere('access_link', 'like', \$prefix . '%');
                }
            })
            ->visibleToTenant(\$this->tenant)"],
["    /** @var array<string, list<int>>|null link => the ids of the visible, switched-on rows that carry it */",
 "    /** @var array<string, list<int>>|null link => the ids of the visible rows that carry it (switched on, or a hidden rights anchor) */"],
];
foreach ($pairs as [$a, $b]) { $n = substr_count($s, $a); if ($n !== 1) { echo "COUNT $n: " . substr($a, 0, 60) . "\n"; continue; } $s = str_replace($a, $b, $s); }
file_put_contents($f, $s);
