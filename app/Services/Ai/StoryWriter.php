<?php

namespace App\Services\Ai;

/**
 * Tek sahnede geçen, anlatıcılı kısa çizgi film hikâyesi yazar.
 * Görüntü kesintisiz akar: her çekim bir öncekinin bittiği yerden devam eder.
 */
class StoryWriter
{
    public function __construct(private ClaudeClient $claude) {}

    /**
     * @return array{title:string, character:string, setting:string, opening_image_prompt:string, narration:array<int,array{text:string}>, shots:array<int,array{motion_prompt:string}>, caption:string, hashtags:array<int,string>}
     */
    public function write(string $topic, ?string $brief, array $style, int $shots, string $visualStyle): array
    {
        if (config('content.fake')) {
            return FakeData::story($topic, $shots);
        }

        $seconds = $shots * 5;

        $system = <<<TXT
Sen Türkçe kısa animasyon filmleri yazan bir senarist ve yönetmensin. Instagram Reels için dikey (9:16), yaklaşık {$seconds} saniyelik, anlatıcılı bir çizgi film hikâyesi yazacaksın.

Önemli kısıt: Film TEK BİR SAHNEDE, KESİNTİSİZ geçer. Kamera kesmesi, mekân değişimi veya zaman atlaması yok. Video, her çekimin bir öncekinin son karesinden devam ettiği bir zincirle üretilecek; bu yüzden her çekim bir öncekinin doğal devamı olmalı.

Alanlar:
- "character": ana karakterin İNGİLİZCE, ayrıntılı ve sabit görsel tarifi (tür, renkler, kıyafet/aksesuar, ayırt edici özellikler).
- "setting": mekânın İNGİLİZCE tarifi (tek mekân).
- "opening_image_prompt": filmin İLK KARESİ için İNGİLİZCE görsel üretim promptu: karakter mekânda, hikâyenin başlangıç pozunda. Dikey kompozisyon, karakter kadrajın ortasında ve üst yarısında; alt üçte birlik kısım altyazı için sade. Görselde yazı yok. Stil: {$visualStyle}.
- "shots": tam olarak {$shots} çekim. Her biri için "motion_prompt": yaklaşık 5 saniyede olacak aksiyonu anlatan İNGİLİZCE, tek-iki cümle (karakterin ne yaptığı + kamera hareketi). Abartılı, sevimli, çizgi film gibi hareketler. Her çekim bir öncekinin bittiği pozdan başlar.
- "narration": anlatıcının Türkçe cümleleri, sırayla. Masal anlatır gibi sıcak, duygulu ve canlı bir dil kullan; ünlemler, sorular ve "..." ile duraksamalar doğal bir ritim versin. Seslendirme Eleven v3 ile yapılacak: duyguyu yönlendirmek için cümle başlarına ya da içine İngilizce köşeli parantezli ses işaretleri koy, ör. [excited], [whispers], [curious], [sad], [laughs], [gasps], [sighs], [warmly], [dramatic]. Cümlelerin çoğunda bir işaret olsun, ama abartma (cümle başına en fazla 2). 6-10 kısa cümle, her biri en fazla 12 kelime (işaretler hariç); toplamda {$seconds} saniyede rahatça okunacak uzunlukta. Anlatım çekimlerdeki aksiyonla aynı sırada ilerlesin. İlk cümle merak uyandıran bir kanca olsun, son cümle izleyiciyle konuşsun (takip et, kaydet, yorum yaz). Her cümlede öne çıkan 1-2 kelimeyi *yıldız* içine al (işaretleri değil, kelimeleri).
- "caption": gönderi açıklaması (kanca + kısa özet + soru, uygun emojiler).
- "hashtags": 8-15 Türkçe ağırlıklı hashtag.
- "title": kısa iç başlık.

Marka tonu: {$style['tone']}. Genel his: {$style['mood']}.
TXT;

        $user = "Konu / mesaj: {$topic}\n".($brief ? "Ek bilgi / marka notları: {$brief}\n" : '');

        $data = $this->claude->json($system, [ClaudeClient::text($user)], $this->schema());

        $data['narration'] = array_values(array_filter(array_map(
            fn ($n) => ['text' => trim($n['text'] ?? '')],
            $data['narration'] ?? []
        ), fn ($n) => $n['text'] !== ''));

        $data['shots'] = array_values(array_map(
            fn ($s) => ['motion_prompt' => trim($s['motion_prompt'] ?? '')],
            $data['shots'] ?? []
        ));

        $data['hashtags'] = array_values(array_map(
            fn ($h) => '#'.ltrim(str_replace(' ', '', $h), '#'),
            $data['hashtags'] ?? []
        ));

        return $data;
    }

    /**
     * Var olan anlatıma (metni değiştirmeden) Eleven v3 duygu işaretleri ekler.
     *
     * @param  array<int, string>  $lines
     * @return array<int, string>
     */
    public function addEmotionTags(array $lines): array
    {
        if (config('content.fake') || ! $lines) {
            return $lines;
        }

        $system = 'Sen bir seslendirme yönetmenisin. Türkçe çizgi film anlatımının cümlelerine, Eleven v3 seslendirme modeli için İngilizce köşeli parantezli duygu işaretleri ekle: [excited], [whispers], [curious], [sad], [laughs], [gasps], [sighs], [warmly], [dramatic] gibi. '
            .'Kelimeleri, *yıldızları* ve noktalamayı AYNEN koru; yalnızca işaret ekle ve gerekirse duraksama için "..." koy. Cümle başına en fazla 2 işaret. Aynı sayıda ve aynı sırada cümle döndür.';

        $data = $this->claude->json($system, [ClaudeClient::text(json_encode(['lines' => array_values($lines)], JSON_UNESCAPED_UNICODE))], [
            'type' => 'object',
            'properties' => ['lines' => ['type' => 'array', 'items' => ['type' => 'string']]],
            'required' => ['lines'],
            'additionalProperties' => false,
        ]);

        return count($data['lines'] ?? []) === count($lines) ? array_values($data['lines']) : $lines;
    }

    private function schema(): array
    {
        $line = fn (string $key) => [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [$key => ['type' => 'string']],
                'required' => [$key],
                'additionalProperties' => false,
            ],
        ];

        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'character' => ['type' => 'string'],
                'setting' => ['type' => 'string'],
                'opening_image_prompt' => ['type' => 'string'],
                'shots' => $line('motion_prompt'),
                'narration' => $line('text'),
                'caption' => ['type' => 'string'],
                'hashtags' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['title', 'character', 'setting', 'opening_image_prompt', 'shots', 'narration', 'caption', 'hashtags'],
            'additionalProperties' => false,
        ];
    }
}
