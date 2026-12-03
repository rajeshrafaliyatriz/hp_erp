<?php

namespace App\Domain\Signals\Ingestion;

use App\Domain\Signals\Support\HtmlText;

/**
 * Extracts text and cell values from legacy Excel (.xls) files in pure PHP.
 *
 * Handles:
 *  - Binary OLE2 Compound Document (.xls BIFF8/BIFF5)
 *  - SpreadsheetML 2003 XML saved as .xls
 *  - HTML tables saved as .xls (common ERP/portal exports)
 */
class LegacyXlsReader
{
    private const OLE2_MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    private const END_OF_CHAIN = 0xFFFFFFFE;
    private const FREE_SECT = 0xFFFFFFFF;
    private const MAX_REG_SECT = 0xFFFFFFFA;

    /** @return array<int, array{ref: string, text: string}> */
    public function extract(string $bytes): array
    {
        if (str_starts_with($bytes, self::OLE2_MAGIC)) {
            return $this->extractOle2Biff($bytes);
        }

        $trimmed = ltrim($bytes);
        if (stripos($trimmed, '<Workbook') !== false || (str_starts_with($trimmed, '<?xml') && stripos($trimmed, '<Worksheet') !== false)) {
            return $this->extractSpreadsheetMl($bytes);
        }

        if (stripos($trimmed, '<html') !== false || stripos($trimmed, '<table') !== false || stripos($trimmed, '<!doctype html') !== false) {
            $html = HtmlText::extract($bytes);
            if (trim($html['text']) !== '') {
                return DocumentExtractor::chunk(trim(($html['title'] ? $html['title'] . "\n\n" : '') . $html['text']), 'Section');
            }
        }

        throw new \RuntimeException('This .xls file is damaged or is not a valid Excel workbook. Please save it as .xlsx and upload it again.');
    }

