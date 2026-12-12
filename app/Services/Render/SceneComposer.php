<?php

namespace App\Services\Render;

use GdImage;
use RuntimeException;

/**
 * Şablon stiline göre sahne katmanlarını çizer (GD):
 *  - background(): kaynak görseli hedef boyuta "cover" kırpar
 *  - overlay(): şeffaf PNG üzerinde metin kutusu, vurgulu kelimeler, ilerleme çubuğu, logo/kullanıcı adı
 */
class SceneComposer
{
    public function background(string $sourcePath, int $w, int $h): GdImage
    {
        $src = @imagecreatefromstring(file_get_contents($sourcePath));
        if (! $src) {
            throw new RuntimeException("Görsel okunamadı: {$sourcePath}");
        }

        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = max($w / $sw, $h / $sh);
        $cw = (int) round($w / $scale);
        $ch = (int) round($h / $scale);
        $sx = (int) (($sw - $cw) / 2);
        $sy = (int) (($sh - $ch) / 2);

        $dst = imagecreatetruecolor($w, $h);
        imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $w, $h, $cw, $ch);

        return $dst;
    }

    /** API kullanmadan deneme için gradyan arka plan. */
    public function placeholder(array $style, int $seed, int $w, int $h): GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        [$r1, $g1, $b1] = $this->rgb($style['palette']['primary']);
        [$r2, $g2, $b2] = $this->rgb($style['palette']['accent']);

        for ($y = 0; $y < $h; $y++) {
            $t = $y / $h;
            $c = imagecolorallocate($im, (int) ($r1 + ($r2 - $r1) * $t * 0.6), (int) ($g1 + ($g2 - $g1) * $t * 0.6), (int) ($b1 + ($b2 - $b1) * $t * 0.6));
            imageline($im, 0, $y, $w, $y, $c);
        }

        mt_srand($seed);
        imagealphablending($im, true);
        for ($i = 0; $i < 7; $i++) {
            $c = imagecolorallocatealpha($im, 255, 255, 255, mt_rand(105, 120));
            $d = mt_rand((int) ($w * 0.2), (int) ($w * 0.8));
            imagefilledellipse($im, mt_rand(0, $w), mt_rand(0, $h), $d, $d, $c);
        }
        mt_srand();

        return $im;
    }

    /**
     * Metnin animasyon süresini (sn) döndürür; animasyonsuz stillerde 0.
     */
    public function animationLength(array $style, string $text): float
    {
        $anim = $style['text_animation'] ?? 'pop';
        if ($anim === 'none') {
            return 0.0;
        }
        if ($anim === 'fade') {
            return 0.7;
        }
        $n = count($this->tokenize($text, false, false));
        [$delay, $stagger, $dur] = $this->timing($n);

        return $delay + max(0, $n - 1) * $stagger + $dur + 0.05;
    }

    /**
     * Animasyonlu yazı katmanını kare kare PNG olarak yazar.
     *
     * @return array{pattern:string, frames:int}
     */
    public function overlayFrames(array $style, string $text, int $w, int $h, int $index, int $total, ?string $logoPath, bool $isReel, string $dir, string $prefix, int $fps): array
    {
        $length = $this->animationLength($style, $text);
        $frames = max(1, (int) ceil($length * $fps) + 1);

        for ($f = 0; $f < $frames; $f++) {
            $time = $frames === 1 ? null : $f / $fps;
            $im = $this->overlay($style, $text, $w, $h, $index, $total, $logoPath, $isReel, $time);
            imagesavealpha($im, true);
            imagepng($im, sprintf('%s/%s_%03d.png', $dir, $prefix, $f), 1);
            imagedestroy($im);
        }

        return ['pattern' => "{$dir}/{$prefix}_%03d.png", 'frames' => $frames];
    }

    /**
     * @param  array  $style  Template::resolvedStyle()
     * @param  string  $text  *yıldızlı* kelimeler vurgulanır
     * @param  float|null  $time  animasyon zamanı (sn); null = son hali
     */
    public function overlay(array $style, string $text, int $w, int $h, int $index, int $total, ?string $logoPath, bool $isReel, ?float $time = null): GdImage
    {
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));

        $font = $this->fontPath($style['font']);
        $words = $this->tokenize($text, (bool) $style['uppercase'], (bool) $style['highlight_keywords']);

        $margin = (int) ($w * 0.08);
        $maxWidth = $w - 2 * $margin;
        $condensed = in_array($style['font'], ['BebasNeue', 'Anton'], true);
        $size = $w * 0.062 * (float) $style['font_scale'] * ($condensed ? 1.35 : 1.0);

        // Metin sığana kadar küçült
        while (true) {
            $layout = $this->layout($words, $font, $size, $maxWidth);
            $blockH = count($layout['lines']) * $layout['lineH'];
            $fits = count($layout['lines']) <= 5 && $blockH <= $h * 0.38;
            if ($fits || $size <= 18) {
                break;
            }
            $size *= 0.93;
        }

        $lines = $layout['lines'];
        $lineH = $layout['lineH'];
        $blockH = count($lines) * $lineH;
        $blockW = max(array_column($lines, 'width') ?: [0]);

        // Reels'te üst ve alt kısımlar Instagram arayüzüyle örtülür: güvenli alan
        $safeTop = $isReel ? $h * 0.15 : $h * 0.10;
        $safeBottom = $isReel ? $h * 0.24 : $h * 0.09;

        $top = match ($style['text_position']) {
            'top' => (int) $safeTop,
            'center' => (int) (($h - $blockH) / 2),
            default => (int) ($h - $safeBottom - $blockH),
        };

        $primary = $style['palette']['primary'];
        $boxIn = $time === null ? 1.0 : min(1.0, $time / 0.25); // kutu ilk 0.25 sn'de belirir
        $opacity = (float) $style['box_opacity'] * $boxIn;
        $pad = (int) ($size * 0.55);

        // 1) Kutu / gradyan (blending kapalı: üst üste binen şekiller koyulaşmasın)
        if ($opacity > 0) {
            switch ($style['box_style']) {
                case 'gradient':
                    $this->gradient($im, $primary, $opacity, $style['text_position'], $top, $blockH, $w, $h);
                    break;
                case 'solid':
                    $this->rect($im, 0, $top - $pad, $w, $top + $blockH + $pad, $primary, $opacity);
                    break;
                case 'rounded':
                    $x1 = $style['text_align'] === 'left' ? $margin - $pad : (int) (($w - $blockW) / 2) - $pad;
                    $this->roundedRect($im, $x1, $top - $pad, $x1 + $blockW + 2 * $pad, $top + $blockH + $pad, (int) ($size * 0.45), $primary, $opacity);
                    break;
                default:
                    // Kutusuz stiller: parlak görsellerde okunurluk için hafif koyu geçiş
                    $this->gradient($im, '#000000', 0.42 * $boxIn, $style['text_position'] === 'center' ? 'center_soft' : $style['text_position'], $top, $blockH, $w, $h);
            }
        }

        imagealphablending($im, true);

        // 2) Metin (kelime bazlı animasyon)
        $space = $layout['space'];
        $asc = $layout['asc'];
        $desc = $layout['desc'];
        $anim = $style['text_animation'] ?? 'pop';
        $wordCount = array_sum(array_map(fn ($l) => count($l['words']), $lines));
        $wi = 0;

        foreach ($lines as $i => $line) {
            $x = $style['text_align'] === 'left' ? $margin : (int) (($w - $line['width']) / 2);
            $baseline = (int) ($top + $i * $lineH + $asc + ($lineH - $asc - $desc) / 2);

            $placed = [];
            foreach ($line['words'] as $j => $word) {
                if ($j > 0 && ! $word['glue']) {
                    $x += $space;
                }
                $state = $this->wordState($anim, $wi++, $wordCount, $time, $size);
                $placed[] = $word + ['x' => $x] + $state;
                $x += $word['w'];
            }

            // highlight: art arda vurgulu kelimeler tek etikette birleşir; etiket, ilk kelimesiyle birlikte belirir
            if ($style['box_style'] === 'highlight') {
                $run = null;
                foreach ([...$placed, null] as $word) {
                    if ($word && $word['hl']) {
                        $run = $run ? [...$run, 'x2' => $word['x'] + $word['w']] : ['x1' => $word['x'], 'x2' => $word['x'] + $word['w'], 's' => $word['s'], 'a' => $word['a'], 'dy' => $word['dy']];

                        continue;
                    }
                    if ($run && $run['a'] > 0) {
                        $px = (int) ($size * 0.13);
                        $y1 = $baseline - $asc - (int) ($size * 0.14) + $run['dy'];
                        $y2 = $baseline + $desc + (int) ($size * 0.04) + $run['dy'];
                        [$x1, $x2, $y1, $y2] = $this->scaleBox($run['x1'] - $px, $run['x2'] + $px, $y1, $y2, $run['s']);
                        $this->roundedRect($im, $x1, $y1, $x2, $y2, (int) ($size * 0.2 * $run['s']), $style['palette']['accent'], $run['a'], true);
                    }
                    $run = null;
                }
            }

            foreach ($placed as $word) {
                if ($word['a'] <= 0) {
                    continue;
                }

                // Kelimeyi kendi merkezi etrafında ölçekle
                $s = $word['s'];
                $ws = $size * $s;
                $wx = (int) round($word['x'] + $word['w'] * (1 - $s) / 2);
                $cy = $baseline - $asc / 2 + $word['dy'];
                $by = (int) round($cy + $asc * $s / 2);
                $a = $word['a'];

                $textHex = $word['hl'] ? ($style['box_style'] === 'highlight' ? $style['palette']['highlight_text'] : $style['palette']['accent']) : $style['palette']['text'];
                $color = $this->color($im, $textHex, $a);
                $shadow = imagecolorallocatealpha($im, 0, 0, 0, (int) (127 - 52 * $a));

                if ($style['box_style'] === 'outline_text') {
                    $stroke = $this->color($im, $primary, $a);
                    $r = max(2, (int) ($ws * 0.07));
                    for ($deg = 0; $deg < 360; $deg += 30) {
                        imagettftext($im, $ws, 0, $wx + (int) round($r * cos(deg2rad($deg))), $by + (int) round($r * sin(deg2rad($deg))), $stroke, $font, $word['t']);
                    }
                } elseif (in_array($style['box_style'], ['none', 'gradient'], true) || ($style['box_style'] === 'highlight' && ! $word['hl'])) {
                    imagettftext($im, $ws, 0, $wx + 3, $by + 4, $shadow, $font, $word['t']);
                }

                imagettftext($im, $ws, 0, $wx, $by, $color, $font, $word['t']);
            }
        }

        // 3) İlerleme çubuğu
        if ($style['show_progress'] && $total > 1) {
            $this->progress($im, $style['palette']['accent'], $index, $total, $w);
        }

        // 4) Logo + kullanıcı adı
        $this->branding($im, $style, $logoPath, $w, $h, $isReel);

        return $im;
    }

    /** @return array{0:float,1:float,2:float} [ilk gecikme, kelimeler arası, kelime süresi] */
    private function timing(int $n): array
    {
        return [0.12, min(0.09, 1.0 / max(1, $n)), 0.32];
    }

    /** @return array{s:float, a:float, dy:int} ölçek, opaklık, dikey kayma */
    private function wordState(string $anim, int $i, int $n, ?float $time, float $size): array
    {
        if ($time === null || $anim === 'none') {
            return ['s' => 1.0, 'a' => 1.0, 'dy' => 0];
        }

        if ($anim === 'fade') {
            $p = $this->clamp(($time - 0.2) / 0.45);

            return ['s' => 1.0, 'a' => $p, 'dy' => 0];
        }

        [$delay, $stagger, $dur] = $this->timing($n);
        $p = $this->clamp(($time - $delay - $i * $stagger) / $dur);

        return match ($anim) {
            'typewriter' => ['s' => 1.0, 'a' => $p > 0 ? 1.0 : 0.0, 'dy' => 0],
            'rise' => ['s' => 1.0, 'a' => $this->clamp($p * 2), 'dy' => (int) round((1 - $this->easeOutCubic($p)) * $size * 0.7)],
            default => ['s' => 0.35 + 0.65 * $this->easeOutBack($p), 'a' => $this->clamp($p * 3), 'dy' => 0], // pop
        };
    }

    private function scaleBox(int $x1, int $x2, int $y1, int $y2, float $s): array
    {
        $cx = ($x1 + $x2) / 2;
        $cy = ($y1 + $y2) / 2;

        return [(int) ($cx - ($cx - $x1) * $s), (int) ($cx + ($x2 - $cx) * $s), (int) ($cy - ($cy - $y1) * $s), (int) ($cy + ($y2 - $cy) * $s)];
    }

    private function clamp(float $v): float
    {
        return max(0.0, min(1.0, $v));
    }

    private function easeOutCubic(float $p): float
    {
        return 1 - (1 - $p) ** 3;
    }

    private function easeOutBack(float $p): float
    {
        $c1 = 1.3;
        $c3 = $c1 + 1;

        return 1 + $c3 * ($p - 1) ** 3 + $c1 * ($p - 1) ** 2;
    }

    public function composite(GdImage $bg, GdImage $overlay): GdImage
    {
        $out = imagecreatetruecolor(imagesx($bg), imagesy($bg));
        imagecopy($out, $bg, 0, 0, 0, 0, imagesx($bg), imagesy($bg));
        imagealphablending($out, true);
        imagecopy($out, $overlay, 0, 0, 0, 0, imagesx($overlay), imagesy($overlay));

        return $out;
    }

    public function savePng(GdImage $im, string $path): void
    {
        imagesavealpha($im, true);
        imagepng($im, $path, 6);
    }

    public function saveJpg(GdImage $im, string $path): void
    {
        imagejpeg($im, $path, 92);
    }

    // ---------------------------------------------------------------------

    /** @return array<int, array{t:string, hl:bool}> */
    private function tokenize(string $text, bool $uppercase, bool $highlight): array
    {
        if ($uppercase) {
            // Türkçe büyük harf: i→İ, ı→I
            $text = mb_strtoupper(str_replace(['i', 'ı'], ['İ', 'I'], $text), 'UTF-8');
        }

        $words = [];
        $hl = false;
        $glue = false; // önceki parçayla arasında boşluk yoksa kelimeye yapıştır (ör. "*başla*," → "başla,")
        foreach (preg_split('/(\*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $part) {
            if ($part === '*') {
                $hl = ! $hl;

                continue;
            }
            $tokens = preg_split('/\s+/u', trim($part), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($tokens as $k => $t) {
                $words[] = ['t' => $t, 'hl' => $highlight && $hl, 'glue' => $k === 0 && $glue && $words && ! preg_match('/^\s/u', $part)];
            }
            $glue = $part !== '' && ! preg_match('/\s$/u', $part);
        }

        return $words;
    }

    private function layout(array $words, string $font, float $size, int $maxWidth): array
    {
        $m = imagettfbbox($size, 0, $font, 'ÇĞİÖŞÜÂgjpqy');
        $asc = -$m[7];
        $desc = $m[1];
        $space = $this->textWidth($font, $size, 'a a') - $this->textWidth($font, $size, 'aa');

        $lines = [];
        $current = ['words' => [], 'width' => 0];
        foreach ($words as $word) {
            $word['w'] = $this->textWidth($font, $size, $word['t']);
            $newWidth = $current['width'] + ($current['words'] && ! $word['glue'] ? $space : 0) + $word['w'];
            if ($current['words'] && $newWidth > $maxWidth && ! $word['glue']) {
                $lines[] = $current;
                $current = ['words' => [$word], 'width' => $word['w']];
            } else {
                $current['words'][] = $word;
                $current['width'] = $newWidth;
            }
        }
        if ($current['words']) {
            $lines[] = $current;
        }

        return ['lines' => $lines, 'asc' => $asc, 'desc' => $desc, 'lineH' => (int) (($asc + $desc) * 1.12), 'space' => $space];
    }

    private function textWidth(string $font, float $size, string $text): int
    {
        $b = imagettfbbox($size, 0, $font, $text);

        return $b[2] - $b[0];
    }

    private function gradient(GdImage $im, string $hex, float $opacity, string $position, int $top, int $blockH, int $w, int $h): void
    {
        [$r, $g, $b] = $this->rgb($hex);
        $maxAlpha = 127 - (int) (127 * $opacity);

        if ($position === 'center_soft') {
            // Metin bloğunun etrafında yumuşak bant
            $fade = (int) ($h * 0.12);
            for ($y = max(0, $top - $fade); $y < min($h, $top + $blockH + $fade); $y++) {
                $d = $y < $top ? ($top - $y) / $fade : ($y > $top + $blockH ? ($y - $top - $blockH) / $fade : 0);
                imageline($im, 0, $y, $w, $y, imagecolorallocatealpha($im, $r, $g, $b, (int) (127 - (127 - $maxAlpha) * (1 - $d))));
            }

            return;
        }

        if ($position === 'center') {
            $c = imagecolorallocatealpha($im, $r, $g, $b, 127 - (int) (127 * $opacity * 0.6));
            imagefilledrectangle($im, 0, 0, $w, $h, $c);

            return;
        }

        $fade = (int) ($h * 0.22);
        if ($position === 'top') {
            $solidEnd = $top + $blockH;
            for ($y = 0; $y < min($h, $solidEnd + $fade); $y++) {
                $t = $y <= $solidEnd ? 1 : 1 - ($y - $solidEnd) / $fade;
                imageline($im, 0, $y, $w, $y, imagecolorallocatealpha($im, $r, $g, $b, (int) (127 - (127 - $maxAlpha) * $t)));
            }

            return;
        }

        $solidStart = $top;
        for ($y = max(0, $solidStart - $fade); $y < $h; $y++) {
            $t = $y >= $solidStart ? 1 : 1 - ($solidStart - $y) / $fade;
            imageline($im, 0, $y, $w, $y, imagecolorallocatealpha($im, $r, $g, $b, (int) (127 - (127 - $maxAlpha) * $t)));
        }
    }

    private function rect(GdImage $im, int $x1, int $y1, int $x2, int $y2, string $hex, float $opacity): void
    {
        [$r, $g, $b] = $this->rgb($hex);
        imagefilledrectangle($im, $x1, $y1, $x2, $y2, imagecolorallocatealpha($im, $r, $g, $b, 127 - (int) (127 * $opacity)));
    }

    private function roundedRect(GdImage $im, int $x1, int $y1, int $x2, int $y2, int $radius, string $hex, float $opacity, bool $blend = false): void
    {
        [$r, $g, $b] = $this->rgb($hex);
        $c = imagecolorallocatealpha($im, $r, $g, $b, 127 - (int) (127 * $opacity));
        $radius = min($radius, (int) (($x2 - $x1) / 2), (int) (($y2 - $y1) / 2));

        // Yarı saydam şekil parçaları üst üste binince koyulaşmasın diye blending kapalı çizilir.
        // Opak (blend=true) çizimde sorun yok; zaten açık bırakıyoruz.
        if (! $blend) {
            imagealphablending($im, false);
        }
        imagefilledrectangle($im, $x1 + $radius, $y1, $x2 - $radius, $y2, $c);
        imagefilledrectangle($im, $x1, $y1 + $radius, $x2, $y2 - $radius, $c);
        foreach ([[$x1 + $radius, $y1 + $radius], [$x2 - $radius, $y1 + $radius], [$x1 + $radius, $y2 - $radius], [$x2 - $radius, $y2 - $radius]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, $radius * 2, $radius * 2, $c);
        }
    }

    private function progress(GdImage $im, string $accentHex, int $index, int $total, int $w): void
    {
        $margin = 40;
        $gap = 8;
        $y = 28;
        $segW = ($w - 2 * $margin - ($total - 1) * $gap) / $total;
        $on = $this->color($im, $accentHex);
        $off = imagecolorallocatealpha($im, 255, 255, 255, 80);

        for ($i = 0; $i < $total; $i++) {
            $x = (int) ($margin + $i * ($segW + $gap));
            imagefilledrectangle($im, $x, $y, (int) ($x + $segW), $y + 6, $i <= $index ? $on : $off);
        }
    }

    private function branding(GdImage $im, array $style, ?string $logoPath, int $w, int $h, bool $isReel): void
    {
        $handle = trim((string) ($style['handle'] ?? ''));
        $y = (int) ($h * ($isReel ? 0.075 : 0.05));
        $x = 50;

        if ($logoPath && is_file($logoPath) && ($logo = @imagecreatefromstring(file_get_contents($logoPath)))) {
            $lh = (int) ($h * 0.045);
            $lw = (int) (imagesx($logo) * $lh / imagesy($logo));
            imagecopyresampled($im, $logo, $x, $y - (int) ($lh / 2), 0, 0, $lw, $lh, imagesx($logo), imagesy($logo));
            $x += $lw + 18;
        }

        if ($handle !== '') {
            $font = $this->fontPath($style['secondary_font']);
            $size = $w * 0.024;
            $b = imagettfbbox($size, 0, $font, $handle);
            $tw = $b[2] - $b[0];
            $tx = $x === 50 ? (int) (($w - $tw) / 2) : $x;
            $ty = $y + (int) ((-$b[7]) / 2);
            imagettftext($im, $size, 0, $tx + 2, $ty + 2, imagecolorallocatealpha($im, 0, 0, 0, 80), $font, $handle);
            [$r, $g, $bb] = $this->rgb($style['palette']['text']);
            imagettftext($im, $size, 0, $tx, $ty, imagecolorallocatealpha($im, $r, $g, $bb, 20), $font, $handle);
        }
    }

    private function fontPath(string $key): string
    {
        $fonts = config('content.fonts');
        $file = $fonts[$key] ?? reset($fonts);

        return resource_path("fonts/{$file}");
    }

    private function color(GdImage $im, string $hex, float $opacity = 1.0): int
    {
        [$r, $g, $b] = $this->rgb($hex);

        return imagecolorallocatealpha($im, $r, $g, $b, (int) round(127 * (1 - $this->clamp($opacity))));
    }

    /** @return array{0:int,1:int,2:int} */
    private function rgb(string $hex): array
    {
        $hex = ltrim(trim($hex), '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        if (! preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = '000000';
        }

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }
}
