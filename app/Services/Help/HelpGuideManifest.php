<?php

namespace App\Services\Help;

use App\Models\Help\HelpGuideEntry;

/**
 * The manifest Track C builds (Docs/platform-services/help-guide/02-CONTRACT.md section 8) and the seed command reads: which PDFs are the platform guides and where each one is placed.
 *
 *   { "generated": "...", "commit": "hp_erp@... g2gv0@...",
 *     "guides": [ { "slug", "title", "file": "pdf/<slug>.pdf", "sha256", "module_link", "place_link", "content_type", "required_link", "summary", "sort_order", "status", "verified_commit" } ] }
 *
 * `file` is relative to the folder of the manifest and may not leave it. `status` is the guide's own (`published`, `draft` or `unfinished-feature`); a guide for a feature that is not
 * built is still PUBLISHED, so readers are told the truth, and only `draft` stays a draft. Every guide is checked on its own: one bad guide is reported and skipped, never a reason to
 * refuse the rest, and a manifest that cannot be read at all is refused whole.
 *
 * The stable key of a guide is its slug: `source_system = help_guide`, `source_table = manifest`, `source_id = crc32(slug)`, so a second run finds the same document. Two slugs with
 * one crc32 would be one document, so such a manifest is refused.
 */
final class HelpGuideManifest
{
    public const SOURCE_SYSTEM = 'help_guide';

    public const SOURCE_TABLE = 'manifest';

    /** @var list<array<string, mixed>> the guides that passed their own checks, normalised */
    public array $guides = [];

    /** @var array<string, string> slug (or "#n") => why that guide was refused */
    public array $refused = [];

    public string $commit = '';

    public string $generated = '';

    public string $directory = '';

    /** @throws HelpGuideRefusal when the manifest as a whole cannot be used */
    public static function read(string $path): self
    {
        if (! is_file($path)) {
            throw new HelpGuideRefusal("There is no manifest at {$path}.", 422);
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded) || ! isset($decoded['guides']) || ! is_array($decoded['guides'])) {
            throw new HelpGuideRefusal('The manifest is not valid JSON with a "guides" list.', 422);
        }

        $manifest = new self();
        $manifest->directory = (string) realpath(dirname($path));
        $manifest->commit = (string) ($decoded['commit'] ?? '');
        $manifest->generated = (string) ($decoded['generated'] ?? '');

        $slugs = [];
        $keys = [];

        foreach (array_values($decoded['guides']) as $index => $guide) {
            $label = is_array($guide) && is_string($guide['slug'] ?? null) && $guide['slug'] !== '' ? $guide['slug'] : '#' . ($index + 1);

            try {
                $clean = $manifest->check(is_array($guide) ? $guide : []);
            } catch (HelpGuideRefusal $refusal) {
                $manifest->refused[$label] = $refusal->sentence;

                continue;
            }

            if (isset($slugs[$clean['slug']])) {
                $manifest->refused[$label] = 'The slug is used twice in the manifest.';

                continue;
            }
            if (isset($keys[$clean['source_id']])) {
                throw new HelpGuideRefusal("The slugs \"{$keys[$clean['source_id']]}\" and \"{$clean['slug']}\" have the same key (crc32); rename one.", 422);
            }

            $slugs[$clean['slug']] = true;
            $keys[$clean['source_id']] = $clean['slug'];
            $manifest->guides[] = $clean;
        }

        return $manifest;
    }

    /** The key of a slug in `document_library.source_id`. */
    public static function sourceId(string $slug): int
    {
        return (int) sprintf('%u', crc32($slug));
    }

    /**
     * @param  array<string, mixed>  $guide
     * @return array<string, mixed>
     */
    private function check(array $guide): array
    {
        $text = fn (string $key): string => trim((string) ($guide[$key] ?? ''));
        $nullable = fn (string $key): ?string => ($value = $text($key)) === '' ? null : $value;

        $slug = $text('slug');
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $slug) !== 1) {
            throw new HelpGuideRefusal('The slug must be lower-case letters, digits and hyphens (at most 80).', 422);
        }

        $title = $text('title');
        if ($title === '' || mb_strlen($title) > 187 || preg_match('/[\x00-\x1f\/\\\\]/', $title) === 1) {
            throw new HelpGuideRefusal('The title must be 1 to 187 characters with no slash or control character (it is also the file name).', 422);
        }

        $contentType = $text('content_type');
        if (! array_key_exists($contentType, HelpGuides::contentTypes())) {
            throw new HelpGuideRefusal('The content type must be one of: ' . implode(', ', array_keys(HelpGuides::contentTypes())) . '.', 422);
        }

        $module = $text('module_link');
        if ($module === '' || mb_strlen($module) > 191) {
            throw new HelpGuideRefusal('The module link is missing or longer than 191 characters.', 422);
        }

        $place = $nullable('place_link');
        $required = $nullable('required_link');
        $summary = $nullable('summary');
        if (($place !== null && mb_strlen($place) > 191) || ($required !== null && mb_strlen($required) > 191) || ($summary !== null && mb_strlen($summary) > 255)) {
            throw new HelpGuideRefusal('A link is longer than 191 characters or the summary is longer than 255.', 422);
        }

        $verified = $nullable('verified_commit');
        if ($verified !== null && mb_strlen($verified) > 40) {
            throw new HelpGuideRefusal('verified_commit is longer than 40 characters (the column holds 40).', 422);
        }

        $status = match ($text('status')) {
            'published', 'unfinished-feature' => HelpGuideEntry::STATUS_PUBLISHED,
            'draft' => HelpGuideEntry::STATUS_DRAFT,
            default => throw new HelpGuideRefusal('The status must be published, draft or unfinished-feature.', 422),
        };

        $sort = $guide['sort_order'] ?? 0;
        if (! is_numeric($sort) || (int) $sort < 0 || (int) $sort > 100000) {
            throw new HelpGuideRefusal('sort_order must be a whole number from 0 to 100000.', 422);
        }

        $sha = strtolower($text('sha256'));
        if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            throw new HelpGuideRefusal('sha256 must be 64 hexadecimal characters.', 422);
        }

        $file = $text('file');
        $resolved = $file === '' ? false : realpath($this->directory . DIRECTORY_SEPARATOR . $file);
        if ($resolved === false || ! is_file($resolved) || ! str_starts_with($resolved, $this->directory . DIRECTORY_SEPARATOR)) {
            throw new HelpGuideRefusal("The file \"{$file}\" does not exist inside the manifest's folder.", 422);
        }
        if (hash_file('sha256', $resolved) !== $sha) {
            throw new HelpGuideRefusal("The file \"{$file}\" does not match its sha256: it was changed after the manifest was made.", 422);
        }
        $head = (string) file_get_contents($resolved, false, null, 0, 1024);
        if (! str_contains($head, '%PDF-')) {
            throw new HelpGuideRefusal("The file \"{$file}\" is not a PDF.", 422);
        }

        return [
            'slug' => $slug,
            'source_id' => self::sourceId($slug),
            'title' => $title,
            'path' => $resolved,
            'sha256' => $sha,
            'size' => (int) filesize($resolved),
            'module_link' => $module,
            'place_link' => $place,
            'content_type' => $contentType,
            'required_link' => $required,
            'summary' => $summary,
            'sort_order' => (int) $sort,
            'status' => $status,
            'verified_commit' => $verified,
        ];
    }
}
