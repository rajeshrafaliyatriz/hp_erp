<?php

namespace App\Support\Competency;

use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A VERIFIED CREDENTIAL AS A PDF CERTIFICATE (PL4c, 7 Dec 2026; owner decisions DEC7 = A "two kinds of certificate" and DEC21 = A "yes, reuse the Learning template").
 *
 * The Learning module issues a PDF only for a course completion. The competency register holds the OTHER kind: a professional credential a person holds (who issued it, its number, a
 * valid-until date) that HR has verified. This class is the part with no HTTP in it - which credential may be issued, what the page says, the filename - so it is tested alone and the two
 * controllers (HR's register, and the person's own page) stay thin. Who may ask for WHICH credential is each controller's decision, made before this is called.
 *
 * WHAT "INTERNAL" MEANS HERE, with no new column: a credential held on THIS organisation's own register and verified by its HR - as opposed to the certificates Learning issues from
 * course completions. Measured on 7 Dec (SELECT, dev and live identical): 145 verified rows (143 on organisation 1, 2 on organisation 3), every one with a holder, a verifier and a
 * verified-at date; 144 with an issuing body; types Industry / Vendor / Regulatory (and 1 with no type); no row uses "Internal Certification" even though HR's dialog offers it, so
 * tying the PDF to that one type would have left nothing to issue today. The type is printed; it does not gate the PDF.
 *
 * WHAT THE PAGE CLAIMS, and what it does not: that the holder holds the named credential, issued by the named body, and that the organisation has VERIFIED it. It never says the
 * organisation issued the credential (it usually did not), and it carries NO verification code and links to NO public page: an outward-facing check page is the owner's decision (see
 * the track's OPEN QUESTIONS). The look is the Learning template's (resources/views/lms/certificate.blade.php, copied, not shared: the Learning views are untouched).
 *
 * WHO MAY HAVE ONE: only a credential HR has VERIFIED (a pending or rejected one is a 409 with a sentence), and not a revoked one (the register itself says it is no longer good). An
 * expired credential still can: the page says "(Expired)" in red exactly as the Learning certificate does, because a person may still need the record of what they held.
 */
final class CredentialCertificate
{
    public const TABLE = 's_competency_certifications';

    public const VIEW = 'competency.credential_certificate';

    /** The audit action (the register's History tab prints the description; the Audit Center prints "Issued Credential Certificate"). */
    public const ACTION = 'issued_credential_certificate';

    /** The largest logo that is embedded; a bigger file is left out (the certificate is still correct without it). */
    private const MAX_LOGO_BYTES = 2 * 1024 * 1024;

    /**
     * Why NO certificate may be issued for this row, or null when one may: [HTTP status, sentence]. The row has already been found inside the caller's organisation.
     * The order carries the meaning: rejected, then not yet verified, then revoked, then a credential with nobody to name on it.
     *
     * @return array{0:int, 1:string}|null
     */
    public static function refusal(object $row, int $tenant): ?array
    {
        $state = $row->verification_status ?? null;

        if ($state === 'rejected') {
            return [409, 'HR rejected this credential, so no certificate can be issued for it.'];
        }
        if ($state !== 'verified') {
            return [409, 'HR has not verified this credential yet, so no certificate can be issued for it. A certificate is issued once HR verifies it.'];
        }
        if (($row->status ?? null) === 'revoked') {
            return [409, 'This credential has been revoked, so no certificate can be issued for it.'];
        }
        if (self::holderName($row, $tenant) === '') {
            return [409, 'This credential has no holder with a name on record, so no certificate can be issued for it. Ask HR to fix the record.'];
        }

        return null;
    }

    /** The holder's name as the register shows it, from THIS organisation's people; '' when the row has no holder or the holder has no name. */
    public static function holderName(object $row, int $tenant): string
    {
        $holder = (int) ($row->user_id ?? 0);

        return $holder > 0 ? self::personName($holder, $tenant) : '';
    }

