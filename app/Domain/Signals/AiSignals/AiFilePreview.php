<?php

namespace App\Domain\Signals\AiSignals;

use App\Domain\Signals\Context\MarketContext;
use App\Domain\Signals\Ingestion\DataConnector;
use App\Domain\Signals\Market\BuyerResolver;
use App\Domain\Signals\Market\CompanyAlias;
use App\Domain\Signals\Market\MarketImporter;
use App\Domain\Signals\Opportunities\Company;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Products\ProductCatalog;
use App\Domain\Signals\Support\StructuredAi;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Upload -> Preview -> Import for ONE AI source (one provider card), through the existing signal pipeline. Nothing here is a second import path.
 *
 *   preview()  reads the file (AiFileReader), runs every record through the EXISTING quality gate in dry-run mode (MarketImporter `dry_run`: no signal, no
 *              company, no scan log is written), looks for duplicates without writing anything, and keeps the normalised records as a delivery with
 *              status `preview`. No signal is created.
 *   confirm()  turns that preview into a real delivery and imports it with the existing AiDeliveryImporter (the same gate, duplicate rules, context
 *              rules and source identity `ai:<provider>` / LLM · <provider>). Rows the gate rejected are sent too and are rejected again, with their reason,
 *              so the delivery history is complete. Only one confirm can win (a conditional status change), so a double click imports once.
 *   cancel()   discards a preview: the stored records are blanked and nothing is imported.
 *
 * The delivery's idempotency key is the hash of the normalised content (as for a webhook delivery), so uploading the same content again never imports
 * twice. The uploaded file itself is never kept: only the normalised records, in the delivery row, until the preview is confirmed, cancelled or expired.
 * A source that has never been set up gets a file-only connector (switched off, no secret): it is NOT shown as connected and receives nothing from outside.
 */
final class AiFilePreview
{
    public function __construct(private readonly AiFileReader $reader, private readonly MarketImporter $gate, private readonly AiDeliveryImporter $importer)
    {
    }

    /** The connector the file belongs to; created switched off (file-only) the first time, so a file never makes a source look connected. */
    public function connectorFor(int $tenantId, string $provider, ?int $userId): DataConnector
    {
        $existing = DataConnector::where('sub_institute_id', $tenantId)->where('type', AiSignalProviders::typeFor($provider))->orderBy('id')->first();
        if ($existing) {
            return $existing;
        }
        $known = array_keys(ProductCatalog::definitionsFor($tenantId));

        return DataConnector::create([
            'sub_institute_id' => $tenantId, 'type' => AiSignalProviders::typeFor($provider), 'name' => AiSignalProviders::label($provider) . ' signals',
            'product_key' => $known[0] ?? 'ai_feed', 'connection_status' => 'disconnected', 'sync_enabled' => false, 'created_by' => $userId,
        ]);
    }

