<?php

namespace App\Domain\Releases;

use App\Domain\Releases\Errors\ReleaseForbidden;
use App\Domain\Releases\Errors\ReleaseInvalid;
use App\Domain\Releases\Errors\ReleaseNotFound;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * EVERY READ OF A RELEASE (CONTRACT.md sections 5 and 6): the summary, the list, one release, one document and the search.
 *
 * THE ONE RULE, DECIDED HERE AND NEVER IN THE BROWSER. A reader (anybody who is not a platform owner) sees releases that are `published` or `upcoming`; a draft or a withdrawn release is
 * "not found", the same answer as an unknown version. Inside a release a line or a document is shown by `ModuleVisibility`. Every number that describes a release (the counts per
 * kind, the number of lines that ask an administrator to do something, the number of documents), the list of modules offered as a filter, every document list and every search result
 * is computed from the SAME filtered rows, so a hidden line leaves no trace: not in a count, not in a filter option, not in a search.
 *
 * What only a platform owner receives: `refs` on a line, `rev`, `withdrawn_at` and `withdraw_reason` on a release, and every draft and withdrawn release. For a reader those fields are null.
 * A platform owner also gets each line's and document's STORED `sort_order`; a reader gets the position among the rows they are shown (0, 1, 2 ...), so a row they may not read leaves no
 * hole in the sequence.
 *
 * Nothing here writes. Identity is a `Viewer` the controller built from the token.
 */
final class ReleaseReader
{
    public const DEFAULT_PER_PAGE = 50;

    public const MAX_PER_PAGE = 100;

    public const SEARCH_LIMIT = 20;

    public const QUERY_MIN = 2;

    public const QUERY_MAX = 80;

    private const READER_STATUSES = ['upcoming', 'published'];

    private const ALL_STATUSES = ['draft', 'upcoming', 'published', 'withdrawn'];

    /** The order a list is shown in: unfinished work first, then what is coming, then what is out, withdrawn last. Inside each group the newest version first. */
    private const RANK = "CASE status WHEN 'draft' THEN 0 WHEN 'upcoming' THEN 1 WHEN 'published' THEN 2 ELSE 3 END";

    private const EXCERPT_RADIUS = 80;

    // ─── summary ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What the screen opens with: the current version, what is coming, how many have been published and the modules to filter by.
     *
     * @return array{viewer: array{can_manage: bool}, current: ?array<string,mixed>, upcoming: list<array<string,mixed>>, total_published: int, modules: list<array{link: string, label: string}>}
     */
    public function summary(Viewer $viewer): array
    {
        $current = $this->currentRow();
        $upcoming = DB::table('g2g_releases')->where('status', 'upcoming')
            ->orderBy('release_date')->orderBy('ver_major')->orderBy('ver_minor')->orderBy('ver_patch')->limit(3)->get()->all();

        $rows = $current === null ? $upcoming : array_merge([$current], $upcoming);

        // The modules offered as a filter: those with a line in a release this person may open. Judged together with the lines and documents of the releases shown above.
        $moduleRows = DB::table('g2g_release_items as i')
            ->join('g2g_releases as r', 'r.id', '=', 'i.release_id')
            ->whereIn('r.status', $this->visibleStatuses($viewer))
            ->whereNotNull('i.module_link')
            ->where('i.module_link', '<>', '')
            ->distinct()
            ->get(['i.module_link', 'i.module_label', 'r.ver_major', 'r.ver_minor', 'r.ver_patch'])
            ->all();

        [$presented, $visible] = $this->presentMany($viewer, $rows, array_map(fn ($row) => (string) $row->module_link, $moduleRows));

        $currentId = $current === null ? null : (int) $current->id;
        $byId = [];
        foreach ($presented as $release) {
            $byId[$release['id']] = $release;
        }

        return [
            'viewer' => ['can_manage' => $viewer->isOwner],
            'current' => $currentId === null ? null : ($byId[$currentId] ?? null),
            'upcoming' => array_values(array_filter(array_map(fn ($row) => $byId[(int) $row->id] ?? null, $upcoming))),
            'total_published' => (int) DB::table('g2g_releases')->where('status', 'published')->count(),
            'modules' => $this->modulesFilter($moduleRows, $visible),
        ];
    }

