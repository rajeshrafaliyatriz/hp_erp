<?php

namespace App\Http\Controllers\Api\Fields;

use App\Domain\Fields\Actor;
use App\Http\Controllers\Platform\PlatformController;
use App\Services\Fields\ActorFactory;
use App\Services\Fields\Entity;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldRefusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Shared base of the Field settings API (`routes/fields.php`). It uses the platform's own envelope (`success`, `message`, `data`, `errors`) and error mapper, and adds the two things this
 * feature needs that the platform's scope does not give:
 *
 * - WHO IS ASKING comes from the token's owner and from nothing the caller typed (rule R5): `ActorFactory`. The platform's `scope()` lets a platform owner, or an account with no
 *   organisation, name any organisation in a header, and this feature is exactly where that must not happen. Nothing in this API calls `scope()`.
 * - A REFUSAL (`FieldRefusal`) keeps its own status and its per-field sentences.
 */
abstract class FieldsController extends PlatformController
{
    public function __construct(protected readonly EntityRegistry $registry, protected readonly ActorFactory $actors)
    {
    }

    protected function actor(Request $request): Actor
    {
        $actor = $this->actors->fromRequest($request);

        if ($actor === null) {
            throw new FieldRefusal('Sign in again to continue.', 401);
        }

        return $actor;
    }

    protected function entity(string $key): Entity
    {
        $entity = $this->registry->find($key);

        if ($entity === null) {
            throw FieldRefusal::notFound('Custom fields cannot be added to that kind of record.');
        }

        return $entity;
    }

    protected function handle(Throwable $exception): JsonResponse
    {
        if ($exception instanceof FieldRefusal) {
            return $this->failure($exception->getMessage(), $exception->status, $exception->errors);
        }

        return parent::handle($exception);
    }
}
