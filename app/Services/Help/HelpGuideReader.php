<?php

namespace App\Services\Help;

use App\Models\Help\HelpGuideEntry;
use App\Services\Documents\Search\DocumentSearchService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * What a person is shown: the list (with the modules and their counts), one guide, and the guide that the PDF endpoint serves. Every one of them goes through
 * HelpGuideAccess::permits(), the single place of the read rules.
 *
 * ── THE LIST ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *   `modules`  EVERY module the organisation can see (the menu's roots, plus the configured pseudo-modules), in menu order, with `count`: how many PUBLISHED guides THIS person can read
 *              in it, among those that match `q` and `content_type` (so the rail of a search shows where the answers are). A module with no guide is listed with count 0: an author
 *              needs it to place the first guide. The screen decides what to hide.
 *   `entries`  the guides, narrowed by `module_link`, `q` and `content_type`; with a `path` each one also says how near it is (`match`: screen, module or other) and the list is ordered by it.
 *   `can`, `can_add`, `can_edit`, `is_master`   what the person's role holds on the Help screen, and whether their organisation is the master one, so the screen needs no second call
 *              (and no probe of /insights, which is a 403 for everybody who is not an author) to know whether to show the author's controls.
 *
 * ── SEARCH ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *   `q` is every word of it, in any order, found in the guide's title or one-line summary, OR the guide's document found by DocumentSearchService (its own text, which the library
 *   extracted at upload). The document search runs only on documents the rules already allow: it can add a match, never a document. A search that cannot run (the full-text index
 *   is a MariaDB feature) falls back to the title and the summary and is reported, never fatal.
 */
final class HelpGuideReader
{
    private HelpGuideAccess $access;

    private HelpGuideCatalog $catalog;

    public function __construct(private readonly HelpGuideCaller $caller)
    {
        $this->catalog = new HelpGuideCatalog($caller->tenant);
        $this->access = new HelpGuideAccess($caller, $this->catalog);
    }

    public function access(): HelpGuideAccess
    {
        return $this->access;
    }

    public function catalog(): HelpGuideCatalog
    {
        return $this->catalog;
    }

    /**
     * @param  array{module_link?: ?string, path?: ?string, q?: ?string, content_type?: ?string, limit?: int}  $query
     * @return array{modules: list<array<string, mixed>>, entries: list<array<string, mixed>>, can: array<string, bool>}
     */
    public function list(array $query): array
    {
        $visible = $this->visible();

        $type = trim((string) ($query['content_type'] ?? ''));
        if ($type !== '') {
            $visible = $visible->filter(fn (object $row) => (string) $row->content_type === $type);
        }

        $q = trim((string) ($query['q'] ?? ''));
        if ($q !== '') {
            $visible = $this->matching($visible, $q);
        }

        // the rail counts the PUBLISHED guides the search and the type found, whatever module is chosen (a draft is in the list for its author, not in a count)
        $counts = $visible->filter(fn (object $row) => (string) $row->status === HelpGuideEntry::STATUS_PUBLISHED)->countBy(fn (object $row) => (string) $row->module_link);

        $module = trim((string) ($query['module_link'] ?? ''));
        if ($module !== '') {
            $visible = $visible->filter(fn (object $row) => (string) $row->module_link === $module);
        }

        $path = trim((string) ($query['path'] ?? ''));
        $entries = $visible->map(fn (object $row) => $this->shape($row) + ($path !== '' ? ['match' => $this->matchOf($row, $path)] : []))->values()->all();
        $entries = $this->ordered($entries, $path !== '');

        $limit = max(1, (int) ($query['limit'] ?? 100));

        return [
            'modules' => array_map(fn (array $m) => ['link' => $m['link'], 'name' => $m['name'], 'count' => (int) ($counts[$m['link']] ?? 0)], $this->catalog->modules()),
            'entries' => array_slice($entries, 0, $limit),
            'can' => $this->caller->allRights(),
            'can_add' => $this->caller->can('add'),
            'can_edit' => $this->caller->can('edit'),
            'is_master' => $this->caller->isMaster(),
        ];
    }

    /** One guide the person may read, or null (it does not exist, and it exists but is not theirs, look the same). */
    public function find(int $entryId): ?object
    {
        $row = $this->access->byId($entryId);

        return $row !== null && $this->access->permits($row) ? $row : null;
    }

    /** The shape of one placement (contract 4.1). Does NOT judge the row: callers have judged it, or are showing an author what they just wrote. */
    public function shape(object $row): array
    {
        $own = (int) $row->doc_sub_institute_id === $this->caller->tenant;

        return [
            'id' => (int) $row->id,
            'document_id' => (int) $row->document_id,
            'title' => (string) $row->doc_title,
            'summary' => $row->summary,
            'module_link' => (string) $row->module_link,
            'module_name' => $this->catalog->moduleName((string) $row->module_link),
            'place_link' => $row->place_link,
            'place_name' => $this->catalog->placeName($row->place_link),
            'content_type' => (string) $row->content_type,
            'content_type_label' => HelpGuides::contentTypeLabel((string) $row->content_type),
            'scope' => (string) $row->scope,
            'status' => (string) $row->status,
            'sort_order' => (int) $row->sort_order,
            'required_link' => $row->required_link,
            'version' => $row->doc_version !== null ? (int) $row->doc_version : null,
            'size' => $row->doc_size !== null ? (int) $row->doc_size : null,
            'updated_at' => $row->doc_updated_at !== null ? Carbon::parse($row->doc_updated_at)->toIso8601String() : null,
            'verified_commit' => $row->verified_commit,
            'can_edit' => $own && $this->caller->can('edit'),
        ];
    }

    /** @return Collection<int, object> every placement this person may read, judged by HelpGuideAccess::permits() */
    private function visible(): Collection
    {
        return $this->access->candidates()->get()->filter(fn (object $row) => $this->access->permits($row))->values();
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function matching(Collection $rows, string $q): Collection
    {
        $words = array_slice(array_values(array_filter(preg_split('/\s+/u', mb_strtolower($q)) ?: [], fn ($w) => $w !== '')), 0, 12);
        if ($words === [] || $rows->isEmpty()) {
            return $rows;
        }

        $inDocument = $this->documentHits($rows, $q);

        return $rows->filter(function (object $row) use ($words, $inDocument) {
            if (isset($inDocument[(int) $row->document_id])) {
                return true;
            }

            $haystack = mb_strtolower((string) $row->doc_title . ' ' . (string) $row->summary);
            foreach ($words as $word) {
                if (! str_contains($haystack, $word)) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * The ids of the candidate documents that DocumentSearchService finds for `$q`: asked once per organisation that owns candidates (the reader's own, and the master's). The search
     * works inside one organisation and applies the library's own access rules for this person; whatever it returns is then intersected with the candidates, which the rules already passed.
     *
     * @param  Collection<int, object>  $rows
     * @return array<int, true>
     */
    private function documentHits(Collection $rows, string $q): array
    {
        $candidates = $rows->pluck('document_id')->map(fn ($id) => (int) $id)->flip()->all();
        $organisations = $rows->pluck('doc_sub_institute_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $hits = [];

        foreach ($organisations as $organisation) {
            try {
                $found = app(DocumentSearchService::class)->search(['q' => $q], $organisation, $this->caller->userId, $this->caller->department(), 1, 1000);
            } catch (Throwable $exception) {
                report($exception);

                continue;
            }

            foreach ((array) ($found['data'] ?? []) as $document) {
                $id = (int) (is_array($document) ? ($document['id'] ?? 0) : ($document->id ?? 0));
                if (isset($candidates[$id])) {
                    $hits[$id] = true;
                }
            }
        }

        return $hits;
    }

    /** `screen`, `module` or `other`, by how near the guide is to the screen the person is on (contract 4.2). */
    private function matchOf(object $row, string $path): string
    {
        $place = trim((string) $row->place_link);

        if ($place !== '') {
            return HelpGuides::pathHasPrefix($path, $place) ? 'screen' : 'other';
        }

        return HelpGuides::pathHasPrefix($path, (string) $row->module_link) ? 'module' : 'other';
    }

    /**
     * Without a path: start-here guides first, then by the author's order, then by title. With a path: screen, module, other first, the most specific screen first among the
     * screen matches, then the same order.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function ordered(array $entries, bool $withPath): array
    {
        $near = ['screen' => 0, 'module' => 1, 'other' => 2];

        usort($entries, function (array $a, array $b) use ($withPath, $near) {
            if ($withPath) {
                $byNear = $near[$a['match']] <=> $near[$b['match']];
                if ($byNear !== 0) {
                    return $byNear;
                }
                if ($a['match'] === 'screen') {
                    $bySpecific = strlen((string) $b['place_link']) <=> strlen((string) $a['place_link']);
                    if ($bySpecific !== 0) {
                        return $bySpecific;
                    }
                }
            }

            return [HelpGuides::contentTypeRank($a['content_type']), $a['sort_order'], mb_strtolower((string) $a['title']), $a['id']]
                <=> [HelpGuides::contentTypeRank($b['content_type']), $b['sort_order'], mb_strtolower((string) $b['title']), $b['id']];
        });

        return $entries;
    }
}
