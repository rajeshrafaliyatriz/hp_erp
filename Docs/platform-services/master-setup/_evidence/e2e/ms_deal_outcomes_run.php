<?php
/**
 * Asks the REAL database (dev, MariaDB) what the won and lost stages do in the SQL of the pipeline, for ONE sentinel organisation. READ-ONLY: it writes, sends and stores nothing.
 *
 *   php ms_deal_outcomes_run.php <organisation id> [<opportunity ids, comma separated>]
 *
 * Prints one JSON line:
 *   forecast_open        the open deals the forecast counts for the organisation (`ForecastSnapshots::compute`, rows of scope `total`, all currencies added up)
 *   task_open_tenant     the organisation's opportunities the task mirror calls open (`DealOutcomes::taskLinkOpenSql` for the organisation)
 *   task_open_all        the same count for that organisation when the SQL is the one a pass over EVERY organisation uses (`taskLinkOpenSql` with no organisation)
 *   by_stage             how many live deals sit in each stage (plain SQL, the oracle for the counts above)
 *   gtm                  for each given opportunity id: its CRM stage and the stage and closing date of the GTM deal it is linked to
 *
 * Refuses: the deployed database or production; an organisation that is not one of ms_sentinel_manifest.json and still named "MS TEST ORG ...".
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Crm\Sales\ForecastSnapshots;
use App\Services\Crm\DealOutcomes;
use Illuminate\Support\Facades\DB;

$host = (string) config('database.connections.' . config('database.default') . '.host', '');
if ($host === '128.199.17.97' || app()->environment('production')) {
    fwrite(STDERR, "refusing: the deployed database or production\n");
    exit(2);
}

$tenant = (int) ($argv[1] ?? 0);
$known = array_map('intval', (json_decode((string) @file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['organisations'] ?? []));
if ($tenant <= 0 || ! in_array($tenant, $known, true) || ! DB::table('school_setup')->where('id', $tenant)->where('SchoolName', 'like', 'MS TEST ORG %')->exists()) {
    fwrite(STDERR, "refusing: give the id of an organisation of ms_sentinel_seed.php\n");
    exit(2);
}
$ids = array_values(array_filter(array_map('intval', explode(',', (string) ($argv[2] ?? '')))));

$forecastOpen = 0;
foreach (app(ForecastSnapshots::class)->compute($tenant) as $row) {
    if ($row['scope'] === ForecastSnapshots::TOTAL) {
        $forecastOpen += (int) $row['open_count'];
    }
}

$entry = (array) config('task_link_sources.opportunity');
$outcomes = app(DealOutcomes::class);
$sqlTenant = $outcomes->taskLinkOpenSql('opportunity', $entry, $tenant);
$sqlAll = $outcomes->taskLinkOpenSql('opportunity', $entry, null);
$base = fn () => DB::table('crm_opportunities')->where('sub_institute_id', $tenant)->whereNull('deleted_at');

$byStage = [];
foreach ($base()->selectRaw('sales_stage, COUNT(*) AS n')->groupBy('sales_stage')->get() as $row) {
    $byStage[(string) $row->sales_stage] = (int) $row->n;
}

$gtm = [];
foreach ($ids as $id) {
    $opp = DB::table('crm_opportunities')->where('id', $id)->where('sub_institute_id', $tenant)->first(['id', 'sales_stage', 'converted_from_gtm_deal_id']);
    $deal = $opp && $opp->converted_from_gtm_deal_id ? DB::table('gtm_deals')->where('id', $opp->converted_from_gtm_deal_id)->first(['id', 'stage', 'closed_at']) : null;
    $gtm[(string) $id] = ['crm_stage' => $opp->sales_stage ?? null, 'gtm_stage' => $deal->stage ?? null, 'gtm_closed' => $deal ? $deal->closed_at !== null : null];
}

echo json_encode([
    'forecast_open' => $forecastOpen,
    'task_open_tenant' => (int) $base()->whereRaw('(' . $sqlTenant . ')')->count(),
    'task_open_all' => (int) $base()->whereRaw('(' . $sqlAll . ')')->count(),
    'by_stage' => $byStage,
    'gtm' => $gtm,
], JSON_UNESCAPED_UNICODE), PHP_EOL;
