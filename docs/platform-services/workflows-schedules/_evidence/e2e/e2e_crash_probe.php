<?php
/**
 * A PROCESS KILLED IN THE MIDDLE OF A STEP, on the real dev MariaDB (14 Dec 2026). Sentinel organisation 99201 only; one scratch table, dropped at the end.
 *
 *   php e2e_crash_probe.php prepare            makes the scratch table, one workflow with one slow step, and one queued run
 *   php e2e_crash_probe.php slow <run_id>      claims the run and starts the step: it writes its side effect, then sleeps (the caller kills this process)
 *   php e2e_crash_probe.php recover            what the server's next clock beat does: the reaper finds the dead run, the run is claimed again, the same step runs again
 *   php e2e_crash_probe.php show <run_id>      the run, its step and the side-effect rows
 *   php e2e_crash_probe.php cleanup            drops the scratch table
 *
 * The step is a probe action defined HERE (the product's registry has no such action and gets none). Its side effect is one row in the scratch table keyed by the step's
 * IDEMPOTENCY KEY, written with INSERT IGNORE on a UNIQUE key, exactly the way the product's own steps are required to be safe: a step that is run a second time with the
 * same key must find that it already happened. If the engine re-ran it with a NEW key, or twice with the same key and a plain insert, the scratch table would show it.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ActionDef;
use App\Domain\Automation\Registry\ActionResult;
use App\Domain\Automation\Registry\Contracts\AutomationModuleProvider;
use App\Domain\Automation\Registry\ParamDef;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const TENANT = 99201;
const SCRATCH = 'zz_probe_wf_crash';

$mode = $argv[1] ?? '';
$sleep = (int) ($argv[1] === 'slow' ? 120 : 0);

final class SlowProbe implements AutomationModuleProvider
{
    public function __construct(private readonly int $sleepSeconds)
    {
    }

    public function module(): string
    {
        return 'platform';
    }

    public function triggers(): array
    {
        return [];
    }

    public function actions(): array
    {
        return [new ActionDef('probe.slow', 'Probe', 'platform', 'targets', [new ParamDef('to', 'Who', 'target', true)], function (ActionContext $c, array $p): ActionResult {
            $wrote = DB::table(SCRATCH)->insertOrIgnore(['idem_key' => $c->idempotencyKey, 'run_id' => $c->runId, 'written_at' => date('Y-m-d H:i:s')]);
            fwrite(STDOUT, 'side effect written (rows changed: ' . $wrote . "), now sleeping\n");
            fflush(STDOUT);
            if ($this->sleepSeconds > 0) {
                sleep($this->sleepSeconds);
            }

            return new ActionResult(1, 'Probe done.');
        })];
    }
}

function admin(): int
{
    return (int) DB::table('tbluser')->where('sub_institute_id', TENANT)->where('user_name', 'wf_e2e_a_admin')->value('id');
}

if ($mode === 'prepare') {
    if (! Schema::hasTable(SCRATCH)) {
        DB::statement('CREATE TABLE `' . SCRATCH . '` (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, `idem_key` VARCHAR(64) NOT NULL, `run_id` BIGINT UNSIGNED NOT NULL, `written_at` DATETIME NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `uq_idem` (`idem_key`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }
    $owner = admin();
    $definition = ['trigger' => ['kind' => 'manual'], 'conditions' => [], 'steps' => [['key' => 'slow', 'type' => 'probe.slow', 'when' => [], 'params' => ['to' => 'owner']]], 'settings' => ['retries' => 0, 'overlap' => 'allow', 'misfire' => 'fire_once', 'misfire_grace_min' => 60, 'pause_after_failures' => 0], 'meta' => ['modules' => [], 'summary' => 'probe']];
    $id = DB::table(Tables::AUTOMATION)->insertGetId(['sub_institute_id' => TENANT, 'name' => 'E2E crash probe', 'module' => 'platform', 'scope_type' => 'tenant', 'scope_ref' => 0, 'owner_user_id' => $owner, 'status' => Status::ACTIVE, 'trigger_kind' => 'manual', 'activated_at' => Utc::ms(Utc::now()->subDay()), 'created_at' => Utc::str(Utc::now()), 'updated_at' => Utc::str(Utc::now())]);
    $version = DB::table(Tables::VERSION)->insertGetId(['sub_institute_id' => TENANT, 'automation_id' => $id, 'version_no' => 1, 'definition' => json_encode($definition), 'summary' => 'probe', 'published_by' => $owner, 'published_at' => Utc::ms(Utc::now())]);
    DB::table(Tables::AUTOMATION)->where('id', $id)->update(['current_version_id' => $version]);
    $run = DB::table(Tables::RUN)->insertGetId(['sub_institute_id' => TENANT, 'automation_id' => $id, 'version_id' => $version, 'trigger_kind' => 'manual', 'dedupe_key' => 'm:crash-probe', 'run_as_user_id' => $owner, 'status' => Status::RUN_QUEUED, 'context' => json_encode(['facts' => []]), 'created_at' => Utc::str(Utc::now()), 'updated_at' => Utc::str(Utc::now())]);
    echo json_encode(['automation' => $id, 'run' => $run]), "\n";
} elseif ($mode === 'slow') {
    config(['automation.tick.lease_seconds' => 5]);
    ProviderRegistry::useProviders([new CoreProvider(), new SlowProbe($sleep)]);
    $executor = new RunExecutor(ProviderRegistry::shared());
    $run = $executor->claim((int) $argv[2], Utc::now());
    echo 'claimed: ' . ($run === null ? 'no' : 'yes') . "\n";
    fflush(STDOUT);
    $executor->execute($run, Utc::now()->addMinutes(5));
    echo "finished normally (it was not killed)\n";
} elseif ($mode === 'recover') {
    config(['automation.tick.lease_seconds' => 5]);
    ProviderRegistry::useProviders([new CoreProvider(), new SlowProbe(0)]);
    $summary = (new Tick())->run(TENANT);
    echo json_encode(['reaped' => $summary['reaped'] ?? null, 'runs' => $summary['runs'] ?? null, 'errors' => $summary['errors'] ?? null]), "\n";
} elseif ($mode === 'show') {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
    $run = DB::table(Tables::RUN)->where('id', (int) $argv[2])->first(['status', 'attempt', 'reaped', 'reason', 'claimed_by', 'lease_expires_at']);
    $step = DB::table(Tables::STEP)->where('run_id', (int) $argv[2])->get(['step_key', 'status', 'attempt', 'idempotency_key', 'result', 'error']);
    $side = Schema::hasTable(SCRATCH) ? DB::table(SCRATCH)->where('run_id', (int) $argv[2])->get(['idem_key']) : collect();
    echo json_encode(['run' => $run, 'steps' => $step, 'side_effect_rows' => $side->count(), 'side_effect_keys' => $side->pluck('idem_key')], JSON_PRETTY_PRINT), "\n";
} elseif ($mode === 'cleanup') {
    DB::statement('DROP TABLE IF EXISTS `' . SCRATCH . '`');
    echo "scratch table dropped\n";
} else {
    fwrite(STDERR, "usage: prepare | slow <run_id> | recover | show <run_id> | cleanup\n");
    exit(2);
}
