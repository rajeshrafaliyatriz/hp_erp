<?php

namespace App\Domain\Releases;

use DateTimeImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * WHAT A PERSON MAY SEND, AND WHAT IT BECOMES (CONTRACT.md sections 3, 4 and 6).
 *
 * Every rule about the text of a release lives here, once, so the editor, the create route and the importer (`releases:import`) cannot disagree: the importer calls the same writer,
 * and the writer calls these. Nothing here touches the database; what needs a row (is this version taken, does this id belong to this release) is the writer's to ask.
 *
 * LENGTHS ARE CHECKED HERE BECAUSE THE DATABASE DOES NOT: live is MariaDB 10.1 in non-strict mode and silently cuts an over-long value. A length is counted in characters, after the text
 * has been cleaned (one kind of new line, no control characters, none of the characters that print nothing, no leading or trailing space; a single-line field also collapses runs of white
 * space), so what is checked is what is stored.
 *
 * TEXT A PERSON CANNOT SEE IS NOT TEXT. A title made of a zero width space, a byte order mark, a direction mark or a no-break space renders as a blank line, so it is "nothing given" like
 * an empty string is: a required field refuses it and an optional one is left empty. (The request filters of the editor's route already empty a field that is made only of some of these;
 * the importer and every other caller are not behind them, and the direction controls and isolates are not on their list.)
 *
 * Every message is plain words a screen may show as it stands: sentence case, no trailing period, none of the words a person should not meet.
 */
final class ReleaseInput
{
    public const MAX_TITLE = 160;

    public const MAX_SUMMARY = 500;

    public const MAX_REASON = 255;

    public const MAX_LINE_TITLE = 200;

    public const MAX_DETAIL = 600;

    public const MAX_ACTION = 255;

    public const MAX_REFS = 255;

    public const MAX_DOC_TITLE = 200;

    public const MAX_SLUG = 120;

    public const MAX_BODY = 200000;

    public const MAX_LINK = 191;

    public const MAX_ITEMS = 300;

    public const MAX_DOCS = 80;

    /** The earliest and latest years a release date may have: a typing slip (0026, 20266) is refused instead of stored. */
    private const FIRST_YEAR = 2000;

    private const LAST_YEAR = 2999;

    private const SLUG = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /**
     * The characters that take no room and show nothing: the zero width space, the left-to-right and right-to-left marks, the embeddings and overrides (U+202A to U+202E), the word joiner
     * and the invisible operators, the isolates and the old formatting marks (U+2060 to U+206F), and the byte order mark. They are never wanted in a title, a change, a document, a
     * name for an address or a reason, so they are taken out. NOT here: the zero width joiner and non-joiner (U+200D, U+200C), which Gujarati, Devanagari and Persian words are written
     * with, and the line and paragraph separators (U+2028, U+2029), which are new lines (see clean()).
     */
    private const PRINTS_NOTHING = '/[\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}]/u';

    /** Text with nothing in it a person could see: white space of every kind and format characters (this is where the two joiners, kept inside words, count for nothing). */
    private const BLANK = '/\A[\s\p{Cf}]*\z/u';

    // ─── text ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Text as it is stored: one kind of new line (a Unicode line or paragraph separator is a new line too), no control characters, none of the characters that print nothing, trimmed; a
     * single-line field also collapses every run of white space to one space. Text with nothing in it a person could see is the empty string.
     */
    public static function clean(string $value, bool $multiline): string
    {
        $value = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $value);
        // control characters except the tab and the new line: they do not belong in anything a person reads
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        // and the characters that print nothing: a title of only those would pass "required" and show as a blank line
        $value = (string) preg_replace(self::PRINTS_NOTHING, '', $value);

        if (! $multiline) {
            $value = (string) preg_replace('/\s+/u', ' ', $value);
        }

        $value = trim($value);

