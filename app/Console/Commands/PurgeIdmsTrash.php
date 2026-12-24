<?php

namespace App\Console\Commands;

use App\Domain\Audit\Audit;
use App\Models\Idms\DocumentMaster;
use App\Services\Idms\DocumentStorageService;
use Illuminate\Console\Command;

class PurgeIdmsTrash extends Command
{
    protected $signature = 'idms:purge-trash';

    protected $description = 'Permanently delete IDMS documents that have been in the trash longer than the retention window';

    public function handle(DocumentStorageService $storage): int
    {
        $days = (int) config('idms.trash_retention_days', 30);
        $count = 0;
        /** @var array<int,int> organisation id => documents deleted, for the audit trail */
        $perTenant = [];

        DocumentMaster::onlyTrashed()
            ->where('deleted_at', '<', now()->subDays($days))
            ->chunkById(100, function ($documents) use ($storage, &$count, &$perTenant) {
                foreach ($documents as $document) {
                    $tenantId = (int) $document->sub_institute_id;
                    $storage->deleteAllFiles($document);
                    $document->forceDelete();
                    $count++;
                    $perTenant[$tenantId] = ($perTenant[$tenantId] ?? 0) + 1;
                }
            });

        // The audit trail of a permanent deletion: one event per organisation, by the system. A failure to write it never undoes the purge.
        foreach ($perTenant as $tenantId => $n) {
            if ($tenantId > 0) {
                Audit::event('documents.trash_purged')->tenant($tenantId)->actor(null, 'schedule')->with(['count' => $n, 'days' => $days, 'library' => 'document management'])->write();
            }
        }

        $this->info("Purged {$count} document(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
