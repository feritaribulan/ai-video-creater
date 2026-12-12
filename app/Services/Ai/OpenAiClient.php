<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Görsel (gpt-image) ve seslendirme (TTS) üretimi. */
class OpenAiClient
{
    /** PNG baytlarını döndürür. */
    public function image(string $prompt, string $size = '1024x1536'): string
    {
        $response = $this->http(240)->post('images/generations', [
            'model' => config('content.openai.image_model'),
            'prompt' => $prompt,
            'size' => $size,
            'quality' => config('content.openai.image_quality'),
            'n' => 1,
        ]);

        if ($response->failed()) {
            throw new RuntimeException('Görsel üretilemedi: '.$response->json('error.message', $response->body()));
        }

        $b64 = $response->json('data.0.b64_json');
        if ($b64) {
            return base64_decode($b64);
        }
        if ($url = $response->json('data.0.url')) {
            return Http::timeout(60)->get($url)->throw()->body();
        }

        throw new RuntimeException('Görsel yanıtı boş geldi.');
    }

    /** MP3 baytlarını döndürür. */
    public function speech(string $text, string $voice = 'nova', ?string $instructions = null): string
    {
        $response = $this->http(120)->post('audio/speech', array_filter([
            'model' => config('content.openai.tts_model'),
            'voice' => $voice,
            'input' => $text,
            'instructions' => $instructions,
            'response_format' => 'mp3',
        ]));

        if ($response->failed()) {
            throw new RuntimeException('Seslendirme üretilemedi: '.$response->json('error.message', $response->body()));
        }

        return $response->body();
    }

    private function http(int $timeout): PendingRequest
    {
        $key = config('content.openai.key');
        if (! $key) {
            throw new RuntimeException('OPENAI_API_KEY tanımlı değil (.env).');
        }

        return Http::baseUrl(rtrim(config('content.openai.base_url'), '/').'/')
            ->withToken($key)
            ->acceptJson()
            ->timeout($timeout)
            ->retry(2, 2000, throw: false);
    }
}
