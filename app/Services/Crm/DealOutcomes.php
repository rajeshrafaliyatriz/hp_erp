<?php

namespace App\Services\Crm;

use App\Domain\Crm\Sales\OpportunityGtmSyncBridge;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Won and lost stages (`crm.deal_outcomes`): which stage of the shared sales-stage list means a deal was WON and which means it was LOST.
 *
 * The owner's answers of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D26 and D30): an organisation says which stage means won and which means lost, CHOSEN AMONG THE STAGES THAT ALREADY EXIST
 * (`crm_picklist_values`, module `opportunities`, field `sales_stage`: one list for every organisation, with no organisation column; a list of its own for each organisation is not this).
 * Until an organisation saves a version the answer is the DEFAULTS, which are exactly what the code did before this area existed: `Closed Won` and `Closed Lost`. A host that has not made the
 * policy table yet gives the same answer (a missing table is recognised, any other database error is not hidden), so a deal is never refused or left un-won because Master Setup is not there.
 * Not per department: the organisation has one pair of stages.
 *
 * A saved stage that is no longer in the shared list (deactivated since) is still used as saved: the stage written on a deal is free text (`CrmOpportunityController` checks only that it is a
 * string of up to 100 characters), so a deal can sit in it, and the words keep their meaning until the organisation chooses again.
 *
 * THE WORDS, NOT ONE COMPARISON. The code that decides what is won, lost or open spells the two stages at sixteen places and has never compared them the same way: exact and case-sensitive (the
 * win that makes the customer, the workflow rule that asks a reason), without regard to case (the loss rules, "is this deal open"), as an SQL list (`NOT IN (...)`, the forecast, the sweeps, the
 * Organisation 360, the task mirror), or as a part of a word (Ask, the bridge to the GTM deals). Each of those sites takes the organisation's WORDS from here and keeps its own way of
 * comparing, so with nothing saved every one behaves byte for byte as it did. The helpers below that compare (`isWon`, `isLost`, `isClosed`) compare the way `OpportunityRules::same` does
 * (outer spaces and case do not matter); a site that compares another way asks for the words (`wonStage`, `lostStage`, `closedStages`) and compares them itself.
 *
 * ONE LOOKUP PER ORGANISATION PER DAY ASKED, per object: a page, a sweep or an import holds one object and asks it as often as it likes (`app()` gives a new object each time, so nothing is ever
 * stale across requests, and the DEFAULTS are never kept). `forget` empties the memo (a test that saves a new version and asks again).
 */
final class DealOutcomes
{
    public const AREA = 'crm.deal_outcomes';

    /** The stages every organisation has until it saves a version: what the code spelled before this area existed. */
    public const DEFAULT_WON = 'Closed Won';

    public const DEFAULT_LOST = 'Closed Lost';

    /** The most characters a stage may have (`crm_opportunities.sales_stage` is `VARCHAR(100)`). */
    public const MAX_STAGE = 100;

    /** `problem` says this about a stage of more than 100 characters. */
    public const TOO_LONG = 'long';

    /** `problem` says this about a stage with a control character in it. */
    public const BAD_CHARACTERS = 'characters';

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** @var array<string, array{won_stage: string, lost_stage: string}|null> what the policy holds, by organisation and day (null: nothing usable) */
    private array $memo = [];

    /** @var array<int, string> the organisation's own day, kept so a page of rows asks the settings once */
    private array $days = [];

    /** @var array<int, bool> whether the organisation has saved any version at all (asked once per object, before its clock is asked) */
    private array $saved = [];

    /** @var array<int, array{0: string, 1: string}>|null the organisations that follow words of their own, and the words (won, lost) */
    private ?array $custom = null;

    public function __construct(private readonly ?Resolver $resolver = null, private readonly ?PolicyStore $store = null)
    {
    }

    /** @return array{won_stage: string, lost_stage: string, source: string} what applies when nothing has been saved: the two words the code has always used */
    public static function defaults(): array
    {
        return ['won_stage' => self::DEFAULT_WON, 'lost_stage' => self::DEFAULT_LOST, 'source' => self::SOURCE_DEFAULT];
    }

