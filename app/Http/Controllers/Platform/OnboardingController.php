<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Onboarding\Errors\OnboardingForbidden;
use App\Domain\Onboarding\Errors\OnboardingInvalid;
use App\Domain\Onboarding\Errors\OnboardingNotFound;
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Viewer;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Onboarding (Platform Services): the steps a person may see and how far they have got (Docs/platform-services/onboarding/CONTRACT.md section 6).
 *
 * THIN ON PURPOSE. Every rule (what a person may see, what is done, what may be skipped) lives in `App\Domain\Onboarding` and is tested there. This class turns the token's
 * own scope into a `Viewer` and a domain answer into the product's usual envelope. Identity comes from the token (`AiContextHydrator`), never from the request: not the
 * organisation, not the user, not the profile, not the role.
 *
 * Four of the five routes need only the token, because what a person may see is decided step by step from their own rights. Only `people` carries a route right, because it
 * lets one person read another's progress.
 */
class OnboardingController extends PlatformController
{
    private const MAX_SEEN = 20;

    protected function service(): OnboardingService
    {
        return new OnboardingService();
    }

    protected function viewer(Request $request): Viewer
    {
        return Viewer::fromScope($this->scope($request));
    }

    /**
     * Run a handler and turn the domain's refusals into the plain answers a screen shows. An unexpected failure is reported and answered as a generic 500: a database
     * error is a RuntimeException to PHP, so it must be caught before the shared `handle()`, which would show its message.
     *
     * @param  Closure(): array<string, mixed>  $work
     */
    protected function answer(Closure $work, string $message = 'OK'): JsonResponse
    {
        try {
            return $this->success($message, $work());
        } catch (OnboardingNotFound $e) {
            return $this->failure($e->getMessage(), 404);
        } catch (OnboardingInvalid $e) {
            return $this->failure($e->getMessage(), 422, ['action' => [$e->getMessage()]]);
        } catch (OnboardingForbidden $e) {
            return $this->failure($e->getMessage(), 403);
        } catch (QueryException $e) {
            report($e);

            return $this->failure('The request could not be completed.', 500);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** GET /overview?module= : this person's journeys with progress. */
    public function overview(Request $request): JsonResponse
    {
        $module = $request->query('module');

        return $this->answer(fn () => $this->service()->overview($this->viewer($request), is_string($module) && $module !== '' ? $module : null));
    }

    /** GET /journeys/{module} : the steps of one journey. Not found when this person may see none of them. */
    public function journey(Request $request, string $module): JsonResponse
    {
        return $this->answer(fn () => $this->service()->journey($this->viewer($request), $module));
    }

    /** POST /steps/{key} : skip, acknowledge or reopen one step. */
    public function step(Request $request, string $key): JsonResponse
    {
        return $this->answer(function () use ($request, $key) {
            $action = $request->input('action');
            $note = $request->input('note');

            // The service answers "not found" for a step this person cannot see BEFORE it judges the action, so a malformed body cannot tell a hidden step from an unknown one.
            if ($note !== null && ! is_string($note)) {
                throw new OnboardingInvalid('The note must be text.');
            }

            return $this->service()->setState($this->viewer($request), $key, is_string($action) ? $action : '', $note);
        }, 'Saved.');
    }

    /** POST /seen : mark journeys as opened. */
    public function seen(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $modules = $request->input('modules');

            if (! is_array($modules) || array_filter($modules, fn ($module) => ! is_string($module)) !== []) {
                throw new OnboardingInvalid('Send the journeys to mark as a list of names.');
            }

            return $this->service()->markSeen($this->viewer($request), array_slice(array_values($modules), 0, self::MAX_SEEN));
        });
    }

    /** GET /people?module=&page= : everyone in the organisation with their progress (management only; the route asks for the right). */
    public function people(Request $request): JsonResponse
    {
        $module = $request->query('module');

        return $this->answer(fn () => $this->service()->people(
            $this->viewer($request),
            is_string($module) && $module !== '' ? $module : null,
            $this->page($request),
        ));
    }
}
