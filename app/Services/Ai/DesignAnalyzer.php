<?php

namespace App\Services\Ai;

use App\Models\Template;

/** Örnek tasarım görselini inceleyip şablon stil ayarlarını çıkarır. */
class DesignAnalyzer
{
    public function __construct(private ClaudeClient $claude) {}

    public function analyze(string $absoluteImagePath): array
    {
        if (config('content.fake')) {
            return array_merge(Template::defaultStyle(), ['notes' => 'Sahte mod: varsayılan stil döndürüldü.']);
        }

        $fonts = array_keys(config('content.fonts'));
        $fontList = implode(', ', $fonts);

        $system = <<<TXT
Sen bir marka tasarımcısısın. Sana bir Instagram gönderi/reels tasarım örneği verilecek.
Bu tasarımı, otomatik video/gönderi üreten bir sistemin yeniden üretebileceği stil ayarlarına dönüştür.

- Renkleri tasarımdan hex kodu olarak çıkar: primary (ana koyu/zemin rengi, metin kutusu rengi), accent (vurgu rengi), text (ana metin rengi), highlight_text (accent zemin üzerindeki metin rengi).
- Yazı tipini şu listeden en yakın olanla eşleştir: {$fontList}. "font" başlıklar için, "secondary_font" küçük metin için.
- text_position: metnin dikey konumu. text_align: hizalama.
- box_style: none (düz metin, gölgeli), solid (tam genişlik düz kutu), rounded (yuvarlak köşeli kutu), gradient (alttan/üstten koyu geçiş), outline_text (konturlu metin), highlight (kutusuz metin; vurgulu kelimeler accent renkli hap/etiket içinde).
- font_scale: 0.7 (küçük, zarif) ile 1.4 (çok büyük, iddialı) arası.
- image_style: görsellerin fotoğraf/illüstrasyon tarzını anlatan İNGİLİZCE kısa görsel üretim stili (ör. "flat pastel vector illustration" veya "moody cinematic photo, warm tones").
- mood ve tone: Türkçe kısa tanımlar.
- notes: Tasarımda neyi gördüğünü ve neyi nasıl eşlediğini Türkçe 2-3 cümleyle açıkla.
TXT;

        $hex = ['type' => 'string', 'description' => '#RRGGBB'];

        $schema = [
            'type' => 'object',
            'properties' => [
                'palette' => [
                    'type' => 'object',
                    'properties' => ['primary' => $hex, 'accent' => $hex, 'text' => $hex, 'highlight_text' => $hex],
                    'required' => ['primary', 'accent', 'text', 'highlight_text'],
                    'additionalProperties' => false,
                ],
                'font' => ['type' => 'string', 'enum' => $fonts],
                'secondary_font' => ['type' => 'string', 'enum' => $fonts],
                'text_position' => ['type' => 'string', 'enum' => ['top', 'center', 'bottom']],
                'text_align' => ['type' => 'string', 'enum' => ['left', 'center']],
                'box_style' => ['type' => 'string', 'enum' => ['none', 'solid', 'rounded', 'gradient', 'outline_text', 'highlight']],
                'box_opacity' => ['type' => 'number'],
                'font_scale' => ['type' => 'number'],
                'uppercase' => ['type' => 'boolean'],
                'image_style' => ['type' => 'string'],
                'mood' => ['type' => 'string'],
                'tone' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['palette', 'font', 'secondary_font', 'text_position', 'text_align', 'box_style', 'box_opacity', 'font_scale', 'uppercase', 'image_style', 'mood', 'tone', 'notes'],
            'additionalProperties' => false,
        ];

        $data = $this->claude->json($system, [
            ClaudeClient::imageFromPath($absoluteImagePath),
            ClaudeClient::text('Bu tasarımın stil ayarlarını çıkar.'),
        ], $schema, 8000);

        $data['box_opacity'] = max(0, min(1, (float) $data['box_opacity']));
        $data['font_scale'] = max(0.6, min(1.5, (float) $data['font_scale']));

        return $data;
    }
}