    /**
     * The words and dates the page prints. Every optional piece may be absent and the page still reads: an empty issuing body drops the "issued by" phrase, an empty credential id
     * reads "Not recorded", an empty valid-until date reads "Does not expire", no competency drops that line.
     *
     * @return array<string, mixed>
     */
    public static function data(object $row, int $tenant): array
    {
        $today = Carbon::now();
        $expiry = self::date($row->expiry_date ?? null);
        $issued = self::date($row->issued_date ?? null);

        $verifier = (int) ($row->verified_by ?? 0) > 0 ? self::personName((int) $row->verified_by, $tenant) : '';

        $holder = self::holderName($row, $tenant);
        $name = trim((string) $row->name);
        $issuer = self::clean($row->issuing_body ?? null);
        $credentialId = self::clean($row->credential_id ?? null);

        return [
            'organisation' => self::organisation($tenant),
            'holder'       => $holder,
            'credential'   => [
                'name'         => $name,
                'type'         => self::short(self::clean($row->certification_type ?? null), 60),
                'issuing_body' => $issuer,
                // The footer has a narrow slot: an identifier longer than 44 characters (the longest on dev is 13) is cut with an ellipsis there rather than allowed to squeeze the dates out of the line.
                'credential_id'=> self::short($credentialId, 44),
                'valid_from'   => $issued ? $issued->format('F d, Y') : null,
                // null = the credential never expires; the page says so in words.
                'valid_until'  => $expiry ? $expiry->format('F d, Y') : null,
                'is_expired'   => $expiry !== null && $expiry->copy()->endOfDay()->lt($today),
                'competency'   => self::competencyName($row, $tenant),
            ],
            'verified_on'  => self::date($row->verified_at ?? null)?->format('F d, Y'),
            'verified_by'  => $verifier !== '' ? self::short($verifier, 40) : null,
            'issued_on'    => $today->format('F d, Y'),
            // The page is ONE fixed A4 sheet. The register allows a name of 191 characters and a person's name has no limit worth trusting, so the type steps down with the length instead of pushing the page onto a second sheet.
            'size'         => [
                'title'  => self::fit($name, [[40, 25], [60, 20], [95, 16], [PHP_INT_MAX, 12.5]]),
                'holder' => self::fit($holder, [[20, 30], [30, 24], [42, 19], [60, 16], [PHP_INT_MAX, 13]]),
                'issuer' => self::fit((string) $issuer, [[38, 17], [70, 13], [PHP_INT_MAX, 10]]),
                'id'     => self::fit((string) $credentialId, [[22, 8], [PHP_INT_MAX, 6.5]]),
            ],
        ];
    }

    /**
     * The font size, in points, for a text of this length: the first step whose limit the length does not pass.
     *
     * @param  array<int, array{0:int, 1:float|int}>  $steps  [longest length this size is for, size in pt]
     */
    public static function fit(string $text, array $steps): float
    {
        $length = mb_strlen($text);
        foreach ($steps as [$limit, $size]) {
            if ($length <= $limit) {
                return (float) $size;
            }
        }

        return (float) end($steps)[1];
    }

    /** The HTML the PDF is made from (tested directly: the holder's and the credential's name are on it). */
    public static function html(object $row, int $tenant): string
    {
        return view(self::VIEW, self::data($row, $tenant))->render();
    }

    /** The PDF bytes, starting at the %PDF header (a stray byte ahead of it makes strict readers reject the file). */
    public static function pdf(object $row, int $tenant): string
    {
        $output = Pdf::loadView(self::VIEW, self::data($row, $tenant))->setPaper('a4', 'landscape')->output();

        $headerAt = strpos($output, '%PDF');
        if ($headerAt !== false && $headerAt > 0) {
            $output = substr($output, $headerAt);
        }

        return $output;
    }

    /** ASCII only, so it is safe in a header whatever the credential is called: "credential-certificate-<id>-<name>.pdf". */
    public static function filename(object $row): string
    {
        $slug = trim(Str::limit(Str::slug((string) $row->name), 60, ''), '-');

        return 'credential-certificate-' . (int) $row->id . ($slug !== '' ? '-' . $slug : '') . '.pdf';
    }

    /** The headers of the download. Personal data: never cached. */
    public static function headers(string $output, string $filename): array
    {
        return [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length'      => (string) strlen($output),
            'Cache-Control'       => 'private, no-store',
        ];
    }

    /** The audit sentence both controllers write; the audit row itself carries who asked (HR, or the holder). */
    public static function auditDescription(object $row, string $holder, bool $byHolder): string
    {
        return ($byHolder ? 'Downloaded their own certificate for credential "' : 'Issued a certificate PDF for credential "')
            . $row->name . '"' . ($byHolder || $holder === '' ? '' : ' held by ' . $holder);
    }

    /* ------------------------------ pieces ------------------------------ */

