<?php

namespace Tests\Feature;

use App\Domain\Signals\AiSignals\AiDelivery;
use App\Domain\Signals\AiSignals\AiFileException;
use App\Domain\Signals\AiSignals\AiFileReader;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Market\ScanLog;
use App\Domain\Signals\Opportunities\Company;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\ProductProfile;
use App\Models\auth\tbluserModel;
use App\Support\QueueWorkerLauncher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A person's signal file for one AI source: upload -> preview -> import, through the existing pipeline. In-memory sqlite, every external request blocked,
 * no provider, model or search is ever called.
 */
class AiFileImportTest extends TestCase
{
    private const T1 = 1;
    private const T2 = 2;

    private const COLUMNS = 'company,trigger_summary,what_happened,event_date,source_url,source_title,claim_level,fetch_level,trigger_type,buyer_type,buyer_state';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Carbon::setTestNow('2026-11-27 10:00:00');
        Cache::flush();
        config(['signals.legacy_product_icp' => true, 'signals.web_search.driver' => 'none', 'signals_connectors.contact_research.enabled' => false]);
        QueueWorkerLauncher::fake(fn () => null);

        Schema::create('personal_access_tokens', function ($t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('tenant_setting', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('setting_key');
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->integer('status')->default(1);
        });
        foreach ([
            '2026_09_30_150000_create_g2g_opportunity_and_ingestion_tables', '2026_09_30_180000_add_signal_fields_to_ingestion_findings',
            '2026_09_30_200000_add_research_sources_and_signal_kind', '2026_09_30_220000_create_g2g_portfolio_and_partners_tables',
            '2026_09_30_230000_add_claude_feed_and_linking_fields', '2026_10_01_130000_add_stage_to_g2g_research_runs',
            '2026_10_08_100000_extend_g2g_signals_for_market_import', '2026_11_29_090000_add_assessment_to_g2g_company_opportunities',
            '2026_12_01_090000_add_product_key_to_signals_runs_and_sources', '2026_10_14_100000_create_g2g_icp_profiles_tables',
            '2026_12_07_090000_add_scope_to_g2g_company_opportunities', '2026_11_04_120000_create_g2g_data_connector_tables',
            '2026_11_04_140000_extend_g2g_data_connectors_for_social_sync', '2026_12_10_100000_create_g2g_connector_provider_settings_tables',
            '2026_12_20_100000_add_sync_report_and_monitoring_columns', '2026_12_28_100000_create_g2g_signal_contacts_table',
            '2026_12_29_100000_create_g2g_ai_deliveries_table', '2026_12_31_090000_add_source_identity_and_context_audit_to_company_opportunities',
        ] as $m) {
            (require base_path("database/migrations/{$m}.php"))->up();
        }
        DB::table('tbluserprofilemaster')->insert([['id' => 1, 'name' => 'Administrator', 'role_key' => 'administrator'], ['id' => 2, 'name' => 'Employee', 'role_key' => 'employee']]);
        foreach ([self::T1, self::T2] as $tenant) {
            ProductProfile::create([
                'sub_institute_id' => $tenant, 'product_name' => 'ScholarClone', 'description' => 'School ERP system', 'problems_solved' => 'Manual school operations',
                'features' => 'Fee collection', 'target_industries' => ['Education'], 'target_markets' => ['India'], 'keywords' => ['school erp'],
                'excluded' => [], 'research_enabled' => true, 'research_frequency' => 'daily', 'recency_days' => 30,
            ]);
        }
    }

    protected function tearDown(): void
    {
        QueueWorkerLauncher::fake(null);
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function h(int $tenant = self::T1): array
    {
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'sub_institute_id' => $tenant, 'user_profile_id' => 1]);

