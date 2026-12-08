<?php

namespace Tests\Unit\Controllers;

use App\Http\Controllers\API\HarakatController;
use App\Services\DocumentTextExtractorService;
use App\Services\HarakatService;
use App\Services\HarakatTranslationService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\TestCase;

class HarakatControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_controller_can_be_instantiated()
    {
        $mockService = Mockery::mock(HarakatService::class);
        $controller = new HarakatController($mockService);
        $this->assertInstanceOf(HarakatController::class, $controller);
    }

    public function test_vocalize_returns_422_when_text_empty()
    {
        $mockService = Mockery::mock(HarakatService::class);
        $controller = new HarakatController($mockService);

        $request = new Request(['text' => '']);
        $response = $controller->vocalize($request);

        $this->assertEquals(422, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertEquals(422, $data['code']);
        $this->assertEmpty($data['text']);
        $this->assertIsArray($data['aroef']);
    }

    public function test_vocalize_returns_success_response()
    {
        $expectedResult = [
            'text' => 'فِي الْمَسْجِدِ',
            'aroef' => [
                [
                    'arab' => 'فِي',
                    'jenis' => 'Huruf',
                    'hukum' => 'Mabni',
                    'tanda' => 'Sukun',
                    'penjelasan' => 'Huruf Jar',
                    'arti' => 'Di'
                ],
                [
                    'arab' => 'الْمَسْجِدِ',
                    'jenis' => 'Isim',
                    'hukum' => 'Majrur',
                    'tanda' => 'Kasrah',
                    'penjelasan' => 'Isim majrur',
                    'arti' => 'Masjid'
                ]
            ]
        ];

        $mockService = Mockery::mock(HarakatService::class);
        $mockService->shouldReceive('vocalize')
            ->once()
            ->with('في المسجد', 'Indonesian')
            ->andReturn($expectedResult);

        $controller = new HarakatController($mockService);
        $request = new Request(['text' => 'في المسجد', 'lang' => 'Indonesian']);

        $response = $controller->vocalize($request);

        $this->assertEquals(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertEquals(200, $data['code']);
        $this->assertEquals('فِي الْمَسْجِدِ', $data['text']);
        $this->assertCount(2, $data['aroef']);
        $this->assertEquals('فِي', $data['aroef'][0]['arab']);
    }

    public function test_vocalize_handles_service_exception_gracefully()
    {
        $mockService = Mockery::mock(HarakatService::class);
        $mockService->shouldReceive('vocalize')
            ->once()
            ->andThrow(new Exception('AI quota exceeded'));

        $controller = new HarakatController($mockService);
        $request = new Request(['text' => 'في المسجد']);

        $response = $controller->vocalize($request);

        $this->assertEquals(500, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertEquals(500, $data['code']);
        $this->assertEquals('Gagal memproses harakat. Silakan coba beberapa saat lagi.', $data['message']);
    }

    public function test_vocalize_legacy_passes_url_parameter()
    {
        $expectedResult = [
            'text' => 'أَنَا خَالِدٌ',
            'aroef' => []
        ];

        $mockService = Mockery::mock(HarakatService::class);
        $mockService->shouldReceive('vocalize')
            ->once()
            ->with('أنا خالد', 'Indonesian')
            ->andReturn($expectedResult);

        $controller = new HarakatController($mockService);
        $request = new Request();

        $response = $controller->vocalizeLegacy($request, 'أنا خالد');

        $this->assertEquals(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertEquals('أَنَا خَالِدٌ', $data['text']);
    }

    public function test_translate_returns_422_for_invalid_inputs()
    {
        $controller = new HarakatController(Mockery::mock(HarakatService::class));

        // Empty text
        $resEmpty = $controller->translate(new Request(['text' => '   ', 'source_lang' => 'id', 'target_lang' => 'ar']));
        $this->assertEquals(422, $resEmpty->getStatusCode());

        // > 5000 chars
        $resTooLong = $controller->translate(new Request([
            'text' => str_repeat('a', 5001),
            'source_lang' => 'Indonesian',
            'target_lang' => 'Arabic',
        ]));
        $this->assertEquals(422, $resTooLong->getStatusCode());

        // Invalid language
        $resBadLang = $controller->translate(new Request([
            'text' => 'halo',
            'source_lang' => 'French',
            'target_lang' => 'Arabic',
        ]));
        $this->assertEquals(422, $resBadLang->getStatusCode());

        // Same language
        $resSameLang = $controller->translate(new Request([
            'text' => 'halo',
            'source_lang' => 'Indonesia',
            'target_lang' => 'id',
        ]));
        $this->assertEquals(422, $resSameLang->getStatusCode());
    }

    public function test_translate_returns_success_and_sanitizes_provider_errors()
    {
        $mockHarakat = Mockery::mock(HarakatService::class);
        $mockTranslate = Mockery::mock(HarakatTranslationService::class)->makePartial();

        $mockTranslate->shouldReceive('translate')
            ->once()
            ->with('Selamat pagi', 'Indonesian', 'Arabic')
            ->andReturn([
                'translated_text' => 'صَبَاحُ الْخَيْرِ',
                'transliteration' => 'Shabahul khair',
                'source_lang' => 'Indonesian',
                'target_lang' => 'Arabic',
            ]);

        $controller = new HarakatController($mockHarakat, $mockTranslate);
        $response = $controller->translate(new Request([
            'text' => 'Selamat pagi',
            'source_lang' => 'id',
            'target_lang' => 'ar',
        ]));

        $this->assertEquals(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertEquals('صَبَاحُ الْخَيْرِ', $data['translated_text']);
        $this->assertEquals('Shabahul khair', $data['transliteration']);
        $this->assertEquals('Indonesian', $data['source_lang']);
        $this->assertEquals('Arabic', $data['target_lang']);
        $this->assertArrayHasKey('data', $data);

        // Provider error must be sanitized
        $mockTranslateFail = Mockery::mock(HarakatTranslationService::class)->makePartial();
        $mockTranslateFail->shouldReceive('translate')
            ->once()
            ->andThrow(new Exception('Gemini HTTP 403 API key sk-secret-123 Groq OpenAI error'));

        $controllerFail = new HarakatController($mockHarakat, $mockTranslateFail);
        $failRes = $controllerFail->translate(new Request([
            'text' => 'Halo',
            'source_lang' => 'Indonesian',
            'target_lang' => 'English',
        ]));

        $this->assertEquals(500, $failRes->getStatusCode());
        $failData = $failRes->getData(true);
        $this->assertDoesNotMatchRegularExpression('/gemini|groq|openai|sk-secret|403/i', $failData['message']);
    }

    public function test_process_document_chunks_paragraphs_below_max_chunk_limit()
    {
        $p1 = str_repeat('كِتَاب ', 80); // ~560 chars
        $p2 = str_repeat('مَسْجِد ', 80); // ~640 chars

        $tmpFile = tempnam(sys_get_temp_dir(), 'doc_');
        file_put_contents($tmpFile, $p1 . "\n\n" . $p2);
        $uploaded = new UploadedFile($tmpFile, 'story.txt', 'text/plain', null, true);

        $mockHarakat = Mockery::mock(HarakatService::class);
        $mockHarakat->shouldReceive('vocalize')
            ->twice()
            ->withArgs(function (string $chunk, string $lang) {
                return mb_strlen($chunk) <= 900 && $lang === 'Indonesian';
            })
            ->andReturn(['text' => 'نَصٌّ مُشَكَّلٌ', 'aroef' => []]);

        $controller = new HarakatController($mockHarakat);
        $request = Request::create('/api/harakat/document', 'POST', ['lang' => 'Indonesian'], [], ['file' => $uploaded]);

        $response = $controller->processDocument($request);
        @unlink($tmpFile);

        $this->assertEquals(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertEquals(200, $data['code']);
        $this->assertEquals('story.txt', $data['filename']);
        $this->assertEquals('txt', $data['extension']);
        $this->assertNotEmpty($data['vocalized_text']);
        $this->assertIsArray($data['paragraphs']);
    }

    public function test_export_document_returns_sanitized_download_headers()
    {
        $controller = new HarakatController(Mockery::mock(HarakatService::class));

        $response = $controller->exportDocument(new Request([
            'text' => 'بِسْمِ اللَّهِ',
            'format' => 'txt',
            'filename' => "../../evil\r\nname;test",
        ]));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('nosniff', $response->headers->get('X-Content-Type-Options'));
        $disposition = $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment; filename="', $disposition);
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
        $this->assertStringNotContainsString('..', $disposition);
        $this->assertStringEndsWith('.txt"', $disposition);
    }

    public function test_process_document_preserves_paragraph_breaks_and_splits_oversized_paragraphs()
    {
        // 3 paragraphs totaling >1000 chars: first two fit together in 1 chunk (<900), third is >1000 chars across sentences
        $p1 = str_repeat('العلم نور. ', 30); // ~330 chars
        $p2 = str_repeat('الكتاب مفيد. ', 30); // ~390 chars (330 + 2 + 390 = 722 <= 900)
        $p3 = str_repeat('الطالب يقرأ الدرس في المكتبة كل يوم. ', 35); // ~1295 chars -> split into 2 chunks <= 900

        $tmpFile = tempnam(sys_get_temp_dir(), 'chunk_');
        file_put_contents($tmpFile, $p1 . "\n\n" . $p2 . "\n\n" . $p3);
        $uploaded = new UploadedFile($tmpFile, 'multi.txt', 'text/plain', null, true);

        $seenChunks = [];
        $mockHarakat = Mockery::mock(HarakatService::class);
        $mockHarakat->shouldReceive('vocalize')
            ->times(3)
            ->withArgs(function (string $chunk, string $lang) use (&$seenChunks) {
                $seenChunks[] = $chunk;
                return mb_strlen($chunk) <= 900 && $lang === 'Indonesian';
            })
            ->andReturnUsing(fn (string $chunk) => ['text' => $chunk, 'aroef' => []]);

        $controller = new HarakatController($mockHarakat);
        $request = Request::create('/api/harakat/document', 'POST', ['lang' => 'Indonesian'], [], ['file' => $uploaded]);

        $response = $controller->processDocument($request);
        @unlink($tmpFile);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertCount(3, $seenChunks);
        $this->assertStringContainsString("\n\n", $seenChunks[0], 'Adjacent short paragraphs should preserve paragraph break in chunk');

        $data = $response->getData(true);
        $this->assertGreaterThanOrEqual(3, count($data['paragraphs']));
        $this->assertStringContainsString("\n\n", $data['vocalized_text']);
    }

    public function test_non_scalar_inputs_return_422_without_type_error()
    {
        $controller = new HarakatController(Mockery::mock(HarakatService::class));

        $vocalizeRes = $controller->vocalize(new Request(['text' => ['bad'], 'lang' => ['Indonesian']]));
        $this->assertEquals(422, $vocalizeRes->getStatusCode());

        $translateRes = $controller->translate(new Request([
            'text' => ['bad'],
            'source_lang' => ['id'],
            'target_lang' => ['ar'],
        ]));
        $this->assertEquals(422, $translateRes->getStatusCode());
    }
}
