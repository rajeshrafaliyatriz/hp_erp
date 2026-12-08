<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\Competency\ApprovalController;
use App\Support\Competency\ApprovalGate;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "APPROVE EXISTING" from the command line, for ONE organisation (owner decision of 7 Dec 2026: "approve all existing competencies belonging to organisation 6; tenant-scoped and auditable").
 *
 *   php artisan capability:approve-existing --tenant=6                                      DRY RUN: what would be approved (never submitted + waiting), what is left alone (rejected, archived)
 *   php artisan capability:approve-existing --tenant=6 --actor=28 --apply                   saves a before-image, then approves through the SAME code the screen's "Approve existing" button runs
 *   php artisan capability:approve-existing --rollback=<summary.json>                       DRY RUN of the undo; add --apply to put every approved competency back as it was
 *   --connection=live                                                                       the database (without it only the dev host is used)
 *
 * It does not duplicate the rule: it drives ApprovalController::approveExisting(), so the competency update, the approval-queue row and ONE audit row per competency are exactly what the
 * screen writes, in one transaction, repeating the "never reviewed or Pending" test per row (a rejected or archived competency is never overwritten). The approval gate stays OFF; this does
 * not switch it on. Archived and rejected competencies are left alone.
 */
class CapabilityApproveExistingCommand extends Command
{
    public const FORMAT = 'capability-approve-existing/1';

    protected $signature = 'capability:approve-existing
        {--tenant= : The organisation id (required)}
        {--actor= : The user id recorded as the approver: an active person of that organisation (required with --apply)}
        {--apply : Approve (default: a dry run that writes nothing)}
        {--rollback= : Path of a summary written by an earlier --apply: shows (and with --apply, takes back) exactly that run}
        {--connection= : Connection name. Without it only the dev connection is used; any other host must be named here}
        {--image-dir= : Directory for the before-image and the summary (default Docs/capability-intelligence/_evidence/approve-existing)}';

    protected $description = 'Dry run by default: approve the existing (never submitted or waiting) competencies of ONE organisation through the same code as the Approve existing button, with a before-image and a rollback.';

