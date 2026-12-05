<?php

namespace App\Domain\Signals\AiSignals;

use App\Domain\Signals\Ingestion\DocumentExtractor;

/**
 * Reads a signal file a person uploaded for one AI source (JSON, CSV, XLSX or XLS) into the list of records the existing normalizer and quality gate
 * already understand. Pure: no database, no network, no model, nothing is stored.
 *
 *   - The kind of file is decided from its CONTENT (zip header, OLE2 header, JSON start, text), never from the extension or the browser's MIME type alone;
 *     the extension is only checked against it, so a renamed file is refused in words.
 *   - JSON goes through AiSignalNormalizer::parse() (the delivery schema, the common envelopes, the aliases).
 *   - CSV and Excel: the first row is the header; a header is lower-cased and spaces / hyphens become underscores; `buyer_*` and `score_*` columns are nested
 *     exactly as MarketFileReader does, then the same normalizer maps the aliases ("company", "url", "date", ...). Nothing is invented: an empty cell stays empty.
 *   - Excel stores a date as a serial number; in a column known to hold a date that number is converted to its calendar day. Nothing else is converted.
 *   - A cell that a spreadsheet would run as a formula (starts with = @ tab, or + / - followed by a letter) is kept verbatim but REPORTED on its row
 *     (`formula_cells`), so the preview can say so; the screens only ever show it as text and the CSV export neutralises it.
 *
 * Every refusal is an AiFileException with a stable code and a message written for the person.
 */
final class AiFileReader
{
    public const FORMATS = ['json', 'csv', 'xlsx', 'xls'];

    /** Columns whose Excel serial number is a calendar day. */
    private const DATE_COLUMNS = ['event_date', 'date', 'published_at', 'published', 'source_published_at', 'observed_at', 'announced_on', 'detected_on', 'expires_at'];

    /** Columns whose cell holds several values separated by "|". */
    private const LIST_COLUMNS = ['candidate_need_codes', 'buyer_aliases'];

    private const BUYER_HEADERS = ['buyer_name', 'company', 'company_name', 'organisation', 'organization', 'organisation_name', 'organization_name', 'account', 'institution', 'school'];

    private const URL_HEADERS = ['source_url', 'url', 'link', 'source_link', 'sourceurl'];

    /**
     * @return array{format: string, meta: array<string, mixed>, entries: list<array{row: int, record: ?array<string, mixed>, error: ?string, formula_cells: list<string>}>, canonical_hash: ?string}
     *
     * @throws AiFileException
     */
    public function read(string $bytes, string $originalName, int $maxRecords): array
    {
        $declared = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (! in_array($declared, self::FORMATS, true)) {
            throw new AiFileException('unsupported_format', 'That file type is not supported. Upload a JSON, CSV, Excel (.xlsx) or Excel 97-2003 (.xls) file.');
        }
        if (trim($bytes) === '') {
            throw new AiFileException('empty_file', 'The file is empty.');
        }

        $actual = $this->sniff($bytes);
        if ($actual === 'binary') {
            throw new AiFileException('unsupported_format', 'The content of this file is not one of the supported formats (JSON, CSV, XLSX, XLS). Its extension does not decide how it is read.');
        }
        $compatible = ['xlsx' => ['xlsx', 'xls'], 'xls' => ['xlsx', 'xls'], 'text' => ['json', 'csv']][$actual] ?? [];
        if (! in_array($declared, $compatible, true)) {
            throw new AiFileException('format_mismatch', 'The file is named .' . $declared . ' but its content is ' . ($actual === 'text' ? 'plain text' : 'an Excel workbook') . '. Save it in the format its name says, then upload it again.');
        }

        $result = match (true) {
            $actual === 'text' && $declared === 'json' => $this->json($bytes, $maxRecords),
            $actual === 'text' => $this->csv($bytes, $maxRecords),
            default => $this->workbook($bytes, $declared, $maxRecords),
        };

        return $result + ['format' => $declared];
    }

    /** @return 'xlsx'|'xls'|'text'|'binary' */
    private function sniff(string $bytes): string
    {
        if (str_starts_with($bytes, "PK\x03\x04")) {
            return 'xlsx';
        }
        if (str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return 'xls';
        }
        $head = substr($bytes, 0, 8192);
        if (str_contains($head, "\0")) {
            return 'binary';
        }

        return 'text';
    }

