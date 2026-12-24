<?php

namespace App\Http\Middleware;

use App\Domain\Fields\Actor;
use App\Services\Fields\ActorFactory;
use App\Services\Fields\Entity;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldRefusal;
use App\Services\Fields\ValueStore;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The ONE place that makes custom fields real on the screens that already save a record (CONTRACT.md section 4): a registry entry names the host routes (`config/fields.php` > `guard`),
 * and for those routes, and only those, this runs around the host.
 *
 * BEFORE the host runs it validates the answers the request carries as `custom_fields` ({ "<field id>": "<answer>" }) against the fields THIS person is given on this screen: type,
 * choices, limits, formats, and "required". If anything is wrong the answer is a 422 with one sentence per field (`errors["custom_fields.<id>"]`) and the host never runs: nothing is
 * written. On a create it also asks for every required field whether or not the request mentioned it, so an older client that knows nothing about custom fields cannot slip round a
 * rule an administrator made.
 *
 * AFTER the host answered 2xx it writes the answers, for the record the host named (a create's new id from its reply, an edit's id from the route), and adds `custom_fields: { saved,
 * ignored, invalid }` to the reply. If writing fails the host's save has already happened, so the reply says so (`custom_fields: { error }`) and the answers can be sent again through
 * the generic route: never a silent loss.
 *
 * WHAT IT DOES NOT DO. It never touches a request that is not an exact method + route match of a registry entry. It does nothing for a caller whose token does not resolve (the host's own
 * authentication answers them). It removes `custom_fields` from the request before the host sees it, so no host can try to insert it into its own table. A host's reply is left byte for byte
 * as it was unless answers were sent.
 *
 * ORDER. As a member of the `api` group it runs before a route's own authentication and rights middleware. That is safe: it only validates before the host, it writes only after the host
 * accepted the request, and the answers it validates are shaped by what the token's owner may see. A person the host would refuse can at worst learn which of their own organisation's
 * answers are malformed.
 */
class CustomFieldsGuard
{
    public const INPUT = 'custom_fields';

    public function __construct(
        private readonly EntityRegistry $registry,
        private readonly ActorFactory $actors,
        private readonly \App\Services\Fields\RecordLocator $records,
        private readonly ValueStore $values,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $match = $route === null ? null : $this->registry->guardMatch($request->method(), $route->uri());

        if ($match === null) {
            return $next($request);
        }

        $actor = $this->actors->fromRequest($request);

        if ($actor === null || $actor->orgId === null) {
            return $next($request);
        }

        /** @var Entity $entity */
        $entity = $match['entity'];
        $entry = $this->entryForRecord($entity, $match['entry'], $actor);
        $surface = (string) $entry['surface'];

        try {
            $answers = $this->take($request);
        } catch (FieldRefusal $refusal) {
            return $this->refuse($refusal->getMessage(), [self::INPUT => [$refusal->getMessage()]]);
        }

        $check = $this->values->validate($entity, $actor, $surface, $answers, $surface === 'edit' ? $this->recordIdForValidation($entity, $request, $entry, $actor) : null);

        if ($check['errors'] !== []) {
            $errors = [];

            foreach ($check['errors'] as $fieldId => $sentence) {
                $errors[self::INPUT . '.' . $fieldId] = [$sentence];
            }

            return $this->refuse('Some custom fields need attention.', $errors);
        }

        $response = $next($request);

        if ($answers === [] || ! $response->isSuccessful()) {
            return $response;
        }

        return $this->withReply($response, $request, $entity, $entry, $actor, $check);
    }

    /**
     * The answers the request carries, taken OUT of every place the host could read them from (so a host that does `$request->all()` never meets them).
     *
     * @return array<int|string, mixed>
     */
    private function take(Request $request): array
    {
        $raw = $request->input(self::INPUT);

        $request->request->remove(self::INPUT);
        $request->query->remove(self::INPUT);

        if ($request->isJson()) {
            $request->json()->remove(self::INPUT);
        }

        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        // A multipart form can only carry text, so its answers may arrive as one JSON string.
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            if (! is_array($decoded)) {
                throw new FieldRefusal('Send the custom field answers as an object of field id to answer.', 422);
            }

            $raw = $decoded;
        }

        if (! is_array($raw)) {
            throw new FieldRefusal('Send the custom field answers as an object of field id to answer.', 422);
        }

        return $raw;
    }

    /**
     * @param  array<string, string>  $entry
     * @param  array{errors: array<int, string>, ignored: list<int>, clean: array<int, ?string>}  $check
     */
    private function withReply(Response $response, Request $request, Entity $entity, array $entry, Actor $actor, array $check): Response
    {
        if (! $response instanceof JsonResponse) {
            return $response;
        }

        $decoded = json_decode($response->getContent());

        if (! $decoded instanceof \stdClass) {
            return $response;
        }

        try {
            $recordId = $this->recordIdOf($request, $decoded, $entry);

            if ($recordId === null) {
                throw new FieldRefusal('The save worked, but the new record\'s number could not be read, so its custom fields were not saved.', 500);
            }

            $saved = $this->values->persistForRecord($entity, $actor, $recordId, $check['clean'], ($entry['surface'] ?? '') === 'create');
            $decoded->{self::INPUT} = ['saved' => $saved, 'ignored' => $check['ignored'], 'invalid' => new \stdClass()];
        } catch (FieldRefusal $e) {
            $decoded->{self::INPUT} = ['error' => $e->getMessage() . ' Send the custom field answers again from the record\'s page.'];
        } catch (Throwable $e) {
            report($e);
            $decoded->{self::INPUT} = ['error' => 'The save worked, but the custom fields could not be saved. Send them again from the record\'s page.'];
        }

        $response->setContent(json_encode($decoded, $response->getEncodingOptions()));

        return $response;
    }

    /** The record an EDIT is about, from the route's own parameter (never from the body); null when the route has none. @param array<string, string> $entry */
    private function routeRecordId(Request $request, array $entry): ?int
    {
        if (isset($entry['id_from_input'])) {
            $id = data_get($request->all(), (string) $entry['id_from_input']);

            return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
        }

        $id = $request->route((string) ($entry['id_param'] ?? 'id'));

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /** A singleton host route may create its organisation row on the first save and edit it thereafter. */
    private function entryForRecord(Entity $entity, array $entry, Actor $actor): array
    {
        if (($entry['record_lookup'] ?? null) !== 'organisation' || $actor->orgId === null) {
            return $entry;
        }

        if ($this->records->firstIdInOrg($entity, $actor->orgId) !== null) {
            $entry['surface'] = (string) ($entry['existing_surface'] ?? 'edit');
        }

        return $entry;
    }

    private function recordIdForValidation(Entity $entity, Request $request, array $entry, Actor $actor): ?int
    {
        if (($entry['record_lookup'] ?? null) === 'organisation' && $actor->orgId !== null) {
            return $this->records->firstIdInOrg($entity, $actor->orgId);
        }

        return $this->routeRecordId($request, $entry);
    }

    /** @param array<string, string> $entry */
    private function recordIdOf(Request $request, \stdClass $reply, array $entry): ?int
    {
        $id = isset($entry['id_from'])
            ? data_get($reply, (string) $entry['id_from'])
            : $this->routeRecordId($request, $entry);

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /** @param array<string, list<string>> $errors */
    private function refuse(string $message, array $errors): JsonResponse
    {
        // `status: 0` is the shape the employee and CRM screens already read; `success: false` is the platform's. Both, so either kind of screen understands it.
        return response()->json(['status' => 0, 'success' => false, 'message' => $message, 'data' => null, 'errors' => $errors], 422);
    }
}
