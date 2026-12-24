<?php

namespace App\Services\Help;

use App\Models\Help\HelpGuideEntry;
use App\Services\Documents\DocumentStorageService;
use App\Services\Documents\Extraction\TextExtractionManager;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Puts the platform guides of a manifest into the Document Library of the MASTER organisation and places them (Docs/platform-services/help-guide/02-CONTRACT.md section 6).
 * The logic of `php artisan help:seed-guides`; the command only chooses the connection, applies the guards and prints.
 *
 * WHAT IT DOES TO ONE GUIDE, found by its key (`source_system = help_guide`, `source_table = manifest`, `source_id = crc32(slug)`) in the master organisation:
 *   - no document yet           CREATE: a `help_guide` document, organisation-visible, owner NULL (a platform guide belongs to nobody, the Sales Kit precedent), filed in the folder
 *                               "Help Guides" > the module's name, its version-1 history row, the text of the PDF extracted so the library can search it, and the entry;
 *   - same checksum             nothing about the file; the title follows the manifest if it changed; the entry is made or brought up to date;
 *   - another checksum          NEW VERSION: the file replaced, the old one kept in the history, exactly the fields the controller's new-version path writes;
 *   - the document is deleted   BLOCKED and reported: its key is still taken, and a person deleted it on purpose.
 * Each guide is ONE transaction. Entries are upserted by (document, module, place); `status`, `summary`, `content_type`, `required_link`, `sort_order` and `verified_commit` come from the
 * manifest. A guide that is in the library with this key but no longer in the manifest is REPORTED, never deleted.
 *
 * A DRY RUN (the default) reads and prints; it stores no file, makes no folder and writes no row. With `$apply` it also writes an UNDO FILE after every guide, so a stopped run can still
 * be undone; `rollback()` restores from it. Rolling back refuses a document that has changed since the run wrote it.
 *
 * It works on the DEFAULT connection: the command sets it (and sets it back), so every query here, the models and the folder helper follow it.
 */
final class HelpGuideSeeder
{
    public const UNDO_FORMAT = 'help-seed-undo/1';

    /** @var list<array<string, mixed>> what happened, per guide, in order */
    private array $results = [];

    /** @var list<array<string, mixed>> the undo operations written so far */
    private array $operations = [];

    private string $undoPath = '';

    private HelpGuideCatalog $catalog;

    public function __construct(private readonly HelpGuideManifest $manifest, private readonly string $connection)
    {
        $this->catalog = new HelpGuideCatalog(HelpGuides::master());
    }

    public function undoPath(): string
    {
        return $this->undoPath;
    }

    /**
     * @return array{guides: list<array<string, mixed>>, refused: array<string, string>, orphans: list<array<string, mixed>>, undo: string}
     */
    public function run(bool $apply): array
    {
        if ($apply) {
            $this->openUndoFile();
        }

        foreach ($this->manifest->guides as $guide) {
            $result = $this->plan($guide);

            if ($apply && ! in_array($result['document'], ['blocked'], true) && $result['problem'] === null) {
                try {
                    $result = $this->apply($guide, $result);
                } catch (Throwable $failure) {
                    report($failure);
                    $result['problem'] = 'Nothing of this guide was written: ' . ($failure instanceof HelpGuideRefusal ? $failure->sentence : $failure::class . ': ' . $failure->getMessage());
                    $result['applied'] = false;
                }
            }

            $this->results[] = $result;
        }

        return ['guides' => $this->results, 'refused' => $this->manifest->refused, 'orphans' => $this->orphans(), 'undo' => $apply ? $this->undoPath : ''];
    }

    // ------------------------------------------------------------------ planning (reads only)

