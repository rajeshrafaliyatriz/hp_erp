<?php

/**
 * One-off, idempotent importer for the user-supplied Gujarat partner workbook.
 *
 * Run against the requested DB3 connection:
 *   $env:DB_CONNECTION='db3'; php scripts/import_g2g_gujarat_partner_workbook.php "C:\\Users\\MILAN\\Downloads\\G2G_Gujarat_Partner_Import_Enriched.xlsx"
 *
 * The workbook is a partner-prospect research pack, rather than a tender/feed. Each
 * organisation is therefore stored as a partnership signal in the G2G/B2B lane; its
 * row's research status and confidence are kept on the Outreach contact description.
 */

use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Outreach\OutreachWriter;
use App\Domain\Signals\Support\StructuredAi;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

const TENANT_ID = 6;
const ACTOR_ID = 28;
const REPORT_DATE = '2026-12-02';

$path = $argv[1] ?? '';
if ($path === '' || ! is_file($path)) {
    fwrite(STDERR, "Usage: php scripts/import_g2g_gujarat_partner_workbook.php <workbook.xlsx>\n");
    exit(2);
}
if ((string) config('database.default') !== 'db3') {
    fwrite(STDERR, "Refusing to run: set DB_CONNECTION=db3 explicitly.\n");
    exit(2);
}
if (! class_exists(ZipArchive::class)) {
    fwrite(STDERR, "ZipArchive is required to read .xlsx files.\n");
    exit(2);
}

/** @return list<array<string, string>> */
function workbookRows(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('Could not open the workbook.');
    }
    try {
        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $xml = simplexml_load_string($sharedXml);
            $xml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            foreach ($xml->xpath('//x:si') ?: [] as $item) {
                $item->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $shared[] = implode('', array_map('strval', $item->xpath('.//x:t') ?: []));
            }
        }
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($sheetXml === false) {
            throw new RuntimeException('The workbook has no first worksheet.');
        }
        $xml = simplexml_load_string($sheetXml);
        $xml->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $raw = [];
        foreach ($xml->xpath('//x:sheetData/x:row') ?: [] as $row) {
            $row->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $out = [];
            foreach ($row->xpath('./x:c') ?: [] as $cell) {
                $ref = (string) $cell['r'];
                $col = preg_replace('/\d+/', '', $ref);
                $cell->registerXPathNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
                $value = (string) (($cell->xpath('./x:v')[0] ?? null));
                if ((string) $cell['t'] === 's' && $value !== '') {
                    $value = $shared[(int) $value] ?? '';
                } elseif ($value === '') {
                    $value = implode('', array_map('strval', $cell->xpath('./x:is/x:t') ?: []));
                }
                $out[$col] = trim($value);
            }
            $raw[] = $out;
        }
    } finally {
        $zip->close();
    }
    if ($raw === []) {
        return [];
    }
    $headers = $raw[0];
    $rows = [];
    foreach (array_slice($raw, 1) as $rawRow) {
        $row = [];
        foreach ($headers as $col => $header) {
            $row[$header] = $rawRow[$col] ?? '';
        }
        if (trim($row['Company'] ?? '') !== '') {
            $rows[] = $row;
        }
    }
    return $rows;
}

function cityFromNotes(string $notes): ?string
{
    $first = null;
    foreach (['Ahmedabad', 'Vadodara', 'Surat', 'Jamnagar', 'Gandhinagar', 'Vapi', 'Bharuch', 'Bhat'] as $city) {
        if (preg_match('/\b' . preg_quote($city, '/') . '\b/ui', $notes, $match, PREG_OFFSET_CAPTURE)) {
            if ($first === null || $match[0][1] < $first['offset']) {
                $first = ['city' => $city, 'offset' => $match[0][1]];
            }
        }
    }
    // Bhat is a locality in Gandhinagar. The catalogue does not treat it as a city,
    // so keep the parent city for the filter rather than creating a false city value.
    $found = $first['city'] ?? null;

    return $found === 'Bhat' ? 'Gandhinagar' : $found;
}

