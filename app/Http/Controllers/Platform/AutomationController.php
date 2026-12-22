<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Service\AutomationConflict;
use App\Domain\Automation\Service\AutomationForbidden;
use App\Domain\Automation\Service\AutomationInvalid;
use App\Domain\Automation\Service\AutomationNotFound;
use App\Domain\Automation\Service\AutomationQuery;
use App\Domain\Automation\Service\AutomationService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Workflows and Schedules: the definitions (CONTRACT.md section 10).
 *
 * THIN ON PURPOSE. Every rule (who may do what, what a valid definition is, how a schedule moves on) lives in the domain classes and is tested there; this
 * class turns a request into a call and a domain answer into the product's usual envelope. It reads the organisation and the person from the token's scope
 * (`AiContextHydrator`), never from the request, so a caller cannot name someone else's organisation.
 *
 * The gate on the routes is per verb (view to read, add to create, edit to change, delete to archive), unlike the older Workflow routes, which used `view` for
 * writes (WS-025). A personal-workflow person holds only the personal right, which the same middleware accepts as an alternative.
 */
class AutomationController extends PlatformController
{
    protected function service(): AutomationService
    {
        return new AutomationService(ProviderRegistry::shared());
    }

    protected function query(): AutomationQuery
    {
        return new AutomationQuery(ProviderRegistry::shared(), $this->service());
    }

    protected function caller(Request $request): Caller
    {
        return Caller::fromScope($this->scope($request));
    }

    /**
     * Run a handler and turn the domain's own refusals into the plain answers a screen shows. Anything unexpected is logged and answered as a generic 500 by
     * the shared `handle()`, which never returns internals.
     *
     * @param  Closure(): array<string, mixed>|null  $work
     */
    protected function answer(Closure $work, string $message = 'OK', int $status = 200): JsonResponse
    {
        try {
            return $this->success($message, $this->mapsAsObjects($work()), $status);
        } catch (AutomationInvalid $e) {
            return $this->failure($e->getMessage(), 422, $e->errors());
        } catch (AutomationForbidden $e) {
            return $this->failure($e->getMessage(), 403);
        } catch (AutomationNotFound $e) {
            return $this->failure($e->getMessage(), 404);
        } catch (AutomationConflict $e) {
            return $this->failure($e->getMessage(), 409);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /**
     * The fields whose empty value is a MAP (field => sentence) must leave as `{}`, not `[]`. PHP cannot tell an empty map from an empty list; JSON, and the
     * screen's types, can. A client that reads `problems['steps']` is fine either way; one that checks the shape, or a typed one, is not.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mapsAsObjects(array $data): array
    {
        if (array_key_exists('problems', $data) && $data['problems'] === []) {
            $data['problems'] = new \stdClass();
        }

        return $data;
    }

    // ─── reads ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->query()->list($this->caller($request), $request->only(['module', 'scope', 'status', 'trigger', 'q', 'mine', 'page', 'limit'])));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->query()->show($this->caller($request), $id));
    }

    public function registry(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->query()->registry($this->caller($request)));
    }

    public function health(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->query()->health($this->caller($request)));
    }

    // ─── writes ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function store(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->service()->create($this->caller($request), $request->only(['name', 'description', 'module', 'scope_type', 'scope_ref', 'definition', 'template_key'])), 'Saved as a draft.', 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->service()->update($this->caller($request), $id, $request->only(['name', 'description', 'definition'])), 'Saved.');
    }

    public function activate(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->service()->activate($this->caller($request), $id), 'The workflow is on.');
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->service()->pause($this->caller($request), $id), 'The workflow is paused.');
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        return $this->answer(fn () => $this->service()->resume($this->caller($request), $id), 'The workflow is on again.');
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        return $this->answer(function () use ($request, $id) {
            $this->service()->archive($this->caller($request), $id);

            return ['id' => $id];
        }, 'The workflow was archived.');
    }

    public function run(Request $request, int $id): JsonResponse
    {
        $key = $request->input('idempotency_key') ?? $request->header('Idempotency-Key');

        return $this->answer(fn () => $this->service()->runNow($this->caller($request), $id, is_string($key) ? $key : null), 'The run was started.', 202);
    }

    public function preview(Request $request): JsonResponse
    {
        return $this->answer(fn () => $this->service()->preview($this->caller($request), $request->only(['scope_type', 'scope_ref', 'definition', 'sample_user_id'])));
    }
}
