<?php

namespace Tests\Unit;

use App\Domain\Signals\Ingestion\DocumentExtractor;
use Tests\Support\OfficeFixtures;
use Tests\TestCase;

class DocumentExtractorFormatsTest extends TestCase
{
    public function test_extracts_csv_and_tsv_with_headers_and_row_references(): void
    {
        $extractor = new DocumentExtractor();

        $csv = "\xEF\xBB\xBFCompany,Need,City\nAcme Corp,\"ERP, Payroll\",Pune\nBeta Ltd,LMS,Mumbai\n";
        $res = $extractor->extract($csv, 'csv');
        $this->assertFalse($res['truncated']);
        $this->assertCount(2, $res['segments']);
        $this->assertSame('Row 2', $res['segments'][0]['ref']);
        $this->assertStringContainsString('Company: Acme Corp', $res['segments'][0]['text']);
        $this->assertStringContainsString('Need: ERP, Payroll', $res['segments'][0]['text']);

        $tsv = "Org\tBudget\nDelta Schools\t50L\n";
        $tsvRes = $extractor->extract($tsv, 'tsv');
        $this->assertCount(1, $tsvRes['segments']);
        $this->assertSame('Row 2', $tsvRes['segments'][0]['ref']);
        $this->assertSame('Org: Delta Schools | Budget: 50L', $tsvRes['segments'][0]['text']);
    }

    public function test_extracts_pptx_slides_and_speaker_notes(): void
    {
        $pptx = OfficeFixtures::zip([
            'ppt/slides/slide1.xml' => '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>Q4 Expansion Plan</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>',
            'ppt/notesSlides/notesSlide1.xml' => '<p:notes xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>Hiring 150 teachers in Jaipur</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:notes>',
            'ppt/slides/slide2.xml' => '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>Budget Approved</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>',
        ]);

        $res = (new DocumentExtractor())->extract($pptx, 'pptx');
        $this->assertCount(2, $res['segments']);
        $this->assertSame('Slide 1', $res['segments'][0]['ref']);
        $this->assertStringContainsString('Q4 Expansion Plan', $res['segments'][0]['text']);
        $this->assertStringContainsString('Hiring 150 teachers in Jaipur', $res['segments'][0]['text']);
        $this->assertSame('Slide 2', $res['segments'][1]['ref']);
        $this->assertSame('Budget Approved', $res['segments'][1]['text']);
    }

    public function test_extracts_opendocument_odt_ods_and_odp(): void
    {
        $extractor = new DocumentExtractor();

        $odt = OfficeFixtures::zip([
            'content.xml' => '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:text><text:h>Tender Notice</text:h><text:p>State board seeks digital platform.</text:p></office:text></office:body></office:document-content>',
        ]);
        $odtRes = $extractor->extract($odt, 'odt');
        $this->assertStringContainsString('Tender Notice', $odtRes['segments'][0]['text']);
        $this->assertStringContainsString('State board seeks digital platform.', $odtRes['segments'][0]['text']);

        $ods = OfficeFixtures::zip([
            'content.xml' => '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:spreadsheet><table:table table:name="Pipeline"><table:table-row><table:table-cell><text:p>Gamma</text:p></table:table-cell><table:table-cell><text:p>RFP Open</text:p></table:table-cell></table:table-row></table:table></office:spreadsheet></office:body></office:document-content>',
        ]);
        $odsRes = $extractor->extract($ods, 'ods');
        $this->assertSame('Pipeline row 1', $odsRes['segments'][0]['ref']);
        $this->assertSame('Gamma | RFP Open', $odsRes['segments'][0]['text']);

        $odp = OfficeFixtures::zip([
            'content.xml' => '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><office:body><office:presentation><draw:page draw:name="page1"><draw:frame><draw:text-box><text:p>Annual Summit 2027</text:p></draw:text-box></draw:frame></draw:page></office:presentation></office:body></office:document-content>',
        ]);
        $odpRes = $extractor->extract($odp, 'odp');
        $this->assertSame('Slide 1', $odpRes['segments'][0]['ref']);
        $this->assertSame('Annual Summit 2027', $odpRes['segments'][0]['text']);
    }

