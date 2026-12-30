<?php

namespace App\Http\Controllers\Api\Signals;

use App\Domain\Gtm\Outreach\EmailCopies;
use App\Domain\Gtm\Outreach\Suppressions;
use App\Domain\Signals\Outreach\DirectEmailSend;
use App\Domain\Signals\Outreach\OutreachDirectory;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The one call of the Outreach tab that sends (30 Dec 2026, docs/agentic-crm/briefs/OUTREACH-EMAIL-CONTRACT.md): the send box's E-mail, now through the gated send of the GTM engine instead of the
 * Next route that has no safeguards. It is a controller of its own so that SignalOutreachController can keep saying that nothing in it sends.
 *
 * Tenant and user come from the token only. This class checks the REQUEST (shape, the Cc and Bcc lists, the suppression list for the copied addresses); everything about each PERSON and the
 * message is in DirectEmailSend, and every condition of the real send is in OutreachMailer.
 */
class SignalOutreachSendController extends Controller
{
    use ResolvesApiIdentity;

    public function __construct(private readonly DirectEmailSend $send)
    {
    }

    public function email(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);
        if (! is_array($identity)) {
            return $identity;
        }
        if (! OutreachDirectory::ready()) {
            return response()->json(['status' => 0, 'code' => 'not_set_up', 'message' => 'The Outreach tab is not set up on this server yet (its database change has not been applied).'], 503);
        }

        $v = Validator::make($request->all(), [
            // The count of people is checked below, in words and with a code; these caps only stop an absurd request.
            'person_ids' => 'sometimes|array|max:500', 'person_ids.*' => 'integer|min:1',
            'message_ids' => 'sometimes|array|max:500', 'message_ids.*' => 'integer|min:1',
            'subject' => 'required|string|max:255', 'body' => 'required|string|min:20|max:20000',
            'messages' => 'sometimes|array|max:500', 'messages.*' => 'array',
            'messages.*.subject' => 'sometimes|nullable|string|max:255', 'messages.*.body' => 'sometimes|nullable|string|min:20|max:20000',
            'cc' => 'sometimes|array|max:100', 'cc.*' => 'string|max:191',
            'bcc' => 'sometimes|array|max:100', 'bcc.*' => 'string|max:191',
        ]);
        if ($v->fails()) {
            return response()->json(['status' => 0, 'message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }
        $d = $v->validated();

        $messageIds = [];
        foreach ((array) ($d['message_ids'] ?? []) as $personId => $draftId) {
            if (! ctype_digit((string) $personId) || (int) $personId < 1) {
                return response()->json(['status' => 0, 'code' => 'bad_message_ids', 'message' => 'message_ids must be keyed by person id.'], 422);
            }
            $messageIds[(int) $personId] = (int) $draftId;
        }
        $perPerson = [];
        foreach ((array) ($d['messages'] ?? []) as $personId => $text) {
            if (! ctype_digit((string) $personId) || (int) $personId < 1) {
                return response()->json(['status' => 0, 'code' => 'bad_messages', 'message' => 'messages must be keyed by person id.'], 422);
            }
            $perPerson[(int) $personId] = ['subject' => $text['subject'] ?? null, 'body' => $text['body'] ?? null];
        }
        $personIds = array_values(array_unique(array_map('intval', (array) ($d['person_ids'] ?? []))));
        $everyone = array_values(array_unique(array_merge($personIds, array_keys($messageIds))));
        if ($everyone === []) {
            return response()->json(['status' => 0, 'code' => 'no_people', 'message' => 'Choose at least one person to send to.'], 422);
        }
        if (count($everyone) > DirectEmailSend::MAX_PEOPLE) {
            return response()->json(['status' => 0, 'code' => 'too_many_people', 'message' => 'Send to at most '.DirectEmailSend::MAX_PEOPLE.' people at a time.'], 422);
        }

        // Cc and Bcc are checked once for the whole request, so a bad or suppressed address stops everything before anything goes out.
        $cc = EmailCopies::clean((array) ($d['cc'] ?? []));
        $bcc = EmailCopies::clean((array) ($d['bcc'] ?? []));
        if ($problem = EmailCopies::problem($cc, $bcc)) {
            return response()->json(['status' => 0] + $problem, 422);
        }
        $tenant = (int) $identity['sub_institute_id'];
        if ($blocked = app(Suppressions::class)->among($tenant, array_merge($cc, $bcc))) {
            return response()->json(['status' => 0, 'code' => 'copy_suppressed', 'message' => 'The address '.$blocked[0].' is on the suppression list, so it cannot be copied. Remove it to send.'], 422);
        }

        $r = $this->send->run($tenant, (int) $identity['user_id'], $personIds, $messageIds, (string) $d['subject'], (string) $d['body'], $perPerson, $cc, $bcc);

        return response()->json(['status' => 1, 'message' => $r['message'], 'data' => ['sent' => $r['sent'], 'failed' => $r['failed'], 'skipped' => $r['skipped'], 'results' => $r['results']]]);
    }
}
