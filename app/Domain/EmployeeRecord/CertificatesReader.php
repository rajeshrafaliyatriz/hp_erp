<?php

namespace App\Domain\EmployeeRecord;

use App\Domain\Audit\LabelRegistry;
use App\Services\Competency\CredentialWindows;
use App\Services\Documents\DocumentAccess;
use App\Support\Competency\CertificationCompliance;
use App\Support\Competency\CredentialCertificate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * THE CERTIFICATES OF ONE EMPLOYEE, from the three places the platform keeps them, as one list (CONTRACT 4.5).
 *
 *   lms          `lms_certificates`: what the Learning area issued when the person completed a course. The person's own rows whose organisation was never filled in (NULL) are included: the
 *                Learning screens already show them to the holder, so the record that omitted them would be the one that was wrong. Another person's NULL-organisation row is never listed.
 *   credential   `s_competency_certifications`: a credential on the competency register (professional body, number, valid-until date), with HR's verification.
 *   upload       the Document Library's files of type `certificate` the person owns (and that the viewer may open under the Library's own rule).
 *
 * The Library also keeps INDEX COPIES of the first two (`document_type` `lms_certificate` and `competency_certificate`, found through `source_system`, `source_table` and `source_id`). They are
 * not listed again: each gives its source item the `library_document_id` to open it in the Library by.
 *
 * WHAT EACH STATE MEANS is what the screen the row came from already says, so no two screens disagree about one certificate:
 *   lms          `LmsLearningController::certificates`: no end date is valid, a past end date expired, an end date within the window `CredentialWindows::warningDays` expiring;
 *                a replaced certificate (status superseded, or `superseded_by` set) is superseded and a revoked one revoked, and either of those outranks the dates.
 *   credential   `CertificationCompliance::ladder` with the organisation's window (`expiringDays`); revoked is revoked, a credential HR REJECTED is shown as revoked (the nearest of the six
 *                words: it is not a credential the person holds), and one not yet verified is pending unless its date has already passed.
 *   upload       a Library file has no end date: valid.
 * The window is the organisation's own number (Master Setup > Credential reminders; 90 days until it saves one), NOT a fixed 60: `expiring_days` in the answer says which, so the screen words it.
 *
 * Read only. Who may ask is Access::READ; what is OFFERED to download is only what that download route will answer for this viewer, so a button is never a refusal.
 */
final class CertificatesReader
{
    /** The order of the sources when two certificates carry the same date. */
    private const SOURCE_RANK = ['lms' => 0, 'credential' => 1, 'upload' => 2];

    /** @return array{items: list<array<string, mixed>>, counts: array{total: int, valid: int, expiring: int, expired: int}, expiring_days: int} */
    public function read(Grant $grant): array
    {
        $now = now();
        $window = CertificationCompliance::expiringDays($grant->tenantId);
        $viewerDepartment = $this->departmentOf($grant->callerId);

        $lms = $this->lmsRows($grant);
        $credentials = $this->credentialRows($grant);
        $copies = $this->libraryCopies($grant, $lms, $credentials, $viewerDepartment);

        $items = [];

        if ($lms !== []) {
            $lmsWindow = app(CredentialWindows::class)->warningDays($grant->tenantId);
            $organisation = LabelRegistry::reference('organisation', $grant->tenantId);

            foreach ($lms as $row) {
                $items[] = $this->lmsItem($row, $grant, $now, $lmsWindow, $organisation, $copies);
            }
        }

        foreach ($credentials as $row) {
            $items[] = $this->credentialItem($row, $grant, $window, $copies);
        }

        foreach ($this->uploadRows($grant, $viewerDepartment) as $row) {
            $items[] = $this->uploadItem($row);
        }

        usort($items, function (array $a, array $b): int {
            // Newest issue date first, a certificate with no issue date last; on the same day Learning, then credentials, then files; then the newest record.
            if (($a['issued_on'] === null) !== ($b['issued_on'] === null)) {
                return $a['issued_on'] === null ? 1 : -1;
            }

            return [strcmp((string) $b['issued_on'], (string) $a['issued_on']), self::SOURCE_RANK[$a['source']], self::recordNumber($b)]
                <=> [0, self::SOURCE_RANK[$b['source']], self::recordNumber($a)];
        });

        $counts = ['total' => count($items), 'valid' => 0, 'expiring' => 0, 'expired' => 0];
        foreach ($items as $item) {
            if (isset($counts[$item['state']])) {
                $counts[$item['state']]++;
            }
        }

        return ['items' => $items, 'counts' => $counts, 'expiring_days' => $window];
    }

