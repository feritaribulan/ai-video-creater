<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Replicate üzerinden görselden videoya (image-to-video).
 * Modeller giriş alanlarını farklı adlandırdığı için (start_image, image, first_frame…)
 * modelin OpenAPI şeması çalışma anında okunup alanlar otomatik eşlenir.
 */
class ReplicateClient
{
    private const IMAGE_FIELDS = ['start_image', 'image', 'first_frame_image', 'first_frame', 'input_image', 'start_image_url', 'image_url'];

    public static function configured(): bool
    {
        return (bool) config('content.replicate.token');
    }

    /**
     * Tahminleri başlatır (paralel üretim için hemen döner).
     *
     * @return string tahmin kimliği
     */
    public function startImageToVideo(string $imagePath, string $prompt, float $seconds): string
    {
        $model = config('content.replicate.video_model');
        $props = $this->inputSchema($model);

        $imageField = collect(self::IMAGE_FIELDS)->first(fn ($f) => isset($props[$f]));
        if (! $imageField) {
            throw new RuntimeException("{$model} modelinde görsel giriş alanı bulunamadı. Bir image-to-video modeli seçin.");
        }

        $input = [
            $imageField => $this->dataUri($imagePath),
            'prompt' => $prompt,
        ];

        if (isset($props['duration'])) {
            $input['duration'] = $this->pickDuration($props['duration'], $seconds);
        }
        if (isset($props['aspect_ratio']) && in_array('9:16', $props['aspect_ratio']['enum'] ?? ['9:16'], true)) {
            $input['aspect_ratio'] = '9:16';
        }
        // 480p, 1080x1920'ye büyütülünce bulanık durur: destekleniyorsa 720p iste
        if (isset($props['resolution']) && in_array('720p', $props['resolution']['enum'] ?? [], true)) {
            $input['resolution'] = '720p';
        }
        // Modelin kendi sesini kullanmıyoruz (müzik + seslendirme ayrı); ek ücret de çıkmasın
        if (isset($props['generate_audio'])) {
            $input['generate_audio'] = false;
        }
        if (isset($props['negative_prompt'])) {
            $input['negative_prompt'] = 'text, letters, subtitles, watermark, logo, blurry, distorted, extra limbs';
        }

        // Düşük kredili hesaplarda Replicate dakikada ~6 istek kabul eder: 429 gelirse söylenen süre kadar bekle
        for ($attempt = 1; ; $attempt++) {
            $response = $this->http(60, retry: false)->post("models/{$model}/predictions", ['input' => $input]);
            if ($response->status() !== 429 || $attempt >= 8) {
                break;
            }
            sleep($this->retryAfter($response));
        }

        if ($response->failed()) {
            $detail = (string) $response->json('detail', $response->body());
            if (str_contains($detail, 'discontinued') || str_contains($detail, 'disabled')) {
                Cache::forget("replicate_schema_{$model}");
                $detail = "{$model} modeli Replicate'te kullanımdan kaldırılmış. .env içindeki REPLICATE_VIDEO_MODEL değerini değiştirin (ör. wan-video/wan-2.2-i2v-fast). Ayrıntı: {$detail}";
            }
            throw new RuntimeException('Video üretimi başlatılamadı: '.$detail);
        }

        return $response->json('id');
    }

    /**
     * Tahminleri bitene kadar izler ve video baytlarını döndürür.
     *
     * @param  array<int|string, string>  $ids  anahtar => tahmin kimliği
     * @param  callable(int|string, string):void  $onDone  her biten video için (anahtar, mp4 baytları)
     */
    public function waitAll(array $ids, callable $onDone, int $timeout = 900, ?callable $tick = null): void
    {
        $pending = $ids;
        $deadline = time() + $timeout;

        try {
            $this->poll($pending, $deadline, $onDone, $tick);
        } catch (\Throwable $e) {
            // İptal ya da hata: bekleyen klipleri durdur, boşuna ücret ödenmesin
            $this->cancel($pending);
            throw $e;
        }
    }