    // ─── the list ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One page of releases. A reader gets published and upcoming ones; a platform owner may ask for any status (`draft`, `upcoming`, `published`, `withdrawn`, `all`).
     *
     * @return array{rows: list<array<string,mixed>>, total: int}
     */
    public function list(Viewer $viewer, ?string $status, int $page, int $perPage): array
    {
        $wanted = $this->statusFilter($viewer, $status);

        if ($wanted === []) {
            return ['rows' => [], 'total' => 0];
        }

        $query = DB::table('g2g_releases')->whereIn('status', $wanted);
        $total = (int) (clone $query)->count();

        $rows = $query->orderByRaw(self::RANK)
            ->orderByDesc('ver_major')->orderByDesc('ver_minor')->orderByDesc('ver_patch')
            ->forPage(max(1, $page), max(1, $perPage))
            ->get()->all();

        [$presented] = $this->presentMany($viewer, $rows);

        return ['rows' => $presented, 'total' => $total];
    }

    // ─── one release ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One release with its lines and the index of its documents. A platform owner may ask for the text of every document too (`$withBodies`, the editor).
     *
     * @return array<string, mixed>
     */
    public function show(Viewer $viewer, string $version, bool $withBodies = false): array
    {
        return $this->detail($viewer, $this->visibleRelease($viewer, $version), $withBodies && $viewer->isOwner);
    }

    /**
     * The same, by id, for the writer to answer with what it just saved (a platform owner only: an id is not something a reader holds).
     *
     * @return array<string, mixed>
     */
    public function showById(Viewer $viewer, int $id, bool $withBodies = true): array
    {
        if (! $viewer->isOwner) {
            throw new ReleaseNotFound();
        }

        $row = DB::table('g2g_releases')->where('id', $id)->first();

        if ($row === null) {
            throw new ReleaseNotFound();
        }

        return $this->detail($viewer, $row, $withBodies);
    }