    /**
     * @param  array<string, mixed>  $guide
     * @return array<string, mixed>
     */
    private function plan(array $guide): array
    {
        $result = ['slug' => $guide['slug'], 'title' => $guide['title'], 'document' => 'create', 'entry' => 'create', 'detail' => [], 'problem' => null, 'applied' => false, 'document_id' => null];

        if (! $this->catalog->hasModule($guide['module_link'])) {
            $result['problem'] = "The module {$guide['module_link']} is not a module of the master organisation (" . HelpGuides::master() . ').';

            return $result;
        }
        if (! $this->catalog->placeBelongs($guide['module_link'], $guide['place_link'])) {
            $result['problem'] = "The place {$guide['place_link']} is not part of the module {$guide['module_link']}.";

            return $result;
        }
        if ($guide['required_link'] !== null && ! DB::table('tblmenumaster_g2g')->where('access_link', $guide['required_link'])->exists()) {
            $result['problem'] = "The required screen {$guide['required_link']} is not a screen of the menu on this host.";

            return $result;
        }

        $document = DB::table('document_library')
            ->where('sub_institute_id', HelpGuides::master())->where('source_system', HelpGuideManifest::SOURCE_SYSTEM)
            ->where('source_table', HelpGuideManifest::SOURCE_TABLE)->where('source_id', $guide['source_id'])->first();

        if ($document === null) {
            return $result;
        }

        $result['document_id'] = (int) $document->id;

        if ($document->deleted_at !== null) {
            $result['document'] = 'blocked';
            $result['entry'] = 'none';
            $result['problem'] = 'The document was deleted in the library; its key is still taken. Restore it there, or give the guide a new slug.';

            return $result;
        }

        $result['document'] = (string) $document->checksum_sha256 === $guide['sha256'] ? 'same' : 'new_version';
        if ($result['document'] === 'same' && (string) $document->title !== $guide['title']) {
            $result['document'] = 'rename';
        }

        $entry = $this->entryOf((int) $document->id, $guide);
        if ($entry === null) {
            $result['entry'] = 'create';
        } else {
            $changes = $this->entryChanges($entry, $guide);
            $result['entry'] = $changes === [] ? 'same' : 'update';
            $result['detail'] = $changes;
        }

        return $result;
    }

    // ------------------------------------------------------------------ applying

