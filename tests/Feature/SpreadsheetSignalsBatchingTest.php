<?php

namespace Tests\Feature;

use App\Domain\Signals\Ingestion\IngestionAnalysis;
use App\Domain\Signals\Ingestion\IngestionSource;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Opportunities\OpportunityResearcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Support\IngestionReliabilityFixtures;
use Tests\Support\OfficeFixtures;
use Tests\TestCase;

/**
 * A long spreadsheet is read in several AI calls (a few ~5,000-character sections each), every call sees the sheet's column headings,
 * and every school with a stated buying event becomes a signal. Mocked AI/HTTP, in-memory sqlite.
 *
 * The fake AI answers each call with a card for every school whose row is in THAT call's prompt, quoting the row verbatim, so the
 * real prompt builder, quote check, qualification gate and importer all run. It proves the batching and the data path; it cannot prove
 * how a real model behaves on a real sheet.
 */
class SpreadsheetSignalsBatchingTest extends TestCase
{
    use IngestionReliabilityFixtures;

    /** @var list<array{body: string, sids: list<string>}> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootIngestionFixtures();
        $this->calls = [];
    }

    private function school(int $n): string
    {
        return sprintf('Riverdale Public School %03d', $n);
    }

    /** One row: name, a concrete buying event, then padding so a few rows fill a section and the file needs several. */
    private function row(int $n): array
    {
        return [
            $this->school($n),
            'invited bids for a school ERP and fee collection system to replace its manual records',
            str_repeat('Campus note: affiliated school with several grades and a long admissions history. ', 8),
        ];
    }

    private function workbook(int $rows): string
    {
        $data = [['School', 'Buying event', 'Notes']];
        for ($i = 1; $i <= $rows; $i++) {
            $data[] = $this->row($i);
        }

        return OfficeFixtures::xlsx(['Leads' => $data]);
    }

