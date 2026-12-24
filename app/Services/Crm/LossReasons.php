<?php

namespace App\Services\Crm;

use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Loss reasons (`crm.loss_reasons`): the reasons an organisation's people may give when a deal is lost, and whether choosing one is required.
 *
 * The owner's answer of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D27): the organisation keeps its OWN list of reasons and a switch "a reason is required" (a deal cannot be marked Lost
 * without one from the list). Until an organisation saves a version the answer is the DEFAULTS, which are exactly what the code did before this area existed: the installation's seven
 * reasons and its switch (`config/crm_sales.php`, read AT CALL TIME through `OpportunityRules`, the one class that parses those two keys, so a test or an operator that changes them is
 * obeyed at once and an organisation that never saved sees nothing change). A host that has not made the policy table yet gives the same answer (a missing table is recognised, any other
 * database error is not hidden), so a deal is never refused because Master Setup is not there. Not per department: the organisation has one list.
 *
 * What a version stores, and the codes: `{reasons: [{code, label}, ...], required}`. A reason's CODE is what a deal stores (`crm_opportunities.loss_reason_code`, 30 characters); the label
 * is only what people read, so it can be reworded at any time without touching a deal. The server makes the code (`codeFor`: a lower-case slug of the label, a short numeric suffix on a
 * clash) and never changes one that exists. A deal that holds a code which is no longer in the list still reads, as its own code (`OpportunityRules::lossReason`), and is never hidden.
 * A list that is empty or missing means the standard seven (never "no reasons"): saving only the switch keeps the standard list.
 *
 * ONE LOOKUP PER ORGANISATION PER DAY ASKED, per object: a page of opportunities asks once, however many rows it draws (`app()` gives a new object each time, so nothing is ever stale
 * across requests, and the DEFAULTS are never kept: they are read from the config on every question). `forget` empties the memo (a test that saves a new version and asks again).
 */
final class LossReasons
{
    public const AREA = 'crm.loss_reasons';

    /** The most reasons an organisation may list, and the most characters a reason's words may have. */
    public const MAX_REASONS = 20;

    public const MAX_LABEL = 60;

    /** A code is at most 30 characters (the column is `VARCHAR(30)`). */
    public const MAX_CODE = 30;

    /** The code a reason gets when its words have no letter or digit the code can be spelled with (a label in Gujarati, say): `reason`, `reason_2`, ... */
    public const FALLBACK_CODE = 'reason';

    /** `problem` says this about words over 60 characters. */
    public const TOO_LONG = 'long';

    /** `problem` says this about words with a `<` or `>` in them, or a control character. */
    public const BAD_CHARACTERS = 'characters';

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** @var array<string, array{reasons: list<array{code: string, label: string}>, required: bool}|null> what the policy holds, by organisation and day (null: nothing usable) */
    private array $memo = [];

    /** @var array<int, string> the organisation's own day, kept so a page of rows asks the settings once */
    private array $days = [];

    public function __construct(private readonly ?Resolver $resolver = null, private readonly ?PolicyStore $store = null)
    {
    }

    // ── what applies when nothing has been saved (read at call time) ─────────────────────────────────────────────────────────────

    /**
     * The installation's own seven reasons, in the config's order: what every organisation has until it saves a list of its own, and what an empty list means.
     *
     * @return list<array{code: string, label: string}>
     */
    public static function standard(): array
    {
        $list = [];
        foreach (OpportunityRules::lossReasons() as $code => $label) {
            $list[] = ['code' => (string) $code, 'label' => (string) $label];
        }

        return $list;
    }

    /** @return array{reasons: list<array{code: string, label: string}>, required: bool, source: string} what applies when nothing has been saved: the config, as it stands now */
    public static function defaults(): array
    {
        return ['reasons' => self::standard(), 'required' => OpportunityRules::lossReasonRequired(), 'source' => self::SOURCE_DEFAULT];
    }

    // ── the small checkers (pure) ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The words as they are kept: outer spaces gone and every run of spaces (tabs and line breaks too) one space. A number is read as its digits. Null for anything that is not text.
     */
    public static function tidy(mixed $v): ?string
    {
        if (is_int($v) || is_float($v)) {
            $v = (string) $v;
        }
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            return null;
        }

