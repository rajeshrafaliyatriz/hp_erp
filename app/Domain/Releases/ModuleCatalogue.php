<?php

namespace App\Domain\Releases;

use App\Models\tblmenumaster_g2gModel;

/**
 * The modules a line or a page of a release may be filed under (CONTRACT.md section 6, `GET /modules`): the level-1 rows of the menu, by their `access_link`, never by id (ids differ
 * between the hosts), plus Platform services, which is no menu row of its own.
 *
 * A module is chosen by its link and named by the menu: `module_label` on a line is a SNAPSHOT of that name taken when the line was saved, because menu names change and an old
 * release should still read as it did.
 *
 * Rows come through `tblmenumaster_g2gModel`, so a soft-deleted row is gone here as it is everywhere that model is read.
 */
final class ModuleCatalogue
{
    /** Lines and pages that belong to the platform as a whole, not to a module. Everybody may read them. */
    public const PLATFORM_LINK = '/platform-services';

    public const PLATFORM_LABEL = 'Platform services';

    /** The width of `module_label` (VARCHAR(80)): live is not strict, so the code cuts the name instead of trusting the database. */
    public const LABEL_MAX = 80;

    /**
     * The modules an owner may pick, in menu order, each link once (the first row wins), Platform services last.
     *
     * @return list<array{link: string, label: string}>
     */
    public static function selectable(): array
    {
        $rows = tblmenumaster_g2gModel::query()
            ->where('parent_id', 0)
            ->where('status', 1)
            ->whereNotNull('access_link')
            ->where('access_link', '<>', '')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'menu_name', 'access_link']);

        $out = [];
        $seen = [];

        foreach ($rows as $row) {
            $link = trim((string) $row->access_link);
            $key = ModuleVisibility::key($link);

            if ($link === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $out[] = ['link' => $link, 'label' => self::label((string) $row->menu_name)];
        }

        if (! isset($seen[ModuleVisibility::key(self::PLATFORM_LINK)])) {
            $out[] = ['link' => self::PLATFORM_LINK, 'label' => self::PLATFORM_LABEL];
        }

        return $out;
    }

    /** @return array<string, array{link: string, label: string}> the same modules, by the lower-case form of their link */
    public static function byKey(): array
    {
        $map = [];

        foreach (self::selectable() as $module) {
            $map[ModuleVisibility::key($module['link'])] = $module;
        }

        return $map;
    }

    /** A menu name as a snapshot: one line, at most LABEL_MAX characters. */
    public static function label(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return mb_substr($name, 0, self::LABEL_MAX, 'UTF-8');
    }
}