    /**
     * @return array{ok: bool, code: string, message: string, preview: ?array<string, mixed>, delivery: ?AiDelivery}
     */
    public function preview(DataConnector $connector, UploadedFile $file, ?int $userId): array
    {
        $fail = fn (string $code, string $message) => ['ok' => false, 'code' => $code, 'message' => $message, 'preview' => null, 'delivery' => null];
        $provider = AiSignalProviders::keyFromType($connector->type);
        if ($provider === null) {
            return $fail('not_ready', 'This connector is not an AI signal source.');
        }
        $maxBytes = max(1, (int) config('signals_connectors.ai_delivery.file_max_kb', 5120)) * 1024;
        if (! $file->isValid()) {
            return $fail('upload_failed', 'The file could not be uploaded (' . ($file->getErrorMessage() ?: 'unknown error') . '). The server may limit the upload size.');
        }
        if ($file->getSize() > $maxBytes) {
            return $fail('too_large', 'The file is larger than ' . intdiv($maxBytes, 1024 * 1024) . ' MB. Split it into smaller files.');
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        $name = $this->safeName($file->getClientOriginalName());

        $this->expireOld($connector);

        try {
            $read = $this->reader->read($bytes, $name, max(1, (int) config('signals_connectors.ai_delivery.max_records', 200)));
        } catch (AiFileException $e) {
            return $fail($e->reasonCode, $e->getMessage());
        }
        $claimed = AiSignalProviders::normaliseName($read['meta']['provider'] ?? null);
        if ($claimed !== null && $claimed !== $provider) {
            return $fail('provider_mismatch', 'This file says it is from ' . AiSignalProviders::label($claimed) . ' but you uploaded it to the ' . AiSignalProviders::label($provider) . ' card. Upload it to the matching card.');
        }

        // The records exactly as they will be imported. A row that could not be read at all stays in its place as null: the gate rejects it by its position.
        $records = array_map(fn ($e) => $e['record'], $read['entries']);
        $envelope = ['schema' => AiSignalNormalizer::SCHEMA, 'provider' => $provider, 'signals' => $records];
        if (is_array($read['meta']['market_context'] ?? null)) {
            $envelope['market_context'] = $read['meta']['market_context'];
        }
        $payload = (string) json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $key = (string) (AiSignalNormalizer::parse($payload)['canonical_hash'] ?? hash('sha256', $payload));

        $tenant = (int) $connector->sub_institute_id;
        $existing = AiDelivery::where('sub_institute_id', $tenant)->where('connector_id', $connector->id)->where('idempotency_key', $key)->first();
        if ($existing && ! in_array($existing->status, ['preview', 'cancelled'], true)) {
            return [
                'ok' => false, 'code' => 'already_received',
                'message' => 'This exact content was already received' . ($existing->received_at ? ' on ' . $existing->received_at->format('j M Y') : '') . ' (' . $this->statusWords($existing->status) . '). Nothing new to import. Open its delivery details to see what happened to each signal.',
                'preview' => null, 'delivery' => $existing,
            ];
        }

        $rows = $this->analyse($tenant, $provider, $read['entries'], $read['meta']['market_context'] ?? null);
        $summary = $this->summary($rows);
        $attributes = [
            'delivery_ref' => mb_substr('file:' . $name, 0, 191), 'via' => 'file', 'status' => 'preview', 'attempts' => 0, 'payload' => $payload,
            'records_total' => count($rows), 'records_accepted' => 0, 'records_updated' => 0, 'records_duplicate' => 0, 'records_rejected' => 0,
            'results' => json_encode(['format' => $read['format'], 'rows' => $rows, 'summary' => $summary], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            'error_message' => null, 'received_at' => now(), 'imported_at' => null,
        ];

        if ($existing) {   // a preview that was left open, or one that was cancelled: the same content reuses its row
            $existing->forceFill($attributes)->save();
            $delivery = $existing;
        } else {
            $delivery = AiDelivery::create($attributes + ['sub_institute_id' => $tenant, 'connector_id' => $connector->id, 'provider' => $provider, 'idempotency_key' => $key]);
        }

        return ['ok' => true, 'code' => 'preview', 'message' => 'Preview ready. Nothing has been imported yet.', 'preview' => $this->present($delivery, $rows, $summary), 'delivery' => $delivery];
    }

    /** The stored preview of one delivery (null when it is not a preview any more). @return ?array<string, mixed> */
    public function show(DataConnector $connector, int $deliveryId): ?array
    {
        $this->expireOld($connector);
        $d = AiDelivery::where('sub_institute_id', $connector->sub_institute_id)->where('connector_id', $connector->id)->whereKey($deliveryId)->where('status', 'preview')->first();
        if (! $d) {
            return null;
        }
        $stored = json_decode((string) $d->results, true);

        return $this->present($d, (array) ($stored['rows'] ?? []), (array) ($stored['summary'] ?? []));
    }

    /**
     * @return array{ok: bool, code: string, message: string, delivery: ?AiDelivery}
     */
    public function confirm(DataConnector $connector, int $deliveryId, ?int $userId): array
    {
        $tenant = (int) $connector->sub_institute_id;
        $this->expireOld($connector);
        $delivery = AiDelivery::where('sub_institute_id', $tenant)->where('connector_id', $connector->id)->whereKey($deliveryId)->first();
        if (! $delivery) {
            return ['ok' => false, 'code' => 'not_found', 'message' => 'Preview not found.', 'delivery' => null];
        }
        if ($delivery->status === 'cancelled' && str_starts_with((string) $delivery->error_message, 'The preview expired')) {
            return ['ok' => false, 'code' => 'expired', 'message' => 'This preview expired. Upload the file again.', 'delivery' => $delivery];
        }
        $stored = json_decode((string) $delivery->results, true);
        $importable = (int) ($stored['summary']['importable'] ?? 0);
        if ($delivery->status === 'preview' && $importable < 1) {
            return ['ok' => false, 'code' => 'nothing_to_import', 'message' => 'There is nothing to import: no row in this file passed the quality checks.', 'delivery' => $delivery];
        }
        // Only ONE confirmation can move a preview on; a second click, tab or request finds it already taken.
        $won = AiDelivery::where('sub_institute_id', $tenant)->where('connector_id', $connector->id)->whereKey($deliveryId)->where('status', 'preview')
            ->update(['status' => 'importing', 'attempts' => 0, 'error_message' => null]);
        if ($won !== 1) {
            return ['ok' => false, 'code' => 'not_a_preview', 'message' => 'This preview was already imported or cancelled.', 'delivery' => $delivery->refresh()];
        }

        @set_time_limit(300);
        $delivery->refresh();
        $this->importer->importOne($connector, $delivery, $userId);
        $delivery->refresh();

        return ['ok' => true, 'code' => $delivery->status, 'message' => $this->outcomeMessage($delivery), 'delivery' => $delivery];
    }

    /** @return array{ok: bool, code: string, message: string} */
    public function cancel(DataConnector $connector, int $deliveryId): array
    {
        $changed = AiDelivery::where('sub_institute_id', $connector->sub_institute_id)->where('connector_id', $connector->id)->whereKey($deliveryId)->where('status', 'preview')
            ->update(['status' => 'cancelled', 'payload' => '', 'results' => null, 'error_message' => 'The preview was cancelled. Nothing was imported.']);

        return $changed === 1
            ? ['ok' => true, 'code' => 'cancelled', 'message' => 'Preview cancelled. Nothing was imported.']
            : ['ok' => false, 'code' => 'not_a_preview', 'message' => 'This preview was already imported or cancelled.'];
    }

    /** An unconfirmed preview is discarded after the configured time: its stored records are blanked. */
    public function expireOld(DataConnector $connector): void
    {
        $cutoff = now()->subHours(max(1, (int) config('signals_connectors.ai_delivery.preview_ttl_hours', 24)));
        AiDelivery::where('sub_institute_id', $connector->sub_institute_id)->where('connector_id', $connector->id)->where('status', 'preview')->where('updated_at', '<', $cutoff)
            ->update(['status' => 'cancelled', 'payload' => '', 'results' => null, 'error_message' => 'The preview expired and was discarded. Nothing was imported.']);
    }

    // ── analysis ─────────────────────────────────────────────────────────────

    /**
     * One row per entry of the file: what the existing gate says (dry-run), whether the same signal is already in G2G or earlier in the file, and what a
     * person should look at. Reads only; writes nothing.
     *
     * @param  list<array{row: int, record: ?array<string, mixed>, error: ?string, formula_cells: list<string>}>  $entries
     * @return list<array<string, mixed>>
     */
    private function analyse(int $tenant, string $provider, array $entries, mixed $deliveryContext): array
    {
        // The gate, in dry-run: every record in one call, answers by position. A row that could not be read is rejected by position too.
        $records = array_map(fn ($e) => $e['record'] ?? null, $entries);
        $strip = array_map(function ($r) {
            if (is_array($r)) {
                unset($r['market_context']);
            }

            return $r;
        }, $records);
        $verdicts = $this->gate->import($tenant, array_values($strip), ['dry_run' => true, 'strict_dates' => true])['results'];
        $byIndex = [];
        foreach ($verdicts as $v) {
            $byIndex[(int) $v['index']] = $v;
        }

        $seen = [];
        $rows = [];
        foreach ($entries as $i => $entry) {
            $record = $entry['record'];
            $v = $byIndex[$i] ?? ['outcome' => 'rejected', 'reason_code' => 'invalid_record', 'reason' => 'The row could not be read.'];
            $buyer = is_array($record['buyer'] ?? null) ? $record['buyer'] : [];
            $company = $this->text($buyer['name'] ?? null);
            $row = [
                'index' => $i, 'row' => $entry['row'], 'company' => $company ? mb_substr($company, 0, 160) : null,
                'title' => $this->text($record['headline'] ?? ($record['trigger_summary'] ?? null), 200),
                'summary' => $this->text($record['what_happened'] ?? ($record['trigger_summary'] ?? null), 500),
                'location' => $this->location($buyer),
                'published' => $this->text($record['event_date'] ?? null, 40), 'provider' => $provider,
                'source_url' => $this->text($record['source_url'] ?? null, 2048),
                'status' => 'valid', 'reason_code' => null, 'reason' => null, 'hint' => null, 'notes' => [], 'formula_cells' => $entry['formula_cells'], 'duplicate_of' => null,
            ];

            if ($entry['error'] !== null) {
                $row['status'] = 'rejected';
                $row['reason_code'] = 'invalid_record';
                $row['reason'] = $entry['error'];
                $rows[] = $row;

                continue;
            }
            if (($v['outcome'] ?? '') === 'rejected') {
                $row['status'] = 'rejected';
                $row['reason_code'] = (string) ($v['reason_code'] ?? 'rejected');
                $row['reason'] = mb_substr((string) ($v['reason'] ?? 'Rejected by the quality checks.'), 0, 600);
                $row['hint'] = AiRejectionHints::for($row['reason_code']);
                $rows[] = $row;

                continue;
            }

            $row['notes'] = array_slice(array_map(fn ($n) => is_string($n) ? $n : (string) json_encode($n), (array) ($v['notes'] ?? [])), 0, 5);
            $context = MarketContext::fromInput($tenant, is_array($record['market_context'] ?? null) ? $record['market_context'] : (is_array($deliveryContext) ? $deliveryContext : null));
            $row['context_status'] = $context->valid() ? 'assigned' : 'unassigned';
            if ($context->status === 'invalid') {
                $row['notes'][] = 'The market context in the file is not valid, so the signal will be saved Unassigned: ' . implode(' ', array_slice($context->problems, 0, 2));
            }
            if ($entry['formula_cells'] !== []) {
                $row['notes'][] = 'A value starts like a spreadsheet formula (' . implode(', ', array_slice($entry['formula_cells'], 0, 3)) . '). It is kept as plain text and never run.';
            }

            // The same signal earlier in this file, or already in G2G for this organisation: read-only.
            $key = $this->identity($company, (string) ($record['source_url'] ?? ''), (string) ($record['trigger_type'] ?? ''));
            if ($key !== null && isset($seen[$key])) {
                $row['status'] = 'duplicate';
                $row['reason_code'] = 'duplicate_in_file';
                $row['reason'] = 'The same organisation, event type and source link appear in row ' . $seen[$key] . ' of this file.';
                $row['duplicate_of'] = ['kind' => 'file', 'row' => $seen[$key]];
            } elseif (($existing = $company !== null ? $this->existingSignal($tenant, $company, (string) ($record['source_url'] ?? ''), (string) ($record['trigger_type'] ?? '')) : null) !== null) {
                $row['status'] = 'duplicate';
                $row['reason_code'] = 'already_in_g2g';
                $row['reason'] = 'This organisation, event type and source link are already saved as a signal in G2G. Importing it will not create another; it is only refreshed if the evidence is stronger.';
                $row['duplicate_of'] = ['kind' => 'signal', 'id' => $existing];
            } elseif ($row['notes'] !== []) {
                $row['status'] = 'review';
            }
            if ($key !== null) {
                $seen[$key] ??= $entry['row'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** Same buyer + trigger + source link, as the importer's fingerprint reads them, without the product / region scope. */
    private function identity(?string $company, string $url, string $trigger): ?string
    {
        if ($company === null || trim($url) === '') {
            return null;
        }

        return hash('sha256', BuyerResolver::strongNormalise($company) . '|' . strtolower($trigger) . '|' . $this->urlKey($url));
    }

    /** The id of a signal of this organisation that already has the same buyer, trigger and source link; null when none. Never writes. */
    private function existingSignal(int $tenant, string $company, string $url, string $trigger): ?int
    {
        if (trim($url) === '') {
            return null;
        }
        $found = Company::where('sub_institute_id', $tenant)->where('normalized_name', StructuredAi::normalise($company))->first();
        if ($found === null) {
            $alias = CompanyAlias::where('sub_institute_id', $tenant)->where('normalized_alias', BuyerResolver::strongNormalise($company))->first();
            $found = $alias ? Company::where('sub_institute_id', $tenant)->find($alias->company_id) : null;
        }
        if ($found === null) {
            return null;
        }
        $key = $this->urlKey($url);
        $rows = CompanyOpportunity::where('sub_institute_id', $tenant)->where('company_id', $found->id)->orderByDesc('id')->limit(300)->get(['id', 'source_url', 'trigger_type']);
        foreach ($rows as $r) {
            if ($this->urlKey((string) $r->source_url) === $key && ($trigger === '' || (string) $r->trigger_type === '' || strtolower((string) $r->trigger_type) === strtolower($trigger))) {
                return (int) $r->id;
            }
        }

        return null;
    }

    private function urlKey(string $url): string
    {
        $p = parse_url(strtolower(trim($url)));

        return preg_replace('/^www\./', '', $p['host'] ?? '') . rtrim($p['path'] ?? '', '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /** @param list<array<string, mixed>> $rows @return array<string, int> */
    private function summary(array $rows): array
    {
        $count = fn (string $s) => count(array_filter($rows, fn ($r) => $r['status'] === $s));
        $valid = $count('valid');
        $review = $count('review');

        return ['total' => count($rows), 'valid' => $valid, 'duplicate' => $count('duplicate'), 'rejected' => $count('rejected'), 'review' => $review, 'importable' => $valid + $review];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function present(AiDelivery $d, array $rows, array $summary): array
    {
        return [
            'delivery_id' => (int) $d->id, 'status' => 'preview', 'filename' => preg_replace('/^file:/', '', (string) $d->delivery_ref), 'provider' => $d->provider,
            'received_at' => $d->received_at?->toIso8601String(),
            'expires_at' => $d->updated_at?->copy()->addHours(max(1, (int) config('signals_connectors.ai_delivery.preview_ttl_hours', 24)))->toIso8601String(),
            'summary' => $summary + ['importable' => 0], 'rows' => $rows,
        ];
    }

    private function outcomeMessage(AiDelivery $d): string
    {
        return match ($d->status) {
            'imported' => 'Import finished: ' . $this->counts($d) . '.',
            'partial' => 'Import finished with some rows not imported: ' . $this->counts($d) . '. The reasons are in the delivery details.',
            'failed' => (string) ($d->error_message ?: 'The import failed. Nothing was saved.'),
            default => 'The import is ' . $this->statusWords($d->status) . '.',
        };
    }

    private function counts(AiDelivery $d): string
    {
        return $d->records_accepted . ' new, ' . $d->records_updated . ' updated, ' . $d->records_duplicate . ' duplicate, ' . $d->records_rejected . ' rejected';
    }

    private function statusWords(string $status): string
    {
        return ['received' => 'queued', 'importing' => 'processing', 'imported' => 'imported', 'partial' => 'partially imported', 'failed' => 'failed', 'preview' => 'preview ready', 'cancelled' => 'cancelled'][$status] ?? $status;
    }

    private function safeName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[^\p{L}\p{N}._ \-()]+/u', '_', $base) ?? 'file';

        return mb_substr($base === '' ? 'file' : $base, 0, 120);
    }

    private function text(mixed $v, int $max = 300): ?string
    {
        if (! is_string($v) && ! is_int($v) && ! is_float($v)) {
            return null;
        }
        $t = trim((string) $v);

        return $t === '' ? null : mb_substr($t, 0, $max);
    }

    /** @param array<string, mixed> $buyer */
    private function location(array $buyer): ?string
    {
        $parts = [];
        foreach (['location', 'city', 'state', 'country'] as $k) {
            if (($t = $this->text($buyer[$k] ?? null, 80)) !== null && ! in_array($t, $parts, true)) {
                $parts[] = $t;
            }
        }

        return $parts === [] ? null : implode(', ', $parts);
    }
}