    /** @return array{meta: array<string, mixed>, entries: list<array<string, mixed>>, canonical_hash: ?string} */
    private function json(string $bytes, int $maxRecords): array
    {
        $parsed = AiSignalNormalizer::parse($bytes);
        if (! $parsed['ok']) {
            throw new AiFileException('invalid_json', (string) $parsed['error'] . ' Check that the file is valid JSON with a list of signals.');
        }
        $records = $parsed['records'];
        if ($records === []) {
            throw new AiFileException('no_records', 'The file has no signals in it.');
        }
        if (count($records) > $maxRecords) {
            throw new AiFileException('too_many_records', "A file may hold at most {$maxRecords} signals. Split it into several files.");
        }
        $entries = [];
        foreach ($records as $i => $record) {
            $entries[] = is_array($record)
                ? ['row' => $i + 1, 'record' => $record, 'error' => null, 'formula_cells' => $this->formulaCells($record)]
                : ['row' => $i + 1, 'record' => null, 'error' => 'This entry is not an object, so it cannot be read as a signal.', 'formula_cells' => []];
        }

        return ['meta' => $parsed['meta'], 'entries' => $entries, 'canonical_hash' => $parsed['canonical_hash']];
    }

    /** @return array{meta: array<string, mixed>, entries: list<array<string, mixed>>, canonical_hash: ?string} */
    private function csv(string $bytes, int $maxRecords): array
    {
        $text = ltrim($bytes, "\xEF\xBB\xBF");
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($text, "\r\n") ?: '';
        $delimiter = collect([',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")])->sortDesc()->keys()->first();

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $text);
        rewind($handle);
        $rows = [];
        $n = 0;
        while (($row = fgetcsv($handle, 0, (string) $delimiter, '"', '')) !== false) {
            $n++;
            if ($row === [null] || count(array_filter($row, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            $rows[] = ['row' => $n, 'cells' => array_map(fn ($c) => (string) $c, $row)];
            if (count($rows) > $maxRecords + 1) {
                break;
            }
        }
        fclose($handle);

        return $this->fromGrid($rows, $maxRecords, false);
    }

    /** @return array{meta: array<string, mixed>, entries: list<array<string, mixed>>, canonical_hash: ?string} */
    private function workbook(string $bytes, string $declared, int $maxRecords): array
    {
        try {
            $extracted = (new DocumentExtractor())->extract($bytes, str_starts_with($bytes, "PK\x03\x04") ? 'xlsx' : 'xls');
        } catch (\Throwable $e) {
            throw new AiFileException('invalid_workbook', $e instanceof \RuntimeException ? $e->getMessage() : 'The Excel file could not be read.');
        }
        if ($extracted['truncated']) {
            throw new AiFileException('too_large', 'The workbook is too large to read in full. Split it into smaller files.');
        }

        // Only the FIRST sheet that has data is used: a workbook with several sheets is read from its first, and says so.
        $firstSheet = null;
        $rows = [];
        foreach ($extracted['segments'] as $segment) {
            if (preg_match('/^(.*) row (\d+)$/', (string) $segment['ref'], $m) !== 1) {
                continue;
            }
            $firstSheet ??= $m[1];
            if ($m[1] !== $firstSheet) {
                continue;
            }
            $cells = [];
            // "A2: value | B2: value": the cell reference is what keeps a blank cell from shifting the columns.
            $parts = preg_split('/(?:^| \| )([A-Z]{1,3})\d+: /', (string) $segment['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
            if ($parts === [] || preg_match('/^[A-Z]{1,3}$/', (string) $parts[0]) !== 1) {
                throw new AiFileException('invalid_workbook', 'This workbook does not keep its cell positions, so its columns cannot be read safely. Save it as .xlsx or CSV and upload that.');
            }
            for ($i = 0; $i < count($parts); $i += 2) {
                $cells[self::columnIndex((string) $parts[$i])] = (string) ($parts[$i + 1] ?? '');
            }
            $grid = [];
            if ($cells !== []) {
                for ($c = 0; $c <= max(array_keys($cells)); $c++) {
                    $grid[] = $cells[$c] ?? '';
                }
            }
            $rows[] = ['row' => (int) $m[2], 'cells' => $grid];
            if (count($rows) > $maxRecords + 1) {
                break;
            }
        }

        return $this->fromGrid($rows, $maxRecords, true);
    }

    private static function columnIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    /**
     * @param  list<array{row: int, cells: list<string>}>  $rows  the first is the header
     * @return array{meta: array<string, mixed>, entries: list<array<string, mixed>>, canonical_hash: ?string}
     */
    private function fromGrid(array $rows, int $maxRecords, bool $spreadsheet): array
    {
        if ($rows === []) {
            throw new AiFileException('empty_file', 'The file has no rows.');
        }
        $header = array_map(fn ($h) => $this->headerName($h), $rows[0]['cells']);
        $known = array_filter($header, fn ($h) => $h !== '');
        if ($known === []) {
            throw new AiFileException('invalid_headers', 'The first row must be the column names (for example company, signal, source_url, event_date).');
        }
        $missing = [];
        if (array_intersect($header, self::BUYER_HEADERS) === []) {
            $missing[] = 'the organisation (a column named company, organisation or buyer_name)';
        }
        if (array_intersect($header, self::URL_HEADERS) === []) {
            $missing[] = 'the source link (a column named source_url or url)';
        }
        if ($missing !== []) {
            throw new AiFileException('invalid_headers', 'The first row is missing ' . implode(' and ', $missing) . '. Columns found: ' . implode(', ', array_slice(array_values($known), 0, 12)) . '.');
        }
        if (count($rows) - 1 > $maxRecords) {
            throw new AiFileException('too_many_records', "A file may hold at most {$maxRecords} signals. Split it into several files.");
        }
        if (count($rows) === 1) {
            throw new AiFileException('no_records', 'The file has column names but no signals under them.');
        }

        $entries = [];
        foreach (array_slice($rows, 1) as $row) {
            $cells = $row['cells'];
            // More filled cells than columns: the row is damaged (an unquoted delimiter in a value shifts everything after it).
            $extra = array_filter(array_slice($cells, count($header)), fn ($c) => trim($c) !== '');
            if ($extra !== []) {
                $entries[] = ['row' => $row['row'], 'record' => null, 'error' => 'This row has more values than the file has columns (a comma or quote inside a value may have split it). Quote the value and upload again.', 'formula_cells' => []];

                continue;
            }
            $flat = [];
            foreach ($header as $i => $name) {
                if ($name === '') {
                    continue;
                }
                $value = trim((string) ($cells[$i] ?? ''));
                if ($value === '') {
                    continue;
                }
                if ($spreadsheet && in_array($name, self::DATE_COLUMNS, true) && preg_match('/^\d{5}(\.\d+)?$/', $value) === 1 && (float) $value > 20000 && (float) $value < 80000) {
                    $value = gmdate('Y-m-d', (int) round(((float) $value - 25569) * 86400));
                }
                $flat[$name] = $value;
            }
            $record = AiSignalNormalizer::normaliseRecord($this->nest($flat));
            $entries[] = ['row' => $row['row'], 'record' => $record, 'error' => null, 'formula_cells' => $this->formulaCells($record)];
        }

        return ['meta' => ['delivery_ref' => null, 'provider' => null, 'generated_at' => null, 'task' => null, 'schema' => null, 'market_context' => null], 'entries' => $entries, 'canonical_hash' => null];
    }

    private function headerName(string $h): string
    {
        $h = strtolower(trim(ltrim($h, "\xEF\xBB\xBF")));

        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $h), '_');
    }

    /**
     * @param  array<string, string>  $flat
     * @return array<string, mixed>
     */
    private function nest(array $flat): array
    {
        $record = [];
        $buyer = [];
        $scores = [];
        foreach ($flat as $key => $value) {
            if (in_array($key, self::LIST_COLUMNS, true)) {
                $value = array_values(array_filter(array_map('trim', explode('|', $value)), fn ($v) => $v !== ''));
            }
            if (str_starts_with($key, 'buyer_') && $key !== 'buyer_segment') {
                $buyer[substr($key, 6)] = $value;
            } elseif (str_starts_with($key, 'score_')) {
                $scores[substr($key, 6)] = $value;
            } else {
                $record[$key] = $value;
            }
        }
        if ($buyer !== []) {
            $record['buyer'] = $buyer;
        }
        if ($scores !== []) {
            $record['scores'] = $scores;
        }

        return $record;
    }

    /**
     * @param  array<mixed>  $record
     * @return list<string> the names of the fields whose text a spreadsheet would run as a formula
     */
    private function formulaCells(array $record, string $prefix = ''): array
    {
        $out = [];
        foreach ($record as $key => $value) {
            $name = $prefix . $key;
            if (is_array($value)) {
                $out = array_merge($out, $this->formulaCells($value, $name . '.'));
            } elseif (is_string($value) && preg_match('/^(?:[=@\t\r]|[+\-][A-Za-z(@])/', $value) === 1) {
                $out[] = $name;
            }
        }

        return array_slice($out, 0, 10);
    }
}