    private static function date($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** A line that sits in a small slot of the page is cut with an ellipsis rather than allowed to wrap the sheet onto a second page. */
    private static function short(?string $text, int $max): ?string
    {
        return $text === null ? null : Str::limit($text, $max, '...');
    }

    private static function clean($value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** A person's name inside this organisation: first + last name, else the login name; '' when there is no such person here. */
    private static function personName(int $userId, int $tenant): string
    {
        $user = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first();
        if (! $user) {
            return '';
        }
        $name = trim(trim((string) ($user->first_name ?? '')) . ' ' . trim((string) ($user->last_name ?? '')));

        return $name !== '' ? $name : trim((string) ($user->user_name ?? ''));
    }

    /** The competency the credential supports, only when it is a real one of THIS organisation: an unknown id is left off the certificate rather than printed as "Unknown competency". */
    private static function competencyName(object $row, int $tenant): ?string
    {
        if ((int) ($row->competency_id ?? 0) <= 0) {
            return null;
        }
        $found = CompetencyNames::lookupMany($tenant, [0 => ['id' => $row->competency_id, 'saved_at' => $row->created_at ?? null]])[0];

        return ($found['source'] ?? null) !== null ? self::short(self::clean($found['name']), 80) : null;
    }

    /**
     * The organisation that stands behind the certificate, by the Learning certificate's own priority (statutory legal name, then the school set-up name, then the institute detail
     * name) and its logo. Every failure is non-fatal: a certificate without a name or a logo is still a certificate.
     *
     * @return array{name:?string, logo:?string}
     */
    private static function organisation(int $tenant): array
    {
        try {
            $setup = DB::table('school_setup')->where('id', $tenant)->first(['SchoolName', 'Logo']);
            $org = DB::table('org_details')->where('sub_institute_id', $tenant)->first(['legal_name', 'logo']);

            $name = null;
            if (self::clean($org->legal_name ?? null) !== null) {
                $name = self::clean($org->legal_name);
            } elseif (self::clean($setup->SchoolName ?? null) !== null) {
                $name = self::clean($setup->SchoolName);
            } else {
                $name = self::clean(DB::table('institute_detail')->where('sub_institute_id', $tenant)->value('organization_name'));
            }

            $rawLogo = self::clean($setup->Logo ?? null) ?? self::clean($org->logo ?? null);

            return ['name' => self::short($name, 90), 'logo' => self::inlineLogo($rawLogo)];
        } catch (\Throwable $e) {
            Log::info('Credential certificate: organisation not resolved', ['tenant' => $tenant, 'error' => $e->getMessage()]);

            return ['name' => null, 'logo' => null];
        }
    }

    /** A stored logo filename as a data URI DomPDF can draw: local folders first, then the object store, then (only for an absolute address) the network. Null when nothing is found. */
    private static function inlineLogo(?string $filename): ?string
    {
        $filename = trim((string) $filename);
        if ($filename === '') {
            return null;
        }
        if (str_starts_with($filename, 'data:image/')) {
            return $filename;
        }

        try {
            $clean = ltrim((string) preg_replace('#^(public/)?(hp_logo/)?#i', '', $filename), '/\\');
            $body = null;
            $mime = null;

            foreach ([
                public_path('hp_logo/' . $clean),
                public_path('storage/hp_logo/' . $clean),
                storage_path('app/public/hp_logo/' . $clean),
                public_path('Images/' . $clean),
                public_path('images/' . $clean),
            ] as $candidate) {
                if (is_file($candidate) && is_readable($candidate)) {
                    $contents = @file_get_contents($candidate);
                    if ($contents !== false && $contents !== '') {
                        $body = $contents;
                        $mime = self::mimeFor($candidate);
                        break;
                    }
                }
            }

            if ($body === null) {
                $path = 'public/hp_logo/' . $clean;
                try {
                    if (Storage::disk('digitalocean')->exists($path)) {
                        $body = Storage::disk('digitalocean')->get($path);
                        $mime = self::mimeFor($clean);
                    }
                } catch (\Throwable) {
                    // credentials missing or the disk is down: fall through
                }

                if ($body === null) {
                    $url = filter_var($filename, FILTER_VALIDATE_URL) ? $filename : null;
                    if ($url === null) {
                        try {
                            $url = Storage::disk('digitalocean')->url($path);
                        } catch (\Throwable) {
                            $url = null;
                        }
                    }
                    // Only an absolute address is fetched: a relative one is no address at all.
                    if ($url !== null && preg_match('#^https?://#i', $url)) {
                        $response = Http::timeout(5)->get($url);
                        if ($response->successful()) {
                            $body = $response->body();
                            $mime = $response->header('Content-Type') ?: 'image/png';
                        }
                    }
                }
            }

            if (! $body || strlen($body) > self::MAX_LOGO_BYTES) {
                return null;
            }

            return 'data:' . ($mime ?: 'image/png') . ';base64,' . base64_encode($body);
        } catch (\Throwable $e) {
            Log::info('Credential certificate: logo not embedded', ['file' => $filename, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private static function mimeFor(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'svg'         => 'image/svg+xml',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp'        => 'image/webp',
            'gif'         => 'image/gif',
            default       => 'image/png',
        };
    }
}
