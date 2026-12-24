<?php

namespace App\Services\Help;

use App\Models\Help\HelpGuideEntry;
use App\Services\Documents\DocumentAccess;
use App\Support\MenuRight;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Making, changing and taking away a PLACEMENT of a guide (contract 4.4). The guide's file is never touched here: a placement says where an existing document shows.
 *
 * Who may write, in the order it is checked:
 *   - the person's role holds the right (Help add to make, edit to change, delete to take away). The route says it too; the Document Library upload reaches this class without that
 *     route, so the check is here as well;
 *   - the document belongs to the person's OWN organisation and they may see it (DocumentAccess::canView), so nobody places a document they could not open, and nobody places another
 *     organisation's;
 *   - the document is a PDF;
 *   - the module is one the organisation has, the place lies under it, `required_link` names a real screen of the menu (a link nobody could satisfy would hide the guide from everybody);
 *   - `scope` is set by the SERVER (`platform` for the master organisation, else `tenant`); a client cannot ask for it.
 *
 * A placement of the same document in the same module and place is one: a second one is refused (409), and one that was taken away earlier is brought back instead of duplicated,
 * because the table's unique key spans the deleted rows and a database never treats two NULL places as equal.
 */
final class HelpGuideEntries
{
    private HelpGuideCatalog $catalog;

    public function __construct(private readonly HelpGuideCaller $caller)
    {
        $this->catalog = new HelpGuideCatalog($caller->tenant);
    }