    /**
     * @param  array<string, mixed>  $guide
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function apply(array $guide, array $result): array
    {
        if ($result['document'] === 'same' && $result['entry'] === 'same') {
            return $result;
        }

        $operation = ['slug' => $guide['slug'], 'document' => $result['document'], 'document_id' => $result['document_id'], 'storage_paths_created' => [], 'folders_created' => [],
            'history_ids' => [], 'entries_created' => [], 'entries_changed' => [], 'previous' => null, 'written_sha256' => $guide['sha256']];
        $storage = new DocumentStorageService();

        try {
            DB::transaction(function () use ($guide, &$result, &$operation, $storage) {
                $this->applyDocument($guide, $result, $operation, $storage);
                $this->applyEntry($guide, $result, $operation);
            });
        } catch (Throwable $failure) {
            foreach ($operation['storage_paths_created'] as $path) {
                $storage->delete($path);   // the file went out before the transaction could fail
            }

            throw $failure;
        }

        $result['applied'] = true;
        $this->operations[] = $operation;
        $this->writeUndoFile();

        return $result;
    }

    /**
     * @param  array<string, mixed>  $guide
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $operation
     */
    private function applyDocument(array $guide, array &$result, array &$operation, DocumentStorageService $storage): void
    {
        $master = HelpGuides::master();
        $fileName = $guide['title'] . '.pdf';

        if ($result['document'] === 'create') {
            $lastFolder = (int) DB::table('document_folders')->max('id');
            $folderId = HelpGuideFolders::forModule($master, null, (string) $this->catalog->moduleName($guide['module_link']));
            $operation['folders_created'] = DB::table('document_folders')->where('sub_institute_id', $master)->where('id', '>', $lastFolder)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

            $stored = $this->store($guide, $storage, $operation);
            $documentId = (int) DB::table('document_library')->insertGetId([
                'sub_institute_id' => $master,
                'owner_id' => null,
                'folder_id' => $folderId,
                'title' => $guide['title'],
                'title_source' => 'filename',
                'original_file_name' => $fileName,
                'mime_type' => HelpGuides::PDF,
                'size' => $stored['size'],
                'checksum_sha256' => $stored['checksum_sha256'],
                'storage_path' => $stored['storage_path'],
                'current_version' => 1,
                'category' => 'organization',
                'document_type' => HelpGuides::documentType(),
                'department_id' => null,
                'extracted_text' => $this->text($guide['path']),
                'visibility' => 'organization',
                'view_principals' => null,
                'processing_status' => 'done',
                'source_system' => HelpGuideManifest::SOURCE_SYSTEM,
                'source_table' => HelpGuideManifest::SOURCE_TABLE,
                'source_id' => $guide['source_id'],
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $operation['document_id'] = $documentId;
            $result['document_id'] = $documentId;
            $operation['history_ids'][] = $this->history($documentId, 1, $stored, $fileName, 'Seeded from the guide manifest');

            return;
        }

        $current = DB::table('document_library')->where('id', $result['document_id'])->first();

        if ($result['document'] === 'new_version') {
            $operation['previous'] = $this->previousOf($current);
            $stored = $this->store($guide, $storage, $operation);
            $version = (int) $current->current_version + 1;

            DB::table('document_library')->where('id', $current->id)->update([
                'storage_path' => $stored['storage_path'],
                'checksum_sha256' => $stored['checksum_sha256'],
                'size' => $stored['size'],
                'mime_type' => HelpGuides::PDF,
                'original_file_name' => $fileName,
                'title' => $guide['title'],
                'title_source' => 'filename',
                'current_version' => $version,
                'extracted_text' => $this->text($guide['path']),
                'processing_status' => 'done',
                'updated_at' => now(),
            ]);
            $operation['history_ids'][] = $this->history((int) $current->id, $version, $stored, $fileName, 'New version from the guide manifest');

            return;
        }

        if ($result['document'] === 'rename') {
            $operation['previous'] = $this->previousOf($current);
            DB::table('document_library')->where('id', $current->id)->update(['title' => $guide['title'], 'original_file_name' => $fileName, 'updated_at' => now()]);
        }
    }

    /**
     * @param  array<string, mixed>  $guide
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $operation
     */
    private function applyEntry(array $guide, array $result, array &$operation): void
    {
        $documentId = (int) $result['document_id'];
        $entry = $this->entryOf($documentId, $guide);

        $fields = [
            'scope' => HelpGuideEntry::SCOPE_PLATFORM,
            'sub_institute_id' => HelpGuides::master(),
            'content_type' => $guide['content_type'],
            'required_link' => $guide['required_link'],
            'sort_order' => $guide['sort_order'],
            'status' => $guide['status'],
            'summary' => $guide['summary'],
            'verified_commit' => $guide['verified_commit'],
            'verified_at' => now(),
        ];

        if ($entry === null) {
            $created = HelpGuideEntry::create($fields + ['document_id' => $documentId, 'module_link' => $guide['module_link'], 'place_link' => $guide['place_link']]);
            $operation['entries_created'][] = (int) $created->id;

            return;
        }

        if ($this->entryChanges($entry, $guide) === []) {
            return;
        }

        $operation['entries_changed'][] = ['id' => (int) $entry->id, 'before' => $entry->getAttributes()];
        if ($entry->trashed()) {
            $entry->deleted_at = null;
        }
        $entry->fill($fields)->save();
    }

    // ------------------------------------------------------------------ rollback

    /**
     * Restores from an undo file. Dry (`$apply` false) it only says what it would do.
     *
     * @return list<string> one line per thing undone, or that would be, or that was left alone and why
     */
    public static function rollback(string $file, bool $apply, string $connection): array
    {
        $undo = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($undo) || ($undo['format'] ?? null) !== self::UNDO_FORMAT) {
            throw new HelpGuideRefusal("{$file} is not an undo file of help:seed-guides.", 422);
        }
        if (($undo['connection'] ?? null) !== $connection) {
            throw new HelpGuideRefusal('This undo file was written on the connection "' . ($undo['connection'] ?? '?') . "\", not \"{$connection}\". Nothing was done.", 422);
        }

        $lines = [];
        $storage = new DocumentStorageService();

        foreach (array_reverse((array) ($undo['operations'] ?? [])) as $operation) {
            $lines = array_merge($lines, self::undoOne((array) $operation, $apply, $storage));
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return list<string>
     */
    private static function undoOne(array $operation, bool $apply, DocumentStorageService $storage): array
    {
        $slug = (string) ($operation['slug'] ?? '?');
        $documentId = (int) ($operation['document_id'] ?? 0);
        $document = $documentId > 0 ? DB::table('document_library')->where('id', $documentId)->first() : null;
        $lines = [];
        $created = ($operation['document'] ?? '') === 'create';

        // a document somebody changed since this run wrote it is theirs now
        if ($document !== null && (string) $document->checksum_sha256 !== (string) ($operation['written_sha256'] ?? '') && in_array($operation['document'] ?? '', ['create', 'new_version'], true)) {
            return ["{$slug}: LEFT ALONE, the document was changed after the seed run wrote it"];
        }

        $others = $document !== null && $created
            ? HelpGuideEntry::query()->where('document_id', $documentId)->whereNotIn('id', array_map('intval', (array) ($operation['entries_created'] ?? [])))->count()
            : 0;
        if ($others > 0) {
            return ["{$slug}: LEFT ALONE, {$others} other placement(s) of this document were made since"];
        }

        $act = function (string $line, callable $do) use ($apply, &$lines, $slug): void {
            $lines[] = "{$slug}: " . ($apply ? '' : 'would ') . $line;
            if ($apply) {
                $do();
            }
        };

        DB::beginTransaction();
        try {
            foreach ((array) ($operation['entries_created'] ?? []) as $entryId) {
                $act("remove the placement {$entryId}", fn () => HelpGuideEntry::withTrashed()->where('id', (int) $entryId)->forceDelete());
            }
            foreach ((array) ($operation['entries_changed'] ?? []) as $changed) {
                $act("restore the placement {$changed['id']} to what it was", function () use ($changed) {
                    $before = (array) $changed['before'];
                    unset($before['id']);
                    DB::table('help_guide_entries')->where('id', (int) $changed['id'])->update($before);
                });
            }

            if ($created && $document !== null) {
                $act("delete the document {$documentId} and its history", function () use ($documentId) {
                    DB::table('document_library_history')->where('document_id', $documentId)->delete();
                    DB::table('document_library')->where('id', $documentId)->delete();
                });
            } elseif (is_array($operation['previous'] ?? null) && $document !== null) {
                $act("put the document {$documentId} back to version " . ($operation['previous']['current_version'] ?? '?'), function () use ($documentId, $operation) {
                    DB::table('document_library')->where('id', $documentId)->update((array) $operation['previous']);
                    DB::table('document_library_history')->where('document_id', $documentId)->whereIn('id', array_map('intval', (array) $operation['history_ids']))->delete();
                });
            }

            foreach ((array) ($operation['storage_paths_created'] ?? []) as $path) {
                $act("delete the file {$path}", fn () => $storage->delete((string) $path));
            }
            foreach (array_reverse((array) ($operation['folders_created'] ?? [])) as $folderId) {
                $empty = ! DB::table('document_library')->where('folder_id', (int) $folderId)->exists() && ! DB::table('document_folders')->where('parent_id', (int) $folderId)->exists();
                if ($empty) {
                    $act("delete the empty folder {$folderId}", fn () => DB::table('document_folders')->where('id', (int) $folderId)->delete());
                }
            }

            DB::commit();
        } catch (Throwable $failure) {
            DB::rollBack();

            throw $failure;
        }

        return $lines;
    }

    // ------------------------------------------------------------------ pieces

    /** @return array<int, array<string, mixed>> documents of the master organisation with this manifest's key that are not in the manifest */
    private function orphans(): array
    {
        $known = array_map(fn (array $guide) => $guide['source_id'], $this->manifest->guides);

        // a refused guide is still in the manifest: its document is not an orphan
        foreach (array_keys($this->manifest->refused) as $label) {
            $known[] = HelpGuideManifest::sourceId((string) $label);
        }

        return DB::table('document_library')
            ->where('sub_institute_id', HelpGuides::master())->where('source_system', HelpGuideManifest::SOURCE_SYSTEM)->where('source_table', HelpGuideManifest::SOURCE_TABLE)
            ->whereNull('deleted_at')->whereNotIn('source_id', $known === [] ? [0] : $known)
            ->get(['id', 'title', 'source_id'])->map(fn ($row) => ['document_id' => (int) $row->id, 'title' => (string) $row->title])->all();
    }

    /** @param  array<string, mixed>  $guide */
    private function entryOf(int $documentId, array $guide): ?HelpGuideEntry
    {
        $query = HelpGuideEntry::withTrashed()->where('document_id', $documentId)->where('module_link', $guide['module_link']);

        return ($guide['place_link'] === null ? $query->whereNull('place_link') : $query->where('place_link', $guide['place_link']))->first();
    }

    /**
     * @param  array<string, mixed>  $guide
     * @return list<string> the fields whose value differs from the manifest
     */
    private function entryChanges(HelpGuideEntry $entry, array $guide): array
    {
        $changes = [];

        if ($entry->trashed()) {
            $changes[] = 'was taken off, comes back';
        }
        foreach (['content_type', 'required_link', 'status', 'summary', 'verified_commit'] as $field) {
            if ((string) ($entry->{$field} ?? '') !== (string) ($guide[$field] ?? '')) {
                $changes[] = $field;
            }
        }
        if ((int) $entry->sort_order !== (int) $guide['sort_order']) {
            $changes[] = 'sort_order';
        }
        if ((string) $entry->scope !== HelpGuideEntry::SCOPE_PLATFORM || (int) $entry->sub_institute_id !== HelpGuides::master()) {
            $changes[] = 'scope';
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $guide
     * @param  array<string, mixed>  $operation
     * @return array{storage_path: string, size: int, checksum_sha256: string}
     */
    private function store(array $guide, DocumentStorageService $storage, array &$operation): array
    {
        $stored = $storage->storeGenerated((string) file_get_contents($guide['path']), $guide['title'] . '.pdf', HelpGuides::PDF, 0);
        $operation['storage_paths_created'][] = $stored['storage_path'];

        return ['storage_path' => $stored['storage_path'], 'size' => (int) $stored['size'], 'checksum_sha256' => (string) $stored['checksum_sha256']];
    }

    /** The text of the PDF for the library's search, or null when it cannot be read (the guide is still placed; its title and summary are still searched). */
    private function text(string $path): ?string
    {
        try {
            $text = (new TextExtractionManager())->extract($path, 'pdf');

            return $text !== '' ? $text : null;
        } catch (Throwable $failure) {
            report($failure);

            return null;
        }
    }

    /** @param  array{storage_path: string, size: int, checksum_sha256: string}  $stored */
    private function history(int $documentId, int $version, array $stored, string $fileName, string $note): int
    {
        return (int) DB::table('document_library_history')->insertGetId([
            'document_id' => $documentId,
            'entry_type' => 'version',
            'version_number' => $version,
            'storage_path' => $stored['storage_path'],
            'checksum_sha256' => $stored['checksum_sha256'],
            'size' => $stored['size'],
            'mime_type' => HelpGuides::PDF,
            'original_file_name' => $fileName,
            'change_note' => $note,
            'created_by' => null,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> the columns a new version or a rename changes, as they are now */
    private function previousOf(object $row): array
    {
        $out = [];
        foreach (['storage_path', 'checksum_sha256', 'size', 'mime_type', 'original_file_name', 'title', 'title_source', 'current_version', 'extracted_text', 'processing_status', 'updated_at'] as $column) {
            $out[$column] = $row->{$column} ?? null;
        }

        return $out;
    }

    private function openUndoFile(): void
    {
        $dir = rtrim((string) (config('help_guides.work_dir') ?: storage_path('app/help-guides')), '/\\');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new HelpGuideRefusal("The folder for the undo file could not be made: {$dir}", 500);
        }

        $this->undoPath = $dir . DIRECTORY_SEPARATOR . 'undo-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $this->connection) . '-' . now()->format('Ymd-His-u') . '.json';
        $this->writeUndoFile();
    }

    private function writeUndoFile(): void
    {
        $body = json_encode([
            'format' => self::UNDO_FORMAT,
            'connection' => $this->connection,
            'created' => now()->toIso8601String(),
            'master' => HelpGuides::master(),
            'manifest_commit' => $this->manifest->commit,
            'operations' => $this->operations,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        $temporary = $this->undoPath . '.tmp';
        if ($body === false || @file_put_contents($temporary, $body) === false || ! @rename($temporary, $this->undoPath)) {
            throw new HelpGuideRefusal("The undo file could not be written: {$this->undoPath}", 500);
        }
    }
}
