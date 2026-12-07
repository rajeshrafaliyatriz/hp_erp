<?php

namespace App\Support\Competency;

use App\Services\Documents\Federation\CompetencyEvidenceIndexer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * ATTACHING A FILE OR A LINK TO A CREDENTIAL - one copy for HR and for the person (PL4a, 7 Dec 2026).
 *
 * This was the body of `CertificationController::storeDocument`. A person attaching the scan of their own certificate must obey the very same size and type rules and write the very
 * same rows (the shared evidence table, the same Spaces folder, the same document-library index), so the code moved here and both controllers call it: a second copy would let the two
 * paths accept different files one day without anyone noticing. Who may attach to WHICH credential is each controller's decision, made before this is called.
 *
 * What is accepted: a title, an optional description, and a file (pdf, jpg, jpeg, png, doc, docx, up to 10 MB) or a link (up to 500 characters) - at least one of the two.
 */
final class CredentialDocuments
{
    public const EVIDENCE = 's_competency_evidence';

    public const FOLDER = 'public/competency_certifications/';

    /**
     * Validate and store. Returns the new evidence id, or the JSON refusal the caller sends back as it is (422 for a bad field or when neither a file nor a link came, 500 when the
     * storage disk refused the upload).
     *
     * @param  object  $cert  the credential row, already known to belong to $sid and to be attachable by the caller
     */
    public static function store(Request $request, int $sid, object $cert, ?int $actorId): int|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'title'         => 'required|string|max:191',
            'evidence_type' => 'nullable|in:certification,project,document,endorsement,training',
            'description'   => 'nullable|string',
            'link'          => 'nullable|string|max:500',
            'file'          => 'nullable|file|max:10240|mimes:pdf,jpg,jpeg,png,doc,docx',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => 0,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $link = self::link($request->input('link'));

        if (! $request->hasFile('file') && ! $link) {
            return response()->json(['status' => 0, 'message' => 'Attach a file or provide a link'], 422);
        }

        $fileName = null;
        $filePath = null;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $fileName = $file->getClientOriginalName();
            $stored = time() . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $fileName);
            $filePath = self::FOLDER . $stored;

            try {
                Storage::disk('digitalocean')->putFileAs(self::FOLDER, $file, $stored, 'public');
            } catch (\Throwable $e) {
                return response()->json(['status' => 0, 'message' => 'File upload failed: ' . $e->getMessage()], 500);
            }
        }

        $evidenceId = DB::table(self::EVIDENCE)->insertGetId([
            'sub_institute_id' => $sid,
            'user_id'          => $cert->user_id ?: ($actorId ?? 0),
            'competency_id'    => $cert->competency_id,
            'certification_id' => (int) $cert->id,
            'title'            => $request->input('title'),
            'evidence_type'    => $request->input('evidence_type', 'certification'),
            'description'      => $request->input('description'),
            'link'             => $link,
            'file_name'        => $fileName,
            'file_path'        => $filePath,
            'status'           => 'pending',
            'created_by'       => $actorId,
            'updated_by'       => $actorId,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        // The document library's search index is optional: its failure is reported and never undoes an upload that succeeded.
        try {
            app(CompetencyEvidenceIndexer::class)->indexById((int) $evidenceId);
        } catch (\Throwable $e) {
            report($e);
        }

        return (int) $evidenceId;
    }

    /** Take a stored document out of the document library's index (best effort, like adding one). */
    public static function unindex(int $evidenceId): void
    {
        try {
            app(CompetencyEvidenceIndexer::class)->removeById($evidenceId);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** A link as the register has always read it: trimmed, and an empty value, "0" or "all" means no link. */
    private static function link($value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }
        $value = trim((string) $value);

        return ($value === '' || $value === '0' || strtolower($value) === 'all') ? null : $value;
    }
}
