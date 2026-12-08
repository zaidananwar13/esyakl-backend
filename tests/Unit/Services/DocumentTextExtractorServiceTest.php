<?php

namespace Tests\Unit\Services;

use App\Services\DocumentTextExtractorService;
use Exception;
use InvalidArgumentException;
use Tests\TestCase;
use ZipArchive;

class DocumentTextExtractorServiceTest extends TestCase
{
    protected DocumentTextExtractorService $service;

    /** @var array<int, string> */
    protected array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new DocumentTextExtractorService();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

    protected function makeTempPath(string $prefix = 'doc_test_'): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        $this->tempFiles[] = $path;

        return $path;
    }

    public function test_extracts_docx_paragraphs_preserving_arabic()
    {
        $path = $this->makeTempPath('docx_');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body>'
            . '<w:p><w:r><w:t>بسم الله</w:t><w:t> الرحمن</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>الحمد لله</w:t></w:r></w:p>'
            . '</w:body></w:document>');
        $zip->close();

        $paragraphs = $this->service->extractParagraphs($path, 'docx');

        $this->assertCount(2, $paragraphs);
        $this->assertEquals('بسم الله الرحمن', $paragraphs[0]);
        $this->assertEquals('الحمد لله', $paragraphs[1]);
    }

    public function test_extracts_pptx_slides_sorted_numerically()
    {
        $path = $this->makeTempPath('pptx_');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('ppt/slides/slide10.xml', '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>Slide 10</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>');
        $zip->addFromString('ppt/slides/slide2.xml', '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>Slide 2</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>');
        $zip->addFromString('ppt/slides/slide1.xml', '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>Slide 1</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>');
        $zip->close();

        $paragraphs = $this->service->extractParagraphs($path, 'pptx');

        $this->assertEquals(['Slide 1', 'Slide 2', 'Slide 10'], $paragraphs);
    }

    public function test_extracts_xlsx_shared_strings_and_inline_values()
    {
        $path = $this->makeTempPath('xlsx_');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>كتاب</t></si><si><t>قلم</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
            . '<row r="2"><c r="A2" t="inlineStr"><is><t>مسجد</t></is></c><c r="B2"><v>42</v></c></row>'
            . '</sheetData></worksheet>');
        $zip->close();

        $paragraphs = $this->service->extractParagraphs($path, 'xlsx');

        $this->assertEquals(['كتاب قلم', 'مسجد 42'], $paragraphs);
    }

    public function test_extracts_txt_with_bom_and_crlf_normalization()
    {
        $path = $this->makeTempPath('txt_');
        file_put_contents($path, "\xEF\xBB\xBFمرحبا\r\nأهلا وسهلا\r\n");

        $paragraphs = $this->service->extractParagraphs($path, 'txt');

        $this->assertEquals(['مرحبا', 'أهلا وسهلا'], $paragraphs);
    }

    public function test_extracts_flatedecode_and_hex_utf16be_pdf()
    {
        $path = $this->makeTempPath('pdf_');

        $streamBody = "BT\n/F1 12 Tf\n(Salamun ) Tj\n[(Alaykum) -200 (Warahmatullah)] TJ\nT*\n<FEFF06270644063906310628064A0629> Tj\nET";
        $compressed = gzcompress($streamBody);

        $pdf = "%PDF-1.4\n"
            . "1 0 obj\n<< /Length " . strlen($compressed) . " /Filter /FlateDecode >>\n"
            . "stream\n" . $compressed . "\nendstream\nendobj\n"
            . "%%EOF";

        file_put_contents($path, $pdf);

        $paragraphs = $this->service->extractParagraphs($path, 'pdf');

        $this->assertCount(2, $paragraphs);
        $this->assertEquals('Salamun Alaykum Warahmatullah', $paragraphs[0]);
        $this->assertEquals('العربية', $paragraphs[1]);
    }

    public function test_rejects_scanned_image_only_pdf()
    {
        $path = $this->makeTempPath('pdf_scan_');
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /XObject /Subtype /Image /Width 100 /Height 100 >>\nstream\n\x00\x01\x02\nendstream\nendobj\n%%EOF";
        file_put_contents($path, $pdf);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('PDF tidak mengandung teks yang dapat diekstrak');

        $this->service->extractParagraphs($path, 'pdf');
    }

    public function test_rejects_xxe_doctype_and_entity_in_ooxml()
    {
        $path = $this->makeTempPath('xxe_');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?>'
            . '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:body><w:p><w:r><w:t>&xxe;</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('tidak diizinkan');

        $this->service->extractParagraphs($path, 'docx');
    }

    public function test_rejects_zip_bomb_with_excessive_entries()
    {
        $path = $this->makeTempPath('zipbomb_');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        for ($i = 0; $i < 505; $i++) {
            $zip->addFromString("dummy_{$i}.txt", 'x');
        }
        $zip->close();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('batas jumlah entri');

        $this->service->extractParagraphs($path, 'docx');
    }

    public function test_rejects_unsupported_extension()
    {
        $path = $this->makeTempPath('bad_');
        file_put_contents($path, 'test');

        $this->expectException(InvalidArgumentException::class);
        $this->service->extractParagraphs($path, 'exe');
    }

    public function test_builds_export_files_for_txt_docx_and_pdf()
    {
        $arabicText = "بِسْمِ اللَّهِ الرَّحْمَنِ الرَّحِيمِ\nالْحَمْدُ لِلَّهِ رَبِّ الْعَالَمِينَ";

        $txt = $this->service->buildExportFile($arabicText, 'txt', "../unsafe\r\nfile");
        $this->assertEquals('text/plain; charset=utf-8', $txt['mime']);
        $this->assertEquals('unsafe-file.txt', $txt['filename']);
        $this->assertStringContainsString('بِسْمِ اللَّهِ', $txt['content']);

        $docx = $this->service->buildExportFile($arabicText, 'docx', 'my-doc');
        $this->assertEquals('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $docx['mime']);
        $this->assertEquals('my-doc.docx', $docx['filename']);
        $this->assertStringStartsWith('PK', $docx['content']);

        // Verify generated .docx can be parsed back cleanly
        $tmpDocx = $this->makeTempPath('exp_docx_');
        file_put_contents($tmpDocx, $docx['content']);
        $extracted = $this->service->extractParagraphs($tmpDocx, 'docx');
        $this->assertCount(2, $extracted);
        $this->assertEquals('بِسْمِ اللَّهِ الرَّحْمَنِ الرَّحِيمِ', $extracted[0]);

        $pdf = $this->service->buildExportFile($arabicText, 'pdf', 'my-doc');
        $this->assertEquals('application/pdf', $pdf['mime']);
        $this->assertEquals('my-doc.pdf', $pdf['filename']);
        $this->assertStringStartsWith('%PDF-', $pdf['content']);
    }

    public function test_docx_export_has_valid_ooxml_zip_and_xml_structure()
    {
        $arabicWithControl = "بِسْمِ\x00 اللَّهِ\x07\nالْحَمْدُ لِلَّهِ";
        $docx = $this->service->buildExportFile($arabicWithControl, 'docx', 'valid-check');

        $tmpDocx = $this->makeTempPath('struct_docx_');
        file_put_contents($tmpDocx, $docx['content']);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmpDocx) === true);

        try {
            $requiredEntries = ['[Content_Types].xml', '_rels/.rels', 'word/document.xml'];
            foreach ($requiredEntries as $entry) {
                $this->assertNotFalse($zip->locateName($entry), "Missing {$entry} in generated DOCX");
                $xml = $zip->getFromName($entry);
                $this->assertIsString($xml);
                $dom = $this->service->loadXmlSecurely($xml);
                $this->assertNotNull($dom->documentElement);
            }

            $docXml = $zip->getFromName('word/document.xml');
            $this->assertStringContainsString('<w:bidi/>', $docXml);
            $this->assertStringContainsString('<w:rtl/>', $docXml);
            $this->assertStringContainsString('بِسْمِ اللَّهِ', $docXml);
        } finally {
            $zip->close();
        }
    }

    public function test_extracts_xlsx_rich_inline_strings_ignores_empty_shared_ref_and_sorts_sheets()
    {
        $path = $this->makeTempPath('xlsx_edge_');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Pertama</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet2.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="inlineStr"><is><r><t>كِتَابُ </t></r><r><t>النَّحْوِ</t></r></is></c><c r="B1" t="s"><v/></c></row>'
            . '</sheetData></worksheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c></row>'
            . '</sheetData></worksheet>');
        $zip->close();

        $paragraphs = $this->service->extractParagraphs($path, 'xlsx');

        $this->assertEquals(['Pertama', 'كِتَابُ النَّحْوِ'], $paragraphs);
    }

    public function test_pdf_handles_tagged_dictionary_tokens_and_skips_image_or_font_binary_streams()
    {
        // Regression test: '>>' inside BT...ET and binary image stream containing 'BT...ET' bytes
        $taggedStream = gzcompress("BT\n/Span << /MCID 0 >> BDC\n(Tagged Arabic) Tj\nEMC\nET");
        $fakeFontBinary = gzcompress("binary\x00BT\x00] > )\x00ET\x00fontdata");

        $path = $this->makeTempPath('pdf_tagged_');
        $pdf = "%PDF-1.4\n"
            . "1 0 obj\n<< /Filter /FlateDecode /Length1 " . strlen($fakeFontBinary) . " /Length " . strlen($fakeFontBinary) . " >>\n"
            . "stream\n{$fakeFontBinary}\nendstream\nendobj\n"
            . "2 0 obj\n<< /Filter /FlateDecode /Length " . strlen($taggedStream) . " >>\n"
            . "stream\n{$taggedStream}\nendstream\nendobj\n"
            . "%%EOF";
        file_put_contents($path, $pdf);

        $paragraphs = $this->service->extractParagraphs($path, 'pdf');
        $this->assertEquals(['Tagged Arabic'], $paragraphs);

        // Image-only PDF whose raw bytes happen to contain 'BT ... ET' must still be rejected
        $imgPath = $this->makeTempPath('pdf_img_bt_');
        $imgPdf = "%PDF-1.4\n1 0 obj\n<< /Type /XObject /Subtype /Image /Width 50 /Height 50 >>\nstream\nBT (fake) Tj ET\nendstream\nendobj\n%%EOF";
        file_put_contents($imgPath, $imgPdf);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('PDF tidak mengandung teks yang dapat diekstrak');
        $this->service->extractParagraphs($imgPath, 'pdf');
    }

    public function test_rejects_spoofed_magic_bytes_for_ooxml_pdf_and_txt()
    {
        // 1. PHP script renamed to .docx (even if ZIP appended later as polyglot)
        $phpPolyglotDocx = $this->makeTempPath('fake_docx_');
        $zipTmp = $this->makeTempPath('zip_tail_');
        $zip = new ZipArchive();
        $zip->open($zipTmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Test</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        file_put_contents($phpPolyglotDocx, "<?php system(\$_GET['cmd']); ?>\n" . file_get_contents($zipTmp));

        try {
            $this->service->extractParagraphs($phpPolyglotDocx, 'docx');
            $this->fail('Expected InvalidArgumentException for PHP polyglot renamed to .docx');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('tidak valid', $e->getMessage());
        }

        // 2. EXE header renamed to .pptx and .xlsx
        $exePath = $this->makeTempPath('fake_exe_');
        file_put_contents($exePath, "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xFF\xFF");

        foreach (['pptx', 'xlsx'] as $ext) {
            try {
                $this->service->extractParagraphs($exePath, $ext);
                $this->fail("Expected InvalidArgumentException for EXE renamed to .{$ext}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('tidak valid', $e->getMessage());
            }
        }

        // 3. PHP script containing '%PDF-' comment later in file renamed to .pdf
        $fakePdfPath = $this->makeTempPath('fake_pdf_');
        file_put_contents($fakePdfPath, "<?php /* %PDF-1.4 */\nBT (Injected) Tj ET\n?>");

        try {
            $this->service->extractParagraphs($fakePdfPath, 'pdf');
            $this->fail('Expected InvalidArgumentException for PHP script renamed to .pdf');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('PDF tidak valid', $e->getMessage());
        }

        // 4. Binary control bytes (without NUL) and PHP script renamed to .txt
        $ctrlTxtPath = $this->makeTempPath('ctrl_txt_');
        file_put_contents($ctrlTxtPath, "Hello\x07\x1BWorld");

        try {
            $this->service->extractParagraphs($ctrlTxtPath, 'txt');
            $this->fail('Expected InvalidArgumentException for binary control bytes in .txt');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('biner', $e->getMessage());
        }

        $phpTxtPath = $this->makeTempPath('php_txt_');
        file_put_contents($phpTxtPath, "<?php echo 'pwn'; ?>");

        $this->expectException(InvalidArgumentException::class);
        $this->service->extractParagraphs($phpTxtPath, 'txt');
    }

    public function test_rejects_oversized_docx_entry_and_pdf_flatedecode_bomb()
    {
        // 1. Oversized DOCX XML entry (> 10 MB uncompressed, tiny compressed size)
        $docxBomb = $this->makeTempPath('docx_bomb_');
        $zip = new ZipArchive();
        $zip->open($docxBomb, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $hugeBody = str_repeat(' ', 11 * 1024 * 1024);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>' . $hugeBody . '</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        try {
            $this->service->extractParagraphs($docxBomb, 'docx');
            $this->fail('Expected Exception for oversized DOCX XML entry');
        } catch (Exception $e) {
            $this->assertStringContainsString('batas ukuran', $e->getMessage());
        }

        // 2. Bounded PDF FlateDecode decompression bomb (> 10 MB and > 20 MB uncompressed)
        $pdfBomb11Mb = $this->makeTempPath('pdf_bomb_11_');
        $compressedBomb11Mb = gzcompress(str_repeat('A', 11 * 1024 * 1024));
        file_put_contents($pdfBomb11Mb, "%PDF-1.4\n1 0 obj\n<< /Length " . strlen($compressedBomb11Mb) . " /Filter /FlateDecode >>\nstream\n{$compressedBomb11Mb}\nendstream\nendobj\n%%EOF");

        try {
            $this->service->extractParagraphs($pdfBomb11Mb, 'pdf');
            $this->fail('Expected Exception for 11 MB PDF FlateDecode bomb');
        } catch (Exception $e) {
            $this->assertStringContainsString('melebihi batas', $e->getMessage());
        }

        $pdfBomb25Mb = $this->makeTempPath('pdf_bomb_25_');
        $compressedBomb25Mb = gzcompress(str_repeat('B', 25 * 1024 * 1024));
        file_put_contents($pdfBomb25Mb, "%PDF-1.4\n1 0 obj\n<< /Length " . strlen($compressedBomb25Mb) . " /Filter /FlateDecode >>\nstream\n{$compressedBomb25Mb}\nendstream\nendobj\n%%EOF");

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('melebihi batas');
        $this->service->extractParagraphs($pdfBomb25Mb, 'pdf');
    }

    public function test_pdf_export_escapes_html_injection_and_disables_remote_php_and_js_in_dompdf()
    {
        $payload = "<script>alert('xss')</script><img src=\"http://127.0.0.1:9999/ssrf\"><link rel=\"stylesheet\" href=\"http://evil.test/s.css\"><?php system('whoami'); ?> & كِتَابٌ";

        $capturedHtml = null;
        $capturedOptions = null;

        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('setOption')
            ->once()
            ->withArgs(function (array $options) use (&$capturedOptions) {
                $capturedOptions = $options;
                return $options['isRemoteEnabled'] === false
                    && $options['isPhpEnabled'] === false
                    && $options['isJavascriptEnabled'] === false;
            })
            ->andReturnSelf();

        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadHTML')
            ->once()
            ->withArgs(function (string $html) use (&$capturedHtml) {
                $capturedHtml = $html;
                return true;
            })
            ->andReturnSelf();

        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('setPaper')
            ->once()
            ->with('a4', 'portrait')
            ->andReturnSelf();

        \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('output')
            ->once()
            ->andReturn('%PDF-1.4 mock');

        $exported = $this->service->buildExportFile($payload, 'pdf', "evil\r\nname");

        $this->assertEquals('evil-name.pdf', $exported['filename']);
        $this->assertEquals(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false], $capturedOptions);
        $this->assertNotNull($capturedHtml);
        $this->assertStringNotContainsString('<script>', $capturedHtml);
        $this->assertStringNotContainsString('<img ', $capturedHtml);
        $this->assertStringNotContainsString('<link ', $capturedHtml);
        $this->assertStringNotContainsString('<?php', $capturedHtml);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;xss&#039;)&lt;/script&gt;', $capturedHtml);
        $this->assertStringContainsString('&lt;img src=&quot;http://127.0.0.1:9999/ssrf&quot;&gt;', $capturedHtml);
    }

    public function test_docx_export_escapes_xml_entities_and_strips_control_bytes_with_invalid_utf8()
    {
        $payload = "Test <tag> & \"quotes\" 'single'\x01\x0B\x1F\xFF\xFE";
        $docx = $this->service->buildExportFile($payload, 'docx', '../bad"name');

        $this->assertEquals('bad-name.docx', $docx['filename']);
        $tmpDocx = $this->makeTempPath('xml_esc_');
        file_put_contents($tmpDocx, $docx['content']);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmpDocx) === true);
        $docXml = $zip->getFromName('word/document.xml');
        $zip->close();

        $dom = $this->service->loadXmlSecurely($docXml);
        $this->assertNotNull($dom->documentElement);
        $this->assertStringContainsString('&lt;tag&gt; &amp; &quot;quotes&quot;', $docXml);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $docXml);
    }
}