function sourceUrl(array $row): string
{
    foreach (['Contact verification source', 'Company website / domain'] as $key) {
        $url = trim((string) ($row[$key] ?? ''));
        if (filter_var($url, FILTER_VALIDATE_URL)) {
            return $url;
        }
    }
    // A transparent search link is preferable to inventing a company URL. It records that
    // this row is an unverified workbook lead and gives the reviewer a safe starting point.
    return 'https://www.google.com/search?q=' . rawurlencode(trim((string) $row['Company']) . ' Gujarat');
}

function sourceFetchLevel(array $row): string
{
    return trim((string) ($row['Contact verification source'] ?? '')) !== '' || trim((string) ($row['Company website / domain'] ?? '')) !== ''
        ? 'page_text' : 'search_snippet';
}

function personInput(array $row): array
{
    $name = trim((string) ($row['Name'] ?? ''));
    $general = preg_match('/\(general contact\)$/i', $name) === 1;
    if ($general) {
        $name = '';
    }
    $notes = trim((string) ($row['Notes'] ?? ''));
    $research = trim((string) ($row['Research status'] ?? ''));
    $confidence = trim((string) ($row['Data confidence'] ?? ''));
    $provenance = trim((string) ($row['Contact verification source'] ?? ''));
    $description = implode("\n", array_filter([
        $notes,
        $research !== '' ? "Research status: {$research}" : null,
        $confidence !== '' ? "Data confidence: {$confidence}" : null,
        $provenance !== '' ? "Verification source: {$provenance}" : null,
    ]));
    return array_filter([
        'full_name' => $name !== '' ? $name : null,
        'designation' => trim((string) ($row['Job title'] ?? '')) ?: ($general ? 'Organisation contact' : null),
        'contact_role' => trim((string) ($row['Buying role'] ?? '')) ?: null,
        'email' => trim((string) ($row['Email'] ?? '')) ?: null,
        'phone' => trim((string) ($row['Phone'] ?? '')) ?: null,
        'linkedin_url' => trim((string) ($row['LinkedIn URL'] ?? '')) ?: null,
        'description' => $description ?: null,
        'is_primary' => ! $general,
    ], fn ($value) => $value !== null);
}

$rows = workbookRows($path);
if ($rows === []) {
    fwrite(STDERR, "The workbook contains no company rows.\n");
    exit(1);
}

// Website domains identify the two deliberately marked alternate accounts in the workbook
// (BRIOS and HiGraph), so the import creates one company with aliases instead of duplicates.
$groups = [];
foreach ($rows as $row) {
    $website = trim((string) ($row['Company website / domain'] ?? ''));
    $domain = $website !== '' ? strtolower((string) parse_url($website, PHP_URL_HOST)) : '';
    $key = $domain !== '' ? "domain:{$domain}" : 'name:' . StructuredAi::normalise((string) $row['Company']);
    $groups[$key][] = $row;
}

