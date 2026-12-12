<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** ElevenLabs seslendirme (TTS). */
class ElevenLabsClient
{
    public static function configured(): bool
    {
        return (bool) config('content.elevenlabs.key');
    }

    /** MP3 baytlarını döndürür. */
    public const MODELS = [
        'eleven_v3' => 'Eleven v3 · en duygulu, hikâye anlatımı için',
        'eleven_v4' => 'Eleven v4 · en yeni',
        'eleven_multilingual_v2' => 'Multilingual v2 · dengeli, doğal',
        'eleven_turbo_v2_5' => 'Turbo v2.5 · hızlı',
        'eleven_flash_v2_5' => 'Flash v2.5 · en hızlı, ucuz',
    ];

    /** [heyecanla] gibi duygu işaretlerini sese çeviren modeller. */
    public static function supportsAudioTags(?string $model): bool
    {
        return str_starts_with((string) ($model ?: config('content.elevenlabs.model')), 'eleven_v3');
    }

    /** Duygu işaretlerini metinden çıkarır (altyazı ya da işaret desteklemeyen modeller için). */
    public static function stripTags(string $text): string
    {
        return trim(preg_replace(['/\[[^\]]{1,40}\]\s*/u', '/\s{2,}/u'], ['', ' '], $text));
    }

    public function speech(string $text, string $voiceId, ?string $model = null): string
    {
        return $this->request("text-to-speech/{$voiceId}", $text, $model)->body();
    }

    /**
     * Metnin tamamını tek seferde seslendirir ve her karakterin zamanını döndürür.
     *
     * @return array{audio:string, starts:array<int,float>, ends:array<int,float>, chars:array<int,string>}
     */
    public function speechWithTimestamps(string $text, string $voiceId, ?string $model = null): array
    {
        $json = $this->request("text-to-speech/{$voiceId}/with-timestamps", $text, $model)->json();
        $align = $json['alignment'] ?? [];

        return [
            'audio' => base64_decode($json['audio_base64'] ?? ''),
            'chars' => $align['characters'] ?? [],
            'starts' => $align['character_start_times_seconds'] ?? [],
            'ends' => $align['character_end_times_seconds'] ?? [],
        ];
    }

    private function request(string $path, string $text, ?string $model): Response
    {
        $model = $model ?: config('content.elevenlabs.model');
        if (! self::supportsAudioTags($model)) {
            $text = self::stripTags($text);
        }

        $body = ['text' => $text, 'model_id' => $model, 'voice_settings' => $this->settings($model)];
        $send = fn (array $body) => $this->http(180)->withQueryParameters(['output_format' => 'mp3_44100_128'])->post($path, $body);

        $response = $send($body);
        if ($response->status() === 400 || $response->status() === 422) {
            // Bazı modeller ayarların bir kısmını kabul etmez: varsayılanlarla tekrar dene
            unset($body['voice_settings']);
            $response = $send($body);
        }

        if ($response->failed()) {
            $detail = $response->json('detail.message') ?? $response->json('detail') ?? $response->body();
            throw new RuntimeException('ElevenLabs seslendirme hatası: '.(is_string($detail) ? $detail : json_encode($detail)));
        }

        return $response;
    }

    /** Daha canlı, duygulu anlatım için ayarlar (düşük stabilite = daha fazla ifade). */
    private function settings(string $model): array
    {
        if (self::supportsAudioTags($model)) {
            return ['stability' => 0.5]; // v3: 0 Yaratıcı / 0.5 Doğal / 1 Sabit
        }

        return ['stability' => 0.35, 'similarity_boost' => 0.8, 'style' => 0.45, 'use_speaker_boost' => true];
    }

    /** @return array<int, array{id:string, name:string, description:string, preview_url:?string}> */
    public function voices(): array
    {
        return Cache::remember('elevenlabs_voices', now()->addHour(), function () {
            $response = $this->http(30)->get('voices');
            if ($response->failed()) {
                throw new RuntimeException('ElevenLabs ses listesi alınamadı: '.$response->json('detail.message', $response->status()));
            }

            return collect($response->json('voices', []))
                ->map(fn ($v) => [
                    'id' => $v['voice_id'],
                    'name' => $v['name'],
                    'description' => collect($v['labels'] ?? [])->only(['gender', 'age', 'accent', 'use_case', 'descriptive'])->filter()->implode(' · '),
                    'preview_url' => $v['preview_url'] ?? null,
                ])
                ->sortBy('name')
                ->values()
                ->all();
        });
    }

    private function http(int $timeout): PendingRequest
    {
        $key = config('content.elevenlabs.key');
        if (! $key) {
            throw new RuntimeException('ELEVENLABS_API_KEY tanımlı değil (.env).');
        }

        return Http::baseUrl('https://api.elevenlabs.io/v1/')
            ->withHeaders(['xi-api-key' => $key])
            ->timeout($timeout)
            ->retry(2, 2000, throw: false);
    }
}
