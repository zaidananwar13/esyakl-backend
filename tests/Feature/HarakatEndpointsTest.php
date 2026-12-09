<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;
use ZipArchive;

class HarakatEndpointsTest extends TestCase
{
    /** @var array<int, string> */
    protected array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('harakat');
        RateLimiter::clear('harakat-document');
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

    protected function createTempFile(string $contents, string $suffix = '.tmp'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ep_') . $suffix;
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    public function test_translate_endpoint_validates_and_translates_successfully()
    {
        Config::set('services.freellmapi.api_key', '');
        Config::set('services.groq.api_key', 'test-groq-key');
        Config::set('services.gemini.api_key', '');
        Config::set('services.openai.api_key', '');

        Http::fake([
            'https://api.groq.com/*' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'translated_text' => 'الْكِتَابُ جَدِيدٌ',
                                'transliteration' => 'Al-kitabu jadidun',
                            ])
                        ]
                    ]
                ]
            ], 200),
        ]);

        // 422 on invalid input
        $this->postJson('/api/harakat/translate', [
            'text' => '',
            'source_lang' => 'id',
            'target_lang' => 'ar',
        ])->assertStatus(422);

        // 422 on identical language aliases
        $this->postJson('/harakat/translate', [
            'text' => 'Halo dunia',
            'source_lang' => 'Indonesia',
            'target_lang' => 'Indonesian',
        ])->assertStatus(422);

        // 422 on unsupported language
        $this->postJson('/harakat/translate', [
            'text' => 'Halo dunia',
            'source_lang' => 'Indonesian',
            'target_lang' => 'French',
        ])->assertStatus(422);

        // 422 on >5000 chars
        $this->postJson('/harakat/translate', [
            'text' => str_repeat('a', 5001),
            'source_lang' => 'English',
            'target_lang' => 'Arabic',
        ])->assertStatus(422);

        // 200 on valid translation
        $response = $this->postJson('/api/harakat/translate', [
            'text' => 'Buku itu baru',
            'source_lang' => 'Indonesia',
            'target_lang' => 'Arab',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'code' => 200,
                'status' => 200,
                'translated_text' => 'الْكِتَابُ جَدِيدٌ',
                'transliteration' => 'Al-kitabu jadidun',
                'source_lang' => 'Indonesian',
                'target_lang' => 'Arabic',
            ]);

        // Also accessible without /api prefix
        $this->postJson('/harakat/translate', [
            'text' => 'Buku itu baru',
            'source_lang' => 'id',
            'target_lang' => 'ar',
        ])->assertStatus(200);
    }

    public function test_translate_endpoint_sanitizes_provider_failures()
    {
        Config::set('services.freellmapi.api_key', '');
        Config::set('services.groq.api_key', 'test-groq-key');
        Config::set('services.gemini.api_key', 'test-gemini-key');
        Config::set('services.openai.api_key', '');

        Http::fake([
            'https://api.groq.com/*' => Http::response([
                'error' => ['message' => 'Groq HTTP 401 invalid API key sk-test-123']
            ], 401),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'Gemini quota exceeded for key AIzaSySecret']
            ], 429),
        ]);

        $response = $this->postJson('/api/harakat/translate', [
            'text' => 'Selamat malam',
            'source_lang' => 'Indonesian',
            'target_lang' => 'English',
        ]);

        $response->assertStatus(500);
        $message = (string) $response->json('message');
        $this->assertDoesNotMatchRegularExpression('/groq|gemini|openai|401|429|sk-test|AIza/i', $message);
    }

    public function test_document_endpoint_processes_docx_pptx_xlsx_txt_and_flatedecode_pdf()
    {
        Config::set('services.freellmapi.api_key', '');
        Config::set('services.groq.api_key', 'test-groq-key');
        Config::set('services.gemini.api_key', '');
        Config::set('services.openai.api_key', '');

        Http::fake([
            'https://api.groq.com/*' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'text' => 'بِسْمِ اللَّهِ الرَّحْمَنِ الرَّحِيمِ',
                                'aroef' => [
                                    [
                                        'arab' => 'بِسْمِ',
                                        'jenis' => 'Isim',
                                        'hukum' => 'Majrur',
                                        'tanda' => 'Kasrah',
                                        'posisi' => 'Isim Majrur',
                                        'penjelasan' => 'Diawali huruf jar ba',
                                        'arti' => 'Dengan nama',
                                    ]
                                ]
                            ])
                        ]
                    ]
                ]
            ], 200),
        ]);

        // 1. Multi-paragraph .txt exceeding 1000 chars total to verify chunked vocalization
        $para1 = str_repeat('بسم الله ', 70); // ~630 chars
        $para2 = str_repeat('الحمد لله ', 70); // ~700 chars
        $txtPath = $this->createTempFile($para1 . "\n\n" . $para2, '.txt');
        $txtUpload = new UploadedFile($txtPath, 'multi-paragraph.txt', 'text/plain', null, true);

        $txtRes = $this->post('/api/harakat/document', ['file' => $txtUpload, 'lang' => 'Indonesian']);
        $txtRes->assertStatus(200)
            ->assertJson([
                'code' => 200,
                'status' => 200,
                'filename' => 'multi-paragraph.txt',
                'extension' => 'txt',
            ]);
        $this->assertNotEmpty($txtRes->json('vocalized_text'));
        $this->assertIsArray($txtRes->json('paragraphs'));
        $this->assertEquals('Isim Majrur', $txtRes->json('aroef.0.posisi'));

        // 2. Real .docx
        $docxPath = $this->createTempFile('', '.docx');
        $zip = new ZipArchive();
        $zip->open($docxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>بسم الله</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $docxUpload = new UploadedFile($docxPath, 'kitab.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
        $this->post('/api/harakat/document', ['file' => $docxUpload])->assertStatus(200)->assertJson(['extension' => 'docx']);

        // 3. Real .pptx
        $pptxPath = $this->createTempFile('', '.pptx');
        $zipPptx = new ZipArchive();
        $zipPptx->open($pptxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zipPptx->addFromString('ppt/slides/slide1.xml', '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p><a:r><a:t>بسم الله</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>');
        $zipPptx->close();
        $pptxUpload = new UploadedFile($pptxPath, 'slides.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', null, true);
        $this->post('/harakat/document', ['file' => $pptxUpload])->assertStatus(200)->assertJson(['extension' => 'pptx']);

        // 4. Real .xlsx
        $xlsxPath = $this->createTempFile('', '.xlsx');
        $zipXlsx = new ZipArchive();
        $zipXlsx->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zipXlsx->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>بسم الله</t></si></sst>');
        $zipXlsx->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>');
        $zipXlsx->close();
        $xlsxUpload = new UploadedFile($xlsxPath, 'sheet.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
        $this->post('/api/harakat/document', ['file' => $xlsxUpload])->assertStatus(200)->assertJson(['extension' => 'xlsx']);

        // 5. Real FlateDecode .pdf
        $compressed = gzcompress("BT\n/F1 12 Tf\n(Bismillah) Tj\nET");
        $pdfBytes = "%PDF-1.4\n1 0 obj\n<< /Length " . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n{$compressed}\nendstream\nendobj\n%%EOF";
        $pdfPath = $this->createTempFile($pdfBytes, '.pdf');
        $pdfUpload = new UploadedFile($pdfPath, 'doc.pdf', 'application/pdf', null, true);
        $this->post('/api/harakat/document', ['file' => $pdfUpload])->assertStatus(200)->assertJson(['extension' => 'pdf']);
    }

    public function test_document_endpoint_rejects_xxe_payload_with_422()
    {
        $xxePath = $this->createTempFile('', '.docx');
        $zip = new ZipArchive();
        $zip->open($xxePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>&xxe;</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        $upload = new UploadedFile($xxePath, 'xxe.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);

        $this->post('/api/harakat/document', ['file' => $upload])
            ->assertStatus(422);
    }

    public function test_document_export_endpoint_returns_txt_docx_and_pdf_downloads()
    {
        $sampleArabic = "بِسْمِ اللَّهِ الرَّحْمَنِ الرَّحِيمِ";

        $txtRes = $this->post('/api/harakat/document/export', [
            'text' => $sampleArabic,
            'format' => 'txt',
            'filename' => 'hasil-harakat',
        ]);
        $txtRes->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'attachment; filename="hasil-harakat.txt"');
        $this->assertStringContainsString($sampleArabic, $txtRes->getContent());

        $docxRes = $this->post('/harakat/document/export', [
            'text' => $sampleArabic,
            'format' => 'docx',
            'filename' => 'hasil harakat',
        ]);
        $docxRes->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'attachment; filename="hasil-harakat.docx"');
        $this->assertStringStartsWith('PK', $docxRes->getContent());

        $pdfRes = $this->post('/api/harakat/document/export', [
            'text' => $sampleArabic,
            'format' => 'pdf',
            'filename' => 'hasil-pdf',
        ]);
        $pdfRes->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'attachment; filename="hasil-pdf.pdf"');
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());

        // Verify downloaded .docx bytes open cleanly as valid OOXML ZipArchive
        $docxTmp = $this->createTempFile($docxRes->getContent(), '.docx');
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($docxTmp) === true);
        $this->assertNotFalse($zip->locateName('[Content_Types].xml'));
        $this->assertNotFalse($zip->locateName('_rels/.rels'));
        $this->assertNotFalse($zip->locateName('word/document.xml'));
        $zip->close();
    }

    public function test_vocalize_endpoint_preserves_backward_compatible_contract()
    {
        Config::set('services.freellmapi.api_key', '');
        Config::set('services.groq.api_key', 'test-groq-key');
        Config::set('services.gemini.api_key', '');
        Config::set('services.openai.api_key', '');

        Http::fake([
            'https://api.groq.com/*' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'text' => 'الْعِلْمُ نُورٌ',
                                'aroef' => [
                                    [
                                        'arab' => 'الْعِلْمُ',
                                        'jenis' => 'Isim',
                                        'hukum' => "Marfu'",
                                        'tanda' => 'Dhammah',
                                        'posisi' => "Mubtada'",
                                        'penjelasan' => 'Subjek kalimat nominal',
                                        'arti' => 'Ilmu',
                                    ],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/harakat/vocalize', [
            'text' => 'العلم نور',
            'lang' => 'Indonesian',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'code',
                'status',
                'text',
                'aroef' => [
                    ['arab', 'jenis', 'hukum', 'tanda', 'posisi', 'penjelasan', 'arti'],
                ],
                'data' => ['text', 'aroef'],
            ])
            ->assertJson([
                'text' => 'الْعِلْمُ نُورٌ',
                'aroef' => [
                    [
                        'arab' => 'الْعِلْمُ',
                        'jenis' => 'Isim',
                        'hukum' => "Marfu'",
                        'tanda' => 'Dhammah',
                        'posisi' => "Mubtada'",
                        'penjelasan' => 'Subjek kalimat nominal',
                        'arti' => 'Ilmu',
                    ],
                ],
            ]);
    }

    public function test_document_endpoint_rejects_scanned_pdf_with_helpful_422_message()
    {
        $pdfBytes = "%PDF-1.4\n1 0 obj\n<< /Type /XObject /Subtype /Image /Width 200 /Height 200 >>\nstream\n\x00\x01\x02\x03\nendstream\nendobj\n%%EOF";
        $pdfPath = $this->createTempFile($pdfBytes, '.pdf');
        $upload = new UploadedFile($pdfPath, 'scan.pdf', 'application/pdf', null, true);

        $res = $this->post('/harakat/document', ['file' => $upload]);
        $res->assertStatus(422);
        $this->assertStringContainsString('scan atau gambar', $res->json('message'));
    }

    public function test_document_endpoint_rejects_spoofed_executables_and_php_scripts_with_422()
    {
        // .exe renamed to .docx
        $exePath = $this->createTempFile("MZ\x90\x00\x03\x00\x00\x00\x04\x00", '.docx');
        $exeUpload = new UploadedFile($exePath, 'payload.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
        $this->post('/api/harakat/document', ['file' => $exeUpload])->assertStatus(422);

        // .php renamed to .pdf (even with %PDF- inside comment)
        $phpPdfPath = $this->createTempFile("<?php /* %PDF-1.4 */ system('id'); ?>", '.pdf');
        $phpPdfUpload = new UploadedFile($phpPdfPath, 'shell.pdf', 'application/pdf', null, true);
        $this->post('/api/harakat/document', ['file' => $phpPdfUpload])->assertStatus(422);

        // .php renamed to .txt
        $phpTxtPath = $this->createTempFile("<?php echo 'shell'; ?>", '.txt');
        $phpTxtUpload = new UploadedFile($phpTxtPath, 'shell.txt', 'text/plain', null, true);
        $this->post('/api/harakat/document', ['file' => $phpTxtUpload])->assertStatus(422);
    }

    public function test_export_endpoint_sanitizes_crlf_filename_and_renders_escaped_pdf()
    {
        $res = $this->post('/api/harakat/document/export', [
            'text' => "<script>alert(1)</script><img src=\"http://169.254.169.254/latest/meta-data/\">\nبِسْمِ اللَّهِ",
            'format' => 'pdf',
            'filename' => "../../evil\"\r\nSet-Cookie: pwn=1",
        ]);

        $res->assertStatus(200)
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $disposition = (string) $res->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment; filename="', $disposition);
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
        $this->assertStringNotContainsString('..', $disposition);
        $this->assertStringEndsWith('.pdf"', $disposition);
        $this->assertStringStartsWith('%PDF-', $res->getContent());
    }

    public function test_error_responses_never_leak_file_paths_keys_or_provider_names()
    {
        Config::set('services.freellmapi.api_key', 'freellmapi-28-secret-token-value');
        Config::set('services.groq.api_key', 'gsk_secret_value_123456');
        Config::set('services.gemini.api_key', '');
        Config::set('services.openai.api_key', '');

        Http::fake([
            'https://llm.idosiregar.my.id/*' => Http::response([
                'error' => ['message' => 'FreeLLMAPI idosiregar error with freellmapi-28-secret-token-value']
            ], 500),
            'https://api.groq.com/*' => Http::response([
                'error' => ['message' => 'Failed at C:\\var\\www\\app\\Secret.php line 42 using key gsk_secret_value_123456']
            ], 500),
        ]);

        $res = $this->postJson('/api/harakat/vocalize', ['text' => 'بسم الله']);
        $res->assertStatus(500);
        $msg = (string) $res->json('message');
        $this->assertDoesNotMatchRegularExpression('/freellmapi|idosiregar|gsk_|Secret\.php|var\\\\www|line 42|groq/i', $msg);
    }

    public function test_harakat_routes_enforce_rate_limiting()
    {
        Config::set('services.freellmapi.api_key', '');
        Config::set('services.groq.api_key', 'test-groq-key');
        Config::set('services.gemini.api_key', '');
        Config::set('services.openai.api_key', '');

        Http::fake([
            'https://api.groq.com/*' => Http::response([
                'choices' => [
                    [
                        'message' => [
                            'content' => json_encode([
                                'translated_text' => 'Hello',
                                'transliteration' => '',
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $routes = [
            ['uri' => '/api/harakat/translate', 'payload' => ['text' => 'Halo', 'source_lang' => 'id', 'target_lang' => 'en']],
            ['uri' => '/harakat/translate', 'payload' => ['text' => 'Halo', 'source_lang' => 'id', 'target_lang' => 'en']],
            ['uri' => '/api/harakat/document/export', 'payload' => ['text' => 'Halo', 'format' => 'txt']],
            ['uri' => '/harakat/document/export', 'payload' => ['text' => 'Halo', 'format' => 'txt']],
        ];

        foreach ($routes as $index => $route) {
            $server = ['REMOTE_ADDR' => '10.99.0.' . ($index + 1)];
            for ($i = 0; $i < 20; $i++) {
                $this->withServerVariables($server)
                    ->postJson($route['uri'], $route['payload'])
                    ->assertStatus(200);
            }

            $this->withServerVariables($server)
                ->postJson($route['uri'], $route['payload'])
                ->assertStatus(429);
        }

        // Verify document upload routes enforce stricter throttle:harakat-document (6/min) middleware
        $docServer = ['REMOTE_ADDR' => '10.99.0.50'];
        for ($i = 0; $i < 6; $i++) {
            $this->withServerVariables($docServer)
                ->postJson('/api/harakat/document', [])
                ->assertStatus(422);
        }
        $this->withServerVariables($docServer)
            ->postJson('/api/harakat/document', [])
            ->assertStatus(429);

        $docAliasServer = ['REMOTE_ADDR' => '10.99.0.51'];
        for ($i = 0; $i < 6; $i++) {
            $this->withServerVariables($docAliasServer)
                ->postJson('/harakat/document', [])
                ->assertStatus(422);
        }
        $this->withServerVariables($docAliasServer)
            ->postJson('/harakat/document', [])
            ->assertStatus(429);
    }

    public function test_vocalize_returns_422_when_text_exceeds_max_length()
    {
        $oversized = str_repeat('ب', 1001);

        $this->postJson('/api/harakat/vocalize', [
            'text' => $oversized,
            'lang' => 'English',
        ])->assertStatus(422)
          ->assertJson([
              'code' => 422,
              'status' => 422,
          ]);
    }
}