    public function handle(): int
    {
        $explicit = $this->option('connection');
        $explicit = is_string($explicit) && $explicit !== '' ? $explicit : null;
        $refusal = ProductMasterIsolateTenantsCommand::refusal($explicit, (string) config('database.default'), (array) config('database.connections'));
        if ($refusal !== null) {
            $this->error($refusal);

            return self::INVALID;
        }

        $previous = DB::getDefaultConnection();
        if ($explicit !== null) {
            DB::setDefaultConnection($explicit);
        }

        try {
            $label = $explicit ?? $previous;
            $rollback = $this->option('rollback');

            return is_string($rollback) && $rollback !== ''
                ? $this->rollback($label, $rollback, (bool) $this->option('apply'))
                : $this->approve($label, (bool) $this->option('apply'));
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    // ------------------------------------------------------------------ the dry run and the apply

    private function approve(string $connection, bool $apply): int
    {
        $tenant = (string) $this->option('tenant');
        if (! ctype_digit($tenant) || (int) $tenant <= 0) {
            $this->error('--tenant must be an organisation id (a whole number above 0).');

            return self::INVALID;
        }
        $sid = (int) $tenant;

        $actor = null;
        if ($apply) {
            $given = (string) $this->option('actor');
            if (! ctype_digit($given) || (int) $given <= 0) {
                $this->error('--actor must be the id of the person recorded as the approver when you use --apply.');

                return self::INVALID;
            }
            $actor = (int) $given;
            $person = DB::table('tbluser')->where('id', $actor)->where('sub_institute_id', $sid)->where('status', 1)->whereNull('deleted_at')->first(['id', 'first_name', 'last_name']);
            if (! $person) {
                $this->error("User {$actor} is not an active person of organisation {$sid}, so nothing was written.");

                return self::INVALID;
            }
        }

        $controller = $this->controller($sid, $actor ?? 0);
        $preview = $this->decode($controller->approveExistingPreview(Request::create('/approve-existing', 'GET')));
        if (($preview['status'] ?? 0) === 0 || ! isset($preview['data'])) {
            $this->error('The preview could not be read: ' . ($preview['message'] ?? 'unknown error'));

            return self::FAILURE;
        }
        $p = $preview['data'];

        $this->line('capability:approve-existing - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' - organisation ' . $sid);
        $this->line('  Would approve: ' . $p['would_approve'] . ' (never submitted: ' . $p['never_submitted'] . ', waiting for approval: ' . $p['waiting'] . ')');
        $this->line('  Left alone: ' . $p['left_alone']['rejected'] . ' rejected, ' . $p['left_alone']['archived'] . ' archived. Held back (the approver\'s own submissions, while self-approval is off): ' . $p['held_back_own']);
        $this->line('  The approval gate is ' . ($p['gate_on'] ? 'ON' : 'OFF') . ' and this command does not change it.');
        if (! empty($p['sample'])) {
            $this->line('  A few of them: ' . implode(', ', array_map('strval', (array) $p['sample'])));
        }

        if (! $apply) {
            $this->line('Nothing was written. Add --actor=<user id> --apply to approve; a before-image is saved first.');

            return self::SUCCESS;
        }
        if ((int) $p['would_approve'] === 0) {
            $this->line('Nothing to approve.');

            return self::SUCCESS;
        }

        // the before-image: the competencies about to change and the queue rows that will be closed
        $heldBackFor = ! ApprovalGate::selfApprovalAllowed($sid) ? $actor : null;
        $rows = ApprovalGate::existingToApprove($sid, null, $heldBackFor)->orderBy('id')->get(['id', 'name', 'approve_status', 'updated_by', 'updated_at']);
        $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $queue = $ids === [] ? collect() : DB::table('s_competency_approvals')
            ->where('sub_institute_id', $sid)->where('subject_type', 'competency')->whereIn('subject_id', $ids)->where('status', 'pending')->whereNull('deleted_at')
            ->get(['id', 'subject_id', 'status', 'reviewer_id', 'reviewer_name', 'reviewed_at']);

        $stamp = now()->format('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
        $startedAt = now()->toDateTimeString();
        $beforePath = $this->folder() . "/approve-existing-{$stamp}-before.json";
        $before = ['format' => self::FORMAT, 'kind' => 'before-image', 'taken_at' => now()->toIso8601String(), 'connection' => $connection, 'tenant' => $sid, 'actor' => $actor,
            'competencies' => $rows->map(fn ($r) => (array) $r)->all(), 'queue_rows' => $queue->map(fn ($r) => (array) $r)->all()];
        if (! $this->save($beforePath, $before)) {
            $this->error("The before-image could not be saved to {$beforePath}, so nothing was written.");

            return self::FAILURE;
        }
        $this->line("Before-image saved to {$beforePath}");

        $result = $this->decode($controller->approveExisting(Request::create('/approve-existing', 'POST', ['expected' => (int) $p['would_approve']])));
        if (($result['status'] ?? 0) === 0) {
            $this->error('Nothing was approved: ' . ($result['message'] ?? 'unknown error'));

            return self::FAILURE;
        }
        $approved = (int) ($result['data']['approved'] ?? 0);

        $summaryPath = $this->folder() . "/approve-existing-{$stamp}-summary.json";
        $this->save($summaryPath, ['format' => self::FORMAT, 'kind' => 'summary', 'written_at' => now()->toIso8601String(), 'started_at' => $startedAt, 'connection' => $connection,
            'tenant' => $sid, 'actor' => $actor, 'approved' => $approved, 'before_image' => $beforePath, 'competencies' => $before['competencies'], 'queue_rows' => $before['queue_rows']]);

        $this->line("  organisation {$sid}: approved {$approved} competencies (one audit row each, the waiting queue rows closed).");
        $this->line('Summary saved to ' . $summaryPath);
        $this->line('DONE. Running it again approves nothing more. To undo: php artisan capability:approve-existing --rollback=' . $summaryPath . ' --apply' . ($connection !== (string) config('database.default') ? " --connection={$connection}" : ''));

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ rollback

    private function rollback(string $connection, string $path, bool $apply): int
    {
        $summary = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($summary) || ($summary['format'] ?? null) !== self::FORMAT || ($summary['kind'] ?? null) !== 'summary') {
            $this->error('That file is not a summary written by capability:approve-existing.');

            return self::INVALID;
        }
        if (($summary['connection'] ?? null) !== $connection) {
            $this->error("That summary was written on connection '" . ($summary['connection'] ?? '?') . "', not '{$connection}'. Name the same connection with --connection.");

            return self::INVALID;
        }

        $sid = (int) $summary['tenant'];
        $actor = (int) $summary['actor'];
        $this->line('capability:approve-existing --rollback - ' . ($apply ? 'APPLY' : 'DRY RUN (nothing is written)') . ' - connection ' . $connection . ' - organisation ' . $sid);

        $back = 0;
        $kept = [];
        $work = function () use ($summary, $sid, $actor, $apply, &$back, &$kept): void {
            foreach ((array) $summary['competencies'] as $was) {
                $now = DB::table('competency')->where('id', (int) $was['id'])->where('sub_institute_id', $sid)->first(['id', 'approve_status', 'updated_by']);
                // only what is still exactly as the approval left it: approved, by this actor
                if (! $now || trim((string) $now->approve_status) !== ApprovalGate::APPROVED || (int) $now->updated_by !== $actor) {
                    $kept[] = (int) $was['id'];
                    continue;
                }
                $back++;
                if ($apply) {
                    DB::table('competency')->where('id', (int) $was['id'])->where('sub_institute_id', $sid)->update([
                        'approve_status' => $was['approve_status'], 'updated_by' => $was['updated_by'], 'updated_at' => $was['updated_at'],
                    ]);
                }
            }
            if ($apply) {
                foreach ((array) $summary['queue_rows'] as $q) {
                    DB::table('s_competency_approvals')->where('id', (int) $q['id'])->where('sub_institute_id', $sid)->where('status', 'approved')->where('reviewer_id', $actor)
                        ->update(['status' => 'pending', 'reviewer_id' => $q['reviewer_id'], 'reviewer_name' => $q['reviewer_name'], 'reviewed_at' => $q['reviewed_at'], 'updated_at' => now()]);
                }
                DB::table('s_competency_activity_log')->insert([
                    'sub_institute_id' => $sid, 'user_id' => null, 'actor_name' => null, 'action' => 'rolled_back_approve_existing',
                    'description' => 'Took back Approve existing: ' . $back . ' competencies are as they were before (' . count($kept) . ' left as they are because a person changed them since).',
                    'subject_type' => 'competency', 'subject_id' => null, 'subject_name' => 'Competencies', 'changes' => null, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        };
        $apply ? DB::transaction($work) : $work();

        $this->line(($apply ? 'Put back: ' : 'Would put back: ') . $back . ' competencies. Left as they are (changed since by a person): ' . count($kept) . '.');
        if (! $apply) {
            $this->line('Nothing was written. Add --apply to take it back.');
        }

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------ helpers

    private function controller(int $sid, int $actor): ApprovalController
    {
        return new class($sid, $actor) extends ApprovalController {
            public function __construct(private int $tenantId, private int $actorId)
            {
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenantId, 'user_id' => $this->actorId];
            }
        };
    }

    /** @return array<string, mixed> */
    private function decode($response): array
    {
        return json_decode((string) $response->getContent(), true) ?: [];
    }

    private function folder(): string
    {
        $given = $this->option('image-dir');
        $dir = is_string($given) && $given !== '' ? $given : base_path('Docs/capability-intelligence/_evidence/approve-existing');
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
