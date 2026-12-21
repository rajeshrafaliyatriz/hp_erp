<?php

namespace App\Domain\Audit;

use App\Domain\Audit\Legacy\LegacyIds;
use App\Domain\Audit\Legacy\LegacyNote;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * THE READ SIDE: one query for the central list, one record's history, "my activity" and the export.
 *
 * Reads `g2g_event` directly. That is the point: the old screen read a copy that only fills while a scheduled job runs, and no scheduler is confirmed to run anywhere.
 * Rows written before the audit facts existed have NULL facts: they are still listed (module and sentence are derived from the type, the actor's CURRENT name is looked up and
 * said to be current), marked "details not recorded", and never given a before/after value they do not have.
 *
 * Paging is keyset on (occurred_at, id): stable while rows arrive, no OFFSET, no total.
 *
 * OLD TRAILS (track B2): when the database has `g2g_audit_legacy` (the copy of the competency, performance and onboarding trails, see Legacy/), the same list, history and "mine"
 * also read it, through the SAME visibility scope and the SAME filters, and merge the two sorted streams. An entry from that table has the id `LegacyIds::toEntryId(row id)` (a
 * number no event has) and `data_quality` "legacy"; its detail is one note, never a before/after. Without the table everything below behaves exactly as it did.
 */
final class AuditQuery
{
    private const SECURITY_PREFIXES = ['auth', 'access', 'rights', 'role', 'audit', 'login'];
    private const MANUAL_KINDS = ['user', 'delegate', 'import', 'anonymous'];
    private const AUTOMATIC_KINDS = ['system', 'workflow', 'schedule', 'api'];

    public function __construct(private readonly AuditViewer $viewer)
    {
    }

