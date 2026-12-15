<?php

namespace App\Console\Commands;

use App\Domain\Audit\AuditIntegrity;
use Illuminate\Console\Command;

/** Recomputes every seal and says whether the audit log is intact. Exit code 1 when it is not, so a scheduler or a person other than the application can run it. */
class AuditVerify extends Command
{
    protected $signature = 'audit:verify';

    protected $description = 'Verify every audit seal (tamper evidence)';

    public function handle(): int
    {
        try {
            $result = AuditIntegrity::verify();
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        @file_put_contents(AuditIntegrity::verifyFile(), json_encode(['at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'), 'ok' => $result['ok'], 'checked' => $result['checked'], 'problems' => $result['problems']]));

        $this->line('Seals checked: ' . $result['checked'] . '. Events not sealed yet: ' . $result['unsealed'] . '.');

        foreach ($result['problems'] as $problem) {
            $this->error($problem);
        }

        $this->{$result['ok'] ? 'info' : 'error'}($result['ok'] ? 'The audit log is intact.' : 'THE AUDIT LOG DOES NOT MATCH ITS SEALS.');

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
