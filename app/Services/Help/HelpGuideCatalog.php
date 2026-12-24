<?php

namespace App\Services\Help;

use App\Models\tblmenumaster_g2gModel;

/**
 * The places a guide can belong to, read from the menu as it is NOW, for ONE organisation (contract 4.1 and 4.4). An object is made per request and remembers what it read, so a list of
 * a hundred guides asks the menu once.
 *
 *   MODULE   a level-1 row (`parent_id = 0`, `status = 1`, not deleted) that is visible to the organisation by the sidebar's own rule, `tblmenumaster_g2gModel::visibleToTenant` (the tenant
 *            column is NULL, '' or a comma list that holds the organisation's id as a whole item), or one of the pseudo-modules of config/help_guides.php (Platform Services, Document
 *            Library). The link is the access_link, never the menu id: ids differ between hosts and links match.
 *   PLACE    a deeper row of the same tree (any status: a screen the sidebar hides is still a screen), or a link that lies under the module's own link (`/platform-services/communication`
 *            under `/platform-services`). Named by the row's menu_name when there is one.
 *
 * A module the organisation does not have (Support, for an organisation that was never given it) is not here, so a guide of that module is not shown to it (rule 6).
 */
final class HelpGuideCatalog
{
    /** @var list<array{id: int, parent_id: int, link: string, name: string, level: int, status: int}>|null every row visible to the organisation */
    private ?array $rows = null;

    /** @var array<string, array{link: string, name: string, sort: int}>|null */
    private ?array $modules = null;

    public function __construct(private readonly int $tenant)
    {
    }

    /**
     * Every module this organisation can put a guide in or read one from, in menu order, the pseudo-modules last.
     *
     * @return list<array{link: string, name: string, sort: int}>
     */
    public function modules(): array
    {
        if ($this->modules === null) {
            $modules = [];

            $roots = tblmenumaster_g2gModel::visibleToTenant($this->tenant)
                ->where('parent_id', 0)->where('status', 1)
                ->orderBy('sort_order')->orderBy('id')
                ->get(['id', 'menu_name', 'access_link', 'sort_order']);

            foreach ($roots as $position => $root) {
                $link = trim((string) $root->access_link);
                if ($link === '' || isset($modules[$link])) {
                    continue;   // a row with no address, or a second row claiming one: the first (lowest sort order) wins
                }
                $modules[$link] = ['link' => $link, 'name' => (string) $root->menu_name, 'sort' => $position];
            }

            foreach (HelpGuides::extraModules() as $extra) {
                if (! isset($modules[$extra['link']])) {
                    $modules[$extra['link']] = ['link' => $extra['link'], 'name' => $extra['label'], 'sort' => $extra['sort']];
                }
            }

            $this->modules = $modules;
        }

        return array_values($this->modules);
    }

    /** Rule 6 and the write rule "module_link must be a visible menu root or a config extra module". */
    public function hasModule(string $link): bool
    {
        $this->modules();

        return isset($this->modules[$link]);
    }

    public function moduleName(string $link): ?string
    {
        $this->modules();

        return $this->modules[$link]['name'] ?? null;
    }

    /** The write rule: "place_link must be a visible menu row under that module or begin with the module link". Null means the whole module, which always belongs. */
    public function placeBelongs(string $moduleLink, ?string $placeLink): bool
    {
        if ($placeLink === null || $placeLink === '') {
            return true;
        }

        if (HelpGuides::pathHasPrefix($placeLink, $moduleLink)) {
            return true;
        }

        $byId = [];
        $rootIds = [];
        foreach ($this->menu() as $row) {
            $byId[$row['id']] = $row;
            if ($row['link'] === $moduleLink && $row['parent_id'] === 0) {
                $rootIds[$row['id']] = true;
            }
        }
        if ($rootIds === []) {
            return false;
        }

        foreach ($this->menu() as $row) {
            if ($row['link'] !== $placeLink) {
                continue;
            }

            // walk up to the root, bounded: a loop in the data must not hang a request
            $cursor = $row;
            for ($hops = 0; $hops < 12 && $cursor !== null; $hops++) {
                if (isset($rootIds[$cursor['id']])) {
                    return true;
                }
                $cursor = $byId[$cursor['parent_id']] ?? null;
            }
        }

        return false;
    }

    /** The menu name of the row a place_link names, or null (a link with no row of its own, such as a Platform Services route that has none). */
    public function placeName(?string $placeLink): ?string
    {
        if ($placeLink === null || $placeLink === '') {
            return null;
        }

        foreach ($this->menu() as $row) {
            if ($row['link'] === $placeLink) {
                return $row['name'];
            }
        }

        return null;
    }

    /** @return list<array{id: int, parent_id: int, link: string, name: string, level: int, status: int}> */
    private function menu(): array
    {
        if ($this->rows === null) {
            $this->rows = tblmenumaster_g2gModel::visibleToTenant($this->tenant)
                ->orderBy('id')
                ->get(['id', 'parent_id', 'access_link', 'menu_name', 'level', 'status'])
                ->map(fn ($row) => [
                    'id' => (int) $row->id,
                    'parent_id' => (int) $row->parent_id,
                    'link' => trim((string) $row->access_link),
                    'name' => (string) $row->menu_name,
                    'level' => (int) $row->level,
                    'status' => (int) $row->status,
                ])
                ->filter(fn (array $row) => $row['link'] !== '')
                ->values()
                ->all();
        }

        return $this->rows;
    }
}
