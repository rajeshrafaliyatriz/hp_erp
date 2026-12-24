<?php

namespace App\Services\Talent;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Hiring stages (`talent.hiring_stages`): which of seven fixed stages a stored application status belongs to, and what an organisation calls each stage.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D21): ONE standard list for every organisation, Applied, Screened, Assessment, Interview, Offer, Hired and Rejected. The
 * stages, what they mean and their order are FIXED; an organisation may rename the WORDS. Until now four lists read an application's status four ways (the Recruitment board, the drop-off
 * analytics, the dashboards' funnels and the interview-schedule pipeline) and a fifth, coarser one is what a candidate sees. Everything that turns a status into a stage, or a stage into a
 * word, asks HERE, so the board, the reports and the dashboards can never disagree:
 *   - the MEANING (pure, nothing is looked up): `STATUS_STAGE`, `stageOf`, `statusesOf` and `STAGE_MOVE_STATUS`;
 *   - the WORDS (one lookup through the Master Setup `Resolver`): `labels`, `labelOf`, `saved` and `stages`.
 *
 * NOTHING STORED CHANGES. `talent_job_applications.status` keeps the nine values of `talent_jobapplicationcontroller::STATUSES` (a validator, not a vocabulary), and a card dropped on a
 * stage writes the same value it always wrote (`STAGE_MOVE_STATUS`, which is the Recruitment screen's `statusByStage`). `Completed` reads as Hired, as the board has always shown it.
 *
 * Until an organisation saves a word the answer is the DEFAULTS, the owner's seven words. The candidate's own tracking page is coarser (five stages) and keeps its present words until the
 * organisation has saved one for that stage, which is why `saved` (only what the organisation chose) is a different question from `labels` (everything, defaults filled in). A host that has
 * not made the policy table yet gives the defaults too (a missing table is recognised, any other database error is not hidden), so a board is never refused because Master Setup is not
 * there. Not per department: the organisation has one set of words.
 *
 * ONE LOOKUP PER ORGANISATION PER REQUEST. A dashboard that words four funnel steps would otherwise ask four times; the answer is kept for the life of this object, which the container
 * makes one per request (`MasterSetupServiceProvider`, scoped). `forget` empties it (a test that saves a new version and asks again).
 */
final class HiringStages
{
    public const AREA = 'talent.hiring_stages';

    /** The seven stages, in the fixed order. The keys never change; only the words do. */
    public const STAGES = ['applied', 'screened', 'assessment', 'interview', 'offer', 'hired', 'rejected'];

    /** What every stage is called until an organisation says otherwise: the owner's seven words. */
    public const DEFAULT_LABELS = [
        'applied' => 'Applied',
        'screened' => 'Screened',
        'assessment' => 'Assessment',
        'interview' => 'Interview',
        'offer' => 'Offer',
        'hired' => 'Hired',
        'rejected' => 'Rejected',
    ];

    /**
     * Every STORED status and the stage it belongs to, in the order of `talent_jobapplicationcontroller::STATUSES` (a test pins that the two lists hold the same nine values). This is
     * exactly how the Recruitment board has always placed a card (`candidateStage`), so the board does not move: Under Review and Shortlisted are Screened, Interview Scheduled is
     * Interview, Offered is Offer, and Completed is Hired.
     */
    public const STATUS_STAGE = [
        'Pending Review' => 'applied',
        'Under Review' => 'screened',
        'Shortlisted' => 'screened',
        'Assessment' => 'assessment',
        'Interview Scheduled' => 'interview',
        'Offered' => 'offer',
        'Hired' => 'hired',
        'Rejected' => 'rejected',
        'Completed' => 'hired',
    ];

    /** The status a MOVE onto a stage writes (the Recruitment screen's `statusByStage`, unchanged): one of the nine, the one that stage is placed by. */
    public const STAGE_MOVE_STATUS = [
        'applied' => 'Pending Review',
        'screened' => 'Shortlisted',
        'assessment' => 'Assessment',
        'interview' => 'Interview Scheduled',
        'offer' => 'Offered',
        'hired' => 'Hired',
        'rejected' => 'Rejected',
    ];

    /** The longest word a stage may be called. */
    public const MAX_LENGTH = 30;

    /** `problem` says this about a word of more than `MAX_LENGTH` characters. */
    public const TOO_LONG = 'long';

    /** `problem` says this about a word with a `<` or `>` in it, or a control character. */
    public const BAD_CHARACTERS = 'characters';

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** @var array<int, array{labels: array<string, string>, source: string}> the answers already given, by organisation */
    private array $memo = [];

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{labels: array<string, string>, source: string} what applies when nothing has been saved: no word of the organisation's own */
    public static function defaults(): array
    {
        return ['labels' => [], 'source' => self::SOURCE_DEFAULT];
    }

    // ── the meaning (pure) ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The stage a stored status is in. Capitals and outer spaces do not matter (the database compares them that way too), and a value the list does not know, a blank included, is read as the
     * board has always read it: Applied, or Screened when the screening is done. `$screeningCompleted` is the board's own flag (an application whose screening result is complete is Screened
     * even while it still reads Pending Review); nothing but the board's card has it, so every report and dashboard leaves it false.
     */
    public static function stageOf(?string $status, bool $screeningCompleted = false): string
    {
        $needle = trim((string) $status);
        foreach (self::STATUS_STAGE as $known => $stage) {
            if (strcasecmp($known, $needle) === 0) {
                return $stage === 'applied' && $screeningCompleted ? 'screened' : $stage;
            }
        }

        return $screeningCompleted ? 'screened' : 'applied';
    }

    /**
     * Every stored status that reads as a stage, spelled as stored, in the order of the legal list (Hired is `['Hired', 'Completed']`). What a report or a funnel puts in its `whereIn`.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException for a key that is not one of the seven stages
     */
    public static function statusesOf(string $stage): array
    {
        self::assertStage($stage);

        return array_keys(array_filter(self::STATUS_STAGE, static fn (string $of): bool => $of === $stage));
    }

    // ── the words, as a person types them ────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A box's text with its spaces tidied: outer spaces gone, and any run of spaces, tabs or line breaks one space. A number is read as its digits. Null when it is not text at all (a list, a
     * bool, nothing, or bytes that are not valid text); an empty string is an EMPTY BOX, which is not a mistake (the stage keeps its standard word).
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

    /** What is wrong with a tidied word that is not empty, or null when it can be saved: `TOO_LONG` (over 30 characters) or `BAD_CHARACTERS` (a `<` or `>`, or a control character). */
    public static function problem(string $word): ?string
    {
        if (mb_strlen($word) > self::MAX_LENGTH) {
            return self::TOO_LONG;
        }

        return preg_match('/[<>\p{Cc}]/u', $word) === 1 ? self::BAD_CHARACTERS : null;
    }

    /** A word as it is saved: tidied, 1 to 30 characters, no `<` or `>`. Null for an empty box and for anything that cannot be saved. */
    public static function word(mixed $v): ?string
    {
        $tidy = self::tidy($v);

        return $tidy === null || $tidy === '' || self::problem($tidy) !== null ? null : $tidy;
    }

    /**
     * The stages that share a word with another stage (capitals do not matter), in the fixed order. Two stages with one word could not be told apart on any screen or report.
     *
     * @param  array<string, string>  $words  stage => the word it has (every stage that is to be compared)
     * @return list<string>
     */
    public static function shared(array $words): array
    {
        $byWord = [];
        foreach ($words as $stage => $word) {
            $byWord[mb_strtolower($word)][] = $stage;
        }

        $shared = [];
        foreach ($byWord as $stages) {
            if (count($stages) > 1) {
                array_push($shared, ...$stages);
            }
        }

        return array_values(array_intersect(self::STAGES, $shared));
    }

    /**
     * `labels` as stored (stage => word), cleaned: each of the seven stages' own word, tidied. A stage that is not one, a word that cannot be saved and an empty one are left out (that stage
     * keeps its standard word). When two stages would then share a word the whole set is not a naming anybody chose, so none of it is used. In the fixed order. The area uses it to say what a
     * stored payload means; `for` to decide what of it can be trusted.
     *
     * @return array<string, string>
     */
    public static function cleanLabels(mixed $labels): array
    {
        if (! is_array($labels)) {
            return [];
        }

        $clean = [];
        foreach (self::STAGES as $stage) {
            $word = self::word($labels[$stage] ?? null);
            if ($word !== null) {
                $clean[$stage] = $word;
            }
        }

        return self::shared(array_replace(self::DEFAULT_LABELS, $clean)) === [] ? $clean : [];
    }

    // ── the words, as an organisation has saved them ─────────────────────────────────────────────────────────────────────────────

    /**
     * The words an organisation has saved, on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * They are re-checked on the way out: a stored version that was hand-edited into something impossible (a word of 40 characters, a `<`, two stages with one word) is not a naming anybody
     * chose, so the stage keeps its standard word (or, when two stages would share one, all of them do), and a bad row can never stop a board from being drawn.
     *
     * @return array{labels: array<string, string>, source: string}  `labels` holds ONLY the stages the organisation named, in the fixed order; `source` is `organisation`, or `default` when no version applies
     */
    public function for(int $tenant, ?string $onDate = null): array
    {
        if ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate) !== 1) {
            throw new InvalidArgumentException('"' . $onDate . '" is not a date written as year-month-day.');
        }
        if ($tenant <= 0) {
            return self::defaults();
        }
        if ($onDate === null && isset($this->memo[$tenant])) {
            return $this->memo[$tenant];
        }

        try {
            $resolver = $this->resolver ?? app(Resolver::class);
            $version = $resolver->organisationDefault($tenant, self::AREA, $onDate ?? TenantClock::today($tenant));
            $answer = $version === null ? self::defaults() : ['labels' => self::cleanLabels($version->payload['labels'] ?? null), 'source' => Scope::ORGANISATION];
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (! self::isMissingTable($e)) {
                throw $e;
            }
            $answer = self::defaults();
        }

        if ($onDate === null) {
            $this->memo[$tenant] = $answer;
        }

        return $answer;
    }

    /**
     * What every stage is called in this organisation: its own word where it saved one, the standard word everywhere else. All seven, in the fixed order.
     *
     * @return array<string, string> stage => word
     */
    public function labels(int $tenant): array
    {
        return array_replace(self::DEFAULT_LABELS, $this->for($tenant)['labels']);
    }

    /**
     * Only the words the organisation chose (stage => word). The candidate's tracking page asks this: a stage the organisation never named keeps the candidate page's own word.
     *
     * @return array<string, string>
     */
    public function saved(int $tenant): array
    {
        return $this->for($tenant)['labels'];
    }

    /** What one stage is called in this organisation. @throws InvalidArgumentException for a key that is not one of the seven stages */
    public function labelOf(int $tenant, string $stage): string
    {
        self::assertStage($stage);

        return $this->labels($tenant)[$stage];
    }

    /**
     * The seven stages as a screen needs them: the key, the organisation's word and the standard one, the stored statuses that read as this stage and the one a move onto it writes. The
     * Recruitment board (`GET /api/talent/hiring-stages`) and the application list (`options.stages`) hand out exactly this.
     *
     * @return list<array{key: string, label: string, default_label: string, statuses: list<string>, move_status: string}>
     */
    public function stages(int $tenant): array
    {
        $labels = $this->labels($tenant);

        return array_map(static fn (string $stage): array => [
            'key' => $stage,
            'label' => $labels[$stage],
            'default_label' => self::DEFAULT_LABELS[$stage],
            'statuses' => self::statusesOf($stage),
            'move_status' => self::STAGE_MOVE_STATUS[$stage],
        ], self::STAGES);
    }

    /** Forget every answer already given (the next question goes to the policy again). */
    public function forget(): void
    {
        $this->memo = [];
    }

    private static function assertStage(string $stage): void
    {
        if (! in_array($stage, self::STAGES, true)) {
            throw new InvalidArgumentException('"' . $stage . '" is not a hiring stage.');
        }
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