    /** What the AI is shown for the leads call, decoded: the sections with their ids, and the whole body for string checks. */
    private function fakeSpreadsheetAi(?string $failWhenPromptHas = null): void
    {
        $this->freshHttp();
        $leadCalls = 0;
        Http::fake(function ($request) use (&$leadCalls, $failWhenPromptHas) {
            if (str_contains($request->url(), 'robots.txt')) {
                return Http::response('', 404);
            }
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
                return Http::response('', 404);
            }
            $body = (string) $request->body();
            if (str_contains($body, 'extract signals relevant to the business')) {
                return $this->gemini(['summary' => 'A sheet.', 'entities' => [], 'findings' => []]);
            }
            $leadCalls++;
            if ($failWhenPromptHas !== null && str_contains($body, $failWhenPromptHas)) {
                return Http::response(['error' => ['message' => 'temporarily unavailable']], 500);
            }

            // The user message is the JSON payload; find the sources inside it.
            $sections = [];
            foreach ((array) $this->extractSources($body) as $s) {
                $sections[] = $s;
            }
            $cards = [];
            $sids = [];
            foreach ($sections as $s) {
                $sids[] = $s['id'];
                preg_match_all('/A(\d+): (Riverdale Public School (\d{3})) \| B\d+: (invited bids for a school ERP and fee collection system to replace its manual records)/', $s['text'], $m, PREG_SET_ORDER);
                foreach ($m as $hit) {
                    $cards[] = $this->opportunity([
                        'company_name' => $hit[2], 'website' => null, 'location' => null, 'trigger_type' => 'tender',
                        'what_happened' => "{$hit[2]} invited bids for a school ERP. The row says it wants to replace manual records.",
                        'trigger_summary' => "{$hit[2]} invited bids for a school ERP and fee collection system.",
                        'likely_problem' => 'Manual records slow its fee collection. ScholarClone school ERP fits that gap.',
                        'what_we_could_sell' => 'school ERP and fee collection for the whole school',
                        'fit_reason' => 'It asked for a school ERP and fee collection system.',
                        'soft_marketing_angle' => 'Call the principal this week and offer a short ERP demo.',
                        'source_ids' => [$s['id']],
                        'evidence_quote' => "A{$hit[1]}: {$hit[2]} | B{$hit[1]}: {$hit[4]}",
                    ]);
                }
            }
            $this->calls[] = ['body' => $body, 'sids' => $sids, 'texts' => array_column($sections, 'text')];

            return $this->gemini(['opportunities' => $cards]);
        });
    }

    /** @return list<array{id: string, text: string}> */
    private function extractSources(string $requestBody): array
    {
        $outer = json_decode($requestBody, true);
        $out = [];
        foreach ((array) ($outer['contents'] ?? []) as $content) {
            foreach ((array) ($content['parts'] ?? []) as $part) {
                $text = (string) ($part['text'] ?? '');
                $start = strpos($text, '{"product"');
                if ($start === false) {
                    continue;
                }
                $payload = json_decode(substr($text, $start), true);
                foreach ((array) ($payload['sources'] ?? []) as $s) {
                    $out[] = ['id' => (string) $s['id'], 'text' => (string) $s['text']];
                }
            }
        }

        return $out;
    }

    private function gemini(array $data)
    {
        return Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1],
        ], 200);
    }

    private function upload(string $name, string $bytes, array $h)
    {
        return $this->post('/api/signals/ingestion/upload', ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], $h);
    }

    public function test_a_long_spreadsheet_is_read_in_several_calls_and_every_school_becomes_a_signal(): void
    {
        $h = $this->headers();
        $this->fakeSpreadsheetAi();
        $rows = 60;

        $this->upload('schools.xlsx', $this->workbook($rows), $h)->assertStatus(201);

        $source = IngestionSource::sole();
        $this->assertGreaterThan(1, count($this->calls), 'one file is read in more than one AI call');
        $this->assertGreaterThan(2, count(array_filter($this->calls, fn ($c) => $c)), 'about 60 padded rows need several calls');

        // Every call after the first shows the heading row, so a row far down the sheet is still understood.
        foreach (array_slice($this->calls, 1) as $call) {
            $this->assertStringContainsString('Column headings (Leads row 1)', $call['body']);
            $this->assertStringContainsString('A1: School | B1: Buying event | C1: Notes', $call['body']);
        }
        // The AI is shown a whole section, not the first half of it (the old 2,500-character cut).
        $this->assertTrue(
            collect($this->calls)->contains(fn ($c) => collect($c['texts'])->contains(fn ($t) => mb_strlen($t) > 2600)),
            'a section longer than 2,500 characters reaches the prompt in full'
        );
        // Each section went to exactly one call.
        $allSids = array_merge(...array_map(fn ($c) => $c['sids'], $this->calls));
        $this->assertSame(count($allSids), count(array_unique($allSids)));

        $names = CompanyOpportunity::with('company')->get()->map(fn ($o) => $o->company->name)->sort()->values()->all();
        $expected = array_map(fn ($i) => $this->school($i), range(1, $rows));
        sort($expected);
        $this->assertSame($expected, $names, 'every school in the sheet is a signal, not only the first answer\'s');
        $this->assertSame(0, CompanyOpportunity::whereNull('ingestion_source_id')->count());
        $this->assertSame(0, CompanyOpportunity::where('ingestion_source_id', '!=', $source->id)->count());
        $this->assertSame(1, CompanyOpportunity::distinct()->count('product_key'));
        $this->assertNotNull(CompanyOpportunity::first()->product_key);
        $this->assertSame(0, CompanyOpportunity::whereNull('first_discovered_at')->count(), 'the generation date is set on every signal');

        $analysis = IngestionAnalysis::sole();
        $this->assertSame('success', $analysis->status);
        $this->assertNotSame(\App\Domain\Signals\Ingestion\IngestionAnalyzer::NO_SIGNALS, $analysis->error_code);
        $this->getJson('/api/signals/ingestion/sources', $h)->assertOk()->assertJsonPath('data.0.processing_status', 'completed')->assertJsonPath('data.0.id', $source->id);
    }

    public function test_the_source_detail_lists_every_saved_market_signal_with_its_generation_date(): void
    {
        $h = $this->headers();
        $this->fakeSpreadsheetAi();

        $this->upload('schools.xlsx', $this->workbook(30), $h)->assertStatus(201);
        $source = IngestionSource::sole();

        // The screen reads this endpoint: it must answer (it once threw when a source had linked signals) and list what was saved.
        $res = $this->getJson("/api/signals/ingestion/sources/{$source->id}", $h)->assertOk();
        $linked = $res->json('data.linked_opportunities');
        $this->assertCount(30, $linked);
        $this->assertSame(30, collect($linked)->pluck('company_name')->filter()->unique()->count(), 'each signal names its own buyer');
        $this->assertSame(0, collect($linked)->filter(fn ($o) => empty($o['generated_at']))->count(), 'each signal carries its own generation time');
        $this->assertSame(0, collect($linked)->filter(fn ($o) => ! array_key_exists('event_date', $o))->count(), 'the source event date is a separate field');
    }

    public function test_analysing_the_same_file_again_creates_no_duplicates(): void
    {
        $h = $this->headers();
        $this->fakeSpreadsheetAi();
        $this->upload('schools.xlsx', $this->workbook(30), $h)->assertStatus(201);
        $source = IngestionSource::sole();
        $this->assertSame(30, CompanyOpportunity::count());

        // A failed analysis can be retried; the importer deduplicates what the first pass already stored.
        IngestionAnalysis::query()->update(['status' => 'failed', 'error_code' => \App\Domain\Signals\Ingestion\IngestionAnalyzer::EXTRACTION_FAILED]);
        $this->postJson("/api/signals/ingestion/sources/{$source->id}/analyze", [], $h)->assertStatus(202);

        $this->assertSame(30, CompanyOpportunity::count(), 'a retry never duplicates a signal');
        $this->assertSame(30, \App\Domain\Signals\Opportunities\Company::count());
    }

    public function test_a_failure_in_a_later_call_fails_the_analysis_and_a_retry_completes_it(): void
    {
        $h = $this->headers();
        $this->fakeSpreadsheetAi(failWhenPromptHas: $this->school(25));
        $this->upload('schools.xlsx', $this->workbook(40), $h)->assertStatus(201);
        $source = IngestionSource::sole();

        $this->assertSame('failed', IngestionAnalysis::sole()->status, 'a half-read file is not a finished analysis');
        $this->assertSame(0, CompanyOpportunity::count(), 'nothing is imported from a batch that did not finish');

        $this->calls = [];
        $this->fakeSpreadsheetAi();
        $this->postJson("/api/signals/ingestion/sources/{$source->id}/analyze", [], $h)->assertStatus(202);
        $this->assertSame(40, CompanyOpportunity::count());
        $this->assertSame('success', IngestionAnalysis::orderByDesc('id')->first()->status);
    }

    public function test_a_small_file_of_one_section_makes_exactly_one_ai_call(): void
    {
        $h = $this->headers();
        $this->fakeSpreadsheetAi();
        $data = [['School', 'Buying event', 'Notes']];
        for ($i = 1; $i <= 3; $i++) {
            $data[] = [$this->school($i), 'invited bids for a school ERP and fee collection system to replace its manual records', 'Short note.'];
        }

        $this->upload('small.xlsx', OfficeFixtures::xlsx(['Leads' => $data]), $h)->assertStatus(201);

        $this->assertCount(1, $this->calls);
        $this->assertSame(3, CompanyOpportunity::count());
    }

    public function test_several_connector_posts_are_still_read_in_one_ai_call(): void
    {
        $this->fakeSpreadsheetAi();
        $docs = [];
        foreach ([1, 2, 3] as $n) {
            $text = "A{$n}: " . $this->school($n) . " | B{$n}: invited bids for a school ERP and fee collection system to replace its manual records";
            $docs[] = IngestionSource::create([
                'sub_institute_id' => self::T1, 'name' => "post {$n}", 'type' => 'social', 'status' => 'ready',
                'url' => "https://www.facebook.com/page/posts/{$n}", 'page_title' => "Post {$n}", 'product_key' => 'scholarclone',
                'segments' => json_encode([['ref' => "Post {$n}", 'text' => $text]]),
            ]);
        }

        $result = app(OpportunityResearcher::class)->leadsFromSources($docs);

        $this->assertCount(1, $this->calls, 'a batch of posts is one AI call, as before');
        $this->assertSame(['S1', 'S2', 'S3'], $this->calls[0]['sids']);
        $this->assertSame(3, $result['new']);
        // Each signal stays linked to its own post.
        foreach ($docs as $doc) {
            $this->assertSame(1, CompanyOpportunity::where('ingestion_source_id', $doc->id)->count());
        }
    }
}