    /** @param  array<int|string, string>  $ids */
    public function cancel(array $ids): void
    {
        foreach ($ids as $id) {
            $this->http(15)->post("predictions/{$id}/cancel");
        }
    }

    private function poll(array &$pending, int $deadline, callable $onDone, ?callable $tick): void
    {
        while ($pending && time() < $deadline) {
            sleep(5);
            if ($tick) {
                $tick();
            }
            foreach ($pending as $key => $id) {
                $p = $this->http(30)->get("predictions/{$id}")->json();
                $status = $p['status'] ?? 'unknown';

                if ($status === 'succeeded') {
                    $url = is_array($p['output']) ? ($p['output'][0] ?? null) : $p['output'];
                    if (! $url) {
                        throw new RuntimeException('Video modeli çıktı döndürmedi.');
                    }
                    $onDone($key, Http::timeout(120)->get($url)->throw()->body());
                    unset($pending[$key]);
                } elseif (in_array($status, ['failed', 'canceled'], true)) {
                    throw new RuntimeException('Video üretimi başarısız (sahne '.((int) $key + 1).'): '.($p['error'] ?? $status));
                }
            }
        }

        if ($pending) {
            throw new RuntimeException('Video üretimi zaman aşımına uğradı.');
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function inputSchema(string $model): array
    {
        return Cache::remember("replicate_schema_{$model}", now()->addHours(12), function () use ($model) {
            $response = $this->http(30)->get("models/{$model}");
            if ($response->failed()) {
                throw new RuntimeException("Replicate modeli bulunamadı: {$model} (".$response->json('detail', $response->status()).')');
            }

            $props = $response->json('latest_version.openapi_schema.components.schemas.Input.properties');
            if (! is_array($props)) {
                throw new RuntimeException("{$model} için giriş şeması okunamadı.");
            }

            // allOf/$ref ile tanımlanan enum'ları (ör. duration, aspect_ratio) çöz
            $schemas = $response->json('latest_version.openapi_schema.components.schemas');
            foreach ($props as $name => $def) {
                $ref = $def['allOf'][0]['$ref'] ?? $def['$ref'] ?? null;
                if ($ref) {
                    $props[$name] = array_merge($def, $schemas[basename($ref)] ?? []);
                }
            }

            return $props;
        });
    }

    private function pickDuration(array $def, float $seconds): int|float
    {
        $integer = ($def['type'] ?? 'integer') === 'integer';
        if (! empty($def['enum'])) {
            $options = $def['enum'];
            sort($options);

            return collect($options)->first(fn ($o) => $o >= $seconds) ?? end($options);
        }

        $value = max($def['minimum'] ?? 1, min($def['maximum'] ?? 10, ceil($seconds)));

        return $integer ? (int) $value : (float) $value;
    }

    /** Görseli küçültüp JPEG data URI olarak gönderir. */
    private function dataUri(string $path): string
    {
        $src = imagecreatefromstring(file_get_contents($path));
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, 1152 / max($w, $h));
        $dst = imagescale($src, (int) ($w * $scale), (int) ($h * $scale));

        ob_start();
        imagejpeg($dst, null, 88);

        return 'data:image/jpeg;base64,'.base64_encode(ob_get_clean());
    }

    private function retryAfter(Response $response): int
    {
        if ($header = (int) $response->header('Retry-After')) {
            return min(60, $header + 1);
        }
        if (preg_match('/resets in ~?(\d+)s/', (string) $response->json('detail', ''), $m)) {
            return min(60, (int) $m[1] + 1);
        }

        return 11;
    }

    private function http(int $timeout, bool $retry = true): PendingRequest
    {
        $token = config('content.replicate.token');
        if (! $token) {
            throw new RuntimeException('REPLICATE_API_TOKEN tanımlı değil (.env).');
        }

        return Http::baseUrl('https://api.replicate.com/v1/')
            ->withToken($token)
            ->acceptJson()
            ->timeout($timeout)
            ->when($retry, fn (PendingRequest $r) => $r->retry(2, 3000, throw: false));
    }
}
