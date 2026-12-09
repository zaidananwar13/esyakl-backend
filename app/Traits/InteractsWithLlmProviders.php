<?php

namespace App\Traits;

use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

trait InteractsWithLlmProviders
{
    /**
     * Check whether at least one AI provider API key is configured.
     */
    protected function hasConfiguredLlmProvider(): bool
    {
        return !empty(config('services.freellmapi.api_key'))
            || !empty(config('services.groq.api_key'))
            || !empty(config('services.gemini.api_key'))
            || !empty(config('services.openai.api_key'));
    }

    /**
     * Execute an LLM request across configured providers with automatic fallback.
     *
     * Priority: FreeLLMAPI (home server) -> Groq -> Gemini -> OpenAI.
     *
     * @param callable(string): array $parseResponse
     * @throws Exception
     */
    protected function executeWithLlmCascade(
        string $systemInstruction,
        string $prompt,
        float $temperature,
        callable $parseResponse,
        string $logContext,
        string $defaultFailureMessage
    ): array {
        $freeLlmKey = (string) config('services.freellmapi.api_key', '');
        $groqKey = (string) config('services.groq.api_key', '');
        $geminiKey = (string) config('services.gemini.api_key', '');
        $openaiKey = (string) config('services.openai.api_key', '');

        if ($freeLlmKey === '' && $groqKey === '' && $geminiKey === '' && $openaiKey === '') {
            throw new Exception('API Key AI (FREELLMAPI_API_KEY, GEMINI_API_KEY atau GROQ_API_KEY) belum dikonfigurasi di file .env.');
        }

        $errors = [];

        $openAiCompatibleProviders = [];

        if ($freeLlmKey !== '') {
            $openAiCompatibleProviders[] = [
                'name' => 'FreeLLMAPI',
                'endpoint' => $this->resolveChatCompletionsEndpoint(
                    (string) config('services.freellmapi.base_url', 'https://llm.idosiregar.my.id/v1')
                ),
                'model' => (string) (config('services.freellmapi.model') ?: 'auto'),
                'api_key' => $freeLlmKey,
                'timeout' => max(5, (int) config('services.freellmapi.timeout', 45)),
            ];
        }

        if ($groqKey !== '') {
            $openAiCompatibleProviders[] = [
                'name' => 'Groq',
                'endpoint' => 'https://api.groq.com/openai/v1/chat/completions',
                'model' => (string) (config('services.groq.model') ?: 'llama-3.3-70b-versatile'),
                'api_key' => $groqKey,
                'timeout' => 30,
            ];
        }

        foreach ($openAiCompatibleProviders as $provider) {
            try {
                return $this->callOpenAICompatibleEndpoint(
                    $provider['name'],
                    $provider['endpoint'],
                    $provider['model'],
                    $systemInstruction,
                    $prompt,
                    $temperature,
                    $provider['api_key'],
                    $provider['timeout'],
                    $parseResponse
                );
            } catch (Exception $e) {
                Log::warning("{$provider['name']} {$logContext} failed: " . $e->getMessage());
                $errors[] = $e->getMessage();
            }
        }

        if ($geminiKey !== '') {
            try {
                return $this->callGeminiCascade(
                    $systemInstruction,
                    $prompt,
                    $temperature,
                    $geminiKey,
                    $parseResponse,
                    $logContext
                );
            } catch (Exception $e) {
                Log::warning("Gemini {$logContext} failed: " . $e->getMessage());
                $errors[] = $e->getMessage();
            }
        }

        if ($openaiKey !== '') {
            try {
                return $this->callOpenAICompatibleEndpoint(
                    'OpenAI',
                    'https://api.openai.com/v1/chat/completions',
                    (string) (config('services.openai.model') ?: 'gpt-4o-mini'),
                    $systemInstruction,
                    $prompt,
                    $temperature,
                    $openaiKey,
                    30,
                    $parseResponse
                );
            } catch (Exception $e) {
                Log::warning("OpenAI {$logContext} failed: " . $e->getMessage());
                $errors[] = $e->getMessage();
            }
        }

        throw new Exception(implode(' | ', $errors) ?: $defaultFailureMessage);
    }

    /**
     * Normalize an OpenAI-compatible base URL into a chat/completions endpoint.
     *
     * @throws Exception
     */
    protected function resolveChatCompletionsEndpoint(string $baseUrl): string
    {
        $normalized = rtrim(trim($baseUrl), '/');
        if ($normalized === '') {
            throw new Exception('FREELLMAPI_BASE_URL tidak boleh kosong.');
        }

        if (str_ends_with($normalized, '/chat/completions')) {
            return $normalized;
        }

        return $normalized . '/chat/completions';
    }

