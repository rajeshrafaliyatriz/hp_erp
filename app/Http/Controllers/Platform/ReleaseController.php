<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Releases\Errors\ReleaseConflict;
use App\Domain\Releases\Errors\ReleaseForbidden;
use App\Domain\Releases\Errors\ReleaseInvalid;
use App\Domain\Releases\Errors\ReleaseNotFound;
use App\Domain\Releases\ReleaseReader;
use App\Domain\Releases\ReleaseWriter;
use App\Domain\Releases\Viewer;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Releases and Version docs (Platform Services): the numbered versions of the product, what changed in each and the documents that go with them
 * (Docs/platform-services/releases/CONTRACT.md section 6).
 *
 * THIN ON PURPOSE. Every rule (who sees which release and which line, what a status may become, what a save may carry) lives in `App\Domain\Releases` and is tested there. This class
 * turns the token's own scope into a `Viewer` and a domain answer into the product's usual envelope. Identity comes from the token (`AiContextHydrator`), never from the request: not
 * the organisation, not the user, not the profile, not whether the person is a platform owner.
 *
 * The reading routes need only the token: what a person may see is decided line by line, from their own menu rights. The writing routes (and `modules`, which feeds the editor) sit
 * behind `platform.owner`, which answers 404 to everybody else, and the service asks again.
 */
class ReleaseController extends PlatformController
{
    protected function reader(): ReleaseReader
    {
        return new ReleaseReader();
    }

    protected function writer(): ReleaseWriter
    {
        return new ReleaseWriter();
    }

    protected function viewer(Request $request): Viewer
    {
        return Viewer::fromScope($this->scope($request));
    }

    /**
     * Run a handler and turn the domain's refusals into the plain answers a screen shows. An unexpected failure is reported and answered as a generic 500: a database error is a
     * RuntimeException to PHP, so it must be caught before the shared `handle()`, which would show its message.
     *
     * @param  Closure(): mixed  $work
     */
    protected function answer(Closure $work, string $message = 'OK', int $status = 200): JsonResponse
    {
        try {
            return $this->success($message, $work(), $status);
        } catch (ReleaseNotFound|ReleaseForbidden $e) {
            // an owner-only operation does not admit that it exists: "not allowed" is answered as "not found"
            return $this->failure($e->getMessage(), 404);
        } catch (ReleaseConflict $e) {
            return $this->failure($e->getMessage(), 409);
        } catch (ReleaseInvalid $e) {
            return $this->failure($e->getMessage(), 422, $e->errors());
        } catch (QueryException $e) {
            report($e);

            return $this->failure('The request could not be completed.', 500);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    // ─── reading ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** GET /summary : the current version, what is coming, the number published and the modules to filter by. */
    public function summary(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->reader()->summary($this->viewer($request)));
    }

    /** GET /?status=&page=&per_page= : releases, newest first. */
    public function index(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $status = $request->query('status');
            $page = min(100000, $this->page($request));
            $perPage = max(1, min(ReleaseReader::MAX_PER_PAGE, (int) $request->query('per_page', ReleaseReader::DEFAULT_PER_PAGE)));

            $result = $this->reader()->list($this->viewer($request), is_string($status) ? $status : null, $page, $perPage);

            return $this->paged($result['rows'], $result['total'], $page, $perPage);
        });
    }

    /** GET /{version}?include=docs : one release; a platform owner may ask for the text of every document too. */
    public function show(Request $request, string $version): JsonResponse
    {
        return $this->answer(fn () => $this->reader()->show($this->viewer($request), $version, $request->query('include') === 'docs'));
    }

    /** GET /{version}/docs/{slug} : one document, with the one before and the one after it. */
    public function doc(Request $request, string $version, string $slug): JsonResponse
    {
        return $this->answer(fn () => $this->reader()->doc($this->viewer($request), $version, $slug));
    }

    /** GET /search?q=&version= : words in the lines and documents this person may read. */
    public function search(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $query = $request->query('q');
            $version = $request->query('version');

            if ($query !== null && ! is_string($query)) {
                throw ReleaseInvalid::field('q', 'Search for words, not a list');
            }

            if ($version !== null && ! is_string($version)) {
                throw ReleaseInvalid::field('version', 'That is not a version number');
            }

            return $this->reader()->search($this->viewer($request), (string) $query, $version);
        });
    }

    // ─── platform owners ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** GET /modules : the modules a line may be filed under. */
    public function modules(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->reader()->modules($this->viewer($request)));
    }

    /** POST / : a new draft. */
    public function store(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->writer()->create($this->viewer($request), $this->body($request)), 'Created', 201);
    }

    /** PUT /{id} : save the details, changes and documents the request carries. */
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->writer()->update($this->viewer($request), $id, $this->body($request)), 'Saved');
    }

    /** POST /{id}/status {to, reason?, rev?} : schedule, publish, withdraw, restore or move back to draft. A `rev` that is not the release's current one is a 409 and nothing changes. */
    public function status(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $body = $this->body($request);

            return $this->writer()->setStatus($this->viewer($request), $id, $body['to'] ?? null, $body['reason'] ?? null, $body['rev'] ?? null);
        }, 'Saved');
    }

    /** DELETE /{id} : delete a draft. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->writer()->delete($this->viewer($request), $id), 'Deleted');
    }

    /**
     * What the person sent as the body of the request: an object, never the query string (a `?status=published` on a save must not be mistaken for a field).
     *
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $body = $request->isJson() ? $request->json()->all() : $request->request->all();

        if (! is_array($body) || ($body !== [] && array_is_list($body))) {
            throw ReleaseInvalid::field('release', 'Send the details of the release as an object');
        }

        return $body;
    }
}
