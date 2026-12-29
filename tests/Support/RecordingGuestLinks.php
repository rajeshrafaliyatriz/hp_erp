<?php

namespace Tests\Support;

use App\Services\Talent\InterviewGuestLinks;

/**
 * InterviewGuestLinks with its ONE mail seam (`transmit`) replaced: a test sees what WOULD have been sent, or makes the "mail server" refuse. Nothing here talks to a mail server, ever.
 * Bind it with `$this->app->instance(InterviewGuestLinks::class, new RecordingGuestLinks())`; the controllers, the model hook and the tests then all hold the same object.
 */
class RecordingGuestLinks extends InterviewGuestLinks
{
    /** @var list<array{tenant: int, to: string, subject: string, body: string}> */
    public array $messages = [];

    /** When set, the "mail server" refuses with this. */
    public ?\Throwable $refuseWith = null;

    protected function transmit(int $tenantId, string $to, string $subject, string $body): void
    {
        if ($this->refuseWith !== null) {
            throw $this->refuseWith;
        }

        $this->messages[] = ['tenant' => $tenantId, 'to' => $to, 'subject' => $subject, 'body' => $body];
    }
}