    public function test_extracts_html_xml_json_markdown_yaml_log_rtf_and_eml(): void
    {
        $extractor = new DocumentExtractor();

        $html = '<html><head><title>Tender</title></head><body><script>bad()</script><p>New campus opening in Surat.</p></body></html>';
        $htmlRes = $extractor->extract($html, 'html');
        $this->assertStringContainsString('New campus opening in Surat.', $htmlRes['segments'][0]['text']);
        $this->assertStringNotContainsString('bad()', $htmlRes['segments'][0]['text']);

        $xml = '<?xml version="1.0"?><tender><title>Smart Classroom Bid</title><region>Gujarat</region></tender>';
        $xmlRes = $extractor->extract($xml, 'xml');
        $this->assertStringContainsString('title: Smart Classroom Bid', $xmlRes['segments'][0]['text']);
        $this->assertStringContainsString('region: Gujarat', $xmlRes['segments'][0]['text']);

        $json = '{"company":"Zenith Edu","signal":"Expanding 12 branches"}';
        $jsonRes = $extractor->extract($json, 'json');
        $this->assertStringContainsString('Zenith Edu', $jsonRes['segments'][0]['text']);

        $mdRes = $extractor->extract("# Expansion\nOpening 5 centers.", 'md');
        $this->assertStringContainsString('Opening 5 centers.', $mdRes['segments'][0]['text']);

        $yamlRes = $extractor->extract("account: Apex\nstatus: hiring", 'yaml');
        $this->assertStringContainsString('account: Apex', $yamlRes['segments'][0]['text']);

        $logRes = $extractor->extract('[INFO] Partner inquiry from Pune', 'log');
        $this->assertStringContainsString('Partner inquiry from Pune', $logRes['segments'][0]['text']);

        $rtf = '{\rtf1\ansi{\fonttbl{\f0 Arial;}}\pard Acme is upgrading \b CRM\b0 \tab soon.\par Next line.}';
        $rtfRes = $extractor->extract($rtf, 'rtf');
        $this->assertStringContainsString('Acme is upgrading', $rtfRes['segments'][0]['text']);
        $this->assertStringContainsString('Next line.', $rtfRes['segments'][0]['text']);
        $this->assertStringNotContainsString('Arial', $rtfRes['segments'][0]['text']);

        $eml = "From: buyer@acme.example\r\nSubject: RFP for Capability Suite\r\nContent-Type: text/plain\r\n\r\nPlease send proposal by Friday.";
        $emlRes = $extractor->extract($eml, 'eml');
        $this->assertStringContainsString('Subject: RFP for Capability Suite', $emlRes['segments'][0]['text']);
        $this->assertStringContainsString('Please send proposal by Friday.', $emlRes['segments'][0]['text']);
    }

