<?php

namespace App\Domain\Signals\Ingestion;

use App\Domain\Signals\Support\HtmlText;

/**
 * Turns an uploaded document into referenced text segments: [{ref, text}].
 *
 * This is plain extraction. It never calls an AI provider - ingesting a file is a
 * separate act from analysing it. Every segment carries a reference a reader can
 * follow back to the original ("Page 3", "Sheet1 row 12", "Slide 2", "Row 4",
 * "Section 2"), and those references are what AI findings must cite.
 *
 * Supported: .txt, .md, .markdown, .log, .csv, .tsv, .pdf, .docx, .xlsx, .xls, .pptx,
 * .odt, .ods, .odp, .rtf, .html, .htm, .xml, .json, .yaml, .yml, .eml.
 */
class DocumentExtractor
{
    public const EXTENSIONS = [
        'txt', 'md', 'markdown', 'log',
        'csv', 'tsv',
        'pdf', 'docx', 'xlsx', 'xls', 'pptx',
        'odt', 'ods', 'odp',
        'rtf', 'html', 'htm', 'xml', 'json', 'yaml', 'yml', 'eml',
    ];

    /**
     * @return array{segments: array<int, array{ref: string, text: string}>, truncated: bool}
     *
     * @throws \RuntimeException with a user-safe message
     */
    public function extract(string $bytes, string $extension): array
    {
        $segments = match (strtolower($extension)) {
            'txt', 'md', 'markdown', 'log', 'yaml', 'yml' => $this->text($bytes),
            'csv' => $this->delimited($bytes, ','),
            'tsv' => $this->delimited($bytes, "\t"),
            'pdf' => $this->pdf($bytes),
            'docx' => $this->docx($bytes),
            'xlsx' => $this->xlsx($bytes),
            'xls' => $this->xls($bytes),
            'pptx' => $this->pptx($bytes),
            'odt' => $this->odt($bytes),
            'ods' => $this->ods($bytes),
            'odp' => $this->odp($bytes),
            'rtf' => $this->rtf($bytes),
            'html', 'htm' => $this->html($bytes),
            'xml' => $this->xml($bytes),
            'json' => $this->json($bytes),
            'eml' => $this->eml($bytes),
            default => throw new \RuntimeException('This file type is not supported.'),
        };

        return $this->capped($segments);
    }

    /** @return array<int, array{ref: string, text: string}> */
    public static function chunk(string $text, string $prefix = 'Section', int $size = 3000): array
    {
        $text = trim(preg_replace("/[ \t]+/", ' ', str_replace("\r", '', $text)) ?? '');
        if ($text === '') {
            return [];
        }

        $segments = [];
        $buffer = '';
        foreach (preg_split("/\n{1,}/", $text) as $paragraph) {
            if ($buffer !== '' && strlen($buffer) + strlen($paragraph) > $size) {
                $segments[] = ['ref' => "{$prefix} " . (count($segments) + 1), 'text' => trim($buffer)];
                $buffer = '';
            }
            // A single very long paragraph is split hard so no segment is unbounded.
            while (strlen($paragraph) > $size) {
                $segments[] = ['ref' => "{$prefix} " . (count($segments) + 1), 'text' => mb_strcut($paragraph, 0, $size)];
                $paragraph = mb_strcut($paragraph, $size);
            }
            $buffer .= ($buffer === '' ? '' : "\n") . $paragraph;
        }
        if (trim($buffer) !== '') {
            $segments[] = ['ref' => "{$prefix} " . (count($segments) + 1), 'text' => trim($buffer)];
        }

        return $segments;
    }

