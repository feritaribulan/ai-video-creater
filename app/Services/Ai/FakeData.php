<?php

namespace App\Services\Ai;

/** AI_FAKE=true iken API çağırmadan hattı denemek için örnek veri. */
class FakeData
{
    public static function script(string $topic, int $count): array
    {
        $lines = [
            "Bunu bilmeden *{$topic}* deneme!",
            'Çoğu kişi *ilk adımda* hata yapıyor',
            '1. İpucu: *Küçük başla*, düzenli devam et',
            '2. İpucu: Sonuçları *not al*',
            '3. İpucu: Kendini *başkalarıyla* kıyaslama',
            'Asıl fark *tutarlılıkta* saklı',
            'Hangisini denedin? *Yorumlara yaz*',
            'Daha fazlası için *takip et*',
        ];

        $scenes = [];
        for ($i = 0; $i < $count; $i++) {
            $scenes[] = [
                'text' => $lines[$i % count($lines)],
                'voiceover' => '',
                'image_prompt' => 'placeholder',
                'duration' => 3.0,
            ];
        }

        return [
            'title' => $topic,
            'hook' => $lines[0],
            'scenes' => $scenes,
            'caption' => "✨ {$topic} hakkında bilmen gerekenler\n\nBu bir sahte mod örnek açıklamasıdır. Gerçek içerik için AI_FAKE=false yap.\n\nSen hangisini deniyorsun? 👇",
            'hashtags' => ['#örnek', '#reels', '#keşfet', '#ipuçları'],
        ];
    }

    public static function story(string $topic, int $shots): array
    {
        return [
            'title' => $topic,
            'character' => 'a small orange cartoon fox with a blue scarf',
            'setting' => 'a cozy autumn forest clearing',
            'opening_image_prompt' => 'placeholder',
            'shots' => array_fill(0, $shots, ['motion_prompt' => 'The fox hops forward happily.']),
            'narration' => [
                ['text' => "Bir varmış bir yokmuş, *{$topic}* peşinde bir tilki varmış."],
                ['text' => 'Her sabah *küçük bir adım* atarmış.'],
                ['text' => 'Ve bir gün *büyük bir sürprizle* karşılaşmış!'],
                ['text' => 'Devamı için *takip et*!'],
            ],
            'caption' => "🦊 {$topic} — sahte mod örnek hikâyesi.",
            'hashtags' => ['#hikaye', '#animasyon', '#reels'],
        ];
    }
}