    public function test_extracts_legacy_xls_binary_ole2_biff8_and_xml_and_html_variants(): void
    {
        $extractor = new DocumentExtractor();

        // 1. Minimal valid OLE2 + BIFF8 Workbook stream with BOF, BOUNDSHEET, SST, LABELSST, NUMBER, EOF.
        $biffRec = static fn (int $op, string $payload): string => pack('vv', $op, strlen($payload)) . $payload;
        $sheetBof = $biffRec(0x0809, pack('vvvv', 0x0600, 0x0010, 0, 0) . str_repeat("\x00", 8));
        $sheetCells = $biffRec(0x00FD, pack('vvvV', 0, 0, 0, 0)) // A1 = SST[0]
            . $biffRec(0x0203, pack('vvv', 0, 1, 0) . pack('d', 42.5)) // B1 = 42.5
            . $biffRec(0x000A, '');
        $sstStr = 'Acme Corp';
        $sstPayload = pack('VV', 1, 1) . pack('vC', strlen($sstStr), 0) . $sstStr;
        $sheetName = 'Leads';
        $globalsHeader = $biffRec(0x0809, pack('vvvv', 0x0600, 0x0005, 0, 0) . str_repeat("\x00", 8));
        $sstRec = $biffRec(0x00FC, $sstPayload);
        $eofRec = $biffRec(0x000A, '');
        $boundPosPlaceholder = strlen($globalsHeader);
        $boundLen = 4 + 12 + 2 + strlen($sheetName); // record header(4) + offset/flags/len/uc + name
        $sheetOffset = $boundPosPlaceholder + $boundLen + strlen($sstRec) + strlen($eofRec);
        $boundRec = $biffRec(0x0085, pack('VvCC', $sheetOffset, 0, strlen($sheetName), 0) . $sheetName);
        $workbookStream = $globalsHeader . $boundRec . $sstRec . $eofRec . $sheetBof . $sheetCells;

        // Build OLE2 container (512-byte sectors): Sector 0 = FAT, Sector 1 = Directory, Sector 2+ = Workbook (>4096 bytes)
        $paddedStream = str_pad($workbookStream, 4608, "\x00");
        $streamSectors = intdiv(strlen($paddedStream), 512); // 9 sectors (2..10)

        $makeDirEntry = static function (string $name, int $type, int $startSid, int $size): string {
            $utf16 = mb_convert_encoding($name . "\x00", 'UTF-16LE', 'UTF-8');
            $entry = str_pad($utf16, 64, "\x00");
            $entry .= pack('v', strlen($utf16)); // nameLen
            $entry .= chr($type) . chr(1); // type + red/black
            $entry .= pack('VVV', 0xFFFFFFFF, 0xFFFFFFFF, $type === 5 ? 1 : 0xFFFFFFFF); // left, right, child
            $entry .= str_repeat("\x00", 16); // CLSID
            $entry .= pack('VVV', 0, 0, 0) . pack('VV', 0, 0); // state, ctime, mtime
            $entry .= pack('VV', $startSid, $size) . pack('V', 0);

            return str_pad($entry, 128, "\x00");
        };
        $dirSector = str_pad(
            $makeDirEntry('Root Entry', 5, 0xFFFFFFFE, 0)
            . $makeDirEntry('Workbook', 2, 2, strlen($workbookStream)),
            512,
            "\x00",
        );

        $fatEntries = [
            0 => 0xFFFFFFFD, // FATSECT
            1 => 0xFFFFFFFE, // Dir end
        ];
        for ($s = 0; $s < $streamSectors; $s++) {
            $fatEntries[2 + $s] = ($s === $streamSectors - 1) ? 0xFFFFFFFE : (2 + $s + 1);
        }
        $fatSector = '';
        for ($i = 0; $i < 128; $i++) {
            $fatSector .= pack('V', $fatEntries[$i] ?? 0xFFFFFFFF);
        }

        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"
            . str_repeat("\x00", 16)
            . pack('vvvvvv', 0x003E, 0x0003, 0xFFFE, 9, 6, 0)
            . str_repeat("\x00", 4)
            . pack('VV', 0, 1) // numDirSectors=0, numFatSectors=1 (0x28..0x2F)
            . pack('VVVVVV', 1, 0, 4096, 0xFFFFFFFE, 0, 0xFFFFFFFE) // 0x30..0x47
            . pack('V', 0) // numDifatSectors=0 (0x48..0x4B)
            . pack('V', 0); // difat[0]=0 (0x4C..0x4F)
        for ($i = 1; $i < 109; $i++) {
            $header .= pack('V', 0xFFFFFFFF);
        }
        $this->assertSame(512, strlen($header));
        $ole2 = $header . $fatSector . $dirSector . $paddedStream;

        $biffRes = $extractor->extract($ole2, 'xls');
        $this->assertSame('Leads row 1', $biffRes['segments'][0]['ref']);
        $this->assertSame('A1: Acme Corp | B1: 42.5', $biffRes['segments'][0]['text']);

        // 2. SpreadsheetML 2003 XML .xls
        $xmlXls = '<?xml version="1.0"?><Workbook xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Deals"><Row><Cell><Data>Beta</Data></Cell><Cell><Data>9000</Data></Cell></Row></Worksheet></Workbook>';
        $xmlRes = $extractor->extract($xmlXls, 'xls');
        $this->assertSame('Deals row 1', $xmlRes['segments'][0]['ref']);
        $this->assertSame('Beta | 9000', $xmlRes['segments'][0]['text']);

        // 3. HTML table saved as .xls
        $htmlXls = '<html><body><table><tr><th>Org</th><th>Signal</th></tr><tr><td>Delta</td><td>Expansion</td></tr></table></body></html>';
        $htmlRes = $extractor->extract($htmlXls, 'xls');
        $this->assertStringContainsString('Delta', $htmlRes['segments'][0]['text']);
        $this->assertStringContainsString('Expansion', $htmlRes['segments'][0]['text']);
    }

    public function test_rejects_invalid_json_xml_rtf_and_corrupt_xls_cleanly(): void
    {
        $extractor = new DocumentExtractor();

        foreach (['json' => '{broken', 'xml' => '<broken', 'rtf' => 'plain not rtf'] as $ext => $bad) {
            try {
                $extractor->extract($bad, $ext);
                $this->fail("Expected {$ext} to throw RuntimeException.");
            } catch (\RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('.xlsx');
        $extractor->extract('not really excel', 'xls');
    }
}