    private function normalizeUtf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }

        return $bytes;
    }

    private function text(string $bytes): array
    {
        return self::chunk($this->normalizeUtf8($bytes), 'Section');
    }

    private function delimited(string $bytes, string $delimiter): array
    {
        $clean = $this->normalizeUtf8($bytes);
        if (trim($clean) === '') {
            throw new \RuntimeException('No data could be extracted from this spreadsheet.');
        }

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return self::chunk($clean, 'Section');
        }
        fwrite($handle, $clean);
        rewind($handle);

        $rows = [];
        $rowNum = 0;
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            $rowNum++;
            $trimmed = array_map(static fn ($cell) => trim((string) $cell), $row);
            $hasValue = false;
            foreach ($trimmed as $cell) {
                if ($cell !== '') {
                    $hasValue = true;
                    break;
                }
            }
            if ($hasValue) {
                $rows[] = ['num' => $rowNum, 'cells' => $trimmed];
            }
        }
        fclose($handle);

        if ($rows === []) {
            throw new \RuntimeException('No data could be extracted from this spreadsheet.');
        }

        $headers = count($rows) >= 2 && count($rows[0]['cells']) >= 2 ? $rows[0]['cells'] : null;
        $dataRows = $headers !== null ? array_slice($rows, 1) : $rows;
        $segments = [];

        foreach ($dataRows as $entry) {
            $parts = [];
            foreach ($entry['cells'] as $idx => $value) {
                if ($value === '') {
                    continue;
                }
                $label = $headers !== null && ($headers[$idx] ?? '') !== '' ? $headers[$idx] : null;
                $parts[] = $label !== null ? "{$label}: {$value}" : $value;
            }
            if ($parts !== []) {
                $segments[] = ['ref' => "Row {$entry['num']}", 'text' => implode(' | ', $parts)];
            }
        }

        if ($segments === []) {
            throw new \RuntimeException('No data could be extracted from this spreadsheet.');
        }

        return $segments;
    }

    private function pdf(string $bytes): array
    {
        if (! class_exists(\Smalot\PdfParser\Parser::class)) {
            throw new \RuntimeException('PDF reading is not available on this server.');
        }

        try {
            $document = (new \Smalot\PdfParser\Parser())->parseContent($bytes);
            $segments = [];
            foreach ($document->getPages() as $i => $page) {
                $text = trim(preg_replace('/[ \t]+/', ' ', $page->getText()) ?? '');
                if ($text !== '') {
                    $segments[] = ['ref' => 'Page ' . ($i + 1), 'text' => $text];
                }
            }
        } catch (\Throwable) {
            throw new \RuntimeException('The PDF could not be read. It may be encrypted or damaged.');
        }

        if ($segments === []) {
            throw new \RuntimeException('No text could be extracted from this PDF (it may be a scanned image).');
        }

        return $segments;
    }

    private function docx(string $bytes): array
    {
        $zip = $this->zip($bytes);
        $xml = $zip->read('word/document.xml');
        if ($xml === null) {
            throw new \RuntimeException('This does not look like a Word document.');
        }

        $paragraphs = [];
        preg_match_all('#<w:p[ >].*?</w:p>#s', $xml, $blocks);
        foreach ($blocks[0] as $block) {
            preg_match_all('#<w:t(?: [^>]*)?>(.*?)</w:t>|<w:tab/>#s', $block, $m, PREG_SET_ORDER);
            $line = '';
            foreach ($m as $part) {
                $line .= isset($part[1]) ? html_entity_decode($part[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : "\t";
            }
            if (trim($line) !== '') {
                $paragraphs[] = trim($line);
            }
        }

        if ($paragraphs === []) {
            throw new \RuntimeException('No text could be extracted from this document.');
        }

        return self::chunk(implode("\n", $paragraphs), 'Section');
    }

    private function xlsx(string $bytes): array
    {
        $zip = $this->zip($bytes);
        $workbook = $zip->read('xl/workbook.xml');
        if ($workbook === null) {
            throw new \RuntimeException('This does not look like an Excel workbook.');
        }

        $strings = [];
        if (($shared = $zip->read('xl/sharedStrings.xml')) !== null) {
            preg_match_all('#<si>(.*?)</si>#s', $shared, $items);
            foreach ($items[1] as $item) {
                preg_match_all('#<t(?: [^>]*)?>(.*?)</t>#s', $item, $t);
                $strings[] = html_entity_decode(implode('', $t[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
        }

        $rels = [];
        if (($relXml = $zip->read('xl/_rels/workbook.xml.rels')) !== null) {
            preg_match_all('#<Relationship [^>]*>#', $relXml, $tags);
            foreach ($tags[0] as $tag) {
                if (preg_match('#Id="([^"]+)"#', $tag, $id) && preg_match('#Target="([^"]+)"#', $tag, $target)) {
                    $rels[$id[1]] = ltrim(str_starts_with($target[1], '/') ? substr($target[1], 1) : 'xl/' . $target[1], '/');
                }
            }
        }

        $segments = [];
        preg_match_all('#<sheet [^>]*>#', $workbook, $sheets);
        foreach ($sheets[0] as $n => $tag) {
            $name = preg_match('#name="([^"]*)"#', $tag, $nm) ? html_entity_decode($nm[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : 'Sheet' . ($n + 1);
            $rid = preg_match('#r:id="([^"]+)"#', $tag, $r) ? $r[1] : null;
            $path = $rels[$rid] ?? 'xl/worksheets/sheet' . ($n + 1) . '.xml';
            $sheet = $zip->read($path);
            if ($sheet === null) {
                continue;
            }

            preg_match_all('#<row [^>]*?r="(\d+)"[^>]*>(.*?)</row>#s', $sheet, $rows, PREG_SET_ORDER);
            foreach ($rows as $row) {
                $cells = [];
                preg_match_all('#<c ([^>]*)>(.*?)</c>#s', $row[2], $cs, PREG_SET_ORDER);
                foreach ($cs as $c) {
                    $ref = preg_match('#r="([A-Z]+\d+)"#', $c[1], $rr) ? $rr[1] : '';
                    $type = preg_match('#t="([^"]+)"#', $c[1], $tt) ? $tt[1] : '';
                    $value = '';
                    if ($type === 'inlineStr') {
                        preg_match_all('#<t(?: [^>]*)?>(.*?)</t>#s', $c[2], $t);
                        $value = html_entity_decode(implode('', $t[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
                    } elseif (preg_match('#<v>(.*?)</v>#s', $c[2], $v)) {
                        $value = $type === 's' ? ($strings[(int) $v[1]] ?? '') : html_entity_decode($v[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                    }
                    if (trim($value) !== '') {
                        $cells[] = "{$ref}: " . trim($value);
                    }
                }
                if ($cells !== []) {
                    $segments[] = ['ref' => "{$name} row {$row[1]}", 'text' => implode(' | ', $cells)];
                }
            }
        }

        if ($segments === []) {
            throw new \RuntimeException('No data could be extracted from this workbook.');
        }

        return $segments;
    }

    private function xls(string $bytes): array
    {
        if (str_starts_with($bytes, "PK\x03\x04")) {
            return $this->xlsx($bytes);
        }

        return (new LegacyXlsReader())->extract($bytes);
    }

    private function pptx(string $bytes): array
    {
        $zip = $this->zip($bytes);
        $slidePaths = [];
        foreach ($zip->names() as $name) {
            if (preg_match('#^ppt/slides/slide(\d+)\.xml$#', $name, $m)) {
                $slidePaths[(int) $m[1]] = $name;
            }
        }
        if ($slidePaths === []) {
            throw new \RuntimeException('This does not look like a PowerPoint presentation.');
        }
        ksort($slidePaths);

        $extractDrawingText = static function (string $xml): string {
            $lines = [];
            preg_match_all('#<a:p\b[^>]*>(.*?)</a:p>#s', $xml, $paragraphs);
            foreach ($paragraphs[1] as $p) {
                preg_match_all('#<a:t(?: [^>]*)?>(.*?)</a:t>#s', $p, $runs);
                $line = trim(html_entity_decode(implode('', $runs[1]), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                if ($line !== '') {
                    $lines[] = $line;
                }
            }

            return implode("\n", $lines);
        };

        $segments = [];
        foreach ($slidePaths as $num => $path) {
            $slideXml = $zip->read($path);
            if ($slideXml === null) {
                continue;
            }
            $text = $extractDrawingText($slideXml);

            $notesPath = "ppt/notesSlides/notesSlide{$num}.xml";
            if (($relXml = $zip->read("ppt/slides/_rels/slide{$num}.xml.rels")) !== null
                && preg_match('#Target="([^"]*notesSlide\d+\.xml)"#', $relXml, $nm)) {
                $target = str_replace('../', 'ppt/', ltrim($nm[1], '/'));
                $notesPath = str_starts_with($target, 'ppt/') ? $target : 'ppt/' . $target;
            }
            if (($notesXml = $zip->read($notesPath)) !== null) {
                $notes = trim($extractDrawingText($notesXml));
                if ($notes !== '') {
                    $text = ($text !== '' ? $text . "\n" : '') . '[Notes] ' . $notes;
                }
            }

            if (trim($text) !== '') {
                $segments[] = ['ref' => "Slide {$num}", 'text' => trim($text)];
            }
        }

        if ($segments === []) {
            throw new \RuntimeException('No text could be extracted from this presentation.');
        }

        return $segments;
    }

    private function odt(string $bytes): array
    {
        $content = $this->openDocumentContent($bytes);
        preg_match_all('#<text:(?:h|p)\b[^>]*>(.*?)</text:(?:h|p)>#s', $content, $blocks);
        $paragraphs = [];
        foreach ($blocks[1] as $block) {
            $clean = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($block), ENT_QUOTES | ENT_XML1, 'UTF-8')) ?? '');
            if ($clean !== '') {
                $paragraphs[] = $clean;
            }
        }

        if ($paragraphs === []) {
            throw new \RuntimeException('No text could be extracted from this OpenDocument text file.');
        }

        return self::chunk(implode("\n", $paragraphs), 'Section');
    }

    private function ods(string $bytes): array
    {
        $content = $this->openDocumentContent($bytes);
        $segments = [];
        preg_match_all('#<table:table\b([^>]*)>(.*?)</table:table>#s', $content, $tables, PREG_SET_ORDER);
        foreach ($tables as $idx => $table) {
            $sheetName = preg_match('#table:name="([^"]*)"#', $table[1], $nm)
                ? html_entity_decode($nm[1], ENT_QUOTES | ENT_XML1, 'UTF-8')
                : 'Sheet' . ($idx + 1);
            preg_match_all('#<table:table-row\b[^>]*>(.*?)</table:table-row>#s', $table[2], $rows);
            foreach ($rows[1] as $rIdx => $rowXml) {
                preg_match_all('#<table:(?:covered-)?table-cell\b([^>]*)(?:/>|>(.*?)</table:(?:covered-)?table-cell>)#s', $rowXml, $cells, PREG_SET_ORDER);
                $values = [];
                foreach ($cells as $cell) {
                    $inner = $cell[2] ?? '';
                    if ($inner === '') {
                        continue;
                    }
                    $val = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_XML1, 'UTF-8')) ?? '');
                    if ($val !== '') {
                        $values[] = $val;
                    }
                }
                if ($values !== []) {
                    $segments[] = ['ref' => "{$sheetName} row " . ($rIdx + 1), 'text' => implode(' | ', $values)];
                }
            }
        }

        if ($segments === []) {
            throw new \RuntimeException('No data could be extracted from this OpenDocument spreadsheet.');
        }

        return $segments;
    }

    private function odp(string $bytes): array
    {
        $content = $this->openDocumentContent($bytes);
        $segments = [];
        preg_match_all('#<draw:page\b[^>]*>(.*?)</draw:page>#s', $content, $pages);
        foreach ($pages[1] as $idx => $pageXml) {
            preg_match_all('#<text:(?:h|p)\b[^>]*>(.*?)</text:(?:h|p)>#s', $pageXml, $blocks);
            $lines = [];
            foreach ($blocks[1] as $block) {
                $clean = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($block), ENT_QUOTES | ENT_XML1, 'UTF-8')) ?? '');
                if ($clean !== '') {
                    $lines[] = $clean;
                }
            }
            if ($lines !== []) {
                $segments[] = ['ref' => 'Slide ' . ($idx + 1), 'text' => implode("\n", $lines)];
            }
        }

        if ($segments === []) {
            throw new \RuntimeException('No text could be extracted from this OpenDocument presentation.');
        }

        return $segments;
    }

    private function openDocumentContent(string $bytes): string
    {
        $zip = $this->zip($bytes);
        $content = $zip->read('content.xml');
        if ($content === null) {
            throw new \RuntimeException('This does not look like a valid OpenDocument file.');
        }

        return $content;
    }

    private function html(string $bytes): array
    {
        $extracted = HtmlText::extract($this->normalizeUtf8($bytes));
        $text = trim(($extracted['title'] ? $extracted['title'] . "\n\n" : '') . $extracted['text']);
        if ($text === '') {
            throw new \RuntimeException('No readable text could be extracted from this HTML document.');
        }

        return self::chunk($text, 'Section');
    }

    private function xml(string $bytes): array
    {
        $clean = $this->normalizeUtf8($bytes);
        if (trim($clean) === '') {
            throw new \RuntimeException('No readable content found in this XML file.');
        }

        $previous = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $loaded = $dom->loadXML($clean, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new \RuntimeException('This XML file is invalid or could not be parsed.');
        }

        $lines = [];
        $walk = static function (\DOMNode $node) use (&$walk, &$lines): void {
            if ($node->nodeType === XML_ELEMENT_NODE) {
                $hasChildElement = false;
                foreach ($node->childNodes as $child) {
                    if ($child->nodeType === XML_ELEMENT_NODE) {
                        $hasChildElement = true;
                        break;
                    }
                }
                if (! $hasChildElement) {
                    $value = trim(preg_replace('/\s+/', ' ', $node->textContent) ?? '');
                    if ($value !== '') {
                        $lines[] = "{$node->nodeName}: {$value}";
                    }

                    return;
                }
            }
            foreach ($node->childNodes as $child) {
                $walk($child);
            }
        };
        if ($dom->documentElement) {
            $walk($dom->documentElement);
        }

        if ($lines === []) {
            throw new \RuntimeException('No readable text could be extracted from this XML file.');
        }

        return self::chunk(implode("\n", $lines), 'Section');
    }

    private function json(string $bytes): array
    {
        $clean = $this->normalizeUtf8($bytes);
        try {
            $decoded = json_decode($clean, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('This JSON file is invalid or could not be parsed.');
        }

        if ($decoded === null || $decoded === []) {
            throw new \RuntimeException('No data found in this JSON file.');
        }

        $pretty = is_string($decoded)
            ? $decoded
            : (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return self::chunk($pretty, 'Section');
    }

    private function rtf(string $bytes): array
    {
        $trimmed = ltrim($bytes);
        if (! str_starts_with($trimmed, '{\\rtf')) {
            throw new \RuntimeException('This does not look like a valid RTF document.');
        }

        $skipGroups = ['fonttbl', 'colortbl', 'stylesheet', 'info', 'pict', 'object', 'header', 'footer', 'headerl', 'headerr', 'headerf', 'footerl', 'footerr', 'footerf', 'themedata', 'colorschememapping', 'datastore', 'latentstyles', 'xmlnstbl'];
        $len = strlen($trimmed);
        $depth = 0;
        $skipDepth = null;
        $out = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];
            if ($ch === '{') {
                $depth++;
                if ($skipDepth === null) {
                    $ahead = substr($trimmed, $i + 1, 32);
                    if (str_starts_with($ahead, '\\*\\')) {
                        $skipDepth = $depth;
                    } elseif (preg_match('/^\\\\([a-zA-Z]+)/', $ahead, $gm) && in_array($gm[1], $skipGroups, true)) {
                        $skipDepth = $depth;
                    }
                }
                continue;
            }
            if ($ch === '}') {
                if ($skipDepth === $depth) {
                    $skipDepth = null;
                }
                $depth = max(0, $depth - 1);
                continue;
            }
            if ($skipDepth !== null) {
                continue;
            }
            if ($ch === "\r" || $ch === "\n") {
                continue;
            }
            if ($ch === '\\' && $i + 1 < $len) {
                $next = $trimmed[$i + 1];
                if ($next === '\\' || $next === '{' || $next === '}') {
                    $out .= $next;
                    $i++;
                    continue;
                }
                if ($next === "'" && $i + 3 < $len && ctype_xdigit(substr($trimmed, $i + 2, 2))) {
                    $char = chr((int) hexdec(substr($trimmed, $i + 2, 2)));
                    $out .= mb_convert_encoding($char, 'UTF-8', 'Windows-1252');
                    $i += 3;
                    continue;
                }
                if ($next === '~') {
                    $out .= ' ';
                    $i++;
                    continue;
                }
                if (preg_match('/^\\\\([a-zA-Z]+)(-?\d*) ?/', substr($trimmed, $i, 40), $cm)) {
                    $word = $cm[1];
                    $param = $cm[2];
                    $i += strlen($cm[0]) - 1;
                    if ($word === 'par' || $word === 'line') {
                        $out .= "\n";
                    } elseif ($word === 'tab') {
                        $out .= "\t";
                    } elseif ($word === 'u' && $param !== '') {
                        $code = (int) $param;
                        if ($code < 0) {
                            $code += 65536;
                        }
                        $out .= mb_chr($code, 'UTF-8');
                        // Skip the ANSI fallback char following \uN if present.
                        if ($i + 1 < $len && $trimmed[$i + 1] !== '\\' && $trimmed[$i + 1] !== '{' && $trimmed[$i + 1] !== '}') {
                            $i++;
                        }
                    }
                    continue;
                }
                $i++;
                continue;
            }
            $out .= $ch;
        }

        $clean = trim($out);
        if ($clean === '') {
            throw new \RuntimeException('No text could be extracted from this RTF document.');
        }

        return self::chunk($clean, 'Section');
    }

    private function eml(string $bytes): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $this->normalizeUtf8($bytes));
        $splitPos = strpos($raw, "\n\n");
        $rawHeaders = $splitPos === false ? $raw : substr($raw, 0, $splitPos);
        $body = $splitPos === false ? '' : substr($raw, $splitPos + 2);

        $headers = [];
        $unfolded = preg_replace("/\n[ \t]+/", ' ', $rawHeaders) ?? $rawHeaders;
        foreach (explode("\n", $unfolded) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $key = strtolower(trim($k));
                if (in_array($key, ['subject', 'from', 'to', 'date', 'content-type', 'content-transfer-encoding'], true)) {
                    $val = trim($v);
                    if (function_exists('iconv_mime_decode')) {
                        $decoded = @iconv_mime_decode($val, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
                        if ($decoded !== false) {
                            $val = $decoded;
                        }
                    }
                    $headers[$key] = $val;
                }
            }
        }

        $bodyText = $this->extractEmailBody($body, $headers['content-type'] ?? 'text/plain', $headers['content-transfer-encoding'] ?? '');
        $meta = [];
        foreach (['subject' => 'Subject', 'from' => 'From', 'to' => 'To', 'date' => 'Date'] as $key => $label) {
            if (! empty($headers[$key])) {
                $meta[] = "{$label}: {$headers[$key]}";
            }
        }

        $combined = trim(implode("\n", $meta) . ($meta !== [] && $bodyText !== '' ? "\n\n" : '') . $bodyText);
        if ($combined === '') {
            throw new \RuntimeException('No readable text could be extracted from this email.');
        }

        return self::chunk($combined, 'Section');
    }

    private function extractEmailBody(string $body, string $contentType, string $encoding): string
    {
        if (preg_match('/boundary="?([^";\s]+)"?/i', $contentType, $bm)) {
            $boundary = '--' . $bm[1];
            $plainParts = [];
            $htmlParts = [];
            foreach (explode($boundary, $body) as $part) {
                $part = ltrim($part, "\n");
                if ($part === '' || str_starts_with($part, '--')) {
                    continue;
                }
                $sep = strpos($part, "\n\n");
                if ($sep === false) {
                    continue;
                }
                $pHeaders = preg_replace("/\n[ \t]+/", ' ', substr($part, 0, $sep)) ?? '';
                $pBody = substr($part, $sep + 2);
                $pType = preg_match('/^Content-Type:\s*(.+)$/im', $pHeaders, $tm) ? trim($tm[1]) : 'text/plain';
                $pEnc = preg_match('/^Content-Transfer-Encoding:\s*(.+)$/im', $pHeaders, $em) ? trim($em[1]) : '';
                if (stripos($pType, 'multipart/') !== false) {
                    $nested = $this->extractEmailBody($pBody, $pType, $pEnc);
                    if ($nested !== '') {
                        $plainParts[] = $nested;
                    }
                } elseif (stripos($pType, 'text/plain') !== false) {
                    $plainParts[] = $this->decodeTransfer($pBody, $pEnc);
                } elseif (stripos($pType, 'text/html') !== false) {
                    $htmlParts[] = HtmlText::extract($this->decodeTransfer($pBody, $pEnc))['text'];
                }
            }
            $chosen = $plainParts !== [] ? implode("\n\n", $plainParts) : implode("\n\n", $htmlParts);

            return trim($chosen);
        }

        $decoded = $this->decodeTransfer($body, $encoding);
        if (stripos($contentType, 'text/html') !== false) {
            return trim(HtmlText::extract($decoded)['text']);
        }

        return trim($decoded);
    }

    private function decodeTransfer(string $body, string $encoding): string
    {
        return match (strtolower(trim($encoding))) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body) ?? '', true),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    private function zip(string $bytes): ZipReader
    {
        try {
            return new ZipReader($bytes);
        } catch (\Throwable) {
            throw new \RuntimeException('The file is damaged or is not a valid Office document.');
        }
    }

    /**
     * @param  array<int, array{ref: string, text: string}>  $segments
     * @return array{segments: array<int, array{ref: string, text: string}>, truncated: bool}
     */
    private function capped(array $segments): array
    {
        $limit = (int) config('signals.ingestion.max_chars', 300000);
        $total = 0;
        $out = [];
        foreach ($segments as $segment) {
            if ($total + strlen($segment['text']) > $limit) {
                return ['segments' => $out, 'truncated' => true];
            }
            $total += strlen($segment['text']);
            $out[] = $segment;
        }

        return ['segments' => $out, 'truncated' => false];
    }
}
