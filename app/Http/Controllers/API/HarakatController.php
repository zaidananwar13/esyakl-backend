<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\DocumentTextExtractorService;
use App\Services\HarakatService;
use App\Services\HarakatTranslationService;
use App\Traits\ApiResponseTrait;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class HarakatController extends Controller
{
    use ApiResponseTrait;

    protected const API_NAME = 'Harakat';

    protected const MAX_DOCUMENT_CHARS = 4000;

    protected const MAX_CHUNK_CHARS = 900;

    protected HarakatService $harakatService;

    protected HarakatTranslationService $translationService;

    protected DocumentTextExtractorService $documentExtractor;

    public function __construct(
        HarakatService $harakatService,
        ?HarakatTranslationService $translationService = null,
        ?DocumentTextExtractorService $documentExtractor = null
    ) {
        $this->harakatService = $harakatService;
        $this->translationService = $translationService ?? app(HarakatTranslationService::class);
        $this->documentExtractor = $documentExtractor ?? app(DocumentTextExtractorService::class);
    }

    /**
     * Vocalize Arabic text with complete harakat and I'rab breakdown.
     */
    public function vocalize(Request $request): JsonResponse
    {
        $rawText = $request->input('text') ?? $request->input('arab') ?? '';
        $rawLang = $request->input('lang', 'Indonesian');
        $text = is_scalar($rawText) ? (string) $rawText : '';
        $lang = is_scalar($rawLang) ? (string) $rawLang : 'Indonesian';

        if (empty(trim($text))) {
            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 422,
                'status' => 422,
                'message' => 'Parameter teks bahasa Arab wajib diisi.',
                'text' => '',
                'aroef' => [],
                'data' => [
                    'text' => '',
                    'aroef' => []
                ]
            ], 422);
        }

        try {
            $result = $this->harakatService->vocalize($text, $lang);

            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 200,
                'status' => 200,
                'message' => 'Pemberian harakat dan i\'rab berhasil diproses.',
                'text' => $result['text'],
                'aroef' => $result['aroef'],
                'data' => $result,
            ], 200);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 422,
                'status' => 422,
                'message' => $this->sanitizeErrorMessage(
                    $e,
                    $lang,
                    'Parameter teks bahasa Arab tidak valid.',
                    'Invalid Arabic text parameter.'
                ),
                'text' => '',
                'aroef' => [],
                'data' => [
                    'text' => '',
                    'aroef' => []
                ]
            ], 422);
        } catch (Exception $e) {
            Log::error('HarakatController vocalize error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            $userFriendlyMessage = $this->sanitizeErrorMessage(
                $e,
                $lang,
                'Gagal memproses harakat. Silakan coba beberapa saat lagi.',
                'Unable to process vocalization at the moment. Please try again later.'
            );

            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 500,
                'status' => 500,
                'message' => $userFriendlyMessage,
                'text' => '',
                'aroef' => [],
                'data' => [
                    'text' => '',
                    'aroef' => []
                ]
            ], 500);
        }
    }

    /**
     * Backward-compatibility handler for legacy GET/POST /api/get/all/{text?} requests.
     */
    public function vocalizeLegacy(Request $request, ?string $text = null): JsonResponse
    {
        $inputText = $text ?? $request->input('text') ?? $request->input('arab') ?? '';
        $request->merge(['text' => is_scalar($inputText) ? (string) $inputText : '']);

        return $this->vocalize($request);
    }

    /**
     * Translate text bidirectionally between Indonesian, English, and Arabic.
     */
    public function translate(Request $request): JsonResponse
    {
        $rawText = $request->input('text') ?? '';
        $rawSource = $request->input('source_lang') ?? $request->input('source') ?? '';
        $rawTarget = $request->input('target_lang') ?? $request->input('target') ?? '';
        $text = is_scalar($rawText) ? (string) $rawText : '';
        $sourceLang = is_scalar($rawSource) ? (string) $rawSource : '';
        $targetLang = is_scalar($rawTarget) ? (string) $rawTarget : '';

        $trimmed = trim($text);
        if ($trimmed === '') {
            return $this->translateValidationError('Teks yang akan diterjemahkan tidak boleh kosong.');
        }

        if (mb_strlen($trimmed) > HarakatTranslationService::MAX_TRANSLATE_LENGTH) {
            return $this->translateValidationError(
                'Panjang teks melebihi batas maksimal ' . HarakatTranslationService::MAX_TRANSLATE_LENGTH . ' karakter.'
            );
        }

        $normalizedSource = $this->translationService->normalizeLanguage($sourceLang);
        $normalizedTarget = $this->translationService->normalizeLanguage($targetLang);

        if ($normalizedSource === null || $normalizedTarget === null) {
            return $this->translateValidationError('Bahasa sumber atau bahasa tujuan tidak valid. Pilih Indonesian, English, atau Arabic.');
        }

        if ($normalizedSource === $normalizedTarget) {
            return $this->translateValidationError('Bahasa sumber dan bahasa tujuan tidak boleh sama.');
        }

        try {
            $result = $this->translationService->translate($trimmed, $normalizedSource, $normalizedTarget);

            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 200,
                'status' => 200,
                'message' => 'Terjemahan berhasil diproses.',
                'translated_text' => $result['translated_text'],
                'transliteration' => $result['transliteration'],
                'source_lang' => $result['source_lang'],
                'target_lang' => $result['target_lang'],
                'data' => $result,
            ], 200);
        } catch (InvalidArgumentException $e) {
            return $this->translateValidationError(
                $this->sanitizeErrorMessage(
                    $e,
                    $normalizedTarget === 'English' ? 'English' : 'Indonesian',
                    'Parameter terjemahan tidak valid.',
                    'Invalid translation parameters.'
                )
            );
        } catch (Exception $e) {
            Log::error('HarakatController translate error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            $userFriendlyMessage = $this->sanitizeErrorMessage(
                $e,
                $normalizedTarget === 'English' ? 'English' : 'Indonesian',
                'Gagal memproses terjemahan. Silakan coba beberapa saat lagi.',
                'Unable to process translation at the moment. Please try again later.'
            );

            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 500,
                'status' => 500,
                'message' => $userFriendlyMessage,
                'translated_text' => '',
                'transliteration' => '',
                'source_lang' => $normalizedSource,
                'target_lang' => $normalizedTarget,
                'data' => [
                    'translated_text' => '',
                    'transliteration' => '',
                    'source_lang' => $normalizedSource,
                    'target_lang' => $normalizedTarget,
                ],
            ], 500);
        }
    }

    /**
     * Extract text from uploaded document and vocalize chunks preserving paragraph boundaries.
     */
    public function processDocument(Request $request): JsonResponse
    {
        $rawLang = $request->input('lang', 'Indonesian');
        $lang = is_scalar($rawLang) && strcasecmp(trim((string) $rawLang), 'English') === 0
            ? 'English'
            : 'Indonesian';

        $validator = Validator::make($request->all(), [
            'file' => 'required|file|max:5120',
            'lang' => 'nullable|string|max:32',
        ]);

        if ($validator->fails()) {
            return $this->documentValidationError($validator->errors()->first() ?: 'File dokumen tidak valid.');
        }

        $file = $request->file('file');
        if (!$file || !$file->isValid()) {
            return $this->documentValidationError('File unggahan tidak valid atau gagal diunggah.');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if (!in_array($extension, DocumentTextExtractorService::ALLOWED_EXTENSIONS, true)) {
            return $this->documentValidationError('Format file tidak didukung. Gunakan DOCX, PDF, PPTX, XLSX, atau TXT.');
        }

        $fileSize = (int) $file->getSize();
        if ($fileSize <= 0 || $fileSize > DocumentTextExtractorService::MAX_FILE_SIZE_BYTES) {
            return $this->documentValidationError('Ukuran file harus antara 1 byte hingga 5 MB.');
        }

        $detectedMime = strtolower((string) $file->getMimeType());
        $blockedMimes = [
            'application/x-dosexec',
            'application/x-executable',
            'application/x-sharedlib',
            'application/x-elf',
            'text/x-php',
            'application/x-php',
            'application/x-httpd-php',
        ];
        if (in_array($detectedMime, $blockedMimes, true)) {
            return $this->documentValidationError('Tipe file tidak diizinkan.');
        }

        $originalName = basename($file->getClientOriginalName());
        $safeBase = $this->documentExtractor->sanitizeFilename($originalName);
        $safeFilename = $safeBase . '.' . $extension;

        try {
            $rawParagraphs = $this->documentExtractor->extractParagraphs($file->getRealPath(), $extension);
        } catch (Exception $e) {
            Log::warning('Document extraction failed: ' . $e->getMessage());

            $safeMessage = $this->sanitizeErrorMessage(
                $e,
                $lang,
                'Dokumen tidak dapat diproses atau tidak mengandung teks yang valid.',
                'Document could not be processed or contains no valid text.'
            );

            return $this->documentValidationError($safeMessage);
        }

        $boundedParagraphs = $this->capParagraphsToLimit($rawParagraphs, self::MAX_DOCUMENT_CHARS);
        $originalText = implode("\n\n", $boundedParagraphs);
        $chunks = $this->chunkParagraphs($boundedParagraphs, self::MAX_CHUNK_CHARS);

        try {
            $vocalizedChunks = [];
            $allAroef = [];

            foreach ($chunks as $chunk) {
                $chunkResult = $this->harakatService->vocalize($chunk, $lang);
                $vocalizedChunks[] = (string) ($chunkResult['text'] ?? '');
                foreach ((array) ($chunkResult['aroef'] ?? []) as $item) {
                    $allAroef[] = $item;
                }
            }

            $vocalizedText = implode("\n\n", array_filter($vocalizedChunks, fn (string $c) => trim($c) !== ''));
            $vocalizedParagraphs = preg_split('/\R+/u', $vocalizedText, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            $payload = [
                'filename' => $safeFilename,
                'file_size' => $fileSize,
                'extension' => $extension,
                'original_text' => $originalText,
                'vocalized_text' => $vocalizedText,
                'paragraphs' => $vocalizedParagraphs,
                'aroef' => $allAroef,
            ];

            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 200,
                'status' => 200,
                'message' => 'Dokumen berhasil diproses.',
                'filename' => $safeFilename,
                'file_size' => $fileSize,
                'extension' => $extension,
                'original_text' => $originalText,
                'vocalized_text' => $vocalizedText,
                'paragraphs' => $vocalizedParagraphs,
                'aroef' => $allAroef,
                'data' => $payload,
            ], 200);
        } catch (Exception $e) {
            Log::error('HarakatController processDocument vocalize error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            $userFriendlyMessage = $this->sanitizeErrorMessage(
                $e,
                $lang,
                'Gagal memproses harakat dokumen. Silakan coba beberapa saat lagi.',
                'Unable to vocalize document at the moment. Please try again later.'
            );

            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 500,
                'status' => 500,
                'message' => $userFriendlyMessage,
                'filename' => $safeFilename,
                'file_size' => $fileSize,
                'extension' => $extension,
                'original_text' => $originalText,
                'vocalized_text' => '',
                'paragraphs' => [],
                'data' => [
                    'filename' => $safeFilename,
                    'file_size' => $fileSize,
                    'extension' => $extension,
                    'original_text' => $originalText,
                    'vocalized_text' => '',
                    'paragraphs' => [],
                ],
            ], 500);
        }
    }

    /**
     * Export vocalized text as downloadable TXT, DOCX, or PDF file.
     */
    public function exportDocument(Request $request): Response|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'text' => 'required|string|max:20000',
            'format' => 'nullable|string|in:txt,docx,pdf,TXT,DOCX,PDF',
            'filename' => 'nullable|string|max:100',
        ]);

        if ($validator->fails() || trim((string) $request->input('text', '')) === '') {
            $message = $validator->fails()
                ? ($validator->errors()->first() ?: 'Parameter ekspor tidak valid.')
                : 'Teks untuk diekspor tidak boleh kosong.';

            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 422,
                'status' => 422,
                'message' => $message,
            ], 422);
        }

        $text = (string) $request->input('text');
        $format = strtolower((string) ($request->input('format') ?: 'txt'));
        $baseFilename = (string) ($request->input('filename') ?: 'harakat-document');

        try {
            $export = $this->documentExtractor->buildExportFile($text, $format, $baseFilename);

            return response($export['content'], 200, [
                'Content-Type' => $export['mime'],
                'Content-Disposition' => 'attachment; filename="' . $export['filename'] . '"',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 422,
                'status' => 422,
                'message' => $this->sanitizeErrorMessage(
                    $e,
                    'Indonesian',
                    'Parameter ekspor tidak valid.',
                    'Invalid export parameters.'
                ),
            ], 422);
        } catch (Exception $e) {
            Log::error('HarakatController exportDocument error: ' . $e->getMessage());

            return response()->json([
                'title' => $this->apiTitle(),
                'code' => 500,
                'status' => 500,
                'message' => 'Gagal mengekspor dokumen. Silakan coba beberapa saat lagi.',
            ], 500);
        }
    }

    protected function apiTitle(): string
    {
        return config('app-settings.api.title_prefix', 'E - Syakl') . ' | ' . self::API_NAME . ' API';
    }

    protected function translateValidationError(string $message): JsonResponse
    {
        return response()->json([
            'title' => $this->apiTitle(),
            'code' => 422,
            'status' => 422,
            'message' => $message,
            'translated_text' => '',
            'transliteration' => '',
            'data' => [
                'translated_text' => '',
                'transliteration' => '',
            ],
        ], 422);
    }

    protected function documentValidationError(string $message): JsonResponse
    {
        return response()->json([
            'title' => $this->apiTitle(),
            'code' => 422,
            'status' => 422,
            'message' => $message,
            'original_text' => '',
            'vocalized_text' => '',
            'paragraphs' => [],
            'data' => [
                'original_text' => '',
                'vocalized_text' => '',
                'paragraphs' => [],
            ],
        ], 422);
    }

    /**
     * Prevent leaking provider names, keys, file paths, or HTTP internals in API error responses.
     */
    protected function sanitizeErrorMessage(Exception $e, string $lang, string $defaultId, string $defaultEn): string
    {
        $rawMessage = $e->getMessage();
        $isTechnical = (bool) preg_match(
            '/freellmapi|idosiregar|gemini|groq|openai|google|curl|guzzle|http|token|key|secret|credential|authorization|bearer|exception|status|tier|demand|quota|\bai\b|error|api|model|timeout|ssl|connection|401|403|404|429|500|502|503|DOMDocument|ZipArchive|Dompdf|gzuncompress|gzinflate|SQLSTATE|stack trace|line \d+|[A-Za-z]:\\\\|\/(?:var|home|usr|etc|tmp|app|vendor|storage|srv|opt|Users|Documents)\b|\.php\b|\b(?:sk-|gsk_|AIza|freellmapi-)[A-Za-z0-9_-]{6,}/i',
            $rawMessage
        );

        if ($isTechnical) {
            return $lang === 'English' ? $defaultEn : $defaultId;
        }

        return $rawMessage;
    }

    /**
     * Cap extracted paragraphs to total character budget cleanly.
     *
     * @param array<int, string> $paragraphs
     * @return array<int, string>
     */
    protected function capParagraphsToLimit(array $paragraphs, int $maxChars): array
    {
        $selected = [];
        $usedChars = 0;

        foreach ($paragraphs as $paragraph) {
            $len = mb_strlen($paragraph);
            $sepLen = empty($selected) ? 0 : 2;

            if ($usedChars + $sepLen + $len <= $maxChars) {
                $selected[] = $paragraph;
                $usedChars += $sepLen + $len;
                continue;
            }

            if (empty($selected)) {
                $selected[] = trim(mb_substr($paragraph, 0, $maxChars));
            }
            break;
        }

        return $selected;
    }

    /**
     * Group paragraphs into chunks <= $maxChunkChars preserving paragraph boundaries.
     *
     * @param array<int, string> $paragraphs
     * @return array<int, string>
     */
    protected function chunkParagraphs(array $paragraphs, int $maxChunkChars): array
    {
        $chunks = [];
        $current = '';

        foreach ($paragraphs as $paragraph) {
            $pLen = mb_strlen($paragraph);

            if ($pLen > $maxChunkChars) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                foreach ($this->splitLongParagraph($paragraph, $maxChunkChars) as $subChunk) {
                    $chunks[] = $subChunk;
                }
                continue;
            }

            if ($current === '') {
                $current = $paragraph;
            } elseif (mb_strlen($current . "\n\n" . $paragraph) <= $maxChunkChars) {
                $current .= "\n\n" . $paragraph;
            } else {
                $chunks[] = $current;
                $current = $paragraph;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * Split an oversized paragraph on whitespace boundaries into <= $maxChunkChars pieces.
     *
     * @return array<int, string>
     */
    protected function splitLongParagraph(string $paragraph, int $maxChunkChars): array
    {
        $words = preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $pieces = [];
        $buffer = '';

        foreach ($words as $word) {
            if (mb_strlen($word) > $maxChunkChars) {
                if ($buffer !== '') {
                    $pieces[] = $buffer;
                    $buffer = '';
                }
                $offset = 0;
                $wordLen = mb_strlen($word);
                while ($offset < $wordLen) {
                    $pieces[] = mb_substr($word, $offset, $maxChunkChars);
                    $offset += $maxChunkChars;
                }
                continue;
            }

            if ($buffer === '') {
                $buffer = $word;
            } elseif (mb_strlen($buffer . ' ' . $word) <= $maxChunkChars) {
                $buffer .= ' ' . $word;
            } else {
                $pieces[] = $buffer;
                $buffer = $word;
            }
        }

        if ($buffer !== '') {
            $pieces[] = $buffer;
        }

        return $pieces;
    }
}