    /** @return array<int, array{ref: string, text: string}> */
    private function extractSpreadsheetMl(string $xml): array
    {
        $segments = [];
        preg_match_all('#<Worksheet\b([^>]*)>(.*?)</Worksheet>#si', $xml, $sheets, PREG_SET_ORDER);
        if ($sheets === []) {
            $sheets = [['', 'ss:Name="Sheet1"', $xml]];
        }

        foreach ($sheets as $sIdx => $sheet) {
            $sheetName = preg_match('#(?:ss:)?Name="([^"]*)"#i', $sheet[1], $nm)
                ? html_entity_decode($nm[1], ENT_QUOTES | ENT_XML1, 'UTF-8')
                : 'Sheet' . ($sIdx + 1);
            preg_match_all('#<Row\b[^>]*>(.*?)</Row>#si', $sheet[2], $rows);
            foreach ($rows[1] as $rIdx => $rowXml) {
                preg_match_all('#<Data\b[^>]*>(.*?)</Data>#si', $rowXml, $cells);
                $values = [];
                foreach ($cells[1] as $val) {
                    $clean = trim(html_entity_decode(strip_tags($val), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                    if ($clean !== '') {
                        $values[] = $clean;
                    }
                }
                if ($values !== []) {
                    $segments[] = ['ref' => "{$sheetName} row " . ($rIdx + 1), 'text' => implode(' | ', $values)];
                }
            }
        }

        if ($segments === []) {
            throw new \RuntimeException('No data could be extracted from this .xls workbook.');
        }

        return $segments;
    }

    /** @return array<int, array{ref: string, text: string}> */
    private function extractOle2Biff(string $bytes): array
    {
        $stream = $this->readWorkbookStream($bytes);
        if ($stream === null || strlen($stream) < 4) {
            throw new \RuntimeException('This .xls file is damaged or is not a valid Excel workbook. Please save it as .xlsx and upload it again.');
        }

        return $this->parseBiffStream($stream);
    }

    private function readWorkbookStream(string $bytes): ?string
    {
        $len = strlen($bytes);
        if ($len < 512) {
            return null;
        }

        $sectorShift = unpack('v', substr($bytes, 0x1E, 2))[1];
        $miniSectorShift = unpack('v', substr($bytes, 0x20, 2))[1];
        $sectorSize = 1 << max(7, min(16, $sectorShift));
        $miniSectorSize = 1 << max(4, min(12, $miniSectorShift));

        $firstDirSector = unpack('V', substr($bytes, 0x30, 4))[1];
        $miniCutoff = unpack('V', substr($bytes, 0x38, 4))[1];
        $firstMiniFatSector = unpack('V', substr($bytes, 0x3C, 4))[1];
        $firstDifatSector = unpack('V', substr($bytes, 0x44, 4))[1];
        $numDifatSectors = unpack('V', substr($bytes, 0x48, 4))[1];

        $sectorAt = static function (int $sid) use ($bytes, $len, $sectorSize): string {
            $offset = ($sid + 1) * $sectorSize;
            if ($sid < 0 || $offset < 0 || $offset >= $len) {
                return '';
            }

            return substr($bytes, $offset, $sectorSize);
        };

        // Build FAT sector ID list from header DIFAT (109 entries) + DIFAT chain.
        $fatSectorIds = [];
        for ($i = 0; $i < 109; $i++) {
            $sid = unpack('V', substr($bytes, 0x4C + $i * 4, 4))[1];
            if ($sid <= self::MAX_REG_SECT) {
                $fatSectorIds[] = $sid;
            }
        }
        $difatSid = $firstDifatSector;
        $difatCount = 0;
        while ($difatSid <= self::MAX_REG_SECT && $difatCount < $numDifatSectors && $difatCount < 1024) {
            $sec = $sectorAt($difatSid);
            if ($sec === '') {
                break;
            }
            $entries = intdiv($sectorSize, 4) - 1;
            for ($i = 0; $i < $entries; $i++) {
                $sid = unpack('V', substr($sec, $i * 4, 4))[1];
                if ($sid <= self::MAX_REG_SECT) {
                    $fatSectorIds[] = $sid;
                }
            }
            $difatSid = unpack('V', substr($sec, $entries * 4, 4))[1];
            $difatCount++;
        }

        // Build FAT table.
        $fat = [];
        foreach ($fatSectorIds as $fsid) {
            $sec = $sectorAt($fsid);
            if ($sec === '') {
                continue;
            }
            $count = intdiv(strlen($sec), 4);
            for ($i = 0; $i < $count; $i++) {
                $fat[] = unpack('V', substr($sec, $i * 4, 4))[1];
            }
        }
        if ($fat === []) {
            return null;
        }

        $readChain = static function (int $startSid, int $maxSize = 31457280) use ($fat, $sectorAt, $sectorSize): string {
            $out = '';
            $sid = $startSid;
            $seen = [];
            while ($sid <= self::MAX_REG_SECT && ! isset($seen[$sid])) {
                $seen[$sid] = true;
                $out .= $sectorAt($sid);
                if (strlen($out) >= $maxSize) {
                    break;
                }
                $sid = $fat[$sid] ?? self::END_OF_CHAIN;
            }

            return $out;
        };

        $dirBytes = $readChain($firstDirSector);
        if ($dirBytes === '') {
            return null;
        }

        $rootStart = null;
        $rootSize = 0;
        $targetStart = null;
        $targetSize = 0;

        $dirEntries = intdiv(strlen($dirBytes), 128);
        for ($i = 0; $i < $dirEntries; $i++) {
            $entry = substr($dirBytes, $i * 128, 128);
            $nameLen = unpack('v', substr($entry, 0x40, 2))[1];
            $type = ord($entry[0x42]);
            if ($type === 0 || $nameLen < 2 || $nameLen > 64) {
                continue;
            }
            $rawName = substr($entry, 0, $nameLen - 2);
            $name = @mb_convert_encoding($rawName, 'UTF-8', 'UTF-16LE');
            $startSid = unpack('V', substr($entry, 0x74, 4))[1];
            $size = unpack('V', substr($entry, 0x78, 4))[1];

            if ($type === 5) {
                $rootStart = $startSid;
                $rootSize = $size;
            } elseif ($type === 2 && in_array(strtolower((string) $name), ['workbook', 'book'], true)) {
                $targetStart = $startSid;
                $targetSize = $size;
            }
        }

        if ($targetStart === null || $targetSize <= 0) {
            return null;
        }

        if ($targetSize >= $miniCutoff || $rootStart === null || $rootStart > self::MAX_REG_SECT || $firstMiniFatSector > self::MAX_REG_SECT) {
            return substr($readChain($targetStart, $targetSize + $sectorSize), 0, $targetSize);
        }

        // Read from MiniFAT & MiniStream.
        $miniStream = substr($readChain($rootStart, $rootSize + $sectorSize), 0, $rootSize);
        $miniFatBytes = $readChain($firstMiniFatSector);
        $miniFat = [];
        $mfCount = intdiv(strlen($miniFatBytes), 4);
        for ($i = 0; $i < $mfCount; $i++) {
            $miniFat[] = unpack('V', substr($miniFatBytes, $i * 4, 4))[1];
        }

        $out = '';
        $sid = $targetStart;
        $seen = [];
        while ($sid <= self::MAX_REG_SECT && ! isset($seen[$sid])) {
            $seen[$sid] = true;
            $out .= substr($miniStream, $sid * $miniSectorSize, $miniSectorSize);
            if (strlen($out) >= $targetSize) {
                break;
            }
            $sid = $miniFat[$sid] ?? self::END_OF_CHAIN;
        }

        return substr($out, 0, $targetSize);
    }

    /** @return array<int, array{ref: string, text: string}> */
    private function parseBiffStream(string $stream): array
    {
        $len = strlen($stream);
        $records = [];
        $pos = 0;

        while ($pos + 4 <= $len) {
            $op = unpack('v', substr($stream, $pos, 2))[1];
            $rlen = unpack('v', substr($stream, $pos + 2, 2))[1];
            $pos += 4;
            if ($pos + $rlen > $len) {
                break;
            }
            $payload = substr($stream, $pos, $rlen);
            $pos += $rlen;

            // Merge CONTINUE (0x003C) records onto SST (0x00FC) for multi-record string tables.
            if ($op === 0x003C && $records !== []) {
                $lastIdx = count($records) - 1;
                if ($records[$lastIdx]['op'] === 0x00FC) {
                    $records[$lastIdx]['continuations'][] = $payload;
                    continue;
                }
            }

            $records[] = ['op' => $op, 'data' => $payload, 'continuations' => []];
        }

        $biffVersion = 8;
        $codepage = 'Windows-1252';
        $sst = [];
        $sheetNames = [];
        $sheets = [];
        $currentSheet = -1;
        $bofDepth = 0;
        $lastFormulaCell = null;

        foreach ($records as $rec) {
            $op = $rec['op'];
            $data = $rec['data'];
            $dlen = strlen($data);

            if ($op === 0x0809 && $dlen >= 4) {
                $ver = unpack('v', substr($data, 0, 2))[1];
                $type = unpack('v', substr($data, 2, 2))[1];
                if ($ver === 0x0500) {
                    $biffVersion = 5;
                } elseif ($ver === 0x0600) {
                    $biffVersion = 8;
                }
                if ($type === 0x0010) {
                    $currentSheet++;
                    $sheets[$currentSheet] ??= [];
                }
                $bofDepth++;
                continue;
            }

            if ($op === 0x000A) { // EOF
                $bofDepth = max(0, $bofDepth - 1);
                $lastFormulaCell = null;
                continue;
            }

            if ($op === 0x0042 && $dlen >= 2) { // CODEPAGE
                $cp = unpack('v', substr($data, 0, 2))[1];
                $codepage = $cp === 65001 ? 'UTF-8' : 'Windows-1252';
                continue;
            }

            if ($op === 0x0085 && $dlen >= 8) { // BOUNDSHEET
                $nameLen = ord($data[6]);
                if ($biffVersion >= 8 && $dlen >= 8) {
                    $flags = ord($data[7]);
                    $isUtf16 = ($flags & 0x01) !== 0;
                    $raw = substr($data, 8, $isUtf16 ? $nameLen * 2 : $nameLen);
                    $name = $isUtf16 ? @mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : @mb_convert_encoding($raw, 'UTF-8', $codepage);
                } else {
                    $name = @mb_convert_encoding(substr($data, 7, $nameLen), 'UTF-8', $codepage);
                }
                $sheetNames[] = trim((string) $name) ?: 'Sheet' . (count($sheetNames) + 1);
                continue;
            }

            if ($op === 0x00FC && $dlen >= 8) { // SST
                $sst = $this->parseSst($data, $rec['continuations'], $codepage);
                continue;
            }

            if ($currentSheet < 0) {
                continue;
            }

            if ($op === 0x00FD && $dlen >= 10) { // LABELSST
                $row = unpack('v', substr($data, 0, 2))[1];
                $col = unpack('v', substr($data, 2, 2))[1];
                $idx = unpack('V', substr($data, 6, 4))[1];
                $val = trim($sst[$idx] ?? '');
                if ($val !== '') {
                    $sheets[$currentSheet][$row][$col] = $val;
                }
            } elseif (($op === 0x0204 || $op === 0x00D6) && $dlen >= 8) { // LABEL / RSTRING
                $row = unpack('v', substr($data, 0, 2))[1];
                $col = unpack('v', substr($data, 2, 2))[1];
                $slen = unpack('v', substr($data, 6, 2))[1];
                $val = '';
                if ($biffVersion >= 8 && $dlen >= 9) {
                    $flags = ord($data[8]);
                    $isUtf16 = ($flags & 0x01) !== 0;
                    $raw = substr($data, 9, $isUtf16 ? $slen * 2 : $slen);
                    $val = $isUtf16 ? (string) @mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : (string) @mb_convert_encoding($raw, 'UTF-8', $codepage);
                } else {
                    $val = (string) @mb_convert_encoding(substr($data, 8, $slen), 'UTF-8', $codepage);
                }
                if (trim($val) !== '') {
                    $sheets[$currentSheet][$row][$col] = trim($val);
                }
            } elseif ($op === 0x0203 && $dlen >= 14) { // NUMBER
                $row = unpack('v', substr($data, 0, 2))[1];
                $col = unpack('v', substr($data, 2, 2))[1];
                $num = unpack('d', substr($data, 6, 8))[1];
                $sheets[$currentSheet][$row][$col] = $this->formatNumber($num);
            } elseif ($op === 0x027E && $dlen >= 10) { // RK
                $row = unpack('v', substr($data, 0, 2))[1];
                $col = unpack('v', substr($data, 2, 2))[1];
                $rk = unpack('V', substr($data, 6, 4))[1];
                $sheets[$currentSheet][$row][$col] = $this->formatNumber($this->decodeRk($rk));
            } elseif ($op === 0x00BD && $dlen >= 10) { // MULRK
                $row = unpack('v', substr($data, 0, 2))[1];
                $colFirst = unpack('v', substr($data, 2, 2))[1];
                $numCols = intdiv($dlen - 6, 6);
                for ($c = 0; $c < $numCols; $c++) {
                    $rk = unpack('V', substr($data, 4 + $c * 6 + 2, 4))[1];
                    $sheets[$currentSheet][$row][$colFirst + $c] = $this->formatNumber($this->decodeRk($rk));
                }
            } elseif ($op === 0x0205 && $dlen >= 8) { // BOOLERR
                $row = unpack('v', substr($data, 0, 2))[1];
                $col = unpack('v', substr($data, 2, 2))[1];
                $isErr = ord($data[7]) !== 0;
                if (! $isErr) {
                    $sheets[$currentSheet][$row][$col] = ord($data[6]) !== 0 ? 'TRUE' : 'FALSE';
                }
            } elseif ($op === 0x0006 && $dlen >= 14) { // FORMULA
                $row = unpack('v', substr($data, 0, 2))[1];
                $col = unpack('v', substr($data, 2, 2))[1];
                $lastFormulaCell = [$row, $col];
                $rawResult = substr($data, 6, 8);
                // Cached numeric value when last 2 bytes != 0xFFFF.
                if (substr($rawResult, 6, 2) !== "\xFF\xFF") {
                    $num = unpack('d', $rawResult)[1];
                    $sheets[$currentSheet][$row][$col] = $this->formatNumber($num);
                } elseif (ord($rawResult[0]) === 1 && $dlen >= 9) { // bool
                    $sheets[$currentSheet][$row][$col] = ord($rawResult[2]) !== 0 ? 'TRUE' : 'FALSE';
                }
            } elseif ($op === 0x0207 && $lastFormulaCell !== null && $dlen >= 3) { // STRING (formula cached string)
                [$row, $col] = $lastFormulaCell;
                $slen = unpack('v', substr($data, 0, 2))[1];
                if ($biffVersion >= 8) {
                    $isUtf16 = (ord($data[2]) & 0x01) !== 0;
                    $raw = substr($data, 3, $isUtf16 ? $slen * 2 : $slen);
                    $val = $isUtf16 ? (string) @mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : (string) @mb_convert_encoding($raw, 'UTF-8', $codepage);
                } else {
                    $slen1 = ord($data[0]);
                    $val = (string) @mb_convert_encoding(substr($data, 1, $slen1), 'UTF-8', $codepage);
                }
                if (trim($val) !== '') {
                    $sheets[$currentSheet][$row][$col] = trim($val);
                }
                $lastFormulaCell = null;
            }
        }

        $segments = [];
        foreach ($sheets as $sIdx => $rows) {
            $name = $sheetNames[$sIdx] ?? 'Sheet' . ($sIdx + 1);
            ksort($rows);
            foreach ($rows as $rIdx => $cols) {
                ksort($cols);
                $cells = [];
                foreach ($cols as $cIdx => $val) {
                    if ($val !== '') {
                        $cells[] = $this->colLetter($cIdx) . ($rIdx + 1) . ': ' . $val;
                    }
                }
                if ($cells !== []) {
                    $segments[] = ['ref' => "{$name} row " . ($rIdx + 1), 'text' => implode(' | ', $cells)];
                }
            }
        }

        if ($segments === []) {
            throw new \RuntimeException('No data could be extracted from this .xls workbook.');
        }

        return $segments;
    }

    /** @param array<int, string> $continuations
     *  @return array<int, string> */
    private function parseSst(string $data, array $continuations, string $codepage): array
    {
        $chunks = array_merge([$data], $continuations);
        $cIdx = 0;
        $pos = 8; // skip cstTotal (4) + cstUnique (4)
        $uniqueCount = unpack('V', substr($data, 4, 4))[1];
        $strings = [];

        $readBytes = static function (int $needed) use (&$chunks, &$cIdx, &$pos): ?string {
            $out = '';
            while ($needed > 0) {
                if (! isset($chunks[$cIdx])) {
                    return null;
                }
                $avail = strlen($chunks[$cIdx]) - $pos;
                if ($avail <= 0) {
                    $cIdx++;
                    $pos = 0;
                    continue;
                }
                $take = min($needed, $avail);
                $out .= substr($chunks[$cIdx], $pos, $take);
                $pos += $take;
                $needed -= $take;
            }

            return $out;
        };

        for ($i = 0; $i < $uniqueCount; $i++) {
            $hdr = $readBytes(3);
            if ($hdr === null) {
                break;
            }
            $charCount = unpack('v', substr($hdr, 0, 2))[1];
            $flags = ord($hdr[2]);
            $isUtf16 = ($flags & 0x01) !== 0;
            $hasExt = ($flags & 0x04) !== 0;
            $hasRich = ($flags & 0x08) !== 0;

            $richRuns = 0;
            $extBytes = 0;
            if ($hasRich) {
                $rb = $readBytes(2);
                if ($rb === null) {
                    break;
                }
                $richRuns = unpack('v', $rb)[1];
            }
            if ($hasExt) {
                $eb = $readBytes(4);
                if ($eb === null) {
                    break;
                }
                $extBytes = unpack('V', $eb)[1];
            }

            $str = '';
            $remChars = $charCount;
            while ($remChars > 0) {
                if (! isset($chunks[$cIdx])) {
                    break;
                }
                $availBytes = strlen($chunks[$cIdx]) - $pos;
                if ($availBytes <= 0) {
                    $cIdx++;
                    $pos = 0;
                    if (! isset($chunks[$cIdx])) {
                        break;
                    }
                    // Each CONTINUE boundary inside string characters starts with a 1-byte option flag.
                    $contFlag = ord($chunks[$cIdx][0]);
                    $isUtf16 = ($contFlag & 0x01) !== 0;
                    $pos = 1;
                    $availBytes = strlen($chunks[$cIdx]) - 1;
                }
                $bpc = $isUtf16 ? 2 : 1;
                $canChars = min($remChars, intdiv($availBytes, $bpc));
                if ($canChars <= 0) {
                    break;
                }
                $raw = substr($chunks[$cIdx], $pos, $canChars * $bpc);
                $pos += $canChars * $bpc;
                $remChars -= $canChars;
                $str .= $isUtf16 ? (string) @mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : (string) @mb_convert_encoding($raw, 'UTF-8', $codepage);
            }

            $skip = $richRuns * 4 + $extBytes;
            if ($skip > 0) {
                $readBytes($skip);
            }

            $strings[] = $str;
        }

        return $strings;
    }

    private function decodeRk(int $rk): float
    {
        $isInt = ($rk & 0x02) !== 0;
        $div100 = ($rk & 0x01) !== 0;
        if ($isInt) {
            // Arithmetic shift right by 2 bits preserving sign on 32-bit value.
            $signed = $rk & 0x80000000 ? ($rk | ~0xFFFFFFFF) : $rk;
            $val = (float) ($signed >> 2);
        } else {
            $hi = $rk & 0xFFFFFFFC;
            $val = unpack('d', "\x00\x00\x00\x00" . pack('V', $hi))[1];
        }

        return $div100 ? $val / 100.0 : $val;
    }

    private function formatNumber(float $num): string
    {
        if (abs($num - round($num)) < 1e-9 && abs($num) < 1e15) {
            return (string) (int) round($num);
        }

        return rtrim(rtrim(sprintf('%.6F', $num), '0'), '.');
    }

    private function colLetter(int $index): string
    {
        $letter = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $n = intdiv($n - 1, 26);
        }

        return $letter;
    }
}
