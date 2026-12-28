<?php

namespace App\Http\Controllers\Api\Portal;

use App\Domain\CustomerPortal\Auth\PortalThrottle;
use App\Domain\CustomerPortal\PortalTickets;
use App\Domain\CustomerPortal\TicketConversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/** Support, as the customer sees it (docs/customer-portal/CONTRACT.md section 5). Without the tickets permission none of it exists. */
class TicketController extends PortalApiController
{
    public function index(Request $request): JsonResponse
    {
        $who = $this->who($request);
        $status = $request->query('status');

        return $who->tickets ? $this->ok('Your tickets.', PortalTickets::list($who, is_string($status) ? $status : 'all')) : $this->notFound();
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $who = $this->who($request);
        $ticket = $who->tickets ? PortalTickets::find($who, $id) : null;

        return $ticket === null ? $this->notFound() : $this->ok('Ticket.', PortalTickets::detail($who, $ticket));
    }

    public function store(Request $request): JsonResponse
    {
        $who = $this->who($request);

        if (! $who->tickets) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), [
            'subject' => 'required|string|max:191',
            'description' => 'required|string|max:10000',
            'priority' => 'nullable|string|in:' . implode(',', PortalTickets::PRIORITIES),
            'productId' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $files = $this->files($request);

        if (($problem = TicketConversation::fileProblem($files)) !== null) {
            return $this->fail($problem);
        }
        if (PortalThrottle::over('ticket', (string) $who->accountId, 10, 600)) {
            return $this->fail('You have raised several tickets in a short time. Please wait a few minutes.', 429);
        }

        $ticketId = PortalTickets::create(
            $who,
            (string) $request->input('subject'),
            (string) $request->input('description'),
            (string) ($request->input('priority') ?: 'Normal'),
            $request->filled('productId') ? (int) $request->input('productId') : null,
            $files,
        );

        if ($ticketId === null) {
            return $this->fail('That product is not on your account.');
        }

        return $this->ok('Your ticket was raised.', PortalTickets::detail($who, PortalTickets::find($who, $ticketId)), 201);
    }

    public function reply(Request $request, int $id): JsonResponse
    {
        $who = $this->who($request);
        $ticket = $who->tickets ? PortalTickets::find($who, $id) : null;

        if ($ticket === null) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), ['message' => 'required|string|max:10000']);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first());
        }

        $files = $this->files($request);

        if (($problem = TicketConversation::fileProblem($files)) !== null) {
            return $this->fail($problem);
        }
        if (PortalThrottle::over('reply', (string) $who->accountId, 30, 600)) {
            return $this->fail('You have sent several replies in a short time. Please wait a few minutes.', 429);
        }

        PortalTickets::reply($who, $ticket, (string) $request->input('message'), $files);

        return $this->ok('Your reply was sent.', PortalTickets::detail($who, PortalTickets::find($who, $id)));
    }

    public function file(Request $request, int $id, int $fileId): Response
    {
        $who = $this->who($request);
        $ticket = $who->tickets ? PortalTickets::find($who, $id) : null;
        $file = $ticket === null ? null : TicketConversation::find($who->tenant, $id, $fileId, true);

        return ($file === null ? null : TicketConversation::download($file)) ?? $this->notFound();
    }

    /** @return list<UploadedFile> the multipart `files[]` (one file is accepted without the brackets too) */
    private function files(Request $request): array
    {
        $files = $request->file('files');
        $files = $files === null ? [] : (is_array($files) ? $files : [$files]);

        return array_values(array_filter($files));
    }
}