// Outreach has two location mechanisms: the canonical geo ids power the common
// geo filter, while the Country > State > City filter reads a signal's named
// region_scope. Keep both representations aligned with Notes. One row can hold
// only one city; for an explicitly multi-city note, its first stated city is used
// (for example, "Jamnagar / Ahmedabad" maps to Jamnagar).
$gujaratStateId = (int) DB::table('geo_states')->where('name', 'Gujarat')->value('id');
$cityIds = DB::table('geo_cities')->where('state_id', $gujaratStateId)->pluck('id', 'name')->all();
$citySync = ['mapped' => 0, 'no_city_stated' => 0, 'companies' => 0, 'signals' => 0, 'contacts' => 0];
foreach ($groups as $group) {
    $primary = $group[0];
    $city = cityFromNotes((string) ($primary['Notes'] ?? ''));
    $cityId = $city === null ? null : (isset($cityIds[$city]) ? (int) $cityIds[$city] : null);
    $company = DB::table('g2g_companies')->where('sub_institute_id', TENANT_ID)
        ->where('normalized_name', StructuredAi::normalise((string) $primary['Company']))->first(['id']);
    if (! $company) {
        continue; // first import: MarketImporter creates the company below.
    }
    $citySync[$cityId === null ? 'no_city_stated' : 'mapped']++;
    $place = ['state' => 'Gujarat', 'state_id' => $gujaratStateId, 'country_code' => 'IN', 'updated_at' => now()];
    if ($cityId !== null) {
        $place += ['city_id' => $cityId, 'geo_source' => 'text'];
    }
    $regionScope = json_encode(array_filter([
        'country' => 'India',
        'state' => 'Gujarat',
        'city' => $city,
    ], fn ($value) => $value !== null && $value !== ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $citySync['companies'] += DB::table('g2g_companies')->where('id', $company->id)->update($place);
    $signalPlace = $place;
    unset($signalPlace['state']);
    $signalScope = $signalPlace + ['region_scope' => $regionScope];
    $citySync['signals'] += DB::table('g2g_company_opportunities')->where('sub_institute_id', TENANT_ID)
        ->where('company_id', $company->id)->where('business_fit', 'g2g')->where('source_url', sourceUrl($primary))->update($signalScope);
    $citySync['contacts'] += DB::table('g2g_signal_contacts')->where('sub_institute_id', TENANT_ID)
        ->where('company_id', $company->id)->whereNull('deleted_at')->update($signalPlace);
}
if (in_array('--sync-cities-only', $argv, true)) {
    echo json_encode(['city_sync' => $citySync], JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

$records = [];
$groupKeys = [];
foreach ($groups as $key => $group) {
    $primary = $group[0];
    $company = trim((string) $primary['Company']);
    $notes = trim((string) ($primary['Notes'] ?? ''));
    $confidence = strtolower(trim((string) ($primary['Data confidence'] ?? '')));
    $official = sourceFetchLevel($primary) === 'page_text';
    $access = (trim((string) ($primary['Email'] ?? '')) !== '' || trim((string) ($primary['Phone'] ?? '')) !== '') ? 4 : 1;
    $evidence = str_starts_with($confidence, 'high') ? 5 : (str_starts_with($confidence, 'medium') ? 3 : 1);
    $city = cityFromNotes($notes);
    $records[] = [
        'buyer' => [
            'name' => $company,
            'type' => 'enterprise',
            'state' => 'Gujarat',
            'city' => $city,
            'country' => 'India',
            'website' => trim((string) ($primary['Company website / domain'] ?? '')) ?: null,
            'aliases' => array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) $r['Company']), $group), fn ($n) => $n !== $company))),
        ],
        'trigger_type' => 'partnership',
        'trigger_summary' => "Potential G2G private-sector partnership identified in the supplied Gujarat research: {$notes}",
        'what_happened' => 'The user-supplied Gujarat partner research identified this organisation as a potential private-sector G2G partner.',
        'source_url' => sourceUrl($primary),
        'source_title' => 'User-supplied G2G Gujarat Partner Import Enriched workbook',
        'event_date' => REPORT_DATE,
        'claim_level' => 'inference',
        'fetch_level' => $official ? 'page_text' : 'search_snippet',
        'business_fit' => 'g2g',
        'candidate_need_codes' => ['N01', 'N03'],
        'buyer_segment' => 'B2B: Private organisations',
        'likely_problem' => $notes ?: 'Potential partner fit requires qualification.',
        'what_we_could_sell' => 'A G2G capability and HRIT partnership discovery meeting for the organisation’s private-sector clients.',
        'entry_point' => 'si_partnership',
        'scale' => 'medium',
        'soft_marketing_angle' => 'Explore a qualified partnership around capability intelligence, competency mapping and HRIT delivery.',
        'scores' => [
            'buying_signal' => 3, 'problem_fit' => 4, 'product_fit' => 4, 'accessibility' => $access,
            'urgency' => 2, 'potential_value' => 3, 'evidence_quality' => $evidence,
            'reasoning' => 'Partner-fit score derived from the supplied research pack; confidence is retained on the contact record.',
        ],
    ];
    $groupKeys[] = $key;
}

