<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;

class GeminiService
{
    public function generate(string $prompt): string
    {
        $apiKey = config('services.gemini.api_key');
        $model = config('services.gemini.model', 'gemini-2.5-flash');

        if (empty($apiKey)) {
            throw new RuntimeException(
                'Gemini API Key belum dikonfigurasi.'
            );
        }

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

        try {
            $startTime = microtime(true);

            $response = Http::connectTimeout(10)
                ->timeout(240)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                ])
                ->post($url, [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $prompt],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'temperature' => 0,
                        'maxOutputTokens' => 1200,
                        'responseMimeType' => 'application/json',
                    ],
                ]);

            logger()->info('Waktu respons Gemini', [
                'seconds' => round(microtime(true) - $startTime, 2),
            ]);

        } catch (ConnectionException $e) {
            throw new RuntimeException(
                'Gemini API tidak dapat dihubungi. Periksa koneksi internet.'
            );
        }

        if ($response->failed()) {
            logger()->error('Gemini API gagal', [
                'status' => $response->status(),
            ]);

            throw new RuntimeException(
                'Gemini gagal memproses permintaan. HTTP Status: '
                . $response->status()
            );
        }

        $geminiData = $response->json();

        logger()->info('Metadata respons Gemini', [
            'prompt_token_count' =>
                $geminiData['usageMetadata']['promptTokenCount'] ?? null,
            'candidates_token_count' =>
                $geminiData['usageMetadata']['candidatesTokenCount'] ?? null,
            'total_token_count' =>
                $geminiData['usageMetadata']['totalTokenCount'] ?? null,
        ]);

        $parts = $geminiData['candidates'][0]['content']['parts'] ?? [];

        $result = '';

        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $result .= $part['text'];
            }
        }

        if (trim($result) === '') {
            throw new RuntimeException(
                'Gemini tidak memberikan hasil analisis.'
            );
        }

        return trim($result);
    }
}
