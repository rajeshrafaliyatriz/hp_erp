<?php

namespace Tests\Feature\Help;

use App\Services\Documents\DocumentAccess;
use App\Services\Documents\Search\DocumentSearchService;
use Illuminate\Support\Facades\DB;

/**
 * A stand-in for DocumentSearchService in tests that run on sqlite. The real one matches with MariaDB's `MATCH ... AGAINST`, which sqlite does not have, and no existing test runs it.
 *
 * It keeps what matters to Help Guide: the SAME access rule (`DocumentAccess::visibleTo`, scoped to ONE organisation, as the real one is), documents that are done, not deleted,
 * and every word of the query found in the title or the extracted text. It returns the same shape: `['data' => rows with an id, 'total' => n]`.
 */
class FakeDocumentSearch extends DocumentSearchService
{
    /** @var list<array{q: string, tenant: int, caller: int}> every call, so a test can say what was asked */
    public static array $calls = [];

    public function search(array $filters, int $tenantId, int $callerId, ?int $departmentId, int $page = 1, int $perPage = 24): array
    {
        self::$calls[] = ['q' => (string) ($filters['q'] ?? ''), 'tenant' => $tenantId, 'caller' => $callerId];

        $query = DB::table('document_library')->whereNull('deleted_at')->where('processing_status', 'done');
        DocumentAccess::visibleTo($query, $callerId, $tenantId, $departmentId);

        foreach (array_filter(preg_split('/\s+/', trim((string) ($filters['q'] ?? ''))) ?: []) as $word) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $word) . '%';
            $query->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('extracted_text', 'like', $like));
        }

        $rows = $query->get(['id', 'title'])->map(fn ($row) => (array) $row)->all();

        return ['data' => $rows, 'total' => count($rows)];
    }
}