// A stopped command can leave completed per-record transactions behind while its scan log
// is still marked running. Resume only records whose exact source URL is not already present.
// This also avoids re-running the legacy alias writer, whose old unique index is stricter than
// the normal resolver's repeat-import path on this MariaDB host.
$pending = [];
foreach ($records as $record) {
    $alreadyStored = DB::table('g2g_company_opportunities')
        ->where('sub_institute_id', TENANT_ID)
        ->where('source_url', $record['source_url'])
        ->where('business_fit', 'g2g')
        ->exists();
    if (! $alreadyStored) {
        $pending[] = $record;
    }
}

$run = DB::table('g2g_research_runs')->where('sub_institute_id', TENANT_ID)->where('report_date', REPORT_DATE)
    ->where('product_key', 'g2g')->where('customer_model', 'b2b')->where('stage_message', 'like', 'G2G Gujarat partner workbook import:%')->first();
if (! $run) {
    $runId = DB::table('g2g_research_runs')->insertGetId([
        'sub_institute_id' => TENANT_ID, 'report_date' => REPORT_DATE, 'trigger' => 'manual', 'status' => 'running',
        'stage' => 'importing', 'stage_message' => 'G2G Gujarat partner workbook import: importing.', 'started_at' => now(), 'product_key' => 'g2g',
        'customer_model' => 'b2b', 'scope_key' => App\Domain\Signals\Opportunities\ResearchRunScope::key(TENANT_ID, 'g2g', null, 'b2b', null),
        'queries_run' => 0, 'queries_failed' => 0,
    ]);
} else {
    $runId = (int) $run->id;
}

$result = $pending === []
    ? ['scan_log_id' => null, 'received' => 0, 'accepted' => 0, 'updated' => 0, 'duplicate' => 0, 'rejected' => 0, 'results' => []]
    : app(MarketImporter::class)->import(TENANT_ID, $pending, [
        'source_label' => 'G2G Gujarat Partner Import Enriched.xlsx', 'origin' => 'command', 'user_id' => ACTOR_ID,
        'research_run_id' => $runId,
    ]);

$writer = app(OutreachWriter::class);
$contactsAdded = $contactsExisting = $contactsSkipped = 0;
foreach ($groups as $group) {
    $companyName = trim((string) $group[0]['Company']);
    $company = DB::table('g2g_companies')->where('sub_institute_id', TENANT_ID)->where('normalized_name', StructuredAi::normalise($companyName))->first(['id']);
    if (! $company) {
        throw new RuntimeException("Imported company could not be resolved: {$companyName}");
    }
    foreach ($group as $row) {
        $input = personInput($row);
        if ($input === []) {
            $contactsSkipped++;
            continue;
        }
        $made = $writer->addPerson(TENANT_ID, ACTOR_ID, ['company_id' => (int) $company->id] + $input);
        if (($made['ok'] ?? false) === true) {
            $contactsAdded++;
        } elseif (($made['code'] ?? '') === 'duplicate') {
            $contactsExisting++;
        } else {
            $contactsSkipped++;
            fwrite(STDERR, 'Skipped contact for ' . $companyName . ': ' . ($made['message'] ?? 'unknown validation error') . "\n");
        }
    }
}

$accepted = $result['accepted'] + $result['updated'] + $result['duplicate'];
DB::table('g2g_research_runs')->where('id', $runId)->update([
    'status' => $result['rejected'] > 0 ? 'partial' : 'success', 'stage' => 'completed',
    'stage_message' => "G2G Gujarat partner workbook import: {$result['accepted']} added, {$result['updated']} updated, {$result['duplicate']} duplicate, {$result['rejected']} rejected.",
    'completed_at' => now(), 'sources_found' => count($records), 'companies_researched' => $accepted,
    'opportunities_qualified' => $accepted, 'opportunities_new' => $result['accepted'], 'opportunities_rejected' => $result['rejected'],
]);

echo json_encode([
    'companies_in_workbook' => count($groups), 'signals_pending_at_start' => count($pending), 'signals' => $result,
    'contacts_added' => $contactsAdded, 'contacts_existing' => $contactsExisting, 'contacts_skipped' => $contactsSkipped,
    'research_run_id' => $runId,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
