<?php

namespace App\Services\Help;

use App\Models\Help\HelpGuideEntry;
use App\Services\Documents\DocumentAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything the Document Library upload needs from Help Guide, so DocumentLibraryController changes by a handful of lines and the logic lives here (contract 5.1 and 5.2).
 *
 * UPLOAD WITH A PLACEMENT (`POST /api/account/documents` with `help_module_link`, and the optional `help_place_link`, `help_content_type`, `help_summary`, `help_required_link`,
 * `help_status`). The controller asks `fromRequest()`; for a request without those fields it answers null and nothing else changes. With them:
 *   - `refusal()` is asked BEFORE anything is stored: the person must hold Help ADD (403), the file must be a PDF (422), and the placement must be valid (422);
 *   - the library row is a `help_guide` document, and, unless the person chose otherwise, it is the ORGANISATION's (category and visibility `organization`); in the master organisation it
 *     always is, because a platform guide that its own library hid would be a contradiction;
 *   - with no folder chosen the document goes into the organisation's "Help Guides" folder;
 *   - `place()` writes the entry in the same transaction as the library row (the controller opens it), so a failed entry leaves no document behind.
 * A guide is filed by its author, never on somebody else's behalf: the library row's owner would be the other person and the guide would not be theirs.
 *
 * A NEW VERSION OF A GUIDE (`POST /api/account/documents/{id}/versions`). Today only the owner may. `guideForAuthor()` adds exactly one more person: somebody who holds Help EDIT, in the
 * document's own organisation, who may read the document, when the document has a live entry. `refuseNonPdfVersion()` keeps a guide a PDF whoever replaces it.
 */
final class HelpGuidePlacement
{
    /** the request fields and the placement fields they carry */
    private const FIELDS = [
        'help_module_link' => 'module_link',
        'help_place_link' => 'place_link',
        'help_content_type' => 'content_type',
        'help_summary' => 'summary',
        'help_required_link' => 'required_link',
        'help_status' => 'status',
    ];

    private HelpGuideEntries $entries;

    private ?HelpGuideEntry $entry = null;

    /** @param  array<string, mixed>  $input  the placement fields, named as HelpGuideEntries::attributes() takes them */
    private function __construct(private readonly HelpGuideCaller $caller, private readonly array $input, private readonly bool $onBehalf)
    {
        $this->entries = new HelpGuideEntries($caller);
    }

    /** Null when the request carries no placement at all. */
    public static function fromRequest(Request $request, int $tenantId, int $actorId, int $subjectId): ?self
    {
        $input = [];
        foreach (self::FIELDS as $field => $key) {
            $value = $request->input($field);
            if ($value !== null && trim((string) $value) !== '') {
                $input[$key] = is_string($value) ? trim($value) : $value;
            }
        }

        if ($input === []) {
            return null;
        }

        return new self(HelpGuideCaller::forUser($actorId, $tenantId), $input, $actorId !== $subjectId);
    }

    /** The answer to give instead of storing the file, or null when the upload may go on. */
    public function refusal(UploadedFile $file): ?JsonResponse
    {
        if ($this->onBehalf) {
            return $this->say('A help guide is filed by its author, not on behalf of somebody else.', 422);
        }

        if (! $this->caller->can('add')) {
            return $this->say('Your role may not add help guides.', 403);
        }

        if (! HelpGuides::isPdf($file)) {
            return $this->say('A help guide must be a PDF.', 422);
        }

        try {
            $attributes = $this->entries->attributes($this->input);
            $this->entries->checkPlace((string) ($attributes['module_link'] ?? ''), $attributes['place_link'] ?? null, $attributes['required_link'] ?? null);
        } catch (HelpGuideRefusal $refusal) {
            return $this->say($refusal->sentence, $refusal->status);
        }

        return null;
    }

    public function documentType(): string
    {
        return HelpGuides::documentType();
    }

    /**
     * The category and the visibility of the library row. A guide belongs to the organisation: that is the default, and in the master organisation (whose guides every organisation
     * reads) it is the only choice.
     *
     * @return array{0: string, 1: string} [category, visibility]
     */
    public function libraryFields(?string $category, ?string $visibility): array
    {
        if ($this->caller->isMaster()) {
            return ['organization', 'organization'];
        }

        return [$category ?: 'organization', $visibility ?: 'organization'];
    }

    /** The organisation's "Help Guides" folder (made when it is missing). Call it inside the upload's transaction. */
    public function folderId(): int
    {
        return HelpGuideFolders::root($this->caller->tenant, $this->caller->userId);
    }

    /** Writes the entry for the document just filed. Throws when it cannot: the caller's transaction then takes the document back. */
    public function place(int $documentId): HelpGuideEntry
    {
        return $this->entry = $this->entries->create(['document_id' => $documentId] + $this->input);
    }

    public function entryId(): ?int
    {
        return $this->entry?->id;
    }

    /**
     * The library row of a guide that this person may give a new version although they do not own it, or null.
     * They hold Help EDIT; the document belongs to their own organisation; they may read it; and it has a live entry.
     */
    public static function guideForAuthor(int $documentId, int $userId, int $tenantId): ?object
    {
        $caller = HelpGuideCaller::forUser($userId, $tenantId);
        if (! $caller->can('edit')) {
            return null;
        }

        $row = DB::table('document_library')->where('id', $documentId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first();
        if ($row === null || ! DocumentAccess::canView($row, $userId, $tenantId, $caller->department())) {
            return null;
        }

        return self::isGuide($documentId) ? $row : null;
    }

    /** A guide stays a PDF: the answer to give instead of a new version that is not one, or null. */
    public static function refuseNonPdfVersion(int $documentId, ?UploadedFile $file): ?JsonResponse
    {
        if ($file !== null && self::isGuide($documentId) && ! HelpGuides::isPdf($file)) {
            return response()->json(['status' => 0, 'message' => 'This document is a help guide, so a new version must also be a PDF.'], 422);
        }

        return null;
    }

    /**
     * Whether a new version (or the restore of an older one) must leave the document's TITLE and `title_source` alone. The library resets the title to the file name without its
     * extension on every new version; for a guide that would let an author who replaces the PDF with `final_v2.pdf` retitle it, for every organisation, without meaning to. The
     * guide's title is the one it was filed under, and only the Document Library's rename changes it. The new file name is still stored (`original_file_name` and the history row).
     * Everything that is not a guide, a guide whose placement was taken off, and a host with no Help tables answer false: the library behaves as it always did.
     */
    public static function keepsTitle(int $documentId): bool
    {
        return self::isGuide($documentId);
    }

    /**
     * Does this document have a live placement? A host that has not been given the Help tables yet (the code is deployed before the migration is run) has no guides, and a version
     * upload there must go on exactly as it did.
     */
    private static function isGuide(int $documentId): bool
    {
        return Schema::hasTable('help_guide_entries') && DB::table('help_guide_entries')->where('document_id', $documentId)->whereNull('deleted_at')->exists();
    }

    private function say(string $sentence, int $status): JsonResponse
    {
        return response()->json(['status' => 0, 'message' => $sentence], $status);
    }
}
