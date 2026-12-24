<?php

namespace App\Services\Help;

use App\Models\Help\HelpGuideEntry;
use App\Services\Documents\DocumentAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WHO MAY READ A GUIDE: THE ONE PLACE (Docs/platform-services/help-guide/02-CONTRACT.md 4.3).
 *
 * The list, one guide and the PDF file all ask `permits()`, so a list and a direct fetch can never disagree about what a person may read (the same reason DocumentAccess has a query scope
 * and a single-row check). There is no second copy of these rules in SQL: the query below only fetches the CANDIDATES (every placement of this organisation and of the master
 * organisation, with its document), and `permits()` decides, row by row. A guide that is hidden is hidden here and nowhere else; a guide that shows, shows because of this method.
 *
 *   1. status is `published`. A person who holds Help EDIT also sees the `draft` entries of their own organisation.
 *   2. scope `platform` AND the document belongs to the master organisation; OR scope `tenant` AND the document belongs to the reader's own organisation. Judged on the DOCUMENT's
 *      organisation, not the entry's: an entry that says one thing about where its document is, and a document that says another, is not shown.
 *   3. The document exists, is not deleted, is done processing, and is a PDF (the only thing the file endpoint can serve and the reader can show).
 *   4. Tenant scope only: the document's own access rules (DocumentAccess::canView) let this person see it, so a private document stays private. Platform scope has no per-document ACL:
 *      published means readable.
 *   5. `required_link` is empty, or the person's role holds VIEW on that menu row.
 *   6. The module is one the reader's organisation has (a visible menu root, or a configured pseudo-module).
 *
 * An unknown scope, an unknown status, a missing menu row for `required_link`: every doubt is a no.
 */
final class HelpGuideAccess
{
    /** @var array<string, bool> */
    private array $held = [];

    public function __construct(private readonly HelpGuideCaller $caller, private readonly HelpGuideCatalog $catalog)
    {
    }

    /**
     * Every placement of the master organisation and of the reader's own organisation that is not deleted, WITH its document's columns (prefixed `doc_`). Candidates only: nothing
     * here decides who may read what; `permits()` does.
     */
    public function candidates(): Builder
    {
        return $this->base()->whereIn('e.sub_institute_id', array_values(array_unique([HelpGuides::master(), $this->caller->tenant])));
    }

    /** One placement by id, with its document, whoever it belongs to. For the reader to judge with `permits()`, and for the writer's own answers. */
    public function byId(int $entryId): ?object
    {
        return $this->base()->where('e.id', $entryId)->first();
    }

    /** The one decision. */
    public function permits(object $row): bool
    {
        $caller = $this->caller;

        // 3. the document
        if ($row->doc_id === null || $row->doc_deleted_at !== null || (string) $row->doc_processing_status !== 'done' || (string) $row->doc_mime_type !== HelpGuides::PDF) {
            return false;
        }
        $documentOrg = (int) $row->doc_sub_institute_id;

        // 1. published, or a draft of the reader's own organisation for somebody who may edit
        $status = (string) $row->status;
        if ($status !== HelpGuideEntry::STATUS_PUBLISHED) {
            if ($status !== HelpGuideEntry::STATUS_DRAFT || $documentOrg !== $caller->tenant || ! $caller->can('edit')) {
                return false;
            }
        }

        // 2. whose document
        $scope = (string) $row->scope;
        $whose = ($scope === HelpGuideEntry::SCOPE_PLATFORM && $documentOrg === HelpGuides::master())
            || ($scope === HelpGuideEntry::SCOPE_TENANT && $documentOrg === $caller->tenant);
        if (! $whose) {
            return false;
        }

        // 4. a tenant guide is only as readable as its document
        if ($scope === HelpGuideEntry::SCOPE_TENANT) {
            $document = (object) [
                'sub_institute_id' => $row->doc_sub_institute_id,
                'owner_id' => $row->doc_owner_id,
                'visibility' => $row->doc_visibility,
                'view_principals' => $row->doc_view_principals,
                'department_id' => $row->doc_department_id,
            ];
            if (! DocumentAccess::canView($document, $caller->userId, $caller->tenant, $caller->department())) {
                return false;
            }
        }

        // 5. the screen the guide is about
        $required = trim((string) ($row->required_link ?? ''));
        if ($required !== '' && ! $this->holdsView($required)) {
            return false;
        }

        // 6. the module
        return $this->catalog->hasModule((string) $row->module_link);
    }

    private function holdsView(string $link): bool
    {
        return $this->held[$link] ??= $this->caller->holdsView($link);
    }

    private function base(): Builder
    {
        return DB::table('help_guide_entries as e')
            ->leftJoin('document_library as d', 'd.id', '=', 'e.document_id')
            ->whereNull('e.deleted_at')
            ->select([
                'e.id', 'e.document_id', 'e.scope', 'e.sub_institute_id', 'e.module_link', 'e.place_link', 'e.content_type', 'e.required_link', 'e.sort_order', 'e.status',
                'e.summary', 'e.verified_commit', 'e.created_at as entry_created_at', 'e.updated_at as entry_updated_at',
                'd.id as doc_id', 'd.title as doc_title', 'd.sub_institute_id as doc_sub_institute_id', 'd.owner_id as doc_owner_id', 'd.visibility as doc_visibility',
                'd.view_principals as doc_view_principals', 'd.department_id as doc_department_id', 'd.processing_status as doc_processing_status', 'd.mime_type as doc_mime_type',
                'd.current_version as doc_version', 'd.size as doc_size', 'd.updated_at as doc_updated_at', 'd.deleted_at as doc_deleted_at', 'd.storage_path as doc_storage_path',
                'd.original_file_name as doc_file_name',
            ]);
    }
}
