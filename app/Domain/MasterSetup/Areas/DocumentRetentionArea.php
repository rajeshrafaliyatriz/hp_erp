<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Documents\DocumentFolderController;
use App\Http\Controllers\Documents\DocumentLibraryController;
use App\Http\Controllers\Documents\DocumentStarController;
use App\Http\Controllers\Documents\MyDepartmentDocumentsController;
use App\Services\Documents\DocumentRetention;
use App\Services\Documents\Search\DocumentSearchService;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Documents > Keeping time of documents: how many days a document is kept before it is MARKED for a person to look at.
 *
 * The owner's answer of 24 Dec 2026 (`02-DECISIONS-GUJARATI.md` D23): the organisation writes the days, there is NO automatic delete and nobody is told; when the time is over the document
 * shows a note on the screen and a person decides. The safe-side details (all of them reversible, put to the owner again in the report): one number for the whole organisation (every
 * kind of document); an empty box is "no keeping time" and then every answer is today's; counted from the day the document was added to the library (never `document_date`); only a
 * document a person put in the library themselves is marked (a row another feature indexed, and a document in the trash, never is). `documents:purge-trash` and its 30 days are another
 * thing and are not touched.
 *
 * Not an area with an on / off (`liveState` stays null) and not per department: a saved version applies from its effective day to the whole organisation, and before any version there is
 * no keeping time, which is exactly what the library did before. A version with the box empty is stored as no number at all (a "no" is never stored as a value), so the same
 * "nothing set" reads the same whether the organisation never opened this screen or opened it and cleared it.
 *
 * One setting, with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one asks `DocumentRetention`, which the preview below also uses, so what
 * the screen shows is what the library does:
 *   - `keep_days`: the lookup itself and the two words every row of the library carries (`retention_due_on`, `retention_over`) on every list and detail that returns a document the
 *     person put in the library (`DocumentLibraryController`: my documents, an employee's documents, one document, recently opened, search; the department list and its folders;
 *     starred; the folder browser), and the search filter `retention=over` (`DocumentSearchService`).
 */
final class DocumentRetentionArea extends Area
{
    public const KEY = DocumentRetention::AREA;

    public function key(): string
    {
        return self::KEY;
    }

    /** A new module word: the central Master Setup page groups it as "Documents". */
    public function module(): string
    {
        return 'documents';
    }

    public function title(): string
    {
        return 'Keeping time of documents';
    }

    public function purpose(): string
    {
        return 'How many days a document is kept before it is marked for a person to look at. Nothing is deleted and nobody is told.';
    }

    /** One number for the whole organisation. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        $library = DocumentLibraryController::class;

        return [
            new SettingDef(
                'keep_days', 'Mark a document for review this many days after it was added', 'whole',
                [
                    DocumentRetention::class . '::keepDaysFor',
                    DocumentRetention::class . '::marked',
                    DocumentRetention::class . '::overBeforeFor',
                    $library . '::mine',
                    $library . '::forEmployee',
                    $library . '::show',
                    $library . '::recent',
                    $library . '::search',
                    DocumentSearchService::class . '::search',
                    MyDepartmentDocumentsController::class . '::index',
                    MyDepartmentDocumentsController::class . '::folderIndex',
                    DocumentStarController::class . '::starred',
                    DocumentFolderController::class . '::index',
                ],
                'days', DocumentRetention::MIN_DAYS, DocumentRetention::MAX_DAYS, null, [],
                'Leave it empty for no keeping time: then no document is marked. A marked document just shows a note. Nothing is deleted and nobody is told.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{keep_days: 30..36500}` or `[]` (no keeping time) and nothing else. An empty box (a missing key, null or empty text) is "no keeping time": the key is left out, so a "no" is never
     * stored as a value. Anything else that is not a whole number of days from 30 to 36500 is a mistake next to the box.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['keep_days']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the keeping time of documents.';
        }

        $given = $payload['keep_days'] ?? null;
        $days = DocumentRetention::days($given);
        $empty = $given === null || (is_string($given) && trim($given) === '');

        if (! $empty && $days === null) {
            $errors['keep_days'] = 'Enter a whole number of days from ' . DocumentRetention::MIN_DAYS . ' to ' . DocumentRetention::MAX_DAYS . ', or leave the box empty for no keeping time.';
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return $days === null ? [] : ['keep_days' => $days];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $days = DocumentRetention::days($payload['keep_days'] ?? null);

        if ($days === null) {
            $none = 'No keeping time is set, so no document is marked.';

            return [['key' => 'keep', 'label' => 'Keeping time', 'sentence' => $none, 'short' => 'No keeping time']];
        }

        return [[
            'key' => 'keep',
            'label' => 'Keeping time',
            'sentence' => 'A document is marked for review ' . $days . ' days after it was added to the library. Nothing is deleted and nobody is told.',
            'short' => 'Marked after ' . $days . ' days',
        ]];
    }

    /**
     * What this does, worked out by the SAME functions the library uses (`DocumentRetention::dueOn` and `isOver`). The keeping time is the organisation's, not a person's: nobody is
     * named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `keep_days` is the number the rule on screen comes to (null when the box is empty) and `examples` holds one worked example when there is a number: a document added on `added`
     * is kept until `keep_until` (the last day it is not marked) and marked from `marked_from`, in `sentence` as the server says it whole. An empty box has no example.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $days = DocumentRetention::days($payload['keep_days'] ?? null);

        $examples = [];
        if ($days !== null) {
            try {
                $keepUntil = DocumentRetention::dueOn($asOf, $days);
                $markedFrom = DocumentRetention::dueOn($keepUntil, 1);
                $examples[] = [
                    'added' => $asOf,
                    'keep_until' => $keepUntil,
                    'marked_from' => $markedFrom,
                    'sentence' => 'A document added on ' . self::say($asOf) . ' is kept until ' . self::say($keepUntil) . ' and marked from ' . self::say($markedFrom) . '.',
                ];
            } catch (InvalidArgumentException) {
                $examples = [];   // a day far beyond any calendar a person works in: no example, never an error
            }
        }

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'keep_days' => $days,
            'examples' => $examples,
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the keeping time is the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** "1 Jan 2027": a day as a person says it. */
    private static function say(string $day): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC')->format('j M Y');
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
