<?php

namespace App\Services\Ai;

use Anthropic\Client;
use RuntimeException;

/**
 * Claude'dan şemaya uygun JSON almak için ince sarmalayıcı.
 * Structured outputs (output_config.format) + reddetme durumunda sunucu taraflı yedek model.
 */
class ClaudeClient
{
    private ?Client $client = null;

    /**
     * @param  array<int, array<string, mixed>>  $content  user mesajının içerik blokları
     * @param  array<string, mixed>  $schema  JSON Schema
     * @return array<string, mixed>
     */
    public function json(string $system, array $content, array $schema, int $maxTokens = 16000): array
    {
        $message = $this->client()->beta->messages->create(
            model: config('content.anthropic.model'),
            maxTokens: $maxTokens,
            system: $system,
            messages: [['role' => 'user', 'content' => $content]],
            thinking: ['type' => 'adaptive'],
            outputConfig: [
                'effort' => config('content.anthropic.effort'),
                'format' => ['type' => 'json_schema', 'schema' => $schema],
            ],
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
        );

        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('Claude bu isteği reddetti: '.($message->stopDetails?->explanation ?? 'sebep belirtilmedi'));
        }
        if ($message->stopReason === 'max_tokens') {
            throw new RuntimeException('Claude yanıtı token sınırında kesildi.');
        }

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);
                if (is_array($data)) {
                    return $data;
                }
            }
        }

        throw new RuntimeException('Claude geçerli JSON döndürmedi.');
    }

    public static function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }

    public static function imageFromPath(string $absolutePath): array
    {
        $mime = mime_content_type($absolutePath) ?: 'image/png';

        return [
            'type' => 'image',
            'source' => ['type' => 'base64', 'mediaType' => $mime, 'data' => base64_encode(file_get_contents($absolutePath))],
        ];
    }

    private function client(): Client
    {
        // API anahtarını ANTHROPIC_API_KEY ortam değişkeninden (veya `ant auth login` profilinden) okur
        return $this->client ??= new Client;
    }
}