    // ── the small checkers (pure) ──────────────────────────────────────────────────────────────────────────────────────────────

    /** A stage as it is kept: outer spaces gone. A number is read as its digits. Null for anything that is not text. */
    public static function tidy(mixed $v): ?string
    {
        if (is_int($v) || is_float($v)) {
            $v = (string) $v;
        }
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            return null;
        }

        return trim($v);
    }

    /** What is wrong with a tidied stage that is not empty, or null when it can be saved: `TOO_LONG` (over 100 characters) or `BAD_CHARACTERS` (a control character in it). */
    public static function problem(string $stage): ?string
    {
        if (mb_strlen($stage) > self::MAX_STAGE) {
            return self::TOO_LONG;
        }

        return preg_match('/\p{Cc}/u', $stage) === 1 ? self::BAD_CHARACTERS : null;
    }

    /** Two stage names are the same stage (case and surrounding spaces do not matter): the way `OpportunityRules::same` has always compared them. */
    public static function same(?string $a, ?string $b): bool
    {
        return mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));
    }

    /**
     * A stage of a payload as it is kept: the tidied words, `$default` for a missing or empty box, null when the value is not a stage anybody could have chosen (not text, too long, a control
     * character in it).
     */
    public static function word(mixed $v, string $default): ?string
    {
        if ($v === null) {
            return $default;
        }
        $tidy = self::tidy($v);
        if ($tidy === null) {
            return null;
        }
        if ($tidy === '') {
            return $default;
        }

        return self::problem($tidy) === null ? $tidy : null;
    }

    /**
     * What a stored (or clean) payload says, checked once more: `{won_stage, lost_stage}`, or null when it is not a policy anybody could have saved (an extra key, a stage that is not text or is
     * too long, the two stages the same). A missing or empty stage is today's word for it. It does NOT ask whether the stage is in the shared list: a stage that was deactivated since is
     * still the organisation's choice (see the class comment).
     *
     * @param  array<string, mixed>  $payload
     * @return array{won_stage: string, lost_stage: string}|null
     */
    public static function fromPayload(array $payload): ?array
    {
        if (array_diff(array_map('strval', array_keys($payload)), ['won_stage', 'lost_stage']) !== []) {
            return null;
        }

        $won = self::word($payload['won_stage'] ?? null, self::DEFAULT_WON);
        $lost = self::word($payload['lost_stage'] ?? null, self::DEFAULT_LOST);
        if ($won === null || $lost === null || self::same($won, $lost)) {
            return null;
        }

        return ['won_stage' => $won, 'lost_stage' => $lost];
    }

    /**
     * What a clean payload comes to, for the area's sentences and preview. A payload that is not a policy anybody could have saved is the defaults, so a screen can always be drawn.
     *
     * @param  array<string, mixed>  $payload
     * @return array{won_stage: string, lost_stage: string}
     */
    public static function resolved(array $payload): array
    {
        return self::fromPayload($payload) ?? ['won_stage' => self::DEFAULT_WON, 'lost_stage' => self::DEFAULT_LOST];
    }

    // ── the shared list of stages ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The stages of the shared list (`crm_picklist_values`, module `opportunities`, field `sales_stage`) as `{value, label}`, in the order the board shows them: the active ones, or every
     * one when asked. `value` is what a deal stores; `label` is only what people read. A host without the table has no stages.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function stages(bool $activeOnly = true): array
    {
        try {
            $query = DB::table('crm_picklist_values')->where('module', 'opportunities')->where('field_key', 'sales_stage');
            if ($activeOnly) {
                $query->where('status', true);
            }

            return $query->orderBy('sort_order')->orderBy('id')->get(['value', 'label'])
                ->map(static fn ($row): array => ['value' => (string) $row->value, 'label' => trim((string) $row->label) !== '' ? (string) $row->label : (string) $row->value])->all();
        } catch (QueryException $e) {
            if (! self::isMissingTable($e)) {
                throw $e;
            }

            return [];
        }
    }

    /** The words people read for a stage of the shared list (active or not), or the stage itself when the list does not hold it. */
    public static function labelOf(string $stage): string
    {
        foreach (self::stages(false) as $row) {
            if ($row['value'] === $stage) {
                return $row['label'];
            }
        }

        return $stage;
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The two stages that apply to an organisation on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * What was stored is re-checked on the way out: a version that was hand-edited into something impossible (the same stage twice, a stage that is not text) is not a policy anybody chose,
     * so the DEFAULTS apply to both words (they are one policy), and a bad row can never stop a deal from being won or lost.
     *
     * @return array{won_stage: string, lost_stage: string, source: string}  `source` is `organisation`, or `default` when no version applies
     */
    public function for(int $tenant, ?string $onDate = null): array
    {
        if ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate) !== 1) {
            throw new InvalidArgumentException('"' . $onDate . '" is not a date written as year-month-day.');
        }
        if ($tenant <= 0 || ! $this->hasSaved($tenant)) {
            return self::defaults();
        }

        $stored = $this->stored($tenant, $onDate ?? ($this->days[$tenant] ??= TenantClock::today($tenant)));
        if ($stored === null) {
            return self::defaults();
        }

        return $stored + ['source' => Scope::ORGANISATION];
    }

    /** The stage that means a deal was won, for this organisation: `Closed Won` until it saves another. */
    public function wonStage(int $tenant): string
    {
        return $this->for($tenant)['won_stage'];
    }

    /** The stage that means a deal was lost, for this organisation: `Closed Lost` until it saves another. */
    public function lostStage(int $tenant): string
    {
        return $this->for($tenant)['lost_stage'];
    }

    /**
     * The two words, won first and lost second, for the sites that list them (an SQL `NOT IN`, a `LIKE`, a filter): `['Closed Won', 'Closed Lost']` until the organisation saves its own.
     *
     * @return list<string>
     */
    public function closedStages(int $tenant): array
    {
        $own = $this->for($tenant);

        return [$own['won_stage'], $own['lost_stage']];
    }

    /** Whether this stage is the organisation's won stage (case and outer spaces do not matter). */
    public function isWon(int $tenant, ?string $stage): bool
    {
        return self::same($stage, $this->wonStage($tenant));
    }

    /** Whether this stage is the organisation's lost stage (case and outer spaces do not matter). */
    public function isLost(int $tenant, ?string $stage): bool
    {
        return self::same($stage, $this->lostStage($tenant));
    }

    /** Whether this stage is won or lost for the organisation (case and outer spaces do not matter); every other stage, and no stage at all, is open. */
    public function isClosed(int $tenant, ?string $stage): bool
    {
        return $this->isWon($tenant, $stage) || $this->isLost($tenant, $stage);
    }

    /** Whether the organisation follows words that are not today's: it has saved a version and a stage of it is not `Closed Won` / `Closed Lost`. */
    public function isCustom(int $tenant): bool
    {
        $own = $this->for($tenant);

        return $own['source'] === Scope::ORGANISATION && ($own['won_stage'] !== self::DEFAULT_WON || $own['lost_stage'] !== self::DEFAULT_LOST);
    }

    /**
     * The organisations that follow words that are not today's, with the words (won, lost), for a pass that runs for every organisation at once. Empty while nobody has saved any, which is
     * the case in which every site must look exactly as it did. One question to the policy table, and one per organisation that is in it.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function customWords(): array
    {
        if ($this->custom !== null) {
            return $this->custom;
        }

        $words = [];
        try {
            foreach (($this->store ?? app(PolicyStore::class))->organisationsWith(self::AREA) as $tenant) {
                $own = $this->for($tenant);
                if ($own['source'] === Scope::ORGANISATION && ($own['won_stage'] !== self::DEFAULT_WON || $own['lost_stage'] !== self::DEFAULT_LOST)) {
                    $words[$tenant] = [$own['won_stage'], $own['lost_stage']];
                }
            }
        } catch (QueryException $e) {
            // A host that has not made the policy table yet has no policy: nobody follows words of their own.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $words = [];
        }

        return $this->custom = $words;
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
        $this->days = [];
        $this->saved = [];
        $this->custom = null;
    }

    // ── the open deals, for the sites that ask the database ───────────────────────────────────────────────────────────────────

    /**
     * Adds "the stage is not the won one and not the lost one" (a deal with no stage is open) to a query over the opportunities, in the shape the sites have always used:
     * `(sales_stage IS NULL OR sales_stage NOT IN (won, lost))`.
     *
     * With an organisation the list is that organisation's words. With none (a pass over every organisation at once) every row follows ITS organisation's words: the organisations that follow
     * words of their own each get their own branch, and every other organisation keeps the one list the query has always had. While nobody has saved words the query is the old one, character
     * for character.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     */
    public function whereOpen($query, ?int $tenant = null, string $stage = 'sales_stage', string $tenantColumn = 'sub_institute_id'): void
    {
        $open = static fn (array $closed) => static function ($q) use ($stage, $closed): void {
            $q->whereNull($stage)->orWhereNotIn($stage, $closed);
        };

        if ($tenant !== null) {
            $query->where($open($this->closedStages($tenant)));

            return;
        }

        $custom = $this->customWords();
        if ($custom === []) {
            $query->where($open([self::DEFAULT_WON, self::DEFAULT_LOST]));

            return;
        }

        $query->where(function ($q) use ($custom, $open, $tenantColumn): void {
            $q->where(function ($others) use ($custom, $open, $tenantColumn): void {
                $others->whereNotIn($tenantColumn, array_keys($custom))->where($open([self::DEFAULT_WON, self::DEFAULT_LOST]));
            });
            foreach ($custom as $id => $words) {
                $q->orWhere(function ($own) use ($id, $words, $open, $tenantColumn): void {
                    $own->where($tenantColumn, $id)->where($open($words));
                });
            }
        });
    }

    /**
     * The same question as raw SQL, for the one place that keeps it as text in a registry (`config/task_link_sources.php`, the record type `opportunity`): `$configSql` is that registry's own
     * string, which stays the answer for every organisation that follows today's words. With an organisation that follows its own, the list of the two stages is its words; with none (a
     * pass over every organisation at once) the rows of each organisation that follows its own words are judged by those words and every other row by `$configSql`.
     *
     * The words are quoted by the database driver, so a stage with an apostrophe in it cannot break the statement.
     */
    public function openSql(string $configSql, ?int $tenant = null, string $table = 'crm_opportunities', string $tenantColumn = 'sub_institute_id', string $stage = 'sales_stage'): string
    {
        $own = fn (array $words): string => "{$stage} IS NULL OR {$stage} NOT IN (" . implode(', ', array_map(fn (string $word): string => $this->quote($word), $words)) . ')';

        if ($tenant !== null) {
            return $this->isCustom($tenant) ? $own($this->closedStages($tenant)) : $configSql;
        }

        $custom = $this->customWords();
        if ($custom === []) {
            return $configSql;
        }

        $column = "{$table}.{$tenantColumn}";
        $branches = ['(' . $column . ' NOT IN (' . implode(', ', array_map('intval', array_keys($custom))) . ') AND (' . $configSql . '))'];
        foreach ($custom as $id => $words) {
            $branches[] = '(' . $column . ' = ' . (int) $id . ' AND (' . $own($words) . '))';
        }

        return '(' . implode(' OR ', $branches) . ')';
    }

    /**
     * The "open" rule of one record type of the task mirror's registry (`config/task_link_sources.php`), as SQL, for one organisation (or every organisation when `$tenant` is null). Every type keeps
     * the registry's own text; the record type `opportunity` is the only one that names the two stages, and for it the registry's text stays the answer for every organisation that follows today's
     * words (`openSql`). Both readers of that text (`CrmAssignmentMirror`, `ReconcileTaskLinks`) ask here, so the mirror and its reconcile report can never disagree.
     *
     * @param  array<string, mixed>  $entry  the registry's entry for the type (`open`, `table`, and `tenant` when the tenant column is not `sub_institute_id`)
     */
    public function taskLinkOpenSql(string $type, array $entry, ?int $tenant = null): string
    {
        $sql = (string) ($entry['open'] ?? '');
        if ($type !== 'opportunity' || $sql === '') {
            return $sql;
        }

        return $this->openSql($sql, $tenant, (string) ($entry['table'] ?? 'crm_opportunities'), (string) ($entry['tenant'] ?? 'sub_institute_id'));
    }

    // ── the bridge between the CRM stage list and the GTM deal stages ─────────────────────────────────────────────────────────

    /**
     * The GTM deal stage of a CRM stage, for this organisation. GTM deals have a FIXED list (discovery, qualification, proposal, negotiation, won, lost) that is nobody's to rename, so the
     * bridge is the one place the two meet, and WON and LOST are the only pair that has to survive the round trip: the organisation's won stage is `won`, its lost stage is `lost`, and every
     * other stage is translated exactly as `OpportunityGtmSyncBridge::mapSalesStageToGtmStage` has always done (a part of the word: "negotiat", "proposal", "quote", "qualif").
     *
     * One difference for an organisation that chose its own stages (`isCustom`): the old rule also read the PARTS "won" and "lost" of any name, which is how the standard `Closed Won` and `Closed
     * Lost` were found. The shared list still holds those two stages for everybody, so for such an organisation they are ordinary stages, and a deal in one of them is NOT won or lost in the GTM
     * deals either: what is left of the name once those two parts are taken out is translated. An organisation that chose nothing is exactly as before (the parts still count).
     */
    public function gtmStageOf(int $tenant, ?string $crmStage): string
    {
        if ($this->isWon($tenant, $crmStage)) {
            return 'won';
        }
        if ($this->isLost($tenant, $crmStage)) {
            return 'lost';
        }

        $mapped = OpportunityGtmSyncBridge::mapSalesStageToGtmStage($crmStage);
        if (($mapped === 'won' || $mapped === 'lost') && $this->isCustom($tenant)) {
            return OpportunityGtmSyncBridge::mapSalesStageToGtmStage(preg_replace('/won|lost/i', '', (string) $crmStage) ?? '');
        }

        return $mapped;
    }

    /**
     * The CRM stage of a GTM deal stage, for this organisation: `won` is its won stage, `lost` is its lost stage, and every other GTM stage is what
     * `OpportunityGtmSyncBridge::mapGtmStageToSalesStage` has always said (the old word `Proposal/Price Quote` included).
     */
    public function crmStageOf(int $tenant, string $gtmStage): string
    {
        return match ($gtmStage) {
            'won' => $this->wonStage($tenant),
            'lost' => $this->lostStage($tenant),
            default => OpportunityGtmSyncBridge::mapGtmStageToSalesStage($gtmStage),
        };
    }

    // ── inside ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Whether the organisation has saved ANY version of this area, in one small question that needs no clock: most organisations never open this screen, and a page full of deals should not
     * cost them a lookup of their timezone and one of their policy for an answer that is always the two standard words. A host that has not made the policy table yet has nothing saved.
     */
    private function hasSaved(int $tenant): bool
    {
        if (array_key_exists($tenant, $this->saved)) {
            return $this->saved[$tenant];
        }

        try {
            $latest = ($this->store ?? app(PolicyStore::class))->latest($tenant, self::AREA, Scope::ORGANISATION, '');
        } catch (QueryException $e) {
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $latest = null;
        }

        return $this->saved[$tenant] = $latest !== null;
    }

    /** @return array{won_stage: string, lost_stage: string}|null what the policy in force holds, or null when nothing is saved or what is saved is not usable */
    private function stored(int $tenant, string $day): ?array
    {
        $key = $tenant . '|' . $day;
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        try {
            $version = ($this->resolver ?? app(Resolver::class))->organisationDefault($tenant, self::AREA, $day);
            $answer = $version === null ? null : self::fromPayload($version->payload ?? []);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = null;
        }

        return $this->memo[$key] = $answer;
    }

    private function quote(string $word): string
    {
        return (string) DB::getPdo()->quote($word);
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
