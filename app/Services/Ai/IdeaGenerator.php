<?php

namespace App\Services\Ai;

/** Bir niş/marka için içerik fikirleri üretir. */
class IdeaGenerator
{
    public function __construct(private ClaudeClient $claude) {}

    /** @return array<int, array{topic:string, angle:string, hook:string}> */
    public function generate(string $niche, int $count = 8): array
    {
        if (config('content.fake')) {
            return array_map(fn ($i) => [
                'topic' => "{$niche} hakkında fikir #{$i}",
                'angle' => 'Sahte mod örneği',
                'hook' => 'Bunu bilmeden paylaşma!',
            ], range(1, $count));
        }

        $data = $this->claude->json(
            'Sen Türkiye pazarını iyi bilen bir Instagram içerik stratejistisin. Kaydedilme ve paylaşılma potansiyeli yüksek, reels formatına uygun içerik fikirleri üretirsin. Tüm çıktılar Türkçe.',
            [ClaudeClient::text("Niş / marka: {$niche}\n{$count} farklı reels fikri üret. Her biri için: topic (net konu başlığı), angle (bakış açısı / format, ör. 'liste', 'efsane vs gerçek', 'önce-sonra'), hook (ilk 2 saniyede ekranda yazacak kanca cümlesi).")],
            [
                'type' => 'object',
                'properties' => [
                    'ideas' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'topic' => ['type' => 'string'],
                                'angle' => ['type' => 'string'],
                                'hook' => ['type' => 'string'],
                            ],
                            'required' => ['topic', 'angle', 'hook'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['ideas'],
                'additionalProperties' => false,
            ],
            8000,
        );

        return $data['ideas'];
    }
}