        return preg_match(self::BLANK, $value) === 1 ? '' : $value;
    }

    /**
     * One text field. Null (or text that is empty once cleaned) is "nothing given": an error when the field is required, null otherwise.
     *
     * @param  string  $label  the field as a person calls it: "title", "summary", ...
     */
    public static function text(mixed $value, string $path, string $label, int $max, bool $required, bool $multiline, ReleaseProblems $problems): ?string
    {
        if ($value === null) {
            if ($required) {
                $problems->add($path, "Enter the {$label}");
            }

            return null;
        }

        if (! is_string($value)) {
            $problems->add($path, "The {$label} must be text");

            return null;
        }

        if (! mb_check_encoding($value, 'UTF-8')) {
            $problems->add($path, "The {$label} has characters that cannot be saved");

            return null;
        }

        $clean = self::clean($value, $multiline);

        if ($clean === '') {
            if ($required) {
                $problems->add($path, "Enter the {$label}");
            }

            return null;
        }

        if (mb_strlen($clean, 'UTF-8') > $max) {
            $problems->add($path, "The {$label} can be at most " . number_format($max) . ' characters');

            return null;
        }

        return $clean;
    }

    /** A version as a person types it (surrounding spaces are not part of it). Returns the canonical text, or null with an error. */
    public static function version(mixed $value, string $path, ReleaseProblems $problems): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            $problems->add($path, 'Enter a version like 1.4.0');

            return null;
        }

        if (! is_string($value) || ReleaseVersion::parse(trim($value)) === null) {
            $problems->add($path, 'Use a version like 1.4.0: three numbers separated by dots, with no leading zeros');

            return null;
        }

        return trim($value);
    }

    /** A calendar day as YYYY-MM-DD. Nothing given is null; something that is not a real day is an error. */
    public static function date(mixed $value, string $path, ReleaseProblems $problems): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        $text = is_string($value) ? trim($value) : '';
        $date = preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $text) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $text) : false;

        if ($date === false || $date->format('Y-m-d') !== $text || (int) $date->format('Y') < self::FIRST_YEAR || (int) $date->format('Y') > self::LAST_YEAR) {
            $problems->add($path, 'Use a real date like 2026-12-23');

            return null;
        }

        return $text;
    }

    /** A pointer to a row of this release: a positive whole number, or nothing (a new row). */
    public static function id(mixed $value, string $path, string $what, ReleaseProblems $problems): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && $value !== '' && strlen($value) <= 18 && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        $problems->add($path, "That {$what} does not belong to this release");

        return null;
    }

    /**
     * The module a line or a document is filed under: a link from the catalogue (the same list `GET /modules` gives) or nothing.
     *
     * When the link is the one this row ALREADY has and the menu no longer offers it (a retired module), the row keeps the link and the name it had: its history is not rewritten.
     * Any other link the catalogue does not know is refused: a mistyped link would otherwise match no menu row and quietly become platform-wide, visible to everybody.
     *
     * @param  array<string, array{link: string, label: string}>  $catalogue  `ModuleCatalogue::byKey()`
     * @return array{0: ?string, 1: ?string} the link and the name to store with it
     */
    public static function module(mixed $value, string $path, ?object $existing, array $catalogue, ReleaseProblems $problems): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return [null, null];
        }

        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value), 'UTF-8') > self::MAX_LINK) {
            $problems->add($path, 'Choose a module from the list');

            return [null, null];
        }

        $key = ModuleVisibility::key($value);

        if (isset($catalogue[$key])) {
            return [$catalogue[$key]['link'], $catalogue[$key]['label']];
        }

        if ($existing !== null && $existing->module_link !== null && ModuleVisibility::key((string) $existing->module_link) === $key) {
            return [(string) $existing->module_link, $existing->module_label === null ? null : (string) $existing->module_label];
        }

        $problems->add($path, 'Choose a module from the list');

        return [null, null];
    }

    /** The pull request numbers of a line, normalised (see ReleaseRefs). */
    public static function refs(mixed $value, string $path, ReleaseProblems $problems): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            $problems->add($path, 'Write pull request numbers like hp_erp#677 or g2gv0#472, separated by spaces');

            return null;
        }

        try {
            $refs = ReleaseRefs::normalise($value);
        } catch (InvalidArgumentException $e) {
            $problems->add($path, $e->getMessage());

            return null;
        }

        if ($refs !== null && mb_strlen($refs, 'UTF-8') > self::MAX_REFS) {
            $problems->add($path, 'The pull request numbers can be at most ' . self::MAX_REFS . ' characters');

            return null;
        }

        return $refs;
    }

    /** The address a person chose for a document, or null when none was given. */
    public static function slug(mixed $value, string $path, ReleaseProblems $problems): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        if (! is_string($value) || strlen(trim($value)) > self::MAX_SLUG || preg_match(self::SLUG, trim($value)) !== 1) {
            $problems->add($path, 'Use lowercase letters, numbers and single hyphens in the address of a document');

            return null;
        }

        return trim($value);
    }

    /** An address made from a title: lower-case letters and numbers joined by single hyphens, at most MAX_SLUG characters. A title with nothing usable in it becomes "document". */
    public static function slugFromTitle(string $title): string
    {
        $slug = trim(substr(Str::slug($title), 0, self::MAX_SLUG), '-');

        return $slug !== '' ? $slug : 'document';
    }

    // ─── lists ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<mixed>|null the list, or null (with an error) when it is not a list or is longer than the release may carry */
    public static function list(mixed $value, string $path, int $max, string $what, ReleaseProblems $problems): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $problems->add($path, "Send the {$what} as a list");

            return null;
        }

        if (count($value) > $max) {
            $problems->add($path, "A release can have at most {$max} {$what}");

            return null;
        }

        return $value;
    }

    /**
     * One change (a "line") of a release.
     *
     * @param  array<int, object>  $existing  the release's own lines by id: an `id` that is not among them is refused
     * @param  array<string, array{link: string, label: string}>  $catalogue
     * @return array{id: ?int, kind: string, module_link: ?string, module_label: ?string, title: string, detail: ?string, admin_action: ?string, refs: ?string}|null
     */
    public static function line(mixed $raw, string $path, array $existing, array $catalogue, ReleaseProblems $problems): ?array
    {
        if (! is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $problems->add($path, 'Each change needs its details');

            return null;
        }

        $id = self::id($raw['id'] ?? null, "{$path}.id", 'change', $problems);

        if ($id !== null && ! isset($existing[$id])) {
            $problems->add("{$path}.id", 'That change does not belong to this release');
            $id = null;
        }

        $kind = $raw['kind'] ?? null;

        if (! ReleaseKinds::isKind($kind)) {
            $problems->add("{$path}.kind", 'Choose what kind of change this is');
            $kind = '';
        }

        [$link, $label] = self::module($raw['module_link'] ?? null, "{$path}.module_link", $id !== null ? $existing[$id] : null, $catalogue, $problems);

        return [
            'id' => $id,
            'kind' => (string) $kind,
            'module_link' => $link,
            'module_label' => $label,
            'title' => (string) self::text($raw['title'] ?? null, "{$path}.title", 'title', self::MAX_LINE_TITLE, true, false, $problems),
            'detail' => self::text($raw['detail'] ?? null, "{$path}.detail", 'detail', self::MAX_DETAIL, false, true, $problems),
            'admin_action' => self::text($raw['admin_action'] ?? null, "{$path}.admin_action", 'action for administrators', self::MAX_ACTION, false, true, $problems),
            'refs' => self::refs($raw['refs'] ?? null, "{$path}.refs", $problems),
        ];
    }

    /**
     * One document of a release. `slug` is the address a person asked for, or null: assignSlugs() decides the rest once it has the whole list.
     *
     * @param  array<int, object>  $existing  the release's own documents by id
     * @param  array<string, array{link: string, label: string}>  $catalogue
     * @return array{id: ?int, slug: ?string, title: string, body: string, module_link: ?string, module_label: ?string}|null
     */
    public static function doc(mixed $raw, string $path, array $existing, array $catalogue, ReleaseProblems $problems): ?array
    {
        if (! is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $problems->add($path, 'Each document needs its details');

            return null;
        }

        $id = self::id($raw['id'] ?? null, "{$path}.id", 'document', $problems);

        if ($id !== null && ! isset($existing[$id])) {
            $problems->add("{$path}.id", 'That document does not belong to this release');
            $id = null;
        }

        [$link, $label] = self::module($raw['module_link'] ?? null, "{$path}.module_link", $id !== null ? $existing[$id] : null, $catalogue, $problems);

        return [
            'id' => $id,
            'slug' => self::slug($raw['slug'] ?? null, "{$path}.slug", $problems),
            'title' => (string) self::text($raw['title'] ?? null, "{$path}.title", 'document title', self::MAX_DOC_TITLE, true, false, $problems),
            'body' => (string) self::text($raw['body'] ?? null, "{$path}.body", 'document text', self::MAX_BODY, true, true, $problems),
            'module_link' => $link,
            'module_label' => $label,
        ];
    }

    /**
     * Gives every document its final address, once the whole list is known.
     *
     * A document that already has one keeps it unless a new one was asked for; a new document without one gets it from its title (`how-releases-work`), and `-2`, `-3` when that is
     * taken. Two documents may not ask for the same address.
     *
     * @param  list<array<string, mixed>>  $docs  as returned by doc(), in the order they will be shown
     * @param  array<int, object>  $existing  the release's own documents by id
     * @return list<array<string, mixed>>  the same documents, each with its `slug`
     */
    public static function assignSlugs(array $docs, array $existing, ReleaseProblems $problems): array
    {
        $used = [];

        foreach ($docs as $position => $doc) {
            $slug = $doc['slug'] ?? (($doc['id'] ?? null) !== null ? (string) $existing[$doc['id']]->slug : null);

            if ($slug === null) {
                continue;
            }

            if (isset($used[$slug])) {
                $problems->add("docs.{$position}.slug", 'Two documents cannot share an address');

                continue;
            }

            $used[$slug] = true;
            $docs[$position]['slug'] = $slug;
        }

        foreach ($docs as $position => $doc) {
            if (($doc['slug'] ?? null) !== null) {
                continue;
            }

            $base = self::slugFromTitle((string) $doc['title']);
            $slug = $base;

            for ($n = 2; isset($used[$slug]); $n++) {
                $suffix = '-' . $n;
                $slug = rtrim(substr($base, 0, self::MAX_SLUG - strlen($suffix)), '-') . $suffix;
            }

            $used[$slug] = true;
            $docs[$position]['slug'] = $slug;
        }

        return $docs;
    }
}
