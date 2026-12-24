<?php

namespace App\Services\Help;

use App\Models\Help\HelpGuideEvent;
use Illuminate\Support\Facades\DB;

/**
 * What readers did (contract 2.2 and the `events` and `insights` endpoints), so an author can see what to write and what to fix.
 *
 * RECORDING. `open`, `helpful_yes` and `helpful_no` are about ONE guide and the guide must be one this person may read (the same rules as everything else: an id of a guide that is not
 * theirs is "not found", exactly as when they ask for it). `search_zero` is about the words: it carries the text as typed, trimmed to 191 characters, and no guide. The module is only
 * a label for the author. The organisation and the user are the token's, never the request's, and nothing else about the person is stored.
 *
 * INSIGHTS (an author's, Help EDIT): the last `insights_days` days (90), the OWN organisation's events only. The searches that found nothing (the same words counted together, letter
 * case ignored), the guides that were answered "no", and the guides opened most. A guide appears with its title only when this person may read it.
 */
final class HelpGuideEvents
{
    private const LIST_LIMIT = 25;

    public function __construct(private readonly HelpGuideCaller $caller, private readonly HelpGuideReader $reader)
    {
    }

    /**
     * @param  array{kind?: mixed, entry_id?: mixed, query?: mixed, module_link?: mixed}  $input
     */
    public function record(array $input): HelpGuideEvent
    {
        $kind = (string) ($input['kind'] ?? '');
        if (! in_array($kind, HelpGuideEvent::KINDS, true)) {
            throw new HelpGuideRefusal('The kind of event must be one of: ' . implode(', ', HelpGuideEvent::KINDS) . '.', 422);
        }

        $entryId = null;
        $query = null;

        if ($kind === HelpGuideEvent::SEARCH_ZERO) {
            $query = mb_substr(trim((string) ($input['query'] ?? '')), 0, 191);
            if ($query === '') {
                throw new HelpGuideRefusal('A search with no result needs the words that were searched.', 422);
            }
        } else {
            if (! isset($input['entry_id']) || ! is_numeric($input['entry_id']) || (int) $input['entry_id'] < 1) {
                throw new HelpGuideRefusal('Say which guide this is about.', 422);
            }
            if ($this->reader->find((int) $input['entry_id']) === null) {
                throw HelpGuideRefusal::notFound();
            }
            $entryId = (int) $input['entry_id'];
        }

        $module = isset($input['module_link']) ? mb_substr(trim((string) $input['module_link']), 0, 191) : '';

        return HelpGuideEvent::create([
            'entry_id' => $entryId,
            'kind' => $kind,
            'query' => $query,
            'module_link' => $module !== '' ? $module : null,
            'sub_institute_id' => $this->caller->tenant,
            'user_id' => $this->caller->userId,
            'created_at' => now(),
        ]);
    }

    /** @return array{zero_result_queries: list<array<string, mixed>>, not_helpful: list<array<string, mixed>>, most_opened: list<array<string, mixed>>} */
    public function insights(): array
    {
        $since = now()->subDays(max(1, (int) config('help_guides.insights_days', 90)));

        $events = fn (string $kind) => DB::table('help_guide_events')
            ->where('sub_institute_id', $this->caller->tenant)->where('kind', $kind)->where('created_at', '>=', $since);

        $zero = $events(HelpGuideEvent::SEARCH_ZERO)->whereNotNull('query')
            ->selectRaw('MIN(`query`) as query, COUNT(*) as count')
            ->groupByRaw('LOWER(`query`)')->orderByDesc('count')->orderBy('query')->limit(self::LIST_LIMIT)->get()
            ->map(fn ($row) => ['query' => (string) $row->query, 'count' => (int) $row->count])->all();

        return [
            'zero_result_queries' => $zero,
            'not_helpful' => $this->perGuide($events(HelpGuideEvent::HELPFUL_NO)),
            'most_opened' => $this->perGuide($events(HelpGuideEvent::OPEN)),
        ];
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $events  the events of one kind
     * @return list<array{entry_id: int, title: string, count: int}>
     */
    private function perGuide($events): array
    {
        $counts = $events->whereNotNull('entry_id')->selectRaw('entry_id, COUNT(*) as count')->groupBy('entry_id')->orderByDesc('count')->orderBy('entry_id')->limit(100)->get();

        $out = [];
        foreach ($counts as $row) {
            $guide = $this->reader->find((int) $row->entry_id);
            if ($guide !== null) {
                $out[] = ['entry_id' => (int) $row->entry_id, 'title' => (string) $guide->doc_title, 'count' => (int) $row->count];
            }
            if (count($out) >= self::LIST_LIMIT) {
                break;
            }
        }

        return $out;
    }
}