    /**
     * Checks everything about a placement except the document: for the Document Library upload, which must refuse BEFORE a file is stored.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the attributes to write (without the document)
     */
    public function attributes(array $input, bool $partial = false): array
    {
        $rules = [
            'module_link' => [$partial ? 'sometimes' : 'required', 'string', 'max:191'],
            'place_link' => ['sometimes', 'nullable', 'string', 'max:191'],
            'content_type' => [$partial ? 'sometimes' : 'required', 'string', 'in:' . implode(',', array_keys(HelpGuides::contentTypes()))],
            'required_link' => ['sometimes', 'nullable', 'string', 'max:191'],
            'summary' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'status' => ['sometimes', 'nullable', 'string', 'in:' . HelpGuideEntry::STATUS_DRAFT . ',' . HelpGuideEntry::STATUS_PUBLISHED],
        ];

        $validator = Validator::make($input, $rules, [
            'module_link.required' => 'Choose the module this guide belongs to.',
            'content_type.required' => 'Choose what kind of guide this is.',
            'content_type.in' => 'The kind of guide must be one of: ' . implode(', ', array_keys(HelpGuides::contentTypes())) . '.',
            'status.in' => 'The status must be draft or published.',
            'summary.max' => 'The one-line summary may have at most 255 characters.',
            'sort_order.integer' => 'The order must be a whole number.',
        ]);

        if ($validator->fails()) {
            throw new HelpGuideRefusal((string) $validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $attributes = [];
        foreach (['module_link', 'place_link', 'content_type', 'required_link', 'summary', 'status'] as $key) {
            if (array_key_exists($key, $input)) {
                $value = $input[$key] === null ? null : trim((string) $input[$key]);
                $attributes[$key] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('sort_order', $input)) {
            $attributes['sort_order'] = $input['sort_order'] === null ? 0 : (int) $input['sort_order'];
        }
        // status has no "empty" value: a blank one means "not given", and create() then makes the placement a draft
        if (array_key_exists('status', $attributes) && $attributes['status'] === null) {
            unset($attributes['status']);
        }

        return $attributes;
    }

    /** The checks that need the menu: the module, the place, the screen a reader must hold. Called with the module and place the placement WILL have. */
    public function checkPlace(string $moduleLink, ?string $placeLink, ?string $requiredLink): void
    {
        if (! $this->catalog->hasModule($moduleLink)) {
            throw new HelpGuideRefusal('That module is not available to your organisation.', 422);
        }

        if (! $this->catalog->placeBelongs($moduleLink, $placeLink)) {
            throw new HelpGuideRefusal('That screen is not part of the chosen module.', 422);
        }

        if ($requiredLink !== null && $requiredLink !== '' && MenuRight::idForAccessLink($requiredLink) === null) {
            throw new HelpGuideRefusal('The screen a reader must be allowed to open is not a screen of the menu.', 422);
        }
    }

    /**
     * Places an existing document.
     *
     * @param  array<string, mixed>  $input  document_id and the fields of attributes()
     */
    public function create(array $input): HelpGuideEntry
    {
        if (! $this->caller->can('add')) {
            throw HelpGuideRefusal::forbidden('Your role may not add help guides.');
        }

        if (! isset($input['document_id']) || ! is_numeric($input['document_id']) || (int) $input['document_id'] < 1) {
            throw new HelpGuideRefusal('Choose the document to place.', 422);
        }

        $attributes = $this->attributes($input);
        $document = $this->ownDocument((int) $input['document_id']);
        $this->checkPlace($attributes['module_link'], $attributes['place_link'] ?? null, $attributes['required_link'] ?? null);

        $existing = $this->same((int) $document->id, $attributes['module_link'], $attributes['place_link'] ?? null);
        if ($existing !== null && $existing->deleted_at === null) {
            throw new HelpGuideRefusal('That guide is already placed there.', 409);
        }

        return DB::transaction(function () use ($existing, $document, $attributes) {
            $entry = $existing ?? new HelpGuideEntry(['document_id' => (int) $document->id, 'created_by' => $this->caller->userId]);
            $entry->fill([
                'scope' => $this->caller->scopeName(),
                'sub_institute_id' => $this->caller->tenant,
                'module_link' => $attributes['module_link'],
                'place_link' => $attributes['place_link'] ?? null,
                'content_type' => $attributes['content_type'],
                'required_link' => $attributes['required_link'] ?? null,
                'sort_order' => $attributes['sort_order'] ?? 0,
                'status' => $attributes['status'] ?? HelpGuideEntry::STATUS_DRAFT,
                'summary' => $attributes['summary'] ?? null,
                'updated_by' => $this->caller->userId,
            ]);
            if ($entry->trashed()) {
                $entry->deleted_at = null;
            }
            $entry->save();

            return $entry;
        });
    }

    /** @param  array<string, mixed>  $input */
    public function update(int $entryId, array $input): HelpGuideEntry
    {
        if (! $this->caller->can('edit')) {
            throw HelpGuideRefusal::forbidden('Your role may not change help guides.');
        }

        $entry = $this->ownEntry($entryId);

        if (array_key_exists('document_id', $input) && (int) $input['document_id'] !== (int) $entry->document_id) {
            throw new HelpGuideRefusal('A placement cannot be moved to another document. Place the other document and take this one off.', 422);
        }

        $attributes = $this->attributes($input, true);

        $module = $attributes['module_link'] ?? (string) $entry->module_link;
        $place = array_key_exists('place_link', $attributes) ? $attributes['place_link'] : $entry->place_link;
        $required = array_key_exists('required_link', $attributes) ? $attributes['required_link'] : $entry->required_link;

        if (array_key_exists('module_link', $attributes) || array_key_exists('place_link', $attributes) || array_key_exists('required_link', $attributes)) {
            $this->checkPlace($module, $place, $required);
        }

        if ($module !== (string) $entry->module_link || $place !== $entry->place_link) {
            $clash = $this->same((int) $entry->document_id, $module, $place);
            if ($clash !== null && (int) $clash->id !== (int) $entry->id) {
                throw new HelpGuideRefusal($clash->deleted_at === null ? 'That guide is already placed there.' : 'That guide was placed there before and taken off; place it again instead.', 409);
            }
        }

        $entry->fill($attributes);
        $entry->updated_by = $this->caller->userId;
        $entry->save();

        return $entry;
    }

    public function delete(int $entryId): void
    {
        if (! $this->caller->can('delete')) {
            throw HelpGuideRefusal::forbidden('Your role may not take help guides off.');
        }

        $entry = $this->ownEntry($entryId);
        $entry->updated_by = $this->caller->userId;
        $entry->save();
        $entry->delete();
    }

    /** The document must be the person's organisation's, not deleted, readable by them and a PDF. Anything else is "not found": another organisation's document is never confirmed to exist. */
    private function ownDocument(int $documentId): object
    {
        $document = DB::table('document_library')->where('id', $documentId)->where('sub_institute_id', $this->caller->tenant)->whereNull('deleted_at')->first();

        if ($document === null || ! DocumentAccess::canView($document, $this->caller->userId, $this->caller->tenant, $this->caller->department())) {
            throw HelpGuideRefusal::notFound('That document');
        }

        if ((string) $document->mime_type !== HelpGuides::PDF) {
            throw new HelpGuideRefusal('A help guide must be a PDF.', 422);
        }

        return $document;
    }

    /** A placement of the person's own organisation, not deleted. Another organisation's is "not found". */
    private function ownEntry(int $entryId): HelpGuideEntry
    {
        $entry = HelpGuideEntry::query()->where('id', $entryId)->where('sub_institute_id', $this->caller->tenant)->first();

        if ($entry === null) {
            throw HelpGuideRefusal::notFound();
        }

        return $entry;
    }

    /** The placement of this document in this module and place, deleted ones included. */
    private function same(int $documentId, string $moduleLink, ?string $placeLink): ?HelpGuideEntry
    {
        $query = HelpGuideEntry::withTrashed()->where('document_id', $documentId)->where('module_link', $moduleLink);

        return ($placeLink === null ? $query->whereNull('place_link') : $query->where('place_link', $placeLink))->first();
    }
}
