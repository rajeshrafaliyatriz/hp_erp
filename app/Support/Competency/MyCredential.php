<?php

namespace App\Support\Competency;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * THE RULES FOR A CREDENTIAL A PERSON SUBMITS THEMSELVES (PL4a, 7 Dec 2026; owner decision DEC20 = A: "an employee can submit a credential for HR to verify").
 *
 * Until now only HR could add a row to the certification register, so a person who held a certificate could not say so. Now they can, through `/competency/my-certifications` - an
 * endpoint with no subject parameter, so the holder is always the caller. This class is the part that has no HTTP in it, so it is tested alone and the controller stays thin.
 *
 * WHAT "THEIR OWN" MEANS - and it is narrower than "held by them": a row is the person's to change only when it is HELD BY THEM (`user_id = me`) AND they SUBMITTED it (`created_by = me`).
 * A credential HR recorded against a person's name (246 rows on tenant 7) is HR's record: letting the holder delete or edit it would let a person remove what HR wrote down.
 * And only while it is still waiting (`verification_status` pending): once HR has verified or rejected it, the decision stands and the person cannot move it.
 *
 * THE ORDER OF REFUSALS, which carries the meaning: another organisation's or a missing row is a 404 (decided by the controller's own query - a 403 would confirm that the id
 * exists), then a colleague's row 403, then an HR-recorded row 403, then a decided row 409.
 *
 * THE STATUS (`valid` / `expired`) FOLLOWS THE VALID-UNTIL DATE, because nobody should have to type it: a past date is `expired`, no date means it never expires (DEC7: a credential's
 * valid-until date is optional), and a status HR set by hand (`revoked`) is never undone by a person editing a date.
 *
 * A REJECTION KEEPS ITS REASON IN THE NOTES, the module's existing mechanism (`addNote` appends dated lines): `[07 Dec 2026 - Name] Rejected: <reason>`. No column was added. The
 * person's page reads the newest such line back while the credential is rejected, and a rejected row with no reason (22 on dev were rejected before reasons were kept) reads as none.
 */
final class MyCredential
{
    public const TABLE = 's_competency_certifications';

    /** The audit action a person's own submission writes. It is also how the register tells a submission from an entry HR made: see CertificationController::unverifiedSelfSubmissions. */
    public const SUBMITTED_ACTION = 'submitted_certification';

    /** The most credentials one person may hold on the register through this path (the list of "my credentials" is capped at the same number). */
    public const MAX_PER_PERSON = 200;

    /** The columns a person may set. Everything else on the row - holder, organisation, verification, status, who created it - belongs to the server. */
    public const FIELDS = ['name', 'issuing_body', 'certification_type', 'credential_id', 'issued_date', 'expiry_date', 'competency_id', 'notes'];

    /** The validator rules. On an edit every key is optional: a key that is not sent is left alone. */
    public static function rules(bool $partial): array
    {
        $name = $partial ? 'sometimes|required|string|max:191' : 'required|string|max:191';

        return [
            'name'               => $name,
            'issuing_body'       => 'nullable|string|max:191',
            'certification_type' => 'nullable|string|max:100',
            'credential_id'      => 'nullable|string|max:191',
            'issued_date'        => 'nullable|date',
            'expiry_date'        => 'nullable|date',
            'competency_id'      => 'nullable|integer|min:1',
            'notes'              => 'nullable|string|max:2000',
        ];
    }

    public static function messages(): array
    {
        return [
            'name.required'      => 'Credential name is required.',
            'name.max'           => 'Credential name can be at most 191 characters.',
            'issued_date.date'   => 'Valid from must be a date.',
            'expiry_date.date'   => 'Valid until must be a date.',
            'competency_id.integer' => 'Choose a competency from the list.',
        ];
    }

    /**
     * ONLY the keys this request carried, trimmed; an empty value is null ("clear it" on an edit, "not given" on a create). The holder, organisation, status and verification
     * are never read from the request.
     *
     * @return array<string, mixed>
     */
    public static function given(Request $request): array
    {
        $given = [];
        foreach (self::FIELDS as $key) {
            if (! $request->has($key)) {
                continue;
            }
            $value = $request->input($key);
            if (is_string($value)) {
                $value = trim($value);
            }
            $given[$key] = ($value === null || $value === '') ? null : ($key === 'competency_id' ? (int) $value : $value);
        }

        return $given;
    }

