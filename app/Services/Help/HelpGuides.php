<?php

namespace App\Services\Help;

use Illuminate\Http\UploadedFile;

/**
 * The few facts every part of Help Guide / Support reads from config/help_guides.php, and the two small pieces of string logic they share. Nothing here touches the database.
 */
final class HelpGuides
{
    public const PDF = 'application/pdf';

    public static function master(): int
    {
        return (int) config('help_guides.master_sub_institute_id', 6);
    }

    public static function documentType(): string
    {
        return (string) config('help_guides.document_type', 'help_guide');
    }

    /** The access_link of the hidden Platform Services row that carries this screen's rights. */
    public static function menuLink(): string
    {
        return (string) config('help_guides.menu_link', '/platform-services/help-guide');
    }

    public static function folderName(): string
    {
        return (string) config('help_guides.folder_name', 'Help Guides');
    }

    /** @return array<string, string> content_type => the words a person sees */
    public static function contentTypes(): array
    {
        return (array) config('help_guides.content_types', []);
    }

    public static function contentTypeLabel(?string $type): string
    {
        return self::contentTypes()[(string) $type] ?? (string) $type;
    }

    /** @return int the rank of a content type for ordering: the order of the config list, so `start_here` comes first */
    public static function contentTypeRank(?string $type): int
    {
        $position = array_search((string) $type, array_keys(self::contentTypes()), true);

        return $position === false ? 999 : (int) $position;
    }

    /** @return list<array{link: string, label: string, sort: int}> */
    public static function extraModules(): array
    {
        $out = [];

        foreach ((array) config('help_guides.extra_modules', []) as $module) {
            $link = trim((string) ($module['link'] ?? ''));
            if ($link !== '') {
                $out[] = ['link' => $link, 'label' => (string) ($module['label'] ?? $link), 'sort' => (int) ($module['sort'] ?? 900)];
            }
        }

        return $out;
    }

    public static function maxUploadKb(): int
    {
        return (int) (config('help_guides.max_upload_kb') ?: config('documents.max_upload_kb'));
    }

    /**
     * Whether `$path` is `$prefix` or lies under it, by whole path segments: `/module/task-management/my-tasks` is under `/module/task-management`, `/module/task` is not a prefix of it.
     * A query string or fragment on either side is ignored (`/platform-services/workflow?module=hrms` is the place `/platform-services/workflow`).
     */
    public static function pathHasPrefix(string $path, string $prefix): bool
    {
        $path = self::cleanPath($path);
        $prefix = self::cleanPath($prefix);

        if ($path === '' || $prefix === '') {
            return false;
        }

        return $path === $prefix || str_starts_with($path, $prefix === '/' ? '/' : $prefix . '/');
    }

    /** A path as the matcher compares it: no query, no fragment, no trailing slash (except the root itself). */
    public static function cleanPath(string $path): string
    {
        $path = trim($path);
        $cut = strcspn($path, '?#');
        $path = substr($path, 0, $cut);

        return strlen($path) > 1 ? rtrim($path, '/') : $path;
    }

    /**
     * Whether an upload is a PDF: the name ends in .pdf, the reported type is PDF, and the bytes begin like one (`%PDF-` within the first kilobyte, which is what the format allows).
     * The name or the reported type alone can be anything a client says.
     */
    public static function isPdf(UploadedFile $file): bool
    {
        if (strtolower((string) $file->getClientOriginalExtension()) !== 'pdf') {
            return false;
        }

        if ((string) $file->getMimeType() !== self::PDF) {
            return false;
        }

        $path = $file->getRealPath();
        if ($path === false || ! is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = (string) fread($handle, 1024);
        fclose($handle);

        return str_contains($head, '%PDF-');
    }
}