        return trim((string) preg_replace('/\s+/u', ' ', $v));
    }

    /** What is wrong with tidied words that are not empty, or null when they can be saved: `TOO_LONG` (over 60 characters) or `BAD_CHARACTERS` (a `<` or `>`, or a control character). */
    public static function problem(string $label): ?string
    {
        if (mb_strlen($label) > self::MAX_LABEL) {
            return self::TOO_LONG;
        }

        return preg_match('/[<>\p{Cc}]/u', $label) === 1 ? self::BAD_CHARACTERS : null;
    }

    /** A yes or no from what a person or a client sent (`true`, `1`, "yes", "off" ...), or null when it is neither. */
    public static function flag(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v) && ($v === 0 || $v === 1)) {
            return $v === 1;
        }
        if (is_string($v)) {
            return match (strtolower(trim($v))) {
                '1', 'true', 'yes', 'on' => true,
                '0', 'false', 'no', 'off' => false,
                default => null,
            };
        }

        return null;
    }

    /**
     * A lower-case slug of some words, made of letters, digits and underscores, at most 30 characters: accents are folded ("Café" is `cafe`), every run of anything else is one underscore,
     * and the underscores at either end are dropped. Empty when the words have no letter or digit that can be spelled in a to z and 0 to 9. A slug that is only digits is not given here
     * (see `codeFor`).
     */
    public static function slug(string $label): string
    {
        $slug = trim(strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', Str::ascii($label))), '_');

        return strlen($slug) > self::MAX_CODE ? rtrim(substr($slug, 0, self::MAX_CODE), '_') : $slug;
    }

    /**
     * The code a NEW reason is given: the slug of its words, different from every code in `$taken`; a clash gets a short numeric suffix (`price_too_high`, `price_too_high_2`, ...), the
     * words cut so the whole stays within 30 characters. Words with letters or digits in a script that has no a-to-z form get `reason`, `reason_2`, ...; a slug that is only digits gets
     * `reason_` in front (a code is never a bare number). Null when the words have no letter and no digit at all ("???"): there is nothing to name the reason by.
     *
     * @param  list<string>  $taken  the codes already in the list
     */
    public static function codeFor(string $label, array $taken): ?string
    {
        $base = self::slug($label);
        if ($base === '') {
            if (preg_match('/[\p{L}\p{N}]/u', $label) !== 1) {
                return null;
            }
            $base = self::FALLBACK_CODE;
        }
        if (ctype_digit($base)) {
            $base = rtrim(substr(self::FALLBACK_CODE . '_' . $base, 0, self::MAX_CODE), '_');
        }

        $code = $base;
        for ($n = 2; in_array($code, $taken, true); $n++) {
            $suffix = '_' . $n;
            $code = rtrim(substr($base, 0, self::MAX_CODE - strlen($suffix)), '_') . $suffix;
        }

        return $code;
    }

    /**
     * What a stored (or clean) payload says, checked once more: `{reasons, required}`, or null when it is not a policy anybody could have saved (an extra key, a switch that is not a yes or
     * no, a list of more than 20, a reason with no code, words that are not tidy or are too long, the same code or the same words twice). An empty list is allowed: it means the standard seven.
     *
     * @param  array<string, mixed>  $payload
     * @return array{reasons: list<array{code: string, label: string}>, required: bool}|null
     */
    public static function fromPayload(array $payload): ?array
    {
        if (array_diff(array_keys($payload), ['reasons', 'required']) !== []) {
            return null;
        }

        $required = $payload['required'] ?? false;
        $given = $payload['reasons'] ?? [];
        if (! is_bool($required) || ! is_array($given) || ! array_is_list($given) || count($given) > self::MAX_REASONS) {
            return null;
        }

        $reasons = [];
        $codes = [];
        $words = [];
        foreach ($given as $entry) {
            if (! is_array($entry) || array_diff(array_keys($entry), ['code', 'label']) !== []) {
                return null;
            }
            $code = $entry['code'] ?? null;
            $label = $entry['label'] ?? null;
            if (! is_string($code) || $code === '' || strlen($code) > self::MAX_CODE || trim($code) !== $code) {
                return null;
            }
            if (! is_string($label) || $label === '' || self::tidy($label) !== $label || self::problem($label) !== null) {
                return null;
            }
            $lower = mb_strtolower($label);
            if (isset($codes[$code]) || isset($words[$lower])) {
                return null;
            }
            $codes[$code] = true;
            $words[$lower] = true;
            $reasons[] = ['code' => $code, 'label' => $label];
        }

        return ['reasons' => $reasons, 'required' => $required];
    }

    /**
     * What a clean payload comes to, for the area's sentences and preview: the reasons people will see (the standard seven for an empty list) and the switch. A payload that is not a policy
     * anybody could have saved is the defaults, so a screen can always be drawn.
     *
     * @param  array<string, mixed>  $payload
     * @return array{reasons: list<array{code: string, label: string}>, required: bool}
     */
    public static function resolved(array $payload): array
    {
        $own = self::fromPayload($payload);
        if ($own === null) {
            $defaults = self::defaults();

            return ['reasons' => $defaults['reasons'], 'required' => $defaults['required']];
        }

        return ['reasons' => $own['reasons'] === [] ? self::standard() : $own['reasons'], 'required' => $own['required']];
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The reasons and the switch that apply to an organisation on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * What was stored is re-checked on the way out: a version that was hand-edited into something impossible is not a policy anybody chose, so the DEFAULTS apply to both the list and the
     * switch (they are one policy), and a bad row can never stop a deal from being marked Lost or empty the list.
     *
     * @return array{reasons: list<array{code: string, label: string}>, required: bool, source: string}  `source` is `organisation`, or `default` when no version applies
     */
    public function for(int $tenant, ?string $onDate = null): array
    {
        if ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate) !== 1) {
            throw new InvalidArgumentException('"' . $onDate . '" is not a date written as year-month-day.');
        }
        if ($tenant <= 0) {
            return self::defaults();
        }

        $stored = $this->stored($tenant, $onDate ?? ($this->days[$tenant] ??= TenantClock::today($tenant)));
        if ($stored === null) {
            return self::defaults();
        }

        return ['reasons' => $stored['reasons'] === [] ? self::standard() : $stored['reasons'], 'required' => $stored['required'], 'source' => Scope::ORGANISATION];
    }

    /** @return list<array{code: string, label: string}> the reasons a lost deal of this organisation may carry, in the order people see them */
    public function reasons(int $tenant): array
    {
        return $this->for($tenant)['reasons'];
    }

    /** Whether a deal of this organisation cannot be marked Lost without one of the reasons. */
    public function required(int $tenant): bool
    {
        return $this->for($tenant)['required'];
    }

    /** The words of a code in this organisation's list, or null when the code is not in it (the caller shows the code itself: a deal is never shown without its reason). */
    public function labelOf(int $tenant, ?string $code): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }

        foreach ($this->reasons($tenant) as $reason) {
            if ($reason['code'] === $code) {
                return $reason['label'];
            }
        }

        return null;
    }

    /** Whether a code is in this organisation's list today. */
    public function has(int $tenant, ?string $code): bool
    {
        return $this->labelOf($tenant, $code) !== null;
    }

    /**
     * Every code this organisation may keep when it saves a list: the standard seven, and every code any version it ever saved has held (so a version that is scheduled, and a past one
     * brought back with "Use this again", keep the codes their deals already carry). A code that is in none of these cannot be invented by a client: the server makes the codes.
     *
     * @return list<string>
     */
    public function knownCodes(int $tenant): array
    {
        $codes = array_column(self::standard(), 'code');
        if ($tenant <= 0) {
            return $codes;
        }

        try {
            foreach (($this->store ?? app(PolicyStore::class))->history($tenant, self::AREA, Scope::ORGANISATION, '', 200) as $version) {
                foreach ((array) ($version->payload['reasons'] ?? []) as $entry) {
                    $code = is_array($entry) ? ($entry['code'] ?? null) : null;
                    if (is_string($code) && $code !== '') {
                        $codes[] = $code;
                    }
                }
            }
        } catch (QueryException $e) {
            // A host that has not made the policy table yet has no history: only the standard codes are known. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
        }

        return array_values(array_unique($codes));
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
        $this->days = [];
    }

    /** @return array{reasons: list<array{code: string, label: string}>, required: bool}|null what the policy in force holds, or null when nothing is saved or what is saved is not usable */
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

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
