<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Signals\AiSignals\AiDelivery;
use App\Domain\Signals\AiSignals\AiDeliveryReceiver;
use App\Domain\Signals\AiSignals\AiRejectionHints;
use App\Domain\Signals\AiSignals\AiSignalProviders;
use App\Domain\Signals\Ingestion\SyncDecision;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use App\Support\ColumnExists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * "Signals Received" in Signals > Ingestion Engine > Connectors: one common list per workspace, read from what the EXISTING pipeline already stored. It
 * saves nothing and calls nothing. Every query is scoped to the caller's organisation (from the token, never from a parameter).
 *
 *   llm     what each LLM delivery became: saved (and the signal it became), duplicate, rejected with its reason, or flagged for a look. Read from the
 *           deliveries' own per-signal history, newest first (a bounded window of deliveries, said in the answer), then filtered and paged here.
 *   social  every post a social or web connector read, with its outcome: a signal was saved from it, the AI read it and found no qualifying signal
 *           (with the reason), or it is still waiting / failed. Filtered and paged in SQL. A post already stored is skipped by the sync (and counted in the
 *           sync report), so there is no per-post "duplicate" entry for it.
 *
 * Filters: provider/platform (an allowlist), date range (the day the signal was RECEIVED: the delivery's or the sync's), status, search. The published date
 * of a signal is always its own source date, never the day it was received.
 */
class SignalsReceivedController extends Controller
{
    use ResolvesApiIdentity;

    /** How many of the newest deliveries one LLM list reads. */
    private const LLM_WINDOW = 150;

    private const LLM_BADGE = ['claude' => 'LLM · Claude', 'gpt' => 'LLM · GPT', 'deepseek' => 'LLM · DeepSeek', 'gemini' => 'LLM · Gemini'];

    /** The social filter values, and the connector `source_platform` values each one stands for. */
    private const SOCIAL_PLATFORMS = [
        'linkedin' => ['linkedin'], 'youtube' => ['youtube'], 'facebook' => ['facebook_page', 'facebook'],
        'instagram' => ['instagram_business', 'instagram'], 'website' => ['public_web_page'],
        'x' => ['x_account'], 'reddit' => ['reddit'], 'pinterest' => ['pinterest'], 'telegram' => ['telegram_channel'], 'whatsapp' => ['whatsapp_business'],
    ];

    private const SOCIAL_BADGE = ['linkedin' => 'Social · LinkedIn', 'youtube' => 'Social · YouTube', 'facebook' => 'Social · Facebook', 'instagram' => 'Social · Instagram', 'website' => 'Website · Public Web',
        'x' => 'Social · X', 'reddit' => 'Social · Reddit', 'pinterest' => 'Social · Pinterest', 'telegram' => 'Social · Telegram', 'whatsapp' => 'Social · WhatsApp'];

    private const STATUS_LABEL = ['imported' => 'Imported', 'duplicate' => 'Duplicate', 'rejected' => 'Rejected', 'needs_review' => 'Needs review'];

    public function index(Request $request, string $workspace): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        $tenant = (int) $identity['sub_institute_id'];
        $providers = $workspace === 'llm' ? AiSignalProviders::keys() : array_keys(self::SOCIAL_PLATFORMS);