    /**
     * One document with its place in the release. A document of a module this person cannot open is not found, not forbidden.
     *
     * @return array<string, mixed>
     */
    public function doc(Viewer $viewer, string $version, string $slug): array
    {
        $release = $this->visibleRelease($viewer, $version);

        $index = DB::table('g2g_release_docs')->where('release_id', $release->id)->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'slug', 'title', 'module_link', 'module_label', 'sort_order'])->all();

        $visible = ModuleVisibility::resolve($viewer, array_map(fn ($doc) => $doc->module_link, $index));
        $shown = array_values(array_filter($index, fn ($doc) => ModuleVisibility::allows($visible, $doc->module_link)));

        $at = null;
        foreach ($shown as $position => $doc) {
            if ((string) $doc->slug === $slug) {
                $at = $position;
                break;
            }
        }

        if ($at === null) {
            throw new ReleaseNotFound();
        }

        $doc = $shown[$at];
        $neighbour = fn (?object $other) => $other === null ? null : ['slug' => (string) $other->slug, 'title' => (string) $other->title];

        return $this->docIndex($viewer, $doc, $at) + [
            'body' => (string) DB::table('g2g_release_docs')->where('id', $doc->id)->value('body'),
            'version' => (string) $release->version,
            'prev' => $neighbour($shown[$at - 1] ?? null),
            'next' => $neighbour($shown[$at + 1] ?? null),
        ];
    }

    // ─── search ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Words in the lines and documents this person may read. `%`, `_` and `\` in the query are ordinary characters; the query is bound, never joined into the SQL.
     *
     * @return array{query: string, results: list<array<string,mixed>>, truncated: bool}
     */
    public function search(Viewer $viewer, string $query, ?string $version = null): array
    {
        $query = ReleaseInput::clean($query, false);
        $length = mb_strlen($query, 'UTF-8');

        if ($length < self::QUERY_MIN) {
            throw ReleaseInvalid::field('q', 'Type at least ' . self::QUERY_MIN . ' characters to search');
        }

        if ($length > self::QUERY_MAX) {
            throw ReleaseInvalid::field('q', 'Search for ' . self::QUERY_MAX . ' characters or fewer');
        }

        $version = $version === null || trim($version) === '' ? null : trim($version);

        if ($version !== null && ReleaseVersion::parse($version) === null) {
            throw ReleaseInvalid::field('version', 'That is not a version number');
        }

        $statuses = $this->visibleStatuses($viewer);
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';

        // Judge every module link that appears in the releases being searched, ONCE, and let the database only look at what may be shown. Filtering after a LIMIT would let hidden rows use up the places.
        $links = array_values(array_unique(array_merge(
            $this->distinctLinks('g2g_release_items', $statuses, $version),
            $this->distinctLinks('g2g_release_docs', $statuses, $version),
        )));
        $resolved = ModuleVisibility::resolve($viewer, $links);
        $allowed = array_values(array_filter($links, fn (string $link) => ModuleVisibility::allows($resolved, $link)));

        $linesQuery = DB::table('g2g_release_items as i')
            ->join('g2g_releases as r', 'r.id', '=', 'i.release_id')
            ->whereIn('r.status', $statuses)
            ->when($version !== null, fn ($q) => $q->where('r.version', $version))
            ->where(fn ($q) => $this->moduleFilter($q, 'i.module_link', $allowed))
            ->where(function ($q) use ($like) {
                $q->whereRaw("i.title LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("i.detail LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("i.admin_action LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderByDesc('r.ver_major')->orderByDesc('r.ver_minor')->orderByDesc('r.ver_patch')->orderBy('i.sort_order')->orderBy('i.id')
            ->limit(self::SEARCH_LIMIT + 1)
            ->get(['i.id', 'i.kind', 'i.title', 'i.detail', 'i.admin_action', 'i.module_label', 'i.sort_order', 'r.version', 'r.ver_major', 'r.ver_minor', 'r.ver_patch']);

        $docsQuery = DB::table('g2g_release_docs as d')
            ->join('g2g_releases as r', 'r.id', '=', 'd.release_id')
            ->whereIn('r.status', $statuses)
            ->when($version !== null, fn ($q) => $q->where('r.version', $version))
            ->where(fn ($q) => $this->moduleFilter($q, 'd.module_link', $allowed))
            ->where(function ($q) use ($like) {
                $q->whereRaw("d.title LIKE ? ESCAPE '!'", [$like])->orWhereRaw("d.body LIKE ? ESCAPE '!'", [$like]);
            })
            ->orderByDesc('r.ver_major')->orderByDesc('r.ver_minor')->orderByDesc('r.ver_patch')->orderBy('d.sort_order')->orderBy('d.id')
            ->limit(self::SEARCH_LIMIT + 1)
            ->get(['d.id', 'd.slug', 'd.title', 'd.body', 'd.module_label', 'd.sort_order', 'r.version', 'r.ver_major', 'r.ver_minor', 'r.ver_patch']);

        $found = [];

        foreach ($linesQuery as $line) {
            $found[] = [
                'order' => [-(int) $line->ver_major, -(int) $line->ver_minor, -(int) $line->ver_patch, 0, (int) $line->sort_order, (int) $line->id],
                'result' => [
                    'type' => 'line',
                    'version' => (string) $line->version,
                    'title' => (string) $line->title,
                    'excerpt' => $this->lineExcerpt($line, $query),
                    'module_label' => $line->module_label === null ? null : (string) $line->module_label,
                    'kind' => (string) $line->kind,
                    'slug' => null,
                ],
            ];
        }

        foreach ($docsQuery as $doc) {
            $found[] = [
                'order' => [-(int) $doc->ver_major, -(int) $doc->ver_minor, -(int) $doc->ver_patch, 1, (int) $doc->sort_order, (int) $doc->id],
                'result' => [
                    'type' => 'doc',
                    'version' => (string) $doc->version,
                    'title' => (string) $doc->title,
                    'excerpt' => self::excerpt((string) $doc->body, $query),
                    'module_label' => $doc->module_label === null ? null : (string) $doc->module_label,
                    'kind' => null,
                    'slug' => (string) $doc->slug,
                ],
            ];
        }

        usort($found, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return [
            'query' => $query,
            'results' => array_map(fn (array $entry) => $entry['result'], array_slice($found, 0, self::SEARCH_LIMIT)),
            'truncated' => count($found) > self::SEARCH_LIMIT,
        ];
    }

    // ─── the module list of the editor ─────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The modules an owner may file a line under (platform owners only).
     *
     * @return array{modules: list<array{link: string, label: string}>}
     */
    public function modules(Viewer $viewer): array
    {
        if (! $viewer->isOwner) {
            throw new ReleaseForbidden();
        }

        return ['modules' => ModuleCatalogue::selectable()];
    }

    // ─── building blocks ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<string> the statuses this person may see a release in */
    private function visibleStatuses(Viewer $viewer): array
    {
        return $viewer->isOwner ? self::ALL_STATUSES : self::READER_STATUSES;
    }

    /**
     * The statuses a list is narrowed to. A reader asking for a status they may not see simply gets none (a reader who asks for drafts finds out nothing); a word that is no status at all
     * is refused for everybody.
     *
     * @return list<string>
     */
    private function statusFilter(Viewer $viewer, ?string $status): array
    {
        $status = $status === null ? 'all' : strtolower(trim($status));
        $visible = $this->visibleStatuses($viewer);

        if ($status === '' || $status === 'all') {
            return $visible;
        }

        if (! in_array($status, self::ALL_STATUSES, true)) {
            throw ReleaseInvalid::field('status', 'Choose draft, upcoming, published, withdrawn or all');
        }

        return in_array($status, $visible, true) ? [$status] : [];
    }

    private function visibleRelease(Viewer $viewer, string $version): object
    {
        if (ReleaseVersion::parse($version) === null) {
            throw new ReleaseNotFound();
        }

        $row = DB::table('g2g_releases')->where('version', $version)->first();

        if ($row === null || ! in_array((string) $row->status, $this->visibleStatuses($viewer), true)) {
            throw new ReleaseNotFound();
        }

        return $row;
    }

    /** The highest published release: the version the product is on. Upcoming and withdrawn releases are never current. */
    private function currentRow(): ?object
    {
        return DB::table('g2g_releases')->where('status', 'published')
            ->orderByDesc('ver_major')->orderByDesc('ver_minor')->orderByDesc('ver_patch')->first();
    }

    /**
     * Releases as the screen reads them, with the counts of what THIS person may see. The lines and documents are counted by the database in groups (release, kind, module), so the cost
     * does not grow with the number of lines, and the groups are judged in one decision.
     *
     * @param  list<object>  $rows
     * @param  list<string>  $extraLinks  more module links the caller wants judged in the same decision
     * @return array{0: list<array<string,mixed>>, 1: array<string,bool>} the releases and the decision
     */
    private function presentMany(Viewer $viewer, array $rows, array $extraLinks = []): array
    {
        $ids = array_map(fn ($row) => (int) $row->id, $rows);

        $lineGroups = $ids === [] ? [] : DB::table('g2g_release_items')
            ->whereIn('release_id', $ids)
            ->groupBy('release_id', 'kind', 'module_link')
            ->selectRaw("release_id, kind, module_link, COUNT(*) AS n, SUM(CASE WHEN admin_action IS NOT NULL AND admin_action <> '' THEN 1 ELSE 0 END) AS asks")
            ->get()->all();

        $docGroups = $ids === [] ? [] : DB::table('g2g_release_docs')
            ->whereIn('release_id', $ids)
            ->groupBy('release_id', 'module_link')
            ->selectRaw('release_id, module_link, COUNT(*) AS n')
            ->get()->all();

        $links = array_merge(
            array_map(fn ($group) => $group->module_link, $lineGroups),
            array_map(fn ($group) => $group->module_link, $docGroups),
            $extraLinks,
        );
        $visible = ModuleVisibility::resolve($viewer, $links);

        $counts = [];
        $asks = [];
        $docs = [];

        foreach ($lineGroups as $group) {
            if (ModuleVisibility::allows($visible, $group->module_link) && ReleaseKinds::isKind((string) $group->kind)) {
                $release = (int) $group->release_id;
                $counts[$release] ??= ReleaseKinds::emptyCounts();
                $counts[$release][(string) $group->kind] += (int) $group->n;
                $asks[$release] = ($asks[$release] ?? 0) + (int) $group->asks;
            }
        }

        foreach ($docGroups as $group) {
            if (ModuleVisibility::allows($visible, $group->module_link)) {
                $docs[(int) $group->release_id] = ($docs[(int) $group->release_id] ?? 0) + (int) $group->n;
            }
        }

        $currentId = $ids === [] ? 0 : (int) ($this->currentRow()?->id ?? 0);

        return [
            array_map(fn ($row) => $this->release(
                $row, $counts[(int) $row->id] ?? ReleaseKinds::emptyCounts(), $asks[(int) $row->id] ?? 0, $docs[(int) $row->id] ?? 0, (int) $row->id === $currentId,
            ), $rows),
            $visible,
        ];
    }

    /**
     * One release with the lines and the documents this person may read.
     *
     * @return array<string, mixed>
     */
    private function detail(Viewer $viewer, object $row, bool $withBodies): array
    {
        $items = DB::table('g2g_release_items')->where('release_id', $row->id)->orderBy('sort_order')->orderBy('id')->get()->all();
        $docs = DB::table('g2g_release_docs')->where('release_id', $row->id)->orderBy('sort_order')->orderBy('id')
            ->get(array_merge(['id', 'slug', 'title', 'module_link', 'module_label', 'sort_order'], $withBodies ? ['body'] : []))->all();

        $visible = ModuleVisibility::resolve($viewer, array_merge(
            array_map(fn ($item) => $item->module_link, $items),
            array_map(fn ($doc) => $doc->module_link, $docs),
        ));

        $items = array_values(array_filter($items, fn ($item) => ModuleVisibility::allows($visible, $item->module_link)));
        $docs = array_values(array_filter($docs, fn ($doc) => ModuleVisibility::allows($visible, $doc->module_link)));

        $counts = ReleaseKinds::emptyCounts();
        $asks = 0;

        foreach ($items as $item) {
            if (isset($counts[(string) $item->kind])) {
                $counts[(string) $item->kind]++;
            }
            $asks += $item->admin_action !== null && $item->admin_action !== '' ? 1 : 0;
        }

        $currentId = (int) ($this->currentRow()?->id ?? 0);

        return array_replace(
            $this->release($row, $counts, $asks, count($docs), (int) $row->id === $currentId),
            [
                'rev' => $viewer->isOwner ? (int) $row->rev : null,
                'withdrawn_at' => $viewer->isOwner ? self::instant($row->withdrawn_at) : null,
                'withdraw_reason' => $viewer->isOwner && $row->withdraw_reason !== null ? (string) $row->withdraw_reason : null,
                'items' => array_map(fn ($item, int $position) => $this->line($viewer, $item, $position), $items, array_keys($items)),
                'docs' => array_map(fn ($doc, int $position) => $this->docIndex($viewer, $doc, $position, $withBodies), $docs, array_keys($docs)),
            ],
        );
    }

    /**
     * The Release shape of the contract.
     *
     * @param  array<string, int>  $counts
     * @return array<string, mixed>
     */
    private function release(object $row, array $counts, int $asks, int $docs, bool $isCurrent): array
    {
        return [
            'id' => (int) $row->id,
            'version' => (string) $row->version,
            'title' => (string) $row->title,
            'summary' => $row->summary === null || $row->summary === '' ? null : (string) $row->summary,
            'status' => (string) $row->status,
            'release_date' => $row->release_date === null || $row->release_date === '' ? null : substr((string) $row->release_date, 0, 10),
            'published_at' => self::instant($row->published_at),
            'revised_at' => self::instant($row->revised_at),
            'is_current' => $isCurrent,
            'counts' => $counts,
            'admin_actions' => $asks,
            'docs' => $docs,
        ];
    }

    /**
     * @param  int  $position  its place among the lines this person is shown, from 0
     * @return array<string, mixed> the Line shape of the contract; `refs` only for a platform owner
     */
    private function line(Viewer $viewer, object $item, int $position): array
    {
        return [
            'id' => (int) $item->id,
            'kind' => (string) $item->kind,
            'module_link' => $item->module_link === null ? null : (string) $item->module_link,
            'module_label' => $item->module_label === null ? null : (string) $item->module_label,
            'title' => (string) $item->title,
            'detail' => $item->detail === null || $item->detail === '' ? null : (string) $item->detail,
            'admin_action' => $item->admin_action === null || $item->admin_action === '' ? null : (string) $item->admin_action,
            'refs' => $viewer->isOwner && $item->refs !== null && $item->refs !== '' ? (string) $item->refs : null,
            'sort_order' => $this->shownOrder($viewer, $item, $position),
        ];
    }

    /**
     * @param  int  $position  its place among the documents this person is shown, from 0
     * @return array<string, mixed> the DocIndex shape of the contract, with the text when it was read
     */
    private function docIndex(Viewer $viewer, object $doc, int $position, bool $withBody = false): array
    {
        $out = [
            'id' => (int) $doc->id,
            'slug' => (string) $doc->slug,
            'title' => (string) $doc->title,
            'module_link' => $doc->module_link === null ? null : (string) $doc->module_link,
            'module_label' => $doc->module_label === null ? null : (string) $doc->module_label,
            'sort_order' => $this->shownOrder($viewer, $doc, $position),
        ];

        return $withBody ? $out + ['body' => (string) ($doc->body ?? '')] : $out;
    }

    /**
     * The `sort_order` a person is given. A platform owner sees every row, so they get the number that is stored (the editor saves the order back). Everybody else gets the POSITION among
     * the rows they are shown, from 0, in the stored order: a stored number would show where the rows they may not read were, as a hole in the sequence. (An `id` is the row's real one and
     * may skip: that is accepted.)
     */
    private function shownOrder(Viewer $viewer, object $row, int $position): int
    {
        return $viewer->isOwner ? (int) $row->sort_order : $position;
    }

    /**
     * The modules to filter by: each link once, with the name its newest line gave it, only those this person may see, by name.
     *
     * @param  list<object>  $moduleRows  distinct (link, label, version) of the lines of the releases this person may open
     * @param  array<string, bool>  $visible
     * @return list<array{link: string, label: string}>
     */
    private function modulesFilter(array $moduleRows, array $visible): array
    {
        usort($moduleRows, fn ($a, $b) => [(int) $b->ver_major, (int) $b->ver_minor, (int) $b->ver_patch] <=> [(int) $a->ver_major, (int) $a->ver_minor, (int) $a->ver_patch]);

        $modules = [];

        foreach ($moduleRows as $row) {
            $key = ModuleVisibility::key((string) $row->module_link);

            if (isset($modules[$key]) || ! ModuleVisibility::allows($visible, (string) $row->module_link)) {
                continue;
            }

            $label = $row->module_label !== null && trim((string) $row->module_label) !== '' ? (string) $row->module_label : (string) $row->module_link;
            $modules[$key] = ['link' => (string) $row->module_link, 'label' => $label];
        }

        $modules = array_values($modules);
        usort($modules, fn (array $a, array $b) => strcasecmp($a['label'], $b['label']));

        return $modules;
    }

    /** @param list<string> $statuses @return list<string> every module link of a table, in the releases of those statuses (one release when `$version` is given) */
    private function distinctLinks(string $table, array $statuses, ?string $version): array
    {
        return DB::table($table . ' as t')
            ->join('g2g_releases as r', 'r.id', '=', 't.release_id')
            ->whereIn('r.status', $statuses)
            ->when($version !== null, fn ($q) => $q->where('r.version', $version))
            ->whereNotNull('t.module_link')
            ->where('t.module_link', '<>', '')
            ->distinct()
            ->pluck('t.module_link')
            ->map(fn ($link) => (string) $link)
            ->all();
    }

    /** No link, or one of the links this person may see. An empty list shows only what has no module. */
    private function moduleFilter($query, string $column, array $allowed): void
    {
        $query->whereNull($column);

        if ($allowed !== []) {
            $query->orWhereIn($column, $allowed);
        }
    }

    private function lineExcerpt(object $line, string $query): string
    {
        foreach ([$line->detail, $line->admin_action] as $field) {
            if ($field !== null && mb_stripos((string) $field, $query, 0, 'UTF-8') !== false) {
                return self::excerpt((string) $field, $query);
            }
        }

        return self::excerpt((string) ($line->detail ?? $line->admin_action ?? ''), $query);
    }

    /** About one line of the text around the first place the query occurs, with the markdown marks taken out. */
    private static function excerpt(string $text, string $query): string
    {
        $text = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $text);
        $text = (string) preg_replace('/^[ \t]*(#{1,6}|>|[-*+]|[0-9]+\.)[ \t]+/mu', '', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace(['**', '__', '`', '*'], '', $text)));

        $length = mb_strlen($text, 'UTF-8');

        if ($length === 0) {
            return '';
        }

        $at = mb_stripos($text, $query, 0, 'UTF-8');

        // around the first match; when the words matched somewhere else (the title), the opening of the text
        $start = $at === false ? 0 : max(0, $at - self::EXCERPT_RADIUS);
        $end = $at === false ? min($length, 2 * self::EXCERPT_RADIUS) : min($length, $at + mb_strlen($query, 'UTF-8') + self::EXCERPT_RADIUS);

        return ($start > 0 ? '…' : '') . trim(mb_substr($text, $start, $end - $start, 'UTF-8')) . ($end < $length ? '…' : '');
    }

    /** A stored moment as ISO-8601 in UTC (`2026-12-23T05:58:21Z`); the application stores its own time zone. */
    private static function instant(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value, (string) config('app.timezone'))->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
