<?php

namespace App\Http\Controllers\Platform;

use App\Services\Documents\DocumentStorageService;
use App\Services\Help\HelpGuideCaller;
use App\Services\Help\HelpGuideEntries;
use App\Services\Help\HelpGuideEvents;
use App\Services\Help\HelpGuideReader;
use App\Services\Help\HelpGuideRefusal;
use App\Services\Help\HelpGuides;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Platform Services > Help Guide / Support (Docs/platform-services/help-guide/02-CONTRACT.md section 4): the one API behind the central screen and the in-module sheet.
 *
 * The routes (routes/help_guides.php) carry the gate of each verb: `platformright:/platform-services/help-guide,<verb>`. This controller reads the organisation and the person from
 * the scope the middleware built from the token, never from input. What a person may READ is decided in ONE place, HelpGuideAccess::permits(), through HelpGuideReader; what they may
 * WRITE is decided in HelpGuideEntries. A guide that may not be read is "not found", never "not allowed", so the existence of another organisation's guide is never confirmed.
 *
 * There is no endpoint that takes a document id: the PDF is reached through its placement only (`GET /{entry}/file`), so the rules of the placement apply to the file, always.
 *
 * Answers use the platform envelope of AiController: `{success, message, data, errors}`.
 */
class HelpGuideController extends PlatformController
{
    /** GET / : the modules with their counts, and the guides this person may read. */
    public function index(Request $request): JsonResponse
    {
        try {
            $query = $request->validate([
                'module_link' => ['nullable', 'string', 'max:191'],
                'path' => ['nullable', 'string', 'max:255'],
                'q' => ['nullable', 'string', 'max:191'],
                'content_type' => ['nullable', 'string', 'in:' . implode(',', array_keys(HelpGuides::contentTypes()))],
            ]);
            $query['limit'] = $this->limit($request, 100, 500);

            return $this->success('Help guides.', $this->reader($request)->list($query));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** GET /{entry} */
    public function show(Request $request, int $entry): JsonResponse
    {
        try {
            $reader = $this->reader($request);
            $row = $reader->find($entry);

            if ($row === null) {
                throw HelpGuideRefusal::notFound();
            }

            return $this->success('Help guide.', $reader->shape($row));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** GET /{entry}/file : the PDF, inline, by the same rules as the guide. */
    public function file(Request $request, int $entry): Response|JsonResponse
    {
        try {
            $row = $this->reader($request)->find($entry);

            if ($row === null) {
                throw HelpGuideRefusal::notFound();
            }

            $storage = new DocumentStorageService();
            $path = (string) $row->doc_storage_path;

            if ($path === '' || ! $storage->exists($path)) {
                throw new HelpGuideRefusal('That guide is recorded but its file is missing.', 404);
            }

            return Storage::disk($storage->disk())->response($path, $this->fileName($row), [
                'Content-Type' => HelpGuides::PDF,
                'Content-Disposition' => 'inline; filename="' . $this->fileName($row) . '"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-cache',
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** POST /events : a reader opened a guide, answered "Was this useful?", or searched and found nothing. */
    public function event(Request $request): JsonResponse
    {
        try {
            $caller = $this->caller($request);
            $recorded = (new HelpGuideEvents($caller, new HelpGuideReader($caller)))->record($request->only(['kind', 'entry_id', 'query', 'module_link']));

            return $this->success('Recorded.', ['id' => (int) $recorded->id], 201);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** GET /insights : an author's view of the last 90 days of their own organisation. */
    public function insights(Request $request): JsonResponse
    {
        try {
            $caller = $this->caller($request);

            return $this->success('Help guide insights.', (new HelpGuideEvents($caller, new HelpGuideReader($caller)))->insights());
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** POST /entries : place an existing document. */
    public function store(Request $request): JsonResponse
    {
        try {
            $caller = $this->caller($request);
            $entry = (new HelpGuideEntries($caller))->create($request->only(['document_id', 'module_link', 'place_link', 'content_type', 'required_link', 'summary', 'sort_order', 'status']));

            return $this->success('The guide is placed.', $this->shapeOf($caller, (int) $entry->id), 201);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** PUT /entries/{entry} */
    public function update(Request $request, int $entry): JsonResponse
    {
        try {
            $caller = $this->caller($request);
            $changed = (new HelpGuideEntries($caller))->update($entry, $request->only(['document_id', 'module_link', 'place_link', 'content_type', 'required_link', 'summary', 'sort_order', 'status']));

            return $this->success('The placement is changed.', $this->shapeOf($caller, (int) $changed->id));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** DELETE /entries/{entry} : the guide comes off the list; the document stays in the Document Library. */
    public function destroy(Request $request, int $entry): JsonResponse
    {
        try {
            (new HelpGuideEntries($this->caller($request)))->delete($entry);

            return $this->success('The guide is taken off.');
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * The same envelope as the rest of Platform Services, with one difference: a refusal that somebody chose the words of is shown as it is, and anything else (a database error is
     * a RuntimeException too) is a fixed sentence with the detail in the log. The platform base would print the SQL, the table names and the bound values on a person's screen.
     */
    protected function handle(Throwable $exception): JsonResponse
    {
        if ($exception instanceof HelpGuideRefusal) {
            return $this->failure($exception->sentence, $exception->status, $exception->errors === [] ? null : $exception->errors);
        }

        if ($exception instanceof ValidationException) {
            $first = collect($exception->errors())->flatten()->first();

            return $this->failure(is_string($first) ? $first : 'Please check what you entered.', 422, $exception->errors());
        }

        if ($exception instanceof \Illuminate\Auth\Access\AuthorizationException) {
            return $this->failure($exception->getMessage(), 403);
        }

        report($exception);

        return $this->failure('The request could not be completed.', 500);
    }

    private function caller(Request $request): HelpGuideCaller
    {
        return HelpGuideCaller::fromScope($this->scope($request));
    }

    private function reader(Request $request): HelpGuideReader
    {
        return new HelpGuideReader($this->caller($request));
    }

    /** The shape of a placement the person has just written, whatever state it is in (a draft is shown to the person who made it). */
    private function shapeOf(HelpGuideCaller $caller, int $entryId): array
    {
        $reader = new HelpGuideReader($caller);
        $row = $reader->access()->byId($entryId);

        if ($row === null) {
            throw HelpGuideRefusal::notFound();
        }

        return $reader->shape($row);
    }

    /** The file name the browser is told: the title, safe for a header, ending in .pdf. */
    private function fileName(object $row): string
    {
        $title = trim((string) ($row->doc_title ?? '')) ?: 'help-guide';
        $safe = trim((string) preg_replace('/[^A-Za-z0-9 _.\-()]/', '', $title)) ?: 'help-guide';

        return $safe . '.pdf';
    }
}