        $v = Validator::make($request->query(), [
            'provider' => ['nullable', 'string', 'in:all,' . implode(',', $providers)],
            'range' => 'nullable|in:all,7,30,90,custom',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'status' => 'nullable|in:all,imported,duplicate,rejected,needs_review',
            'search' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => 'Validation failed', 'errors' => $v->errors()], 422);
        }
        if ($request->query('range') === 'custom' && (! $request->query('from') || ! $request->query('to'))) {
            return response()->json(['status' => 0, 'message' => 'Choose both dates for a custom range.'], 422);
        }
        $filters = [
            'provider' => ($p = (string) $request->query('provider', 'all')) === '' ? 'all' : $p,
            'status' => (string) ($request->query('status') ?: 'all'),
            'search' => trim((string) $request->query('search', '')),
            'page' => max(1, (int) $request->query('page', 1)), 'per_page' => min(50, max(1, (int) $request->query('per_page', 10))),
        ] + $this->window($request);

        try {
            $out = $workspace === 'llm' ? $this->llm($tenant, $filters) : $this->social($tenant, $filters);
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_contains(strtolower($e->getMessage()), 'no such table') || str_contains($e->getMessage(), "doesn't exist")) {
                return response()->json(['status' => 1, 'data' => $this->empty($filters, 'This part of Signals is not set up on this server yet.')]);
            }
            throw $e;
        }

        return response()->json(['status' => 1, 'data' => $out]);
    }

    /** @return array{start: ?Carbon, end: ?Carbon} */
    private function window(Request $request): array
    {
        $tz = (string) config('signals.timezone', config('app.timezone', 'UTC'));
        $range = (string) $request->query('range', 'all');
        if (in_array($range, ['7', '30', '90'], true)) {
            return ['start' => Carbon::now($tz)->subDays((int) $range)->startOfDay(), 'end' => null];
        }
        if ($range === 'custom') {
            return ['start' => Carbon::parse((string) $request->query('from'), $tz)->startOfDay(), 'end' => Carbon::parse((string) $request->query('to'), $tz)->endOfDay()];
        }

        return ['start' => null, 'end' => null];
    }

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function empty(array $f, ?string $note = null): array
    {
        return ['items' => [], 'page' => $f['page'], 'per_page' => $f['per_page'], 'total' => 0, 'counts' => ['imported' => 0, 'duplicate' => 0, 'rejected' => 0, 'needs_review' => 0], 'note' => $note, 'truncated' => false];
    }

    // ── LLM ──────────────────────────────────────────────────────────────────

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function llm(int $tenant, array $f): array
    {
        if (! AiDeliveryReceiver::tableReady()) {
            return $this->empty($f, 'AI signal delivery is not set up on this server yet.');
        }
        $q = AiDelivery::where('sub_institute_id', $tenant)->whereNotIn('status', ['preview', 'cancelled'])->whereIn('provider', AiSignalProviders::keys())
            ->when($f['provider'] !== 'all', fn ($w) => $w->where('provider', $f['provider']))
            ->when($f['start'], fn ($w, $d) => $w->where('received_at', '>=', $d))
            ->when($f['end'], fn ($w, $d) => $w->where('received_at', '<=', $d));
        $total = (clone $q)->count();
        $deliveries = $q->orderByDesc('received_at')->orderByDesc('id')->limit(self::LLM_WINDOW)->get();

        $needle = mb_strtolower($f['search']);
        $entries = [];
        foreach ($deliveries as $d) {
            $items = json_decode((string) $d->results, true);
            $items = is_array($items) && array_is_list($items) ? $items : [];
            if ($items === [] && $d->status === 'failed') {
                $entries[] = $this->llmEntry($d, ['index' => 0, 'outcome' => 'rejected', 'label' => null, 'summary' => null, 'reason_code' => 'delivery_failed', 'reason' => $d->error_message ?: 'This delivery could not be imported.'], 'rejected');

                continue;
            }
            foreach ($items as $item) {
                $outcome = (string) ($item['outcome'] ?? '');
                $status = match (true) {
                    in_array($outcome, ['accepted', 'updated'], true) => ! empty($item['possible_duplicate']) ? 'needs_review' : 'imported',
                    $outcome === 'duplicate' => 'duplicate',
                    $outcome === 'rejected' => 'rejected',
                    default => null,
                };
                if ($status === null) {
                    continue;
                }
                $entries[] = $this->llmEntry($d, $item, $status);
            }
        }

        // Hydrate the saved signals (one query for all of them), so search and the card use what is really stored.
        $ids = array_values(array_unique(array_filter(array_map(fn ($e) => $e['opportunity_id'], $entries))));
        $signals = $this->signals($tenant, $ids);
        foreach ($entries as &$e) {
            if ($e['opportunity_id'] !== null && isset($signals[$e['opportunity_id']])) {
                $e = $this->withSignal($e, $signals[$e['opportunity_id']]);
            }
        }
        unset($e);

        if ($needle !== '') {
            $entries = array_values(array_filter($entries, fn ($e) => str_contains(mb_strtolower(implode(' ', array_filter([$e['company'], $e['title'], $e['summary'], $e['reason']['text'] ?? null]))), $needle)));
        }
        $counts = ['imported' => 0, 'duplicate' => 0, 'rejected' => 0, 'needs_review' => 0];
        foreach ($entries as $e) {
            $counts[$e['status']]++;
        }
        if ($f['status'] !== 'all') {
            $entries = array_values(array_filter($entries, fn ($e) => $e['status'] === $f['status']));
        }
        $matched = count($entries);

        return [
            'items' => array_slice($entries, ($f['page'] - 1) * $f['per_page'], $f['per_page']), 'page' => $f['page'], 'per_page' => $f['per_page'], 'total' => $matched,
            'counts' => $counts, 'truncated' => $total > self::LLM_WINDOW,
            'note' => $total > self::LLM_WINDOW ? 'Showing what the latest ' . self::LLM_WINDOW . ' deliveries became. Narrow the date range to see older ones.' : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $item  one entry of the delivery's per-signal history
     * @return array<string, mixed>
     */
    private function llmEntry(AiDelivery $d, array $item, string $status): array
    {
        $provider = (string) $d->provider;
        $reasonText = $status === 'duplicate' ? ((string) ($item['reason'] ?? '') ?: 'Unchanged: nothing new since it was last imported.') : ($item['reason'] ?? null);
        if ($status === 'needs_review' && ! empty($item['possible_duplicate'])) {
            $reasonText = 'Possibly the same organisation as "' . ($item['possible_duplicate']['name'] ?? 'an existing organisation') . '" (not merged). A person decides.';
        }
        $label = isset($item['label']) ? (string) $item['label'] : null;

        return [
            'key' => 'd' . $d->id . '-' . ($item['index'] ?? 0), 'workspace' => 'llm', 'status' => $status, 'status_label' => self::STATUS_LABEL[$status],
            'company' => $label, 'title' => isset($item['summary']) ? (string) $item['summary'] : null, 'summary' => isset($item['summary']) ? (string) $item['summary'] : null,
            'provider' => $provider, 'badge' => self::LLM_BADGE[$provider] ?? 'LLM · ' . AiSignalProviders::label($provider),
            'published_at' => $item['event_date'] ?? null, 'received_at' => $d->received_at?->toIso8601String(), 'imported_at' => $d->imported_at?->toIso8601String(),
            'location' => null, 'score' => null, 'context_status' => $item['context_status'] ?? null,
            'evidence' => ['available' => ! empty($item['source_url']), 'level' => null, 'claim' => null, 'url' => $item['source_url'] ?? null],
            'source_url' => $item['source_url'] ?? null,
            'reason' => $reasonText === null ? null : ['code' => $item['reason_code'] ?? null, 'text' => (string) $reasonText, 'hint' => $status === 'rejected' ? ($item['hint'] ?? AiRejectionHints::for($item['reason_code'] ?? null)) : null],
            'opportunity_id' => in_array($status, ['imported', 'needs_review', 'duplicate'], true) && ! empty($item['id']) ? (int) $item['id'] : null,
            'delivery_id' => (int) $d->id, 'delivery_ref' => $d->via === 'file' ? preg_replace('/^file:/', '', (string) $d->delivery_ref) : $d->delivery_ref, 'via' => $d->via,
        ];
    }

    // ── social and web connectors ────────────────────────────────────────────

    /** @param array<string, mixed> $f @return array<string, mixed> */
    private function social(int $tenant, array $f): array
    {
        if (! Schema::hasTable('g2g_ingestion_sources') || ! ColumnExists::has('g2g_ingestion_sources', 'connector_id')) {
            return $this->empty($f, 'Social connectors are not set up on this server yet.');
        }
        $hasOpp = fn ($s) => $s->select(DB::raw('1'))->from('g2g_company_opportunities as o')->whereColumn('o.ingestion_source_id', 's.id')->where('o.sub_institute_id', $tenant);
        $analysed = fn ($s) => $s->select(DB::raw('1'))->from('g2g_ingestion_analyses as a')->whereColumn('a.source_id', 's.id')->where('a.sub_institute_id', $tenant)->whereIn('a.status', ['success', 'partial']);

        $base = DB::table('g2g_ingestion_sources as s')
            ->where('s.sub_institute_id', $tenant)->whereNotNull('s.connector_id')
            ->when($f['provider'] !== 'all', fn ($w) => $w->whereIn('s.source_platform', self::SOCIAL_PLATFORMS[$f['provider']]))
            ->when($f['start'], fn ($w, $d) => $w->where('s.created_at', '>=', $d))
            ->when($f['end'], fn ($w, $d) => $w->where('s.created_at', '<=', $d))
            ->when($f['search'] !== '', function ($w) use ($f, $tenant) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['search']) . '%';
                $w->where(fn ($x) => $x->where('s.page_title', 'like', $like)->orWhere('s.name', 'like', $like)->orWhere('s.url', 'like', $like)
                    ->orWhereExists(fn ($e) => $e->select(DB::raw('1'))->from('g2g_company_opportunities as so')->join('g2g_companies as sc', 'sc.id', '=', 'so.company_id')
                        ->whereColumn('so.ingestion_source_id', 's.id')->where('so.sub_institute_id', $tenant)->where(fn ($n) => $n->where('sc.name', 'like', $like)->orWhere('so.title', 'like', $like))));
            });

        $countOf = function (string $status) use ($base, $hasOpp, $analysed): int {
            $q = clone $base;

            return $this->socialStatus($q, $status, $hasOpp, $analysed)->count();
        };
        $counts = ['imported' => $countOf('imported'), 'duplicate' => 0, 'rejected' => $countOf('rejected'), 'needs_review' => $countOf('needs_review')];

        $list = clone $base;
        if ($f['status'] === 'duplicate') {
            $list->whereRaw('1 = 0');   // a post that is already stored is skipped by the sync: there is no per-post entry for it
        } elseif ($f['status'] !== 'all') {
            $this->socialStatus($list, $f['status'], $hasOpp, $analysed);
        }
        $total = (clone $list)->count();
        $sources = $list->orderByDesc('s.id')->forPage($f['page'], $f['per_page'])
            ->get(['s.id', 's.name', 's.page_title', 's.url', 's.source_platform', 's.published_at', 's.created_at', 's.connector_id', 's.connector_sync_id']);

        $ids = $sources->pluck('id')->all();
        $opps = $ids === [] ? collect() : DB::table('g2g_company_opportunities')->where('sub_institute_id', $tenant)->whereIn('ingestion_source_id', $ids)->orderBy('id')->get(['id', 'ingestion_source_id'])->groupBy('ingestion_source_id');
        $signals = $this->signals($tenant, $opps->flatten(1)->pluck('id')->all());
        $decisionColumns = SyncDecision::columnsReady();
        $analyses = $ids === [] ? collect() : DB::table('g2g_ingestion_analyses')->where('sub_institute_id', $tenant)->whereIn('source_id', $ids)->orderBy('id')->get()->groupBy('source_id');

        $items = [];
        foreach ($sources as $s) {
            $platform = $this->platformKey((string) $s->source_platform);
            $mine = $opps->get($s->id, collect());
            $signal = $mine->isNotEmpty() ? ($signals[(int) $mine->first()->id] ?? null) : null;
            $tries = $analyses->get($s->id, collect());
            $done = $tries->first(fn ($a) => in_array($a->status, ['success', 'partial'], true));
            $failed = $tries->last();
            [$status, $reason] = match (true) {
                $mine->isNotEmpty() => ['imported', null],
                $done !== null => ['rejected', ['code' => $decisionColumns ? ($done->decision_code ?? null) : null, 'text' => $this->decisionText($decisionColumns, $done), 'hint' => null]],
                $failed !== null && $failed->status === 'failed' => ['needs_review', ['code' => $decisionColumns ? ($failed->decision_code ?? null) : null, 'text' => 'The analysis of this post failed' . ($failed->error_message ? ': ' . mb_substr((string) $failed->error_message, 0, 240) : '.') . ' It is retried by the next sync.', 'hint' => null]],
                default => ['needs_review', ['code' => 'waiting', 'text' => 'This post has been read but not analysed yet.', 'hint' => null]],
            };
            $entry = [
                'key' => 's' . $s->id, 'workspace' => 'social', 'status' => $status, 'status_label' => self::STATUS_LABEL[$status],
                'company' => null, 'title' => $s->page_title ?: $s->name, 'summary' => null,
                'provider' => $platform, 'badge' => self::SOCIAL_BADGE[$platform] ?? 'Social · ' . ucfirst($platform),
                'published_at' => $s->published_at ? Carbon::parse($s->published_at)->toIso8601String() : null, 'received_at' => $s->created_at ? Carbon::parse($s->created_at)->toIso8601String() : null, 'imported_at' => null,
                'location' => null, 'score' => null, 'context_status' => null,
                'evidence' => ['available' => ! empty($s->url), 'level' => null, 'claim' => null, 'url' => $this->httpUrl($s->url)], 'source_url' => $this->httpUrl($s->url),
                'reason' => $reason, 'opportunity_id' => $mine->isNotEmpty() ? (int) $mine->first()->id : null, 'opportunity_count' => $mine->count(),
                'delivery_id' => null, 'delivery_ref' => null, 'via' => 'connector', 'sync_id' => $s->connector_sync_id ? (int) $s->connector_sync_id : null,
            ];
            $items[] = $signal ? $this->withSignal($entry, $signal, true) : $entry;
        }

        return ['items' => $items, 'page' => $f['page'], 'per_page' => $f['per_page'], 'total' => $total, 'counts' => $counts, 'truncated' => false,
            'note' => 'A post that is already stored is skipped by the sync and counted in its sync report, so duplicates have no separate entry here.'];
    }

    /** Applies one status to the source query (a clone is passed in). */
    private function socialStatus($q, string $status, \Closure $hasOpp, \Closure $analysed)
    {
        return match ($status) {
            'imported' => $q->whereExists($hasOpp),
            'rejected' => $q->whereNotExists($hasOpp)->whereExists($analysed),
            'needs_review' => $q->whereNotExists($hasOpp)->whereNotExists($analysed),
            default => $q,
        };
    }

    private function decisionText(bool $columns, object $analysis): string
    {
        if (! $columns || empty($analysis->decision_code)) {
            return 'The post was analysed and no qualifying signal was found in it.';
        }
        $label = SyncDecision::LABELS[$analysis->decision_code] ?? $analysis->decision_code;

        return $label . (! empty($analysis->decision_detail) ? ': ' . mb_substr((string) $analysis->decision_detail, 0, 300) : '');
    }

    private function platformKey(string $platform): string
    {
        foreach (self::SOCIAL_PLATFORMS as $key => $values) {
            if (in_array($platform, $values, true)) {
                return $key;
            }
        }

        return $platform !== '' ? $platform : 'website';
    }

    // ── shared ───────────────────────────────────────────────────────────────

    /**
     * The saved signals behind the entries, scoped to the organisation, in one query.
     *
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    private function signals(int $tenant, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $cols = ['o.id', 'o.title', 'o.trigger_summary', 'o.event_date', 'o.source_published_at', 'o.source_url', 'o.fetch_level', 'o.claim_level', 'o.score_total', 'o.created_at',
            'c.name as company_name', 'c.location as company_location', 'c.state as company_state'];
        foreach (['customer_model', 'possible_duplicate_of'] as $optional) {
            $cols[] = ColumnExists::has('g2g_company_opportunities', $optional) ? "o.{$optional}" : DB::raw("NULL as {$optional}");
        }
        $rows = DB::table('g2g_company_opportunities as o')
            ->leftJoin('g2g_companies as c', fn ($j) => $j->on('c.id', '=', 'o.company_id')->where('c.sub_institute_id', '=', $tenant))
            ->where('o.sub_institute_id', $tenant)->whereIn('o.id', $ids)->get($cols);

        return $rows->keyBy('id')->all();
    }

    /**
     * What the stored signal knows, on top of the entry. Nothing is invented: a field the signal does not have stays null.
     *
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    private function withSignal(array $e, object $o, bool $social = false): array
    {
        $e['company'] = $o->company_name ?: $e['company'];
        $e['title'] = $o->title ?: $e['title'];
        $e['summary'] = $o->trigger_summary ?: $e['summary'];
        $e['published_at'] = $this->day($o->event_date) ?: ($this->day($o->source_published_at) ?: $e['published_at']);
        $e['location'] = $this->join([$o->company_location, $o->company_state]);
        $e['score'] = $o->score_total !== null && (int) $o->score_total > 0 ? (int) $o->score_total : null;
        $e['context_status'] = ($o->customer_model ?? null) ? 'assigned' : 'unassigned';
        $e['evidence'] = ['available' => ! empty($o->source_url) || ! empty($o->fetch_level), 'level' => $o->fetch_level ?: null, 'claim' => $o->claim_level ?: null, 'url' => $this->httpUrl($o->source_url) ?? ($e['evidence']['url'] ?? null)];
        $e['source_url'] = $this->httpUrl($o->source_url) ?? $e['source_url'];
        if (! $social) {
            $e['signal_saved_at'] = $o->created_at ? Carbon::parse($o->created_at)->toIso8601String() : null;
        }

        return $e;
    }

    /** @param list<?string> $parts */
    private function join(array $parts): ?string
    {
        $out = [];
        foreach ($parts as $p) {
            $p = trim((string) $p);
            if ($p !== '' && ! in_array($p, $out, true)) {
                $out[] = $p;
            }
        }

        return $out === [] ? null : implode(', ', $out);
    }

    /** A stored date ("2026-11-25" or "2026-11-25 00:00:00") as its calendar day; null when it holds none. */
    private function day(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) === 1 ? substr($v, 0, 10) : null;
    }

    private function httpUrl(?string $url): ?string
    {
        return is_string($url) && preg_match('~^https?://~i', trim($url)) === 1 ? trim($url) : null;
    }
}
