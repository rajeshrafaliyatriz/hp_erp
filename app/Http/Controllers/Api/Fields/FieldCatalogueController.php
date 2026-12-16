<?php

namespace App\Http\Controllers\Api\Fields;

use App\Services\Fields\ActorFactory;
use App\Services\Fields\Catalogue;
use App\Services\Fields\EntityRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * What exists (`GET /catalogue`) and what one kind of record looks like to the editor (`GET /forms/{entity}`). Both are reads, gated by the Field settings view right.
 */
class FieldCatalogueController extends FieldsController
{
    public function __construct(EntityRegistry $registry, ActorFactory $actors, private readonly Catalogue $catalogue)
    {
        parent::__construct($registry, $actors);
    }

    public function catalogue(Request $request): JsonResponse
    {
        try {
            $module = trim((string) $request->query('module', ''));

            return $this->success('Field settings.', $this->catalogue->build($this->actor($request), $module !== '' ? $module : null));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function form(Request $request, string $entity): JsonResponse
    {
        try {
            $surface = trim((string) $request->query('surface', 'create'));

            return $this->success('Field settings.', $this->catalogue->form($this->actor($request), $this->entity($entity), $surface));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