    // ---- the Learning area -----------------------------------------------------------------------------------------------------------------------------------------------

    /** @return list<object> */
    private function lmsRows(Grant $grant): array
    {
        if (! RecordSchema::hasTable('lms_certificates')) {
            return [];
        }

        return DB::table('lms_certificates')
            ->where('user_id', $grant->personId)
            ->where(fn ($query) => $query->where('sub_institute_id', $grant->tenantId)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at')
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->get(['id', 'certificate_number', 'course_title', 'name', 'issued_at', 'expires_at', 'status', 'superseded_by', 'sub_institute_id'])
            ->all();
    }

    /**
     * @param array<string, int> $copies
     * @return array<string, mixed>
     */
    private function lmsItem(object $row, Grant $grant, Carbon $now, int $window, ?string $organisation, array $copies): array
    {
        $expiresAt = $row->expires_at ? Carbon::parse($row->expires_at) : null;
        $status = strtolower(trim((string) $row->status));

        if ($status === 'revoked') {
            $state = 'revoked';
        } elseif ($status === 'superseded' || ! empty($row->superseded_by)) {
            $state = 'superseded';
        } elseif ($expiresAt === null) {
            $state = 'valid';
        } elseif ($expiresAt < $now) {
            $state = 'expired';
        } elseif ($expiresAt <= $now->copy()->addDays($window)) {
            $state = 'expiring';
        } else {
            $state = 'valid';
        }

        $ownTenant = $row->sub_institute_id !== null && (int) $row->sub_institute_id === $grant->tenantId;
        $title = trim((string) ($row->name ?: $row->course_title));

        return [
            'id' => 'lms:' . (int) $row->id,
            'source' => 'lms',
            'title' => $title !== '' ? $title : 'Course certificate',
            'issuer' => $ownTenant ? $organisation : null,
            'number' => self::text($row->certificate_number),
            'issued_on' => self::day($row->issued_at),
            'expires_on' => self::day($row->expires_at),
            'state' => $state,
            // The Learning list's own figure: whole days, negative once past.
            'days_to_expiry' => $expiresAt !== null ? (int) $now->diffInDays($expiresAt, false) : null,
            'library_document_id' => $copies['lms:' . (int) $row->id] ?? null,
            'download' => $this->lmsDownload($row, $grant, $ownTenant),
        ];
    }

    /**
     * The Learning download answers the holder, and an administrator or HR for a certificate of THEIR OWN organisation; a certificate with no organisation is the holder's alone.
     *
     * @return array{path: string}|null
     */
    private function lmsDownload(object $row, Grant $grant, bool $ownTenant): ?array
    {
        $path = '/lms/learning/certificates/' . (int) $row->id . '/download';

        if ($grant->isRecordOwner) {
            return $ownTenant ? ['path' => $path] : null;
        }

        return $grant->isSelf ? ['path' => $path] : null;
    }

    // ---- the competency register -----------------------------------------------------------------------------------------------------------------------------------------

    /** @return list<object> */
    private function credentialRows(Grant $grant): array
    {
        if (! RecordSchema::hasTable('s_competency_certifications')) {
            return [];
        }

        return DB::table('s_competency_certifications')
            ->where('user_id', $grant->personId)
            ->where('sub_institute_id', $grant->tenantId)
            ->whereNull('deleted_at')
            ->orderByDesc('issued_date')
            ->orderByDesc('id')
            ->get()
            ->all();
    }

    /**
     * @param array<string, int> $copies
     * @return array<string, mixed>
     */
    private function credentialItem(object $row, Grant $grant, int $window, array $copies): array
    {
        return [
            'id' => 'credential:' . (int) $row->id,
            'source' => 'credential',
            'title' => trim((string) $row->name) !== '' ? trim((string) $row->name) : 'Credential',
            'issuer' => self::text($row->issuing_body ?? null),
            'number' => self::text($row->credential_id ?? null),
            'issued_on' => self::day($row->issued_date ?? null),
            'expires_on' => self::day($row->expiry_date ?? null),
            'state' => self::credentialState($row, $window),
            'days_to_expiry' => CertificationCompliance::daysToExpiry($row->expiry_date ?? null),
            'library_document_id' => $copies['credential:' . (int) $row->id] ?? null,
            'download' => $this->credentialDownload($row, $grant),
        ];
    }

    /**
     * The state of a credential in the six words of the contract. The ladder is `CertificationCompliance`'s (the register and "My certifications" use the same one).
     *
     * @return 'valid'|'expiring'|'expired'|'pending'|'revoked'
     */
    public static function credentialState(object $row, int $window): string
    {
        $verification = strtolower(trim((string) ($row->verification_status ?? '')));

        if (($row->status ?? null) === 'revoked' || $verification === 'rejected') {
            return 'revoked';
        }

        $ladder = CertificationCompliance::ladder($row, $window)['key'];

        if ($ladder === 'non_compliant') {
            return 'expired';
        }

        if ($verification === 'pending') {
            return 'pending';
        }

        return $ladder === 'expiring' ? 'expiring' : 'valid';
    }

    /**
     * A credential's certificate is a PDF HR can issue only for a VERIFIED, not revoked credential (`CredentialCertificate::refusal`). The person asks through their own page, HR and
     * administrators through the register; nobody else is offered a button.
     *
     * @return array{path: string}|null
     */
    private function credentialDownload(object $row, Grant $grant): ?array
    {
        if (! $grant->isSelf && ! $grant->isRecordOwner) {
            return null;
        }

        if (CredentialCertificate::refusal($row, $grant->tenantId) !== null) {
            return null;
        }

        return ['path' => ($grant->isSelf ? '/competency/my-certifications/' : '/competency/certifications/') . (int) $row->id . '/certificate'];
    }

    // ---- the Document Library --------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The files the person filed as certificates that THIS viewer may open under the Library's own rule (DocumentAccess::canView): a private file stays private.
     *
     * @return list<object>
     */
    private function uploadRows(Grant $grant, ?int $viewerDepartment): array
    {
        if (! RecordSchema::hasTable('document_library')) {
            return [];
        }

        $rows = DB::table('document_library')
            ->where('owner_id', $grant->personId)
            ->where('sub_institute_id', $grant->tenantId)
            ->where('document_type', 'certificate')
            ->whereNull('deleted_at')
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->get(['id', 'title', 'document_date', 'storage_path', 'owner_id', 'sub_institute_id', 'visibility', 'view_principals', 'department_id'])
            ->all();

        return array_values(array_filter($rows, fn (object $row): bool => $this->mayOpen($row, $grant, $viewerDepartment)));
    }

    /** @return array<string, mixed> */
    private function uploadItem(object $row): array
    {
        return [
            'id' => 'upload:' . (int) $row->id,
            'source' => 'upload',
            'title' => trim((string) $row->title) !== '' ? trim((string) $row->title) : 'Certificate',
            'issuer' => null,
            'number' => null,
            'issued_on' => self::day($row->document_date),
            'expires_on' => null,
            'state' => 'valid',
            'days_to_expiry' => null,
            'library_document_id' => (int) $row->id,
            // A file that is only recorded (no stored file) has nothing to download.
            'download' => trim((string) $row->storage_path) !== '' ? ['path' => '/account/documents/' . (int) $row->id . '/download'] : null,
        ];
    }

    /**
     * The id, in the Library, of the index copy of each Learning certificate and credential: `lms:12` and `credential:7` to the newest copy the viewer may open. A copy of a certificate that
     * has no organisation was written under organisation 0 and is never matched.
     *
     * @param list<object> $lms
     * @param list<object> $credentials
     * @return array<string, int>
     */
    private function libraryCopies(Grant $grant, array $lms, array $credentials, ?int $viewerDepartment): array
    {
        if (! RecordSchema::hasTable('document_library') || ($lms === [] && $credentials === [])) {
            return [];
        }

        $copies = [];

        $lmsIds = [];
        foreach ($lms as $row) {
            if ($row->sub_institute_id !== null && (int) $row->sub_institute_id === $grant->tenantId) {
                $lmsIds[] = (int) $row->id;
            }
        }

        foreach ($this->copyRows($grant, 'lms_certificate', 'lms_certificates', $lmsIds) as $copy) {
            if ($this->mayOpen($copy, $grant, $viewerDepartment)) {
                $copies['lms:' . (int) $copy->source_id] ??= (int) $copy->id;
            }
        }

        // A credential's file is a row of competency evidence that points at it (`certification_id`); the Library copy points at the evidence row.
        if ($credentials !== [] && RecordSchema::hasTable('s_competency_evidence')) {
            $evidence = DB::table('s_competency_evidence')
                ->whereIn('certification_id', array_map(fn (object $row): int => (int) $row->id, $credentials))
                ->where('sub_institute_id', $grant->tenantId)
                ->whereNull('deleted_at')
                ->pluck('certification_id', 'id');

            foreach ($this->copyRows($grant, 'competency', 's_competency_evidence', $evidence->keys()->map(fn ($id) => (int) $id)->all()) as $copy) {
                $credential = $evidence[(int) $copy->source_id] ?? null;

                if ($credential !== null && $this->mayOpen($copy, $grant, $viewerDepartment)) {
                    $copies['credential:' . (int) $credential] ??= (int) $copy->id;
                }
            }
        }

        return $copies;
    }

    /**
     * Index copies of one kind, newest first.
     *
     * @param list<int> $sourceIds
     * @return list<object>
     */
    private function copyRows(Grant $grant, string $system, string $table, array $sourceIds): array
    {
        if ($sourceIds === []) {
            return [];
        }

        return DB::table('document_library')
            ->where('sub_institute_id', $grant->tenantId)
            ->where('source_system', $system)
            ->where('source_table', $table)
            ->whereIn('source_id', $sourceIds)
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'source_id', 'owner_id', 'sub_institute_id', 'visibility', 'view_principals', 'department_id'])
            ->all();
    }

    private function mayOpen(object $row, Grant $grant, ?int $viewerDepartment): bool
    {
        return DocumentAccess::canView($row, $grant->callerId, $grant->tenantId, $viewerDepartment);
    }

    // ---- small helpers ---------------------------------------------------------------------------------------------------------------------------------------------------

    private function departmentOf(int $userId): ?int
    {
        $department = DB::table('tbluser')->where('id', $userId)->value('department_id');

        return $department ? (int) $department : null;
    }

    /** The number of the record in its own table: 12 for `lms:12`. */
    private static function recordNumber(array $item): int
    {
        $id = (string) $item['id'];

        return (int) substr($id, (int) strpos($id, ':') + 1);
    }

    /** The date part of a date or a timestamp as "YYYY-MM-DD", or null. */
    private static function day(mixed $value): ?string
    {
        $text = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $text) === 1 ? substr($text, 0, 10) : null;
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }
}
