<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Mail;
use App\Mail\NewsletterMail;
use App\Jobs\SendNewsletterJob;
use Carbon\Carbon;

class NewsletterController extends Controller implements HasMiddleware
{
    /** One call mails at most this many addresses (COM-008): a bigger list is sent in parts, by a person who meant to. */
    public const MAX_RECIPIENTS = 50;

    /**
     * WHO MAY CALL THIS: AN ADMINISTRATOR OR HR, AND NOBODY ELSE (COM-008).
     *
     * The route (`POST /api/newsletter/send`) carries only `api.token`, so until now any signed-in user, an Employee profile included, could mail any list of
     * addresses from the platform's own mail account. The route file is not changed: the gate travels with the controller, as the very same `profile:admin,hr`
     * middleware the Delivery settings routes use. It answers 401 without a token and 403 with a plain sentence for any other kind of caller, and it resolves the
     * caller through RoleKey (never the raw `role_key` column, which is NULL on most live profiles).
     *
     * @return array<int, string>
     */
    public static function middleware(): array
    {
        return ['profile:admin,hr'];
    }

    public function sendNewsletter(Request $request)
    {
        $data = $request->all();

        $recipients = $data['test_mode'] ? $data['test_emails'] : $data['emails'];

        if (empty($recipients)) {
            return response()->json(['error' => 'No recipients specified'], 400);
        }

        // Before the mail gate on purpose: a list that is too long or has a bad address is refused whatever the platform-wide switch says.
        $refusal = $this->recipientsRefusal($recipients);
        if ($refusal !== null) {
            return response()->json(['status' => 0, 'message' => $refusal], 422);
        }

        $subject = $data['subject_override'] ?? $this->extractSubjectFromBody($data['body']) ?? 'Newsletter';

        // THE GATE. "Email is off" was a property of ONE file out of seven until
        // 2026-08-13; this route sent regardless. Refused OUT LOUD rather than
        // dropped, because a send that vanishes silently is indistinguishable
        // from one that was delivered.
        if (!\App\Support\MailGate::allowed()) {
            return response()->json(['status' => 0, 'message' => \App\Support\MailGate::reason()], 503);
        }

        if ($data['send_immediately']) {
            // Send immediately
            Mail::to($recipients)->send(new NewsletterMail($data['body'], $data['cta_link'], $data['cta_text'], $subject));
            return response()->json(['message' => 'Newsletter sent immediately']);
        } elseif ($data['scheduled_time']) {
            // Schedule for later
            $scheduledTime = Carbon::parse($data['scheduled_time']);
            SendNewsletterJob::dispatch($data, $recipients)->delay($scheduledTime);
            return response()->json(['message' => 'Newsletter scheduled']);
        } else {
            return response()->json(['error' => 'Neither send_immediately nor scheduled_time specified'], 400);
        }
    }

    /**
     * A sentence saying what is wrong with the list, or null when it is fine: at most MAX_RECIPIENTS entries, each one an address (a string, or an array with an `email`).
     * Addresses are judged as written, not trimmed: Mail::to() would reject "a@b.test " later as a server error, so it is refused here, by name.
     *
     * @param  mixed  $recipients
     */
    private function recipientsRefusal($recipients): ?string
    {
        $list = is_array($recipients) ? array_values($recipients) : [$recipients];

        if (count($list) > self::MAX_RECIPIENTS) {
            return 'A newsletter can go to at most ' . self::MAX_RECIPIENTS . ' addresses at a time. Send the list in smaller parts.';
        }

        $bad = [];
        foreach ($list as $entry) {
            $address = is_array($entry) ? ($entry['email'] ?? null) : $entry;

            if (!is_string($address) || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                $bad[] = is_string($address) ? mb_substr($address, 0, 60) : '(not an address)';
            }
        }

        if ($bad !== []) {
            return 'These are not valid e-mail addresses: ' . implode(', ', array_slice($bad, 0, 5))
                . (count($bad) > 5 ? ' and ' . (count($bad) - 5) . ' more' : '')
                . '. Fix or remove them and send again.';
        }

        return null;
    }

    private function extractSubjectFromBody($body)
    {
        // Extract subject from body if present
        if (preg_match('/Subject:\s*(.+?)\n/', $body, $matches)) {
            return trim($matches[1]);
        }
        return null;
    }
}