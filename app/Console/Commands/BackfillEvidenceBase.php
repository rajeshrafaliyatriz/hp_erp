<?php

namespace App\Console\Commands;

use App\Services\Competency\EvidenceBackfill;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * THE SHARED SHAPE OF THE TWO EVIDENCE BACK-FILL COMMANDS (Track EV-C, 7 Dec 2026): a DRY RUN by default, `--apply` after a saved before-image, `--rollback=<summary>` to undo one run.
 *
 *   --tenant=ID | --all-tenants     the organisation(s); a run for one organisation never touches another
 *   --apply                         write (default: a dry run that writes nothing)
 *   --rollback=<summary file>       undo the run the file describes: delete the rows it created, put back the rows it changed
 *   --connection=NAME               the database; without it only the dev host is used (the connection guard of the other write commands)
 *   --image-dir=DIR                 where the before-image and the summary go (default Docs/capability-intelligence/_evidence/evidence-backfill)
 *
 * THESE COMMANDS WRITE EVIDENCE ROWS ONLY. Never a level, never a certificate, never a proposal, never an event or a message. The numbers a dry run prints are the plan `--apply` carries out.
 * Nobody runs them from code: the lead runs the dry run on dev, then the real database on the owner's word with a before-image.
 */
abstract class BackfillEvidenceBase extends Command
{
    public const FORMAT = 'evidence-backfill/1';

    protected const COMMON = '{--tenant= : The organisation id}
        {--all-tenants : Every organisation that has something to back-fill}
        {--apply : Write (default: a dry run that writes nothing)}
        {--rollback= : A summary file from an earlier --apply: undo that run}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/capability-intelligence/_evidence/evidence-backfill)}';

    /** 'lms' or 'tasks': the file-name prefix and the title. */
    abstract protected function kind(): string;

    /** The evidence `source_type` values this command may touch (its before-image). @return list<string> */
    abstract protected function sources(): array;

    /** @return list<int> */
    abstract protected function tenantsToLookAt(EvidenceBackfill $backfill): array;

    /** @return array<string, mixed> */
    abstract protected function plan(EvidenceBackfill $backfill, int $tenant): array;

    abstract protected function report(array $plan, bool $apply): void;

    /** @return array<string, mixed> what the apply did (printed and saved) */
    abstract protected function carryOut(EvidenceBackfill $backfill, int $tenant, array $plan): array;

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $apply = (bool) $this->option('apply');
        $rollback = $this->option('rollback');
        $rollback = is_string($rollback) && $rollback !== '' ? $rollback : null;
        if ($rollback !== null && $apply) {
            $this->error('Use --rollback on its own: it undoes one earlier run.');

            return self::INVALID;
        }

        $all = (bool) $this->option('all-tenants');
        $tenantOption = (string) $this->option('tenant');
        if ($rollback === null && ! $all && ($tenantOption === '' || ! ctype_digit($tenantOption) || (int) $tenantOption <= 0)) {
            $this->error('Name the organisation with --tenant=<id> (or --all-tenants). A run for one organisation never touches another.');

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        if ($explicit !== null) {
            DB::setDefaultConnection($explicit);
        }

        try {
            $label = $explicit ?? $previous;
            $backfill = app(EvidenceBackfill::class);

            if ($rollback !== null) {
                return $this->undo($backfill, $rollback, $label);
            }

            $tenants = $all ? $this->tenantsToLookAt($backfill) : [(int) $tenantOption];
            $this->line($this->kind() . ' evidence back-fill - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $label . ' - ' . ($all ? count($tenants) . ' organisation(s)' : 'organisation ' . $tenants[0]));

            foreach ($tenants as $tenant) {
                $plan = $this->plan($backfill, $tenant);
                $this->report($plan, $apply);

                if ($apply) {
                    $code = $this->applyOne($backfill, $tenant, $plan, $label);
                    if ($code !== self::SUCCESS) {
                        return $code;
                    }
                }
            }

            if (! $apply) {
                $this->line('Nothing was written. Add --apply to write evidence rows only (never a level, a certificate or a message); a before-image is saved first.');
            }

            return self::SUCCESS;
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    private function applyOne(EvidenceBackfill $backfill, int $tenant, array $plan, string $label): int
    {
        $before = $backfill->evidenceImage($tenant, $this->sources());
        $linksBefore = $this->kind() === 'tasks' ? $backfill->linkImage($tenant) : [];
        $stamp = now()->format('Ymd-His');
        $imagePath = $this->folder() . '/' . $this->kind() . "-evidence-backfill-{$stamp}-org{$tenant}-before.json";

        if (! $this->save($imagePath, ['format' => self::FORMAT, 'kind' => 'before-image', 'command' => $this->kind(), 'taken_at' => now()->toIso8601String(), 'connection' => $label, 'tenant' => $tenant, 'evidence' => array_values($before), 'links' => array_values($linksBefore)])) {
            $this->error("The before-image could not be saved to {$imagePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("  before-image saved to {$imagePath}");

        $result = $this->carryOut($backfill, $tenant, $plan);

        $after = $backfill->evidenceImage($tenant, $this->sources());
        $created = array_values(array_diff(array_keys($after), array_keys($before)));
        $changed = [];
        foreach ($before as $id => $row) {
            if (isset($after[$id]) && $after[$id] != $row) {
                $changed[$id] = $row;
            }
        }
        $createdLinks = array_values(array_diff(array_keys($backfill->linkImage($tenant)), array_keys($linksBefore)));
        if ($this->kind() !== 'tasks') {
            $createdLinks = [];
        }

        $summaryPath = preg_replace('/-before\.json$/', '-summary.json', $imagePath);
        $this->save($summaryPath, [
            'format' => self::FORMAT, 'kind' => 'summary', 'command' => $this->kind(), 'written_at' => now()->toIso8601String(), 'connection' => $label, 'tenant' => $tenant,
            'before_image' => $imagePath, 'result' => $result, 'created_evidence' => $created, 'changed_evidence' => $changed, 'created_links' => $createdLinks,
        ]);

        $this->line('  wrote ' . count($created) . ' new evidence row(s)' . ($changed !== [] ? ' and changed ' . count($changed) : '') . ($createdLinks !== [] ? ', added ' . count($createdLinks) . ' link(s) from the duty' : '') . '; no level, certificate or message was written');
        $this->line("  summary saved to {$summaryPath}");
        $this->line("  to undo this run: php artisan {$this->getName()} --rollback={$summaryPath}" . ($label !== (string) config('database.default') ? ' --connection=' . $label : ''));

        return self::SUCCESS;
    }

    private function undo(EvidenceBackfill $backfill, string $file, string $label): int
    {
        $raw = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($raw) || ($raw['format'] ?? null) !== self::FORMAT || ($raw['kind'] ?? null) !== 'summary' || ($raw['command'] ?? null) !== $this->kind()) {
            $this->error('That is not a summary file written by this command (' . $this->getName() . '), so nothing was changed.');

            return self::INVALID;
        }
        if (($raw['connection'] ?? $label) !== $label) {
            $this->error("That run was made on connection '{$raw['connection']}'; undo it there with --connection={$raw['connection']}. Nothing was changed.");

            return self::INVALID;
        }

        $result = $backfill->rollback([
            'tenant' => (int) $raw['tenant'], 'created_evidence' => (array) ($raw['created_evidence'] ?? []), 'changed_evidence' => (array) ($raw['changed_evidence'] ?? []),
            'created_links' => (array) ($raw['created_links'] ?? []),
        ]);
        $this->line("rolled back organisation {$raw['tenant']}: deleted {$result['deleted']} evidence row(s), restored {$result['restored']}, removed {$result['links_deleted']} link(s) this run had added");

        return self::SUCCESS;
    }

    protected function folder(): string
    {
        $given = $this->option('image-dir');
        $dir = is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/evidence-backfill');
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        return rtrim(str_replace('\\', '/', $dir), '/');
    }

    private function save(string $path, array $data): bool
    {
        return file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false;
    }
}
