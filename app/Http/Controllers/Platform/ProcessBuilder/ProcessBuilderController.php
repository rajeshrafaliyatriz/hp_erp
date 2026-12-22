<?php

namespace App\Http\Controllers\Platform\ProcessBuilder;

use App\Domain\Process\Authority\Actor;
use App\Domain\Process\Authority\ProcessForbidden;
use App\Domain\Process\Engine\ProcessRefusal;
use App\Domain\Process\Library\PlainText;
use App\Domain\Process\Library\ProcessConflict;
use App\Domain\Process\Library\ProcessInvalid;
use App\Domain\Process\Library\ProcessNotFound;
use App\Http\Controllers\Platform\PlatformController;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Shared base of the Process builder API (Docs/platform-services/process-builder/CONTRACT.md section 5): the product's usual envelope `{success, message, data, errors}`, and
 * one place that turns what the domain says into the right answer.
 *
 * THIN ON PURPOSE. Every rule (who may do what, what a valid process is, what a save does) lives in `App\Domain\Process` and is tested there; a controller reads the request,
 * asks, and answers. The organisation and the person come from the token (`Actor`), never from the request.
 *
 *   not found    404   another organisation's id, a deleted one, and one the person may not see: all the same answer
 *   forbidden    403   something the person can see but may not do
 *   conflict     409   somebody saved first
 *   invalid      422   the request cannot be done as asked; `errors` says where
 *   a RuntimeException from the engine is a refusal in plain words: 422 with its sentence
 */
abstract class ProcessBuilderController extends PlatformController
{
    protected function actor(Request $request): Actor
    {
        return Actor::fromRequest($request);
    }

    /**
     * @param  Closure(): mixed  $work  the data to answer with, or a `Reply` when the message or the status depends on what happened
     */
    protected function answer(Closure $work, string $message = 'OK', int $status = 200): JsonResponse
    {
        try {
            $data = $work();
            if ($data instanceof Reply) {
                return $this->success($data->message, $data->data, $data->status);
            }

            return $this->success($message, $data, $status);
        } catch (ProcessNotFound $e) {
            return $this->failure($e->getMessage(), 404);
        } catch (ProcessForbidden $e) {
            return $this->failure($e->getMessage(), 403);
        } catch (ProcessConflict $e) {
            return $this->failure($e->getMessage(), 409);
        } catch (ProcessInvalid $e) {
            return $this->failure($e->getMessage(), 422, $e->errors());
        } catch (ProcessRefusal $e) {
            // The engine's own refusal: its sentence and its status as it meant them, with what else the person could do (the ways a decision may go) in `errors`.
            return $this->failure($e->getMessage(), $e->status, $e->errors === [] ? null : $e->errors);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** A positive whole number or null: for ids and counts read from a request. */
    protected function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** Words from a request as one clean line: anything that is not plain text (a list, an object) is "no words" rather than an error deep in a helper. */
    protected function text(mixed $value, int $max): string
    {
        return PlainText::line(is_scalar($value) ? (string) $value : '', $max);
    }
}
