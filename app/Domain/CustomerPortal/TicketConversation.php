<?php

namespace App\Domain\CustomerPortal;

use App\Services\Documents\DocumentStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * The files that travel with a ticket's conversation, for both sides of it: the staff ticket screen and the customer portal
 * (docs/customer-portal/CONTRACT.md sections 3 and 8). They live in `crm_ticket_files`, never in `document_library`.
 *
 * VISIBILITY is `internal` unless a caller says exactly `customer`. The customer side asks with `customerOnly = true`, which also refuses a file whose
 * comment is internal, whatever the file row says.
 *
 * THE CALLER proves the ticket is the right one first: these methods are scoped to tenant and ticket, not to an organisation.
 */
final class TicketConversation
{
    public const INTERNAL = 'internal';

    public const CUSTOMER = 'customer';

    /**
     * Why these files cannot be taken, or null when they can. Ask before writing the message they travel with, so a refusal never leaves half a reply behind.
     *
     * @param  array<int, mixed>  $uploadedFiles
     */
    public static function fileProblem(array $uploadedFiles): ?string
    {
        $files = array_values(array_filter($uploadedFiles));
        $most = (int) config('portal.uploads.max_files', 5);
        if (count($files) > $most) {
            return "You can attach up to {$most} files to one message.";
        }

        $allowed = array_map(fn (string $e) => strtolower(trim($e)), explode(',', (string) config('documents.allowed_extensions')));
        $maxKb = (int) config('portal.uploads.max_kb', 10240);

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                return 'One of the files did not upload. Please try again.';
            }
            // The name it will be downloaded under must be an allowed type too, not only what the bytes look like.
            $named = strtolower($file->getClientOriginalExtension());
            $check = Validator::make(['file' => $file], ['file' => 'file|mimes:' . implode(',', $allowed) . '|max:' . $maxKb]);
            if (! in_array($named, $allowed, true) || $check->fails()) {
                return 'Files must be ' . implode(', ', $allowed) . ' and no larger than ' . (int) round($maxKb / 1024) . ' MB each.';
            }
        }

        return null;
    }

    /**
     * Stores the files of one message (`$commentId`) or of the ticket itself (null). Exactly one of `$contactId` (the customer) and `$userId` (staff) says who sent them.
     * All are checked before the first is stored; a refusal is a ValidationException on `files`.
     *
     * @param  array<int, UploadedFile|null>  $uploadedFiles
     * @return list<array{id: string, commentId: ?string, name: string, size: int, mimeType: ?string, visibility: string, createdAt: ?string}>
     */
    public static function storeFiles(int $tenant, int $ticketId, ?int $commentId, array $uploadedFiles, string $visibility, ?int $contactId, ?int $userId): array
    {
        $files = array_values(array_filter($uploadedFiles));
        if ($files === []) {
            return [];
        }
        if (($problem = self::fileProblem($files)) !== null) {
            throw ValidationException::withMessages(['files' => $problem]);
        }

        $visibility = $visibility === self::CUSTOMER ? self::CUSTOMER : self::INTERNAL;
        $storage = app(DocumentStorageService::class);
        $ids = [];

        foreach ($files as $file) {
            $stored = $storage->storeUpload($file, $ticketId);
            $ids[] = DB::table('crm_ticket_files')->insertGetId([
                'sub_institute_id' => $tenant,
                'ticket_id' => $ticketId,
                'comment_id' => $commentId,
                'contact_id' => $contactId,
                'uploaded_by' => $userId,
                'file_name' => self::safeName($stored['original_file_name']),
                'mime_type' => mb_substr((string) $stored['mime_type'], 0, 191),
                'size' => $stored['size'],
                'storage_path' => $stored['storage_path'],
                'checksum_sha256' => $stored['checksum_sha256'],
                'visibility' => $visibility,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return DB::table('crm_ticket_files')->whereIn('id', $ids)->orderBy('id')->get()->map(fn (object $row) => self::resource($row))->all();
    }

    /**
     * Every file of the ticket, oldest first: `commentId` null = attached to the ticket itself. With `$customerOnly`, only what the customer may see.
     *
     * @return list<array{id: string, commentId: ?string, name: string, size: int, mimeType: ?string, visibility: string, createdAt: ?string}>
     */
    public static function filesFor(int $tenant, int $ticketId, bool $customerOnly): array
    {
        if (! Schema::hasTable('crm_ticket_files')) {
            return [];
        }

        return self::query($tenant, $ticketId, $customerOnly)->orderBy('f.id')->get(['f.*'])->map(fn (object $row) => self::resource($row))->all();
    }

    /** One file of the ticket with where it is stored (server side only), or null when it is not there for this reader. */
    public static function find(int $tenant, int $ticketId, int $fileId, bool $customerOnly): ?object
    {
        if (! Schema::hasTable('crm_ticket_files')) {
            return null;
        }

        return self::query($tenant, $ticketId, $customerOnly)->where('f.id', $fileId)->first(['f.*']);
    }

    /** The download of a row `find()` returned: always an attachment, never sniffed, never cached by a shared cache. Null when the stored object is missing. */
    public static function download(object $file): ?Response
    {
        $storage = app(DocumentStorageService::class);
        if (! $storage->exists($file->storage_path)) {
            return null;
        }
        $bytes = $storage->get($file->storage_path);
        $name = self::safeName($file->file_name);
        $ascii = trim(preg_replace('/[^\x20-\x7E]|[%\/\\\\]/', '_', Str::ascii($name)) ?? '') ?: 'file';

        return new Response($bytes, 200, [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, $ascii),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function query(int $tenant, int $ticketId, bool $customerOnly)
    {
        $query = DB::table('crm_ticket_files as f')
            ->where('f.sub_institute_id', $tenant)->where('f.ticket_id', $ticketId)->whereNull('f.deleted_at');

        if ($customerOnly) {
            $query->where('f.visibility', self::CUSTOMER)->where(fn ($q) => $q->whereNull('f.comment_id')
                ->orWhereExists(fn ($comment) => $comment->select(DB::raw(1))->from('crm_ticket_comments as tc')
                    ->whereColumn('tc.id', 'f.comment_id')->whereColumn('tc.ticket_id', 'f.ticket_id')->where('tc.visibility', self::CUSTOMER)));
        }

        return $query;
    }

    /** A file name that is safe to store, list and put in a header: no path, no control characters, at most 191 characters. */
    private static function safeName(string $name): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', $name) ?? '');

        return $name !== '' ? mb_substr($name, -191) : 'file';
    }

    /** @return array{id: string, commentId: ?string, name: string, size: int, mimeType: ?string, visibility: string, createdAt: ?string} */
    private static function resource(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'commentId' => $row->comment_id !== null ? (string) $row->comment_id : null,
            'name' => (string) $row->file_name,
            'size' => (int) $row->size,
            'mimeType' => $row->mime_type,
            'visibility' => (string) $row->visibility,
            'createdAt' => $row->created_at,
        ];
    }
}