    /** `expired` for a date that has passed, otherwise `valid` (no date = never expires). */
    public static function statusFor(?string $expiry): string
    {
        return ($expiry !== null && $expiry !== '' && strtotime($expiry) < strtotime(now()->toDateString())) ? 'expired' : 'valid';
    }

    /** The status after a person edits the date: re-derived for the two states the date decides, kept for any state HR set (revoked). */
    public static function statusAfterEdit(?string $current, ?string $expiry): string
    {
        return in_array($current, ['valid', 'expiring', 'expired', null, ''], true) ? self::statusFor($expiry) : (string) $current;
    }

    /** A sentence when the valid-until date is earlier than the valid-from date, else null. */
    public static function rangeProblem(?string $issued, ?string $expiry): ?string
    {
        if ($issued && $expiry && strtotime($expiry) < strtotime($issued)) {
            return 'Valid until cannot be earlier than valid from.';
        }

        return null;
    }

    /**
     * Is this a competency the person may link - one of THIS organisation's, not deleted and not archived (an archived competency is not offered for a NEW choice, QF2b)?
     * The id the row already holds is never re-checked, so an edit of something else still saves after the competency was archived.
     */
    public static function competencyProblem(int $tenant, ?int $competencyId, $held = null): ?string
    {
        if ($competencyId === null || ($held !== null && (int) $held === $competencyId)) {
            return null;
        }
        if (! PlanOrigin::competencyIsThisOrganisations($tenant, $competencyId)) {
            return 'That competency was not found in your organisation.';
        }
        $state = DB::table('competency')->where('id', $competencyId)->where('sub_institute_id', $tenant)->value('approve_status');
        if (CompetencyArchive::isArchived($state)) {
            return 'That competency is archived, so it cannot be chosen.';
        }

        return null;
    }

    /**
     * Why the person may NOT change this row, or null when they may: [HTTP status, sentence]. The row has already been found inside the caller's organisation.
     *
     * @return array{0:int, 1:string}|null
     */
    public static function refusal(object $row, int $me): ?array
    {
        if ((int) $row->user_id !== $me) {
            return [403, 'You can only change your own credentials.'];
        }
        if ((int) ($row->created_by ?? 0) !== $me) {
            return [403, 'HR recorded this credential for you, so only HR can change it. Ask HR if something is wrong.'];
        }
        $state = $row->verification_status ?? null;
        if ($state === 'verified') {
            return [409, 'HR has already verified this credential, so it can no longer be changed. Ask HR if something is wrong.'];
        }
        if ($state === 'rejected') {
            return [409, 'HR rejected this credential, so it can no longer be changed. Add it again with the right details.'];
        }

        return null;
    }

    /** Did the holder put this row in themselves? (The register shows it, so HR can tell a submission from its own entry.) */
    public static function submittedByHolder(object $row): bool
    {
        return $row->user_id !== null && (int) $row->user_id > 0 && (int) ($row->created_by ?? 0) === (int) $row->user_id;
    }

    /** May the person still change this row? True only for their own submission that nobody has decided on. */
    public static function canEdit(object $row, int $me): bool
    {
        return self::refusal($row, $me) === null;
    }

    /** One dated line for the notes column, in the format the notes panel's "+" already writes. */
    public static function noteLine(string $author, string $text): string
    {
        return '[' . now()->format('d M Y') . ' - ' . $author . '] ' . trim($text);
    }

    /** The notes with one more line at the end. */
    public static function appendNote(?string $notes, string $line): string
    {
        $notes = trim((string) $notes);

        return $notes === '' ? $line : $notes . "\n" . $line;
    }

    /** The newest rejection reason in the notes - only while the credential IS rejected, and null when HR left none. */
    public static function rejectionReason(?string $verificationStatus, ?string $notes): ?string
    {
        if ($verificationStatus !== 'rejected' || $notes === null || $notes === '') {
            return null;
        }
        if (! preg_match_all('/^\[[^\]\r\n]*\]\s*Rejected:\s*(.+?)\s*$/m', $notes, $m) || $m[1] === []) {
            return null;
        }

        return trim((string) end($m[1])) ?: null;
    }
}