    /**
     * Call an OpenAI-compatible /v1/chat/completions endpoint.
     * Retries once without response_format if the upstream rejects json_object mode.
     *
     * @param callable(string): array $parseResponse
     * @throws Exception
     */
    protected function callOpenAICompatibleEndpoint(
        string $providerName,
        string $endpoint,
        string $model,
        string $systemInstruction,
        string $prompt,
        float $temperature,
        string $apiKey,
        int $timeout,
        callable $parseResponse
    ): array {
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $systemInstruction],
                ['role' => 'user', 'content' => $prompt],
            ],
            'response_format' => ['type' => 'json_object'],
            'temperature' => $temperature,
        ];

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->post($endpoint, $payload);

        if ($this->shouldRetryWithoutResponseFormat($response->status(), $response->json())) {
            unset($payload['response_format']);
            $response = Http::timeout($timeout)
                ->withToken($apiKey)
                ->post($endpoint, $payload);
        }

        if ($response->failed()) {
            $errorData = $response->json();
            $errorMessage = $errorData['error']['message'] ?? ('HTTP error ' . $response->status());
            throw new Exception("{$providerName} Error: {$errorMessage}");
        }

        $result = $response->json();
        $rawContent = $this->extractMessageContent($result['choices'][0]['message']['content'] ?? '');

        return $parseResponse($rawContent);
    }

    /**
     * Detect if a 400/422 error was caused by unsupported response_format parameter.
     */
    protected function shouldRetryWithoutResponseFormat(int $status, mixed $errorData): bool
    {
        if ($status !== 400 && $status !== 422) {
            return false;
        }

        $message = strtolower((string) ($errorData['error']['message'] ?? ''));

        return str_contains($message, 'response_format') || str_contains($message, 'json_object');
    }

    /**
     * Extract text from string or block-array OpenAI message content.
     */
    protected function extractMessageContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        if (is_array($content)) {
            $parts = [];
            foreach ($content as $block) {
                if (is_array($block) && isset($block['text']) && is_string($block['text'])) {
                    $parts[] = $block['text'];
                }
            }

            return implode("\n", $parts);
        }

        return '';
    }

    /**
     * Extract and decode a JSON object from raw LLM output, tolerating fences,
     * <think> reasoning tags, and surrounding prose.
     */
    protected function decodeJsonObject(string $rawContent): ?array
    {
        $cleaned = preg_replace('/<think>.*?<\/think>/is', '', $rawContent) ?? $rawContent;
        $cleaned = preg_replace('/^```(?:json)?\s*/i', '', trim($cleaned)) ?? trim($cleaned);
        $cleaned = preg_replace('/\s*```$/', '', $cleaned) ?? $cleaned;

        $parsed = json_decode($cleaned, true);
        if (is_array($parsed)) {
            return $parsed;
        }

        $firstBrace = strpos($cleaned, '{');
        $lastBrace = strrpos($cleaned, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $candidate = substr($cleaned, $firstBrace, $lastBrace - $firstBrace + 1);
            $parsed = json_decode($candidate, true);
            if (is_array($parsed)) {
                return $parsed;
            }
        }

        return null;
    }

    /**
     * Call Google Gemini API with automatic model fallback cascading.
     *
     * @param callable(string): array $parseResponse
     * @throws Exception
     */
    protected function callGeminiCascade(
        string $systemInstruction,
        string $prompt,
        float $temperature,
        string $apiKey,
        callable $parseResponse,
        string $logContext
    ): array {
        $models = array_values(array_unique(array_filter([
            config('services.gemini.model', 'gemini-3.5-flash-lite'),
            'gemini-3.5-flash-lite',
            'gemini-3.1-flash-lite',
            'gemini-3.5-flash',
        ])));

        $lastException = null;

        foreach ($models as $model) {
            $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";

            try {
                $response = Http::timeout(25)->post($endpoint, [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $systemInstruction . "\n\n" . $prompt]
                            ]
                        ]
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'temperature' => $temperature,
                    ]
                ]);

                if ($response->status() === 503 || $response->status() === 429) {
                    Log::warning("Gemini {$logContext} model {$model} unavailable ({$response->status()}), trying fallback model...");
                    continue;
                }

                if ($response->failed()) {
                    $errorData = $response->json();
                    $errorMessage = $errorData['error']['message'] ?? ('HTTP error ' . $response->status());

                    if (str_contains($errorMessage, 'free tier is not available for this project')) {
                        throw new Exception("Google Cloud Project ini tidak mengizinkan Free Tier. Gunakan akun Gmail pribadi (@gmail.com) di aistudio.google.com atau aktifkan billing.");
                    }

                    if (str_contains(strtolower($errorMessage), 'demand') || str_contains(strtolower($errorMessage), 'unavailable') || str_contains(strtolower($errorMessage), 'busy')) {
                        Log::warning("Gemini {$logContext} model {$model} high demand, trying fallback model...");
                        continue;
                    }

                    throw new Exception($errorMessage);
                }

                $result = $response->json();
                $rawContent = $result['candidates'][0]['content']['parts'][0]['text'] ?? '';

                return $parseResponse((string) $rawContent);
            } catch (Exception $e) {
                $lastException = $e;
                if (str_contains($e->getMessage(), 'Google Cloud Project')) {
                    throw $e;
                }
                Log::warning("Gemini {$logContext} model {$model} exception: " . $e->getMessage() . ", trying fallback model...");
            }
        }

        if ($lastException) {
            if (str_contains(strtolower($lastException->getMessage()), 'demand') || str_contains(strtolower($lastException->getMessage()), 'unavailable')) {
                throw new Exception("Layanan sedang mengalami lonjakan pengguna sementara. Silakan coba beberapa saat lagi.");
            }
            throw $lastException;
        }

        throw new Exception("Layanan sedang tidak dapat diakses saat ini. Silakan coba lagi nanti.");
    }
}
