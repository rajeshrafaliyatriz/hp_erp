<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Communication\Api\AccountTester;
use App\Domain\Communication\Api\AccountView;
use App\Domain\Communication\Api\AccountWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The Accounts tab (CONTRACT.md 9 and 9a): the list, add, change, remove and test of the mailboxes, SMS gateways and WhatsApp numbers an organisation sends through.
 *
 * Thin: reading is `AccountView`, writing is `AccountWriter` (the same rules the existing Settings > Delivery screen writes with), the Test button is `AccountTester`. A key of
 * another organisation is a 404 in `AccountWriter::parse` before anything else happens, and nothing here ever answers with a secret.
 */
class CommunicationAccountController extends CommunicationBaseController
{
    public function __construct(
        private readonly AccountView $view,
        private readonly AccountWriter $writer,
        private readonly AccountTester $tester,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);

            return $this->success('Accounts.', $this->view->list($tenant, $this->zone($tenant), $this->can($request)));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);
            $channel = (string) $request->input('channel', '');
            $fields = $this->fields($request);

            $key = $this->writer->create($tenant, $this->actor($request)->userId, $channel, $this->label($request), $fields);

            return $this->success('Saved.', ['account' => $this->row($request, $tenant, $key)], 201);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function update(Request $request, string $key): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);
            $this->writer->update($tenant, $this->actor($request)->userId, $key, $this->label($request), $this->fields($request));

            return $this->success('Saved.', ['account' => $this->row($request, $tenant, $key)]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function destroy(Request $request, string $key): JsonResponse
    {
        try {
            $this->writer->remove($this->tenant($request), $key);

            return $this->success('Removed.', ['removed' => true]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function test(Request $request, string $key): JsonResponse
    {
        try {
            $tenant = $this->tenant($request);
            [$kind, $id] = $this->writer->parse($tenant, $key);
            $to = $request->input('to');

            $result = $this->tester->test($tenant, $this->actor($request)->userId, $kind, $id, $key, is_string($to) ? $to : null, $this->zone($tenant));

            return $this->success($result['sentence'], $result);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    /** @return array<string, mixed> */
    private function fields(Request $request): array
    {
        $fields = $request->input('fields', []);

        if (! is_array($fields)) {
            throw \App\Domain\Communication\Api\Refusal::invalid('Nothing was saved.', ['fields' => 'The settings could not be read.']);
        }

        return $fields;
    }

    private function label(Request $request): ?string
    {
        $label = $request->input('label');

        return is_string($label) && trim($label) !== '' ? trim($label) : null;
    }

    /** @return array<string, mixed>|null the account as the list shows it, after a write */
    private function row(Request $request, int $tenant, string $key): ?array
    {
        return $this->view->one($tenant, $key, $this->zone($tenant), $this->can($request));
    }
}
