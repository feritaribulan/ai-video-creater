<?php

namespace App\Services\Ai;

/** Konu + şablon stilinden reels/carousel senaryosu, açıklama ve hashtag üretir. */
class ScriptWriter
{
    public function __construct(private ClaudeClient $claude) {}

    /**
     * @return array{title:string, hook:string, scenes:array<int,array{text:string,voiceover:string,image_prompt:string,duration:float}>, caption:string, hashtags:array<int,string>}
     */
    public function write(string $topic, ?string $brief, array $style, string $type, int $sceneCount, bool $voiceover): array
    {
        if (config('content.fake')) {
            return FakeData::script($topic, $sceneCount);
        }

        $format = $type === 'reel'
            ? "Instagram Reels (9:16 dikey video). Toplam {$sceneCount} sahne. İlk sahne ilk 2 saniyede izleyiciyi yakalayan güçlü bir kanca (hook) olmalı, son sahne net bir eylem çağrısı (kaydet, takip et, yorum yaz) içermeli."
            : "Instagram carousel (kaydırmalı gönderi, 4:5). Toplam {$sceneCount} slayt. İlk slayt kapak/kanca, son slayt eylem çağrısı.";

        $voice = $voiceover
            ? 'Her sahne için "voiceover" alanına o sahnede seslendirilecek doğal, konuşma dilinde 1-2 cümle yaz. Ekrandaki metnin aynısını tekrar etme, onu tamamla.'
            : '"voiceover" alanını boş string bırak.';

        $pace = ($style['tempo'] ?? 'energetic') === 'energetic'
            ? 'Tempo enerjik: 2 ile 3.5 saniye arası, kısa ve vurucu metinler. Görsel promptlarında hareket, aksiyon ve canlı renkler olsun.'
            : 'Tempo sakin: 3 ile 5 saniye arası.';

        $system = <<<TXT
Sen Türkçe içerik üreten, viral Instagram içerikleri konusunda uzman bir sosyal medya içerik stratejisti ve senaristsin.

Kurallar:
- Tüm metinler doğal, akıcı Türkçe olmalı (image_prompt hariç).
- "text": ekranda görünecek metin. Kısa ve vurucu: en fazla 12 kelime. Öne çıkarılacak 1-2 kelimeyi *yıldız* içine al (ör. "Bu *3 hata* cildini yaşlandırıyor").
- "image_prompt": o sahnenin arka plan görseli için İNGİLİZCE, ayrıntılı görsel üretim promptu. Dikey kompozisyon. Görselde kesinlikle yazı, harf, logo veya filigran olmasın. Metin {$style['text_position']} bölgesine yerleşeceği için o bölgeyi sade bırak. Görsel stil: {$style['image_style']}.
- "motion_prompt": bu sahnenin görseli kısa bir animasyona çevrilirse ne hareket edeceğini anlatan İNGİLİZCE, tek cümlelik tarif (karakterin hareketi + kamera hareketi). Ör: "The puppy wags its tail and jumps happily toward the camera, slow camera push-in." Abartılı, canlı, çizgi film gibi hareketler tercih et.
- "duration": sahnenin saniye cinsinden süresi, metni okumaya yetecek kadar. {$pace}
- "caption": gönderi açıklaması. İlk satır merak uyandıran bir kanca, ardından değer veren 3-6 kısa paragraf/madde, sonda soru veya eylem çağrısı. Uygun yerlerde emoji kullan.
- "hashtags": 8-15 adet, # işaretiyle, Türkçe ağırlıklı, konuyla alakalı, popüler ve niş karışık.
- Marka tonu: {$style['tone']}. Genel his: {$style['mood']}.
- Uydurma istatistik veya sağlık/finans konusunda yanıltıcı iddia kullanma.
TXT;

        $user = "Format: {$format}\n\nKonu: {$topic}\n".($brief ? "Ek bilgi / marka notları: {$brief}\n" : '')."\n{$voice}";

        $data = $this->claude->json($system, [ClaudeClient::text($user)], $this->schema());

        $data['scenes'] = array_values(array_map(fn ($s) => [
            'text' => trim($s['text'] ?? ''),
            'voiceover' => $voiceover ? trim($s['voiceover'] ?? '') : '',
            'image_prompt' => trim($s['image_prompt'] ?? ''),
            'motion_prompt' => trim($s['motion_prompt'] ?? ''),
            'duration' => max(2.0, min(8.0, (float) ($s['duration'] ?? 3.5))),
        ], $data['scenes'] ?? []));

        $data['hashtags'] = array_values(array_map(
            fn ($h) => '#'.ltrim(str_replace(' ', '', $h), '#'),
            $data['hashtags'] ?? []
        ));

        return $data;
    }

    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'description' => 'İçeriğin kısa iç başlığı'],
                'hook' => ['type' => 'string'],
                'scenes' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'text' => ['type' => 'string'],
                            'voiceover' => ['type' => 'string'],
                            'image_prompt' => ['type' => 'string'],
                            'motion_prompt' => ['type' => 'string'],
                            'duration' => ['type' => 'number'],
                        ],
                        'required' => ['text', 'voiceover', 'image_prompt', 'motion_prompt', 'duration'],
                        'additionalProperties' => false,
                    ],
                ],
                'caption' => ['type' => 'string'],
                'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['title', 'hook', 'scenes', 'caption', 'hashtags'],
            'additionalProperties' => false,
        ];
    }
}