        return ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    /** @return array<string, mixed> a record that passes the existing quality gate */
    private function signal(array $o = []): array
    {
        return $o + [
            'buyer' => ['name' => 'Sunrise Public School', 'type' => 'school', 'state' => 'Maharashtra'], 'trigger_type' => 'vendor_search',
            'trigger_summary' => 'The school is comparing school ERP vendors for the next academic year.',
            'what_happened' => 'Sunrise Public School published a notice inviting school ERP vendors to demonstrate.', 'event_date' => '2026-11-25',
            'source_url' => 'https://news.example.com/sunrise-erp', 'source_title' => 'Sunrise ERP notice', 'claim_level' => 'inference', 'fetch_level' => 'search_snippet',
        ];
    }

    /** @param list<array<string, mixed>> $signals */
    private function jsonFile(array $signals, string $name = 'signals.json', array $envelope = []): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, json_encode($envelope + ['signals' => $signals], JSON_UNESCAPED_SLASHES));
    }

    private function csvRow(string $company, string $url, string $date = '2026-11-25'): string
    {
        return implode(',', [$company, '"The school is comparing school ERP vendors for the next academic year."', '"A notice invited school ERP vendors to demonstrate."', $date, $url, 'Notice', 'inference', 'search_snippet', 'vendor_search', 'school', 'Maharashtra']);
    }

    private function csvFile(array $rows, string $name = 'signals.csv', string $header = self::COLUMNS): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $header . "\n" . implode("\n", $rows) . "\n");
    }

    /** A real .xlsx (a ZIP of XML parts), built by hand because this PHP has no zip extension. @param list<list<string>> $grid */
    private function xlsx(array $grid, string $name = 'signals.xlsx'): UploadedFile
    {
        $cols = fn (int $i) => chr(65 + $i);
        $rows = '';
        foreach ($grid as $r => $cells) {
            $rows .= '<row r="' . ($r + 1) . '">';
            foreach ($cells as $c => $v) {
                $ref = $cols($c) . ($r + 1);
                $rows .= $v === ''
                    ? ''
                    : (is_numeric($v) && $r > 0 ? "<c r=\"{$ref}\"><v>{$v}</v></c>" : "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>" . htmlspecialchars($v, ENT_XML1) . '</t></is></c>');
            }
            $rows .= '</row>';
        }
        $parts = [
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Signals" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet><sheetData>' . $rows . '</sheetData></worksheet>',
        ];

        return UploadedFile::fake()->createWithContent($name, $this->zip($parts));
    }

    /** @param array<string, string> $parts */
    private function zip(array $parts): string
    {
        $out = '';
        $central = '';
        foreach ($parts as $name => $data) {
            $offset = strlen($out);
            $crc = crc32($data);
            $out .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, 0, 0, 0, $crc, strlen($data), strlen($data), strlen($name), 0) . $name . $data;
            $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, 0, 0, 0, $crc, strlen($data), strlen($data), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }

        return $out . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($parts), count($parts), strlen($central), strlen($out), 0);
    }

    private function preview(string $provider, UploadedFile $file, int $tenant = self::T1): \Illuminate\Testing\TestResponse
    {
        return $this->post("/api/signals/ingestion/ai-signals/{$provider}/files/preview", ['file' => $file], $this->h($tenant));
    }

    private function savedSignals(): int
    {
        return CompanyOpportunity::count();
    }

    // ── reading files ────────────────────────────────────────────────────────

    public function test_each_format_is_read_into_the_same_records(): void
    {
        $reader = new AiFileReader();
        $json = $reader->read(json_encode(['signals' => [$this->signal()]]), 'a.json', 200);
        $this->assertSame('json', $json['format']);
        $this->assertSame('Sunrise Public School', $json['entries'][0]['record']['buyer']['name']);

        $csv = $reader->read(self::COLUMNS . "\n" . $this->csvRow('Sunrise Public School', 'https://news.example.com/sunrise-erp') . "\n", 'a.csv', 200);
        $this->assertSame('Sunrise Public School', $csv['entries'][0]['record']['buyer']['name']);
        $this->assertSame('school', $csv['entries'][0]['record']['buyer']['type']);
        $this->assertSame('2026-11-25', $csv['entries'][0]['record']['event_date']);
        $this->assertSame(2, $csv['entries'][0]['row'], 'the row number is the row in the file (the header is row 1)');

        $grid = [explode(',', self::COLUMNS), ['Sunrise Public School', 'The school is comparing school ERP vendors.', 'A notice.', '46351', 'https://news.example.com/s', 'Notice', 'inference', 'search_snippet', 'vendor_search', 'school', 'Maharashtra']];
        $xlsx = $reader->read($this->xlsx($grid)->getContent(), 'a.xlsx', 200);
        $this->assertSame('Sunrise Public School', $xlsx['entries'][0]['record']['buyer']['name']);
        $this->assertSame('2026-11-25', $xlsx['entries'][0]['record']['event_date'], 'an Excel serial number in a date column becomes its calendar day');
        $this->assertSame('https://news.example.com/s', $xlsx['entries'][0]['record']['source_url']);

        $xls = $reader->read((string) file_get_contents(base_path('tests/Fixtures/ai_files/signals-sample.xls')), 'a.xls', 200);
        $this->assertSame('xls', $xls['format']);
        $this->assertCount(2, $xls['entries']);
        $this->assertSame('Northfield Academy', $xls['entries'][0]['record']['buyer']['name']);
        $this->assertSame('https://news.example.com/lakeview', $xls['entries'][1]['record']['source_url']);
    }

    public function test_unusable_files_are_refused_in_words_and_the_type_is_decided_by_content(): void
    {
        $reader = new AiFileReader();
        $refuses = function (string $bytes, string $name, string $code, int $max = 200) use ($reader) {
            try {
                $reader->read($bytes, $name, $max);
                $this->fail("expected {$code} for {$name}");
            } catch (AiFileException $e) {
                $this->assertSame($code, $e->reasonCode, $name . ': ' . $e->getMessage());
                $this->assertNotSame('', $e->getMessage());
            }
        };
        $refuses('{"signals": [', 'a.json', 'invalid_json');
        $refuses('   ', 'a.csv', 'empty_file');
        $refuses('hello', 'a.txt', 'unsupported_format');
    }

    public function test_csv_with_missing_required_columns_or_a_renamed_binary_is_refused(): void
    {
        $reader = new AiFileReader();
        $cases = [
            ["name,notes\nA,b\n", 'a.csv', 'invalid_headers'],
            [$this->xlsx([['company', 'source_url'], ['A', 'https://x.test']])->getContent(), 'a.csv', 'format_mismatch'],
            ["\x00\x01\x02binary", 'a.csv', 'unsupported_format'],
            ["company,source_url\n", 'a.csv', 'no_records'],
        ];
        foreach ($cases as [$bytes, $name, $code]) {
            try {
                $reader->read($bytes, $name, 200);
                $this->fail("expected {$code}");
            } catch (AiFileException $e) {
                $this->assertSame($code, $e->reasonCode, $e->getMessage());
            }
        }
        try {
            $reader->read(self::COLUMNS . "\n" . $this->csvRow('A', 'https://x.test/1') . "\n" . $this->csvRow('B', 'https://x.test/2') . "\n", 'a.csv', 1);
            $this->fail('expected too_many_records');
        } catch (AiFileException $e) {
            $this->assertSame('too_many_records', $e->reasonCode);
        }
    }

    public function test_a_malformed_row_is_kept_in_place_and_a_formula_like_value_is_reported(): void
    {
        $reader = new AiFileReader();
        $bad = 'Sunrise,"summary",what,2026-11-25,https://x.test/a,t,inference,search_snippet,vendor_search,school,MH,EXTRA,CELLS';
        $formula = '=HYPERLINK("https://evil.test"),"s","w",2026-11-25,https://x.test/b,t,inference,search_snippet,vendor_search,school,MH';
        $r = $reader->read(self::COLUMNS . "\n{$bad}\n{$formula}\n", 'a.csv', 200);
        $this->assertNull($r['entries'][0]['record']);
        $this->assertStringContainsString('more values than', (string) $r['entries'][0]['error']);
        $this->assertNotEmpty($r['entries'][1]['formula_cells'], 'a value that starts like a formula is reported');
        $this->assertSame('=HYPERLINK("https://evil.test")', $r['entries'][1]['record']['buyer']['name'], 'and kept verbatim, as text');
    }

    // ── preview does not import ──────────────────────────────────────────────

    public function test_uploading_a_file_shows_a_preview_and_saves_nothing(): void
    {
        $file = $this->csvFile([
            $this->csvRow('Sunrise Public School', 'https://news.example.com/sunrise-erp'),
            $this->csvRow('Sunrise Public School', 'https://news.example.com/sunrise-erp'),            // the same signal twice in the file
            $this->csvRow('Hillside School', 'https://news.example.com/hillside', 'yesterday'),        // an invalid date
            $this->csvRow('', 'https://news.example.com/none'),                                         // no organisation
            $this->csvRow('Greenfield School', 'https://news.example.com/greenfield'),
        ]);
        $res = $this->preview('claude', $file)->assertOk();
        $d = $res->json('data');

        $this->assertSame('preview', $d['status']);
        $this->assertSame(['total' => 5, 'valid' => 2, 'duplicate' => 1, 'rejected' => 2, 'review' => 0, 'importable' => 2], $d['summary']);
        $statuses = array_column($d['rows'], 'status', 'row');
        $this->assertSame('valid', $statuses[2]);
        $this->assertSame('duplicate', $statuses[3]);
        $this->assertSame('rejected', $statuses[4]);
        $this->assertSame('rejected', $statuses[5]);
        $this->assertNotEmpty($d['rows'][2]['reason'], 'a rejected row says why');
        $this->assertSame('Sunrise Public School', $d['rows'][0]['company']);

        $this->assertSame(0, $this->savedSignals(), 'a preview creates no signal');
        $this->assertSame(0, Company::count(), 'and no organisation');
        $this->assertSame(0, ScanLog::count(), 'and no import log');
        $this->assertSame('preview', AiDelivery::firstOrFail()->status);
    }

    public function test_the_file_alone_does_not_make_a_source_look_connected(): void
    {
        $this->preview('gpt', $this->jsonFile([$this->signal()]))->assertOk();

        $slot = collect($this->getJson('/api/signals/ingestion/ai-signals', $this->h())->assertOk()->json('data'))->firstWhere('provider', 'gpt');
        $this->assertFalse($slot['configured']);
        $this->assertFalse($slot['enabled']);
        $this->assertSame('not_configured', $slot['state']);
        $connector = DataConnector::where('type', 'ai_gpt')->firstOrFail();
        $this->assertFalse((bool) $connector->sync_enabled);
        $this->assertSame('disconnected', $connector->connection_status);
        $this->assertEmpty($connector->credentials['delivery_token_hash'] ?? null, 'no secret was created');
    }

    // ── confirm / cancel / idempotency ───────────────────────────────────────

    public function test_confirming_imports_only_what_passed_with_the_providers_identity(): void
    {
        $file = $this->csvFile([
            $this->csvRow('Sunrise Public School', 'https://news.example.com/sunrise-erp'),
            $this->csvRow('Hillside School', 'https://news.example.com/hillside', 'yesterday'),
        ], 'deepseek-run.csv');
        $id = $this->preview('deepseek', $file)->json('data.delivery_id');

        $res = $this->postJson("/api/signals/ingestion/ai-signals/deepseek/files/{$id}/import", [], $this->h())->assertOk();
        $this->assertSame('partial', $res->json('data.status'));
        $this->assertSame(1, $res->json('data.imported'));
        $this->assertSame(1, $res->json('data.failed'));
        $this->assertSame('deepseek-run.csv', $res->json('data.filename'));

        $this->assertSame(1, $this->savedSignals(), 'only the valid row became a signal');
        $o = CompanyOpportunity::firstOrFail();
        $this->assertSame('llm', $o->source_type);
        $this->assertSame('deepseek', $o->source_provider);
        $this->assertSame('ai:deepseek', $o->import_source);
        $this->assertSame('delivery:' . $id, $o->source_ref);
        $this->assertSame('2026-11-25', $o->event_date->toDateString(), 'the published date is the file\'s own, not the import day');
        $this->assertNull($o->customer_model, 'no Market Context was given, so it is Unassigned: nothing is invented');
        $this->assertSame('partial', AiDelivery::findOrFail($id)->status);
    }

    public function test_two_confirmations_import_once_and_a_repeated_file_is_not_imported_again(): void
    {
        $id = $this->preview('claude', $this->jsonFile([$this->signal()]))->json('data.delivery_id');

        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/import", [], $this->h())->assertOk();
        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/import", [], $this->h())->assertStatus(409)->assertJson(['code' => 'not_a_preview']);
        $this->assertSame(1, $this->savedSignals());

        $again = $this->preview('claude', $this->jsonFile([$this->signal()], 'renamed.json'));
        $again->assertStatus(409)->assertJson(['code' => 'already_received']);
        $this->assertSame(1, AiDelivery::count(), 'the same content is the same delivery');
        $this->assertSame(1, $this->savedSignals());
    }

    public function test_a_cancelled_preview_saves_nothing_and_can_be_uploaded_again(): void
    {
        $file = $this->jsonFile([$this->signal()]);
        $id = $this->preview('claude', $file)->json('data.delivery_id');

        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/cancel", [], $this->h())->assertOk();
        $d = AiDelivery::findOrFail($id);
        $this->assertSame('cancelled', $d->status);
        $this->assertSame('', (string) $d->payload, 'the stored records are blanked');
        $this->assertSame(0, $this->savedSignals());
        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/import", [], $this->h())->assertStatus(409);
        $this->assertSame(0, $this->savedSignals());

        $this->assertSame($id, $this->preview('claude', $this->jsonFile([$this->signal()]))->assertOk()->json('data.delivery_id'), 'the same content revives the same delivery');
    }

    public function test_an_expired_preview_is_discarded_and_cannot_be_imported(): void
    {
        $id = $this->preview('claude', $this->jsonFile([$this->signal()]))->json('data.delivery_id');
        Carbon::setTestNow(Carbon::now()->addHours(30));

        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/import", [], $this->h())->assertStatus(410);
        $this->assertSame(0, $this->savedSignals());
        $this->assertSame('', (string) AiDelivery::findOrFail($id)->payload);
    }

    public function test_a_file_with_nothing_importable_cannot_be_imported(): void
    {
        $id = $this->preview('claude', $this->csvFile([$this->csvRow('Hillside School', 'https://x.test/h', 'yesterday')]))->assertOk()->json('data.delivery_id');

        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/import", [], $this->h())->assertStatus(422)->assertJson(['code' => 'nothing_to_import']);
        $this->assertSame(0, $this->savedSignals());
    }

    public function test_a_signal_already_in_g2g_is_a_duplicate_in_the_preview_and_never_a_second_signal(): void
    {
        $first = $this->preview('claude', $this->jsonFile([$this->signal()]))->json('data.delivery_id');
        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$first}/import", [], $this->h())->assertOk();

        $other = $this->signal(['event_date' => '2026-11-26']);   // different content, same organisation, event type and source link
        $res = $this->preview('claude', $this->jsonFile([$other], 'second.json'))->assertOk();
        $this->assertSame('duplicate', $res->json('data.rows.0.status'));
        $this->assertSame('already_in_g2g', $res->json('data.rows.0.reason_code'));

        $id = $res->json('data.delivery_id');
        $this->assertSame(0, $res->json('data.summary.importable'));
        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/import", [], $this->h())->assertStatus(422);
        $this->assertSame(1, $this->savedSignals());
    }

    // ── identity, tenants, limits ────────────────────────────────────────────

    public function test_a_file_that_names_another_provider_is_refused(): void
    {
        $this->preview('gemini', $this->jsonFile([$this->signal()], 'a.json', ['provider' => 'claude']))
            ->assertStatus(422)->assertJson(['code' => 'provider_mismatch']);
        $this->assertSame(0, AiDelivery::count());
    }

    public function test_one_organisation_cannot_see_confirm_or_cancel_anothers_preview(): void
    {
        $id = $this->preview('claude', $this->jsonFile([$this->signal()]))->json('data.delivery_id');

        $this->getJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/preview", $this->h(self::T2))->assertStatus(404);
        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/import", [], $this->h(self::T2))->assertStatus(404);
        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/cancel", [], $this->h(self::T2))->assertStatus(404);
        $this->assertSame('preview', AiDelivery::findOrFail($id)->status);
        $this->assertSame(0, $this->savedSignals());

        $this->getJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/preview", $this->h())->assertOk()->assertJsonPath('data.delivery_id', $id);
    }

    public function test_an_unknown_provider_and_a_missing_or_oversized_file_are_refused(): void
    {
        $this->post('/api/signals/ingestion/ai-signals/grok/files/preview', ['file' => $this->jsonFile([$this->signal()])], $this->h())->assertStatus(404);
        $this->postJson('/api/signals/ingestion/ai-signals/claude/files/preview', [], $this->h())->assertStatus(422)->assertJson(['code' => 'no_file']);

        config(['signals_connectors.ai_delivery.file_max_kb' => 1]);
        $big = UploadedFile::fake()->createWithContent('big.json', json_encode(['signals' => array_fill(0, 40, $this->signal())]));
        $this->preview('claude', $big)->assertStatus(413)->assertJson(['code' => 'too_large']);
        $this->assertSame(0, AiDelivery::count());
    }

    public function test_the_manual_paste_and_scheduled_delivery_still_work_alongside_files(): void
    {
        $r = $this->postJson('/api/signals/ingestion/ai-signals/claude/enable', [], $this->h())->assertStatus(201);
        $secret = $r->json('secret');
        $this->call('POST', '/api/signals/ai-delivery', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $secret, 'HTTP_ACCEPT' => 'application/json'], json_encode(['signals' => [$this->signal()]]))->assertStatus(202);
        $this->assertSame('webhook', AiDelivery::firstOrFail()->via);

        // a file for the same source goes beside it and does not disturb it
        $id = $this->preview('claude', $this->jsonFile([$this->signal(['buyer' => ['name' => 'Other School', 'type' => 'school'], 'source_url' => 'https://news.example.com/other'])]))->json('data.delivery_id');
        $this->postJson("/api/signals/ingestion/ai-signals/claude/files/{$id}/import", [], $this->h())->assertOk();
        $this->assertSame(['file', 'webhook'], AiDelivery::orderBy('via')->pluck('via')->all());
        $slot = collect($this->getJson('/api/signals/ingestion/ai-signals', $this->h())->json('data'))->firstWhere('provider', 'claude');
        $this->assertTrue($slot['configured'], 'the secret and the schedule are untouched');
    }

    // ── signals received ─────────────────────────────────────────────────────

    public function test_the_llm_signals_received_list_filters_by_provider_status_date_and_search(): void
    {
        $import = function (string $provider, array $signals, string $name) {
            $id = $this->preview($provider, $this->jsonFile($signals, $name))->assertOk()->json('data.delivery_id');
            $this->postJson("/api/signals/ingestion/ai-signals/{$provider}/files/{$id}/import", [], $this->h());
        };
        $import('claude', [$this->signal(), $this->signal(['buyer' => ['name' => 'Bad Date School'], 'event_date' => 'last week', 'source_url' => 'https://x.test/bad'])], 'c.json');
        Carbon::setTestNow('2026-12-20 10:00:00');
        $import('gpt', [$this->signal(['buyer' => ['name' => 'Riverside Academy', 'type' => 'school'], 'source_url' => 'https://news.example.com/riverside'])], 'g.json');

        $list = fn (string $q = '', int $tenant = self::T1) => $this->getJson('/api/signals/ingestion/received/llm' . $q, $this->h($tenant))->assertOk()->json('data');

        $all = $list();
        $this->assertSame(3, $all['total']);
        $this->assertSame(['imported' => 2, 'duplicate' => 0, 'rejected' => 1, 'needs_review' => 0], $all['counts']);
        $this->assertSame('LLM · GPT', $all['items'][0]['badge'], 'newest delivery first, with its provider');

        $this->assertSame(['Sunrise Public School'], array_column($list('?provider=claude&status=imported')['items'], 'company'));
        $this->assertSame('rejected', $list('?status=rejected')['items'][0]['status']);
        $this->assertNotEmpty($list('?status=rejected')['items'][0]['reason']['text']);
        $this->assertSame(1, $list('?search=riverside')['total']);
        $this->assertSame(1, $list('?range=7')['total'], 'last 7 days: only the delivery received on 20 Dec');
        $this->assertSame(3, $list('?range=custom&from=2026-11-01&to=2026-12-31')['total']);
        $this->assertSame(0, $list('?range=custom&from=2025-01-01&to=2025-01-31')['total']);

        $signal = $list('?provider=claude&status=imported')['items'][0];
        $this->assertSame('2026-11-25', $signal['published_at'], 'published date is the signal\'s own');
        $this->assertStringStartsWith('2026-11-27', $signal['received_at'], 'received date is when it arrived');
        $this->assertNotNull($signal['opportunity_id']);

        $this->assertSame(0, $list('', self::T2)['total'], 'another organisation sees none of it');
        $this->getJson('/api/signals/ingestion/received/llm?provider=linkedin', $this->h())->assertStatus(422);
        $this->getJson('/api/signals/ingestion/received/llm?status=bogus', $this->h())->assertStatus(422);
        $this->getJson('/api/signals/ingestion/received/llm?range=custom', $this->h())->assertStatus(422);
    }

    public function test_a_retry_of_a_failed_file_delivery_imports_it_once_and_keeps_its_reference(): void
    {
        $id = $this->preview('claude', $this->jsonFile([$this->signal()], 'retry-me.json'))->json('data.delivery_id');
        AiDelivery::whereKey($id)->update(['status' => 'failed', 'attempts' => 3, 'error_message' => 'Temporary import error']);

        $this->postJson("/api/signals/ingestion/ai-signals/claude/deliveries/{$id}/retry", [], $this->h())->assertOk()
            ->assertJsonPath('data.id', $id)->assertJsonPath('data.filename', 'retry-me.json')->assertJsonPath('data.status', 'imported');
        $this->assertSame(1, $this->savedSignals());

        $this->postJson("/api/signals/ingestion/ai-signals/claude/deliveries/{$id}/retry", [], $this->h())->assertStatus(409);
        $this->assertSame(1, $this->savedSignals());
    }

    public function test_the_social_signals_received_list_shows_each_post_with_its_platform_and_outcome(): void
    {
        $connector = DataConnector::create(['sub_institute_id' => self::T1, 'type' => 'linkedin', 'name' => 'LinkedIn', 'product_key' => 'ai_feed', 'connection_status' => 'connected', 'sync_enabled' => true]);
        $other = DataConnector::create(['sub_institute_id' => self::T2, 'type' => 'linkedin', 'name' => 'LinkedIn', 'product_key' => 'ai_feed', 'connection_status' => 'connected', 'sync_enabled' => true]);
        $post = fn (int $tenant, int $connectorId, string $platform, string $title, int $n) => DB::table('g2g_ingestion_sources')->insertGetId([
            'sub_institute_id' => $tenant, 'type' => 'url', 'name' => $title, 'page_title' => $title, 'url' => "https://social.example.com/p/{$n}", 'status' => 'ready',
            'connector_id' => $connectorId, 'source_platform' => $platform, 'external_content_id' => "ext-{$n}", 'published_at' => '2026-11-10 08:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $imported = $post(self::T1, $connector->id, 'linkedin', 'Sunrise is selecting a school ERP', 1);
        $rejected = $post(self::T1, $connector->id, 'linkedin', 'Our own product update', 2);
        $waiting = $post(self::T1, $connector->id, 'youtube', 'A video nobody has analysed', 3);
        $post(self::T2, $other->id, 'linkedin', 'Another organisation post', 4);

        $company = Company::create(['sub_institute_id' => self::T1, 'name' => 'Sunrise Public School', 'normalized_name' => 'sunrise public school']);
        $opp = $this->signal();
        CompanyOpportunity::forceCreate([
            'sub_institute_id' => self::T1, 'company_id' => $company->id, 'ingestion_source_id' => $imported, 'title' => 'School ERP search', 'category' => 'project', 'signal_kind' => 'opportunity',
            'trigger_summary' => $opp['trigger_summary'], 'event_date' => '2026-11-10', 'source_url' => 'https://social.example.com/p/1', 'fingerprint' => hash('sha256', 'x'),
            'source_type' => 'connector', 'source_provider' => 'linkedin', 'review_status' => 'New', 'pipeline_status' => 'NEW', 'claim_level' => 'inference', 'fetch_level' => 'page_text',
            'observed_event' => 'e', 'why_indicates_need' => 'w', 'product_fit' => 'f', 'recommended_action' => 'a', 'sources' => [], 'confirmed_facts' => [], 'unverified_claims' => [], 'priority' => 'Medium', 'urgency' => 'Medium', 'confidence' => 'Medium', 'qualification' => 'Needs Verification',
        ]);
        DB::table('g2g_ingestion_analyses')->insert(['sub_institute_id' => self::T1, 'source_id' => $rejected, 'status' => 'success', 'created_at' => now(), 'updated_at' => now()]);

        $list = fn (string $q = '', int $tenant = self::T1) => $this->getJson('/api/signals/ingestion/received/social' . $q, $this->h($tenant))->assertOk()->json('data');
        $all = $list();
        $this->assertSame(3, $all['total']);
        $this->assertSame(['imported' => 1, 'duplicate' => 0, 'rejected' => 1, 'needs_review' => 1], $all['counts']);

        $badges = array_column($all['items'], 'badge', 'key');
        $this->assertSame('Social · LinkedIn', $badges['s' . $imported]);
        $this->assertSame('Social · YouTube', $badges['s' . $waiting]);

        $first = collect($all['items'])->firstWhere('key', 's' . $imported);
        $this->assertSame('imported', $first['status']);
        $this->assertSame('Sunrise Public School', $first['company']);
        $this->assertSame('2026-11-10', $first['published_at'], 'the post\'s own date, not the sync date');
        $this->assertSame('https://social.example.com/p/1', $first['source_url']);

        $this->assertSame(['Social · YouTube'], array_column($list('?provider=youtube')['items'], 'badge'));
        $this->assertSame(['rejected'], array_column($list('?status=rejected')['items'], 'status'));
        $this->assertSame(1, $list('?search=nobody')['total']);
        $this->assertSame(0, $list('?status=duplicate')['total']);
        $this->assertSame(1, $list('', self::T2)['total'], 'each organisation sees only its own posts');
        $this->getJson('/api/signals/ingestion/received/social?provider=claude', $this->h())->assertStatus(422);
    }
}