    /**
     * @param array<string,mixed> $filters
     * @param 'central'|'history'|'mine' $mode
     * @return array{entries: list<array<string,mixed>>, next_cursor: ?string, as_of: string}
     */
    public function page(array $filters, string $mode = 'central'): array
    {
        $limit = min(max((int) ($filters['limit'] ?? config('audit.page_size', 50)), 1), (int) config('audit.max_page_size', 100));
        $cursor = self::decodeCursor($filters['cursor'] ?? null);

        $query = $this->base($mode, $filters);
        $this->after($query, $cursor, false);
        $rows = $query->orderByDesc('e.occurred_at')->orderByDesc('e.id')->limit($limit + 1)->get()->all();

        if (AuditSchema::hasLegacyTable()) {
            // The old trails: the same scope, the same filters, the same cursor. The top (limit + 1) of the two streams together is inside the top (limit + 1) of each, so merging
            // the two short lists gives exactly the page a single table would have given.
            $query = $this->legacyBase($mode, $filters);
            $this->after($query, $cursor, true);

            foreach ($query->orderByDesc('e.occurred_at')->orderByDesc('e.id')->limit($limit + 1)->get() as $old) {
                $rows[] = self::asEntryRow($old);
            }

            usort($rows, fn (object $a, object $b) => [self::sortTime($b), (int) $b->id] <=> [self::sortTime($a), (int) $a->id]);
        }

        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        return [
            'entries' => $this->entries($rows),
            'next_cursor' => $more && $rows !== [] ? self::encodeCursor($rows[count($rows) - 1]) : null,
            'as_of' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    /** @return array<string,mixed>|null one event WITH its changes (and the technical details for the full tier), or null if it does not exist or may not be seen */
    public function find(int $id, string $mode = 'central', array $filters = []): ?array
    {
        if (LegacyIds::isLegacy($id)) {
            return AuditSchema::hasLegacyTable() ? $this->findLegacy($id, $mode, $filters) : null;
        }

        $row = $this->base($mode, $filters)->where('e.id', $id)->first();

        if (! $row) {
            return null;
        }

        $entry = $this->entries([$row])[0];
        $full = $this->viewer->isFullTier();
        $changes = [];

        if (AuditSchema::hasChangeTable()) {
            foreach (DB::table('g2g_audit_change')->where('event_id', $id)->orderBy('position')->get() as $c) {
                $change = [
                    'field' => $c->field_key,
                    'label' => $c->field_label,
                    'kind' => $c->change_kind,
                    'type' => $c->value_type,
                    'classification' => $c->classification,
                    'before' => $c->old_display,
                    'after' => $c->new_display,
                ];

                if ($full) {
                    $change['before_raw'] = $c->old_raw;
                    $change['after_raw'] = $c->new_raw;
                }

                $changes[] = $change;
            }
        }

        $entry['changes'] = $changes;
        $entry['note'] = null;
        $entry['technical'] = null;

        if ($full) {
            $ctx = (array) (json_decode((string) ($row->metadata ?? ''), true)['ctx'] ?? []);
            $entry['technical'] = [
                'event_uuid' => $row->event_uuid,
                'type' => $row->type,
                'entity_type' => $row->entity_type,
                'entity_id' => $row->entity_id === null ? null : (int) $row->entity_id,
                'correlation_id' => $row->correlation_id,
                'ip' => $ctx['ip'] ?? null,
                'user_agent' => $ctx['ua'] ?? null,
                'route' => $ctx['route'] ?? null,
                'method' => $ctx['method'] ?? null,
                'request_id' => $ctx['request_id'] ?? null,
            ];
        }

        return $entry;
    }

    /**
     * One entry of the old trails: no before/after list (the old trails never stored values the way the audit log does), and the old text as ONE note named "Old log entry".
     * The same scope as the list: an entry the viewer may not see answers like one that does not exist.
     *
     * @return array<string,mixed>|null
     */
    private function findLegacy(int $entryId, string $mode, array $filters): ?array
    {
        $row = $this->legacyBase($mode, $filters)->where('e.id', LegacyIds::toLegacyId($entryId))->first();

        if (! $row) {
            return null;
        }

        $entry = $this->entries([self::asEntryRow($row)])[0];
        $entry['changes'] = [];
        $entry['note'] = ['label' => LegacyNote::LABEL, 'text' => LegacyNote::render((string) $row->detail)];
        $entry['technical'] = null;

        if ($this->viewer->isFullTier()) {
            $entry['technical'] = [
                'event_uuid' => null,
                'type' => $row->type,
                'entity_type' => $row->entity_type,
                'entity_id' => $row->entity_id === null ? null : (int) $row->entity_id,
                'correlation_id' => null,
                'ip' => null,
                'user_agent' => null,
                'route' => null,
                'method' => null,
                'request_id' => null,
                'source_table' => $row->source_table,
                'source_id' => (int) $row->source_id,
                'batch_id' => $row->batch_id,
                'imported_at' => Carbon::parse((string) $row->imported_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z'),
            ];
        }

        return $entry;
    }

    /** Every row of an export, newest first, in chunks (so a large export never loads at once). @return \Generator<int, array<string,mixed>> */
    public function export(array $filters, int $max): \Generator
    {
        $filters['limit'] = 500;
        $sent = 0;

        do {
            $page = $this->page($filters, 'central');

            foreach ($page['entries'] as $entry) {
                if ($sent >= $max) {
                    return;
                }

                $sent++;
                yield $entry;
            }

            $filters['cursor'] = $page['next_cursor'];
        } while ($page['next_cursor'] !== null);
    }

    /** @return array<string,mixed> what the filters may offer: the modules and actions this organisation's log really contains */
    public function facets(): array
    {
        $tenant = $this->viewer->tenantId;
        $configured = (array) config('audit.modules', []);
        $present = DB::table('g2g_event')->where('sub_institute_id', $tenant)->whereNotNull('module')->distinct()->pluck('module')->all();
        $legacy = AuditSchema::hasLegacyTable();

        if ($legacy) {
            $present = array_merge($present, DB::table('g2g_audit_legacy')->where('sub_institute_id', $tenant)->whereNotNull('module')->distinct()->pluck('module')->all());
        }

        $keys = array_values(array_unique(array_merge(array_keys($configured), array_map(static fn ($key) => AuditCatalogue::canonicalModule((string) $key), $present))));
        sort($keys);

        $types = DB::table('g2g_event')
            ->where('sub_institute_id', $tenant)
            ->where('occurred_at', '>=', now()->subDays(180)->format('Y-m-d H:i:s'))
            ->groupBy('type')
            ->orderBy('type')
            ->limit(300)
            ->pluck('type')
            ->all();

        $actions = array_map(fn (string $type) => ['type' => $type, 'label' => AuditCatalogue::label($type), 'module' => AuditCatalogue::moduleFor($type)], $types);

        if ($legacy) {
            // The old trails are not limited to the last 180 days: they are old by definition.
            foreach (DB::table('g2g_audit_legacy')->where('sub_institute_id', $tenant)->groupBy('type')->orderBy('type')->limit(300)->pluck('type')->all() as $type) {
                $actions[] = ['type' => $type, 'label' => LegacyNote::label($type), 'module' => AuditCatalogue::moduleFor($type)];
            }
        }

        return [
            'modules' => array_map(fn (string $key) => ['key' => $key, 'name' => AuditCatalogue::moduleName($key)], $keys),
            'scopes' => AuditScopes::describe(),
            'actions' => array_values(array_column(array_reverse($actions), null, 'type')),
            'outcomes' => ['success', 'failure', 'denied'],
            'tiers' => ['security', 'business', 'activity'],
            'can_export' => $this->viewer->isFullTier(),
        ];
    }

    /** @return array<string,mixed> */
    public function health(): array
    {
        $tenant = $this->viewer->tenantId;
        $last = DB::table('g2g_event')->where('sub_institute_id', $tenant)->max('occurred_at');
        $day = DB::table('g2g_event')->where('sub_institute_id', $tenant)->where('occurred_at', '>=', now()->subDay()->format('Y-m-d H:i:s'))->count();

        $health = [
            'facts_installed' => AuditSchema::hasFacts(),
            'last_event_at' => $last ? Carbon::parse($last, 'UTC')->format('Y-m-d\TH:i:s.v\Z') : null,
            'events_24h' => $day,
            'spool_depth' => AuditSpool::depth(),
            'write_failures_24h' => AuditSpool::failuresSince(24),
            'unsealed' => null,
            'last_seal_at' => null,
            'last_verify' => null,
        ];

        return array_merge($health, AuditIntegrity::summary($tenant));
    }

    // ------------------------------------------------------------------------------------------------------------------------------------------------------------------

    private function base(string $mode, array $filters): Builder
    {
        $query = DB::table('g2g_event as e')->select([
            'e.id', 'e.event_uuid', 'e.type', 'e.entity_type', 'e.entity_id', 'e.actor_id', 'e.acting_for_id', 'e.occurred_at', 'e.payload', 'e.metadata', 'e.correlation_id',
            'e.module', 'e.sub_module', 'e.tier', 'e.outcome', 'e.actor_kind', 'e.actor_label', 'e.acting_for_label', 'e.subject_label', 'e.subject_user_id', 'e.summary', 'e.data_quality',
        ]);

        Visibility::scope($query, $this->viewer, $mode);
        $this->filter($query, $filters, false);

        return $query;
    }

    /**
     * The old trails as a query with the SAME alias and column names as the event store, so Visibility and the filters apply to them unchanged. Search uses LIKE here (the
     * copy has no FULLTEXT index; it is small and always read through the tenant-first indexes).
     */
    private function legacyBase(string $mode, array $filters): Builder
    {
        $query = DB::table('g2g_audit_legacy as e')->select([
            'e.id', 'e.type', 'e.entity_type', 'e.entity_id', 'e.actor_id', 'e.acting_for_id', 'e.occurred_at',
            'e.module', 'e.sub_module', 'e.tier', 'e.outcome', 'e.actor_kind', 'e.actor_label', 'e.acting_for_label', 'e.subject_label', 'e.subject_user_id', 'e.summary', 'e.data_quality',
            'e.detail', 'e.source_table', 'e.source_id', 'e.batch_id', 'e.imported_at',
        ]);

        Visibility::scope($query, $this->viewer, $mode);
        $this->filter($query, $filters, true);

        return $query;
    }

    /** A row of the copy dressed as a row of the event list: the entry id replaces the row id, the columns the copy does not have are NULL. */
    private static function asEntryRow(object $old): object
    {
        $old->source = 'legacy';
        $old->id = LegacyIds::toEntryId((int) $old->id);
        $old->event_uuid = null;
        $old->payload = null;
        $old->metadata = null;
        $old->correlation_id = null;

        return $old;
    }

    /**
     * Restrict to events of any of these audit modules. Rows written before the facts existed have no module column; their type's first word says it, so those are matched
     * by prefix. Two such clauses (a scope and a module) are ANDed: a module outside the scope's group then matches nothing.
     *
     * @param list<string> $modules
     */
    private static function whereModuleIn(Builder $query, array $modules): void
    {
        if ($modules === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        // A row stamped with an older or stray key (`learning`, `certification` ...) belongs to the listed module that key is an alias of.
        $stamped = $modules;
        $prefixes = [];

        foreach ($modules as $module) {
            foreach (AuditCatalogue::aliasesOf($module) as $alias) {
                $stamped[] = $alias;
                $prefixes[] = $alias;
            }

            $prefixes[] = $module;

            foreach (array_keys(array_filter((array) config('audit.prefix_module', []), fn ($m) => $m === $module)) as $prefix) {
                $prefixes[] = $prefix;
            }
        }

        $prefixes = array_values(array_unique($prefixes));

        $query->where(function (Builder $q) use ($stamped, $prefixes) {
            $q->whereIn('e.module', array_values(array_unique($stamped)))->orWhere(function (Builder $legacy) use ($prefixes) {
                $legacy->whereNull('e.module')->where(function (Builder $any) use ($prefixes) {
                    foreach ($prefixes as $prefix) {
                        $any->orWhere('e.type', 'like', $prefix . '.%');
                    }
                });
            });
        });
    }

    private function filter(Builder $query, array $f, bool $fromLegacy): void
    {
        $zone = (string) config('audit.display_timezone', 'Asia/Kolkata');

        if (! empty($f['from'])) {
            $query->where('e.occurred_at', '>=', Carbon::parse((string) $f['from'], $zone)->startOfDay()->utc()->format('Y-m-d H:i:s.v'));
        }
        if (! empty($f['to'])) {
            $query->where('e.occurred_at', '<', Carbon::parse((string) $f['to'], $zone)->addDay()->startOfDay()->utc()->format('Y-m-d H:i:s.v'));
        }
        if (! empty($f['scope'])) {
            // The module the person is working in: every audit module (section) of its group. An unknown scope matches nothing (the API refuses it before this point).
            self::whereModuleIn($query, AuditScopes::sectionsOf((string) $f['scope']));
        }
        if (! empty($f['module'])) {
            self::whereModuleIn($query, [(string) $f['module']]);
        }
        if (! empty($f['action'])) {
            $query->where('e.type', (string) $f['action']);
        }
        if (! empty($f['actor_id'])) {
            $query->where('e.actor_id', (int) $f['actor_id']);
        }
        if (! empty($f['subject_user_id'])) {
            $query->where('e.subject_user_id', (int) $f['subject_user_id']);
        }
        if (! empty($f['subject_type']) && ! empty($f['subject_id'])) {
            $query->where('e.entity_type', (string) $f['subject_type'])->where('e.entity_id', (int) $f['subject_id']);
        }
        if (! empty($f['about_person'])) {
            // The history of a PERSON's record: events about them, and events whose record IS them (whatever the writer called the entity).
            $about = (int) $f['about_person'];
            $personTypes = (array) config('audit.person_entities', []);
            $query->where(fn (Builder $q) => $q->where('e.subject_user_id', $about)
                ->orWhere(fn (Builder $record) => $record->whereIn('e.entity_type', $personTypes)->where('e.entity_id', $about)));
        }
        if (! empty($f['person_id'])) {
            $person = (int) $f['person_id'];
            $query->where(fn (Builder $q) => $q->where('e.actor_id', $person)->orWhere('e.subject_user_id', $person)->orWhere('e.acting_for_id', $person));
        }
        if (($f['mode'] ?? null) === 'manual') {
            $query->where(fn (Builder $q) => $q->whereIn('e.actor_kind', self::MANUAL_KINDS)->orWhere(fn (Builder $n) => $n->whereNull('e.actor_kind')->whereNotNull('e.actor_id')));
        }
        if (($f['mode'] ?? null) === 'automatic') {
            $query->where(fn (Builder $q) => $q->whereIn('e.actor_kind', self::AUTOMATIC_KINDS)->orWhere(fn (Builder $n) => $n->whereNull('e.actor_kind')->whereNull('e.actor_id')));
        }
        if (! empty($f['outcome'])) {
            $outcome = (string) $f['outcome'];
            $query->where(fn (Builder $q) => $outcome === 'success' ? $q->where('e.outcome', 'success')->orWhereNull('e.outcome') : $q->where('e.outcome', $outcome));
        }
        if (! empty($f['tier'])) {
            $tier = (string) $f['tier'];
            $query->where(function (Builder $q) use ($tier) {
                $q->where('e.tier', $tier)->orWhere(function (Builder $legacy) use ($tier) {
                    $legacy->whereNull('e.tier')->where(function (Builder $by) use ($tier) {
                        foreach (self::SECURITY_PREFIXES as $prefix) {
                            $tier === 'security' ? $by->orWhere('e.type', 'like', $prefix . '.%') : $by->where('e.type', 'not like', $prefix . '.%');
                        }
                    });
                });
            });
        }
        if (! empty($f['q'])) {
            $this->search($query, (string) $f['q'], $fromLegacy);
        }
    }

    /** Words in the names and the sentence. MariaDB FULLTEXT for words of 3+ letters when the host has the index, else LIKE. */
    private function search(Builder $query, string $text, bool $legacy): void
    {
        $words = array_slice(array_filter(array_map(
            fn ($w) => mb_substr((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $w), 0, 40),
            preg_split('/\s+/', trim($text)) ?: []
        ), fn ($w) => $w !== ''), 0, 5);

        $fulltext = ! $legacy && (bool) config('audit.fulltext', true) && DB::getDriverName() !== 'sqlite';

        foreach ($words as $word) {
            if ($fulltext && mb_strlen($word) >= 3) {
                $query->whereRaw('MATCH(e.actor_label, e.subject_label, e.summary) AGAINST (? IN BOOLEAN MODE)', ['+' . $word . '*']);
            } else {
                $like = '%' . $word . '%';
                $query->where(fn (Builder $q) => $q->where('e.actor_label', 'like', $like)->orWhere('e.subject_label', 'like', $like)->orWhere('e.summary', 'like', $like));
            }
        }
    }

    /**
     * Rows after the cursor, in the id space of the table asked: the cursor holds the ENTRY id (an event id, or the legacy offset plus a legacy row id), so an event row at the same
     * instant as a legacy cursor is still ahead of it (every event id is smaller) and a legacy row at the same instant as an event cursor is already behind it.
     *
     * @param array{0:string,1:int,2:string}|null $cursor
     */
    private function after(Builder $query, ?array $cursor, bool $legacy): void
    {
        if ($cursor === null) {
            return;
        }

        [$at, $entryId] = $cursor;
        $id = $legacy ? LegacyIds::toLegacyId($entryId) : $entryId;
        $query->where(fn (Builder $q) => $q->where('e.occurred_at', '<', $at)->orWhere(fn (Builder $tie) => $tie->where('e.occurred_at', $at)->where('e.id', '<', $id)));
    }

    /**
     * @param list<object> $rows
     * @return list<array<string,mixed>>
     */
    private function entries(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_map(fn ($r) => (int) $r->id, array_filter($rows, fn ($r) => ($r->source ?? 'event') !== 'legacy'));
        $counts = [];

        if ($ids !== [] && AuditSchema::hasChangeTable()) {
            foreach (DB::table('g2g_audit_change')->selectRaw('event_id, COUNT(*) as n')->whereIn('event_id', $ids)->groupBy('event_id')->get() as $c) {
                $counts[(int) $c->event_id] = (int) $c->n;
            }
        }

        // Rows written before the facts existed have no stored name: look the current names up in ONE query and say so.
        $needNames = [];
        foreach ($rows as $r) {
            if ($r->actor_label === null && $r->actor_id !== null) {
                $needNames[(int) $r->actor_id] = true;
            }
            if ($r->acting_for_label === null && $r->acting_for_id !== null) {
                $needNames[(int) $r->acting_for_id] = true;
            }
        }
        $current = $this->currentNames(array_keys($needNames));
        $subjects = $this->currentSubjectNames($rows);

        return array_map(function (object $r) use ($counts, $current, $subjects) {
            $module = AuditCatalogue::canonicalModule((string) ($r->module ?? AuditCatalogue::moduleFor((string) $r->type)));
            $old = ($r->source ?? 'event') === 'legacy'; // an entry copied from an old trail: its own sentence and words, stored when it was copied
            $legacy = $r->data_quality === null || $old;
            $actorName = $r->actor_label ?? ($r->actor_id !== null ? ($current[(int) $r->actor_id] ?? null) : 'System');
            $actingName = $r->acting_for_label ?? ($r->acting_for_id !== null ? ($current[(int) $r->acting_for_id] ?? null) : null);
            $ref = $r->subject_label === null && $r->entity_id !== null ? (((array) config('audit.entity_refs', []))[$r->entity_type] ?? null) : null;
            $subjectName = $r->subject_label ?? ($ref !== null ? ($subjects[$ref . ':' . (int) $r->entity_id] ?? null) : null);

            return [
                'id' => (int) $r->id,
                'occurred_at' => Carbon::parse((string) $r->occurred_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z'),
                'module' => ['key' => $module, 'name' => AuditCatalogue::moduleName($module)],
                'sub_module' => $r->sub_module,
                'tier' => $r->tier ?? AuditCatalogue::tierFor((string) $r->type),
                'outcome' => $r->outcome ?? 'success',
                'data_quality' => $legacy ? 'legacy' : $r->data_quality,
                'action' => ['type' => $r->type, 'label' => $old ? LegacyNote::label((string) $r->type) : AuditCatalogue::label((string) $r->type)],
                'actor' => [
                    'id' => $r->actor_id === null ? null : (int) $r->actor_id,
                    'name' => $actorName,
                    'name_is_current' => $legacy && $r->actor_label === null && $r->actor_id !== null,
                    'kind' => $r->actor_kind ?? ($r->actor_id === null ? 'system' : 'user'),
                    'acting_for' => $r->acting_for_id === null ? null : ['id' => (int) $r->acting_for_id, 'name' => $actingName],
                ],
                'subject' => ($r->entity_id !== null || $r->subject_label !== null)
                    ? [
                        'type' => $r->entity_type,
                        'id' => $r->entity_id === null ? null : (int) $r->entity_id,
                        'name' => $subjectName,
                        'name_is_current' => $r->subject_label === null && $subjectName !== null,
                    ]
                    : null,
                'summary' => $r->summary ?? $this->legacySentence($r, $actorName, $subjectName),
                'change_count' => $old ? 0 : (int) ($counts[(int) $r->id] ?? 0),
            ];
        }, $rows);
    }

    /** A sentence for a row that has none stored: the catalogue's own words when it has them, else the action and who did it. */
    private function legacySentence(object $r, ?string $actorName, ?string $subjectName = null): string
    {
        $definition = AuditCatalogue::definition((string) $r->type);

        if (isset($definition['summary_payload']) && is_callable($definition['summary_payload'])) {
            $stored = (string) $r->payload;
            $text = (string) call_user_func($definition['summary_payload'], $stored);

            if ($text !== '' && $text !== $stored) {
                return ($actorName ?? 'The system') . ' ' . lcfirst($text);
            }
        }

        return AuditCatalogue::label((string) $r->type) . ($subjectName !== null ? ': ' . $subjectName : '') . '. By ' . ($actorName ?? 'a person whose account no longer exists') . '.';
    }

    /**
     * Rows written before the facts existed have no stored name for their record: look the CURRENT names up, one query per kind of record and limited to the viewer's own
     * organisation, and say so ("name_is_current"). Never used for a row that has its own stored name.
     *
     * @param list<object> $rows
     * @return array<string,string> "ref:id" => name
     */
    private function currentSubjectNames(array $rows): array
    {
        $want = [];

        foreach ($rows as $r) {
            if ($r->subject_label === null && $r->entity_id !== null) {
                $ref = ((array) config('audit.entity_refs', []))[$r->entity_type] ?? null;

                if ($ref !== null) {
                    $want[$ref][(int) $r->entity_id] = true;
                }
            }
        }

        $names = [];

        foreach ($want as $ref => $ids) {
            foreach (LabelRegistry::referenceMany((string) $ref, array_keys($ids), $this->viewer->tenantId) as $id => $name) {
                $names[$ref . ':' . $id] = $name;
            }
        }

        return $names;
    }

    /** @param list<int> $ids @return array<int,string> */
    private function currentNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $names = [];

        try {
            foreach (DB::table('tbluser')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name', 'user_name']) as $u) {
                $name = trim(trim((string) $u->first_name) . ' ' . trim((string) $u->last_name));
                $names[(int) $u->id] = $name !== '' ? $name : (string) $u->user_name;
            }
        } catch (\Throwable) {
            // no names, the screen says "a person"
        }

        return $names;
    }

    /** The cursor names the last row of the page: its time, its row id IN ITS OWN TABLE, and which table that is ("e" = events, "l" = the old trails). Opaque to the caller. */
    private static function encodeCursor(object $row): string
    {
        $old = ($row->source ?? 'event') === 'legacy';

        return rtrim(strtr(base64_encode((string) json_encode([(string) $row->occurred_at, $old ? LegacyIds::toLegacyId((int) $row->id) : (int) $row->id, $old ? 'l' : 'e'])), '+/', '-_'), '=');
    }

    /** @return array{0:string,1:int,2:string}|null time, ENTRY id (one number space for both tables), source. A cursor of the older two-part form is an event cursor. */
    private static function decodeCursor(?string $cursor): ?array
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($decoded) || ! in_array(count($decoded), [2, 3], true) || ! is_string($decoded[0]) || ! is_int($decoded[1])) {
            return null;
        }

        $source = $decoded[2] ?? 'e';

        if ($source !== 'e' && $source !== 'l') {
            return null;
        }

        return [$decoded[0], $source === 'l' ? LegacyIds::toEntryId($decoded[1]) : $decoded[1], $source];
    }

    /** The row's time in one fixed format, so rows from two tables sort by what happened when, whatever string each table returned. */
    private static function sortTime(object $row): string
    {
        try {
            return Carbon::parse((string) $row->occurred_at, 'UTC')->format('Y-m-d H:i:s.v');
        } catch (\Throwable) {
            return (string) $row->occurred_at;
        }
    }
}
