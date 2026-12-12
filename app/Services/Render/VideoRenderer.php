<?php

namespace App\Services\Render;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Sahne görsellerini FFmpeg ile 9:16 reels videosuna dönüştürür:
 * Ken Burns hareketi + metin katmanı fade-in + sahneler arası xfade geçişleri + seslendirme + müzik.
 */
class VideoRenderer
{
    /** Tempo profilleri: kamera hareketleri, geçişler, geçiş süresi */
    private const TEMPOS = [
        'calm' => [
            'motions' => ['zoom_in', 'pan_right', 'zoom_out', 'pan_left'],
            'transitions' => ['fade', 'smoothleft', 'smoothup', 'fadeblack', 'circleopen', 'slideleft'],
            'transition' => 0.5,
            'zoom' => 0.12,
        ],
        'energetic' => [
            'motions' => ['punch_in', 'pan_right', 'zoom_in', 'punch_in', 'pan_left', 'zoom_out'],
            'transitions' => ['zoomin', 'slideleft', 'fadewhite', 'slideup', 'circleopen', 'wiperight', 'radial'],
            'transition' => 0.35,
            'zoom' => 0.22,
        ],
    ];

    public static function transitionDuration(string $tempo): float
    {
        return (self::TEMPOS[$tempo] ?? self::TEMPOS['energetic'])['transition'];
    }

    /**
     * @param  array<int, array{bg:string, overlay:string, animated?:bool, duration:float, voice?:?string}>  $scenes  overlay: PNG yolu ya da kare deseni (%03d)
     * @return float toplam süre (sn)
     */
    public function render(array $scenes, string $output, string $workDir, int $w, int $h, ?string $musicPath, string $transition = 'mixed', string $tempo = 'energetic'): float
    {
        $fps = (int) config('content.video.fps');
        $profile = self::TEMPOS[$tempo] ?? self::TEMPOS['energetic'];
        $t = $profile['transition'];
        $n = count($scenes);
        if ($n === 0) {
            throw new RuntimeException('Render edilecek sahne yok.');
        }

        // 1) Her sahne için ayrı klip
        $clips = [];
        foreach ($scenes as $i => $scene) {
            $clip = "{$workDir}/clip_{$i}.mp4";
            $motion = $profile['motions'][$i % count($profile['motions'])];
            $this->renderClip($scene['bg'], $scene['overlay'], (bool) ($scene['animated'] ?? false), $scene['duration'], $motion, $profile['zoom'], $clip, $w, $h, $fps, (bool) ($scene['bg_video'] ?? false));
            $clips[] = $clip;
        }

        // 2) Geçiş zamanlamaları
        $starts = [0.0];
        $acc = $scenes[0]['duration'];
        for ($k = 1; $k < $n; $k++) {
            $starts[$k] = $acc - $k * $t;
            $acc += $scenes[$k]['duration'];
        }
        $total = round($acc - ($n - 1) * $t, 3);

        // 3) Birleştirme komutu
        $cmd = [config('content.ffmpeg'), '-y', '-hide_banner', '-loglevel', 'error'];
        foreach ($clips as $clip) {
            array_push($cmd, '-i', $clip);
        }

        $filters = [];
        $last = '[0:v]';
        for ($k = 1; $k < $n; $k++) {
            $name = $transition === 'mixed' ? $profile['transitions'][($k - 1) % count($profile['transitions'])] : $transition;
            $out = $k === $n - 1 ? '[vout]' : "[x{$k}]";
            $filters[] = sprintf('%s[%d:v]xfade=transition=%s:duration=%s:offset=%s%s', $last, $k, $name, $t, round($starts[$k], 3), $out);
            $last = $out;
        }
        if ($n === 1) {
            $filters[] = '[0:v]null[vout]';
        }

        // Ses: sahne seslendirmeleri + müzik
        $voices = [];
        foreach ($scenes as $i => $scene) {
            if (! empty($scene['voice'])) {
                $voices[] = ['path' => $scene['voice'], 'at' => $starts[$i] + ($i === 0 ? 0.15 : $t * 0.6)];
            }
        }
        $this->mixAudio($cmd, $filters, $n, $voices, $musicPath, $total);

        array_push($cmd,
            '-filter_complex', implode(';', $filters),
            '-map', '[vout]', '-map', '[aout]',
            '-c:v', 'libx264', '-preset', 'medium', '-crf', '20', '-profile:v', 'high', '-pix_fmt', 'yuv420p', '-r', (string) $fps,
            '-c:a', 'aac', '-b:a', '192k', '-ar', '44100',
            '-t', (string) $total,
            '-movflags', '+faststart',
            $output,
        );

        $this->run($cmd, 900);

        foreach ($clips as $clip) {
            @unlink($clip);
        }

        return $total;
    }

    /**
     * Seslendirmeleri zamanına yerleştirir, müziği (seslendirme varsa kısık) ekler ve [aout] üretir.
     *
     * @param  array<int, array{path:string, at:float}>  $voices
     */
    private function mixAudio(array &$cmd, array &$filters, int $inputIndex, array $voices, ?string $musicPath, float $total): void
    {
        $labels = [];
        foreach ($voices as $k => $voice) {
            array_push($cmd, '-i', $voice['path']);
            $delay = (int) round($voice['at'] * 1000);
            $filters[] = "[{$inputIndex}:a]aresample=44100,aformat=channel_layouts=stereo,adelay={$delay}|{$delay}[a{$k}]";
            $labels[] = "[a{$k}]";
            $inputIndex++;
        }

        if ($musicPath) {
            array_push($cmd, '-stream_loop', '-1', '-i', $musicPath);
            $vol = $voices ? 0.13 : 0.7;
            $fadeStart = max(0, $total - 1.5);
            $filters[] = "[{$inputIndex}:a]aresample=44100,aformat=channel_layouts=stereo,atrim=0:{$total},volume={$vol},afade=t=in:d=0.4,afade=t=out:st={$fadeStart}:d=1.5[music]";
            $labels[] = '[music]';
            $inputIndex++;
        }

        if ($labels) {
            $filters[] = implode('', $labels).'amix=inputs='.count($labels).':duration=longest:normalize=0,alimiter=limit=0.95,apad,atrim=0:'.$total.'[aout]';
        } else {
            // Sessiz ses kanalı: bazı oynatıcılar/platformlar ses izi bekler
            array_push($cmd, '-f', 'lavfi', '-t', (string) $total, '-i', 'anullsrc=channel_layout=stereo:sample_rate=44100');
            $filters[] = "[{$inputIndex}:a]anull[aout]";
        }
    }

    /** Klibin son karesini PNG olarak çıkarır (bir sonraki çekimin başlangıç karesi). */
    public function lastFrame(string $clip, string $png): void
    {
        $this->run([config('content.ffmpeg'), '-y', '-hide_banner', '-loglevel', 'error', '-sseof', '-0.3', '-i', $clip, '-update', '1', $png], 60);
        if (! is_file($png)) {
            throw new RuntimeException('Klibin son karesi alınamadı.');
        }
    }

    public function videoDuration(string $path): float
    {
        return $this->audioDuration($path); // format süresi, video için de geçerli
    }

    /**
     * Zincirlenmiş çekimleri tek parça, kesintisiz arka plan videosuna birleştirir.
     * Video anlatımdan kısa kalırsa son kare tutulur.
     *
     * @param  array<int, string>  $clips
     */
    public function stitch(array $clips, string $out, int $w, int $h, float $total): void
    {
        $fps = (int) config('content.video.fps');
        $cmd = [config('content.ffmpeg'), '-y', '-hide_banner', '-loglevel', 'error'];
        $filters = [];
        $labels = '';
        $have = 0.0;
        foreach ($clips as $i => $clip) {
            $have += $this->videoDuration($clip);
            array_push($cmd, '-an', '-i', $clip);
            // Sonraki çekimin ilk karesi öncekinin son karesiyle aynı: tekrar etmesin
            $trim = $i > 0 ? 'trim=start_frame=1,setpts=PTS-STARTPTS,' : '';
            $filters[] = sprintf('[%d:v]%sscale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,fps=%d,setsar=1,format=yuv420p[c%d]', $i, $trim, $w, $h, $w, $h, $fps, $i);
            $labels .= "[c{$i}]";
        }
        // Anlatım kliplerden uzunsa (ör. ses değiştirildi) animasyon en fazla %30 yavaşlatılır, kalan süre son karede bekler
        $stretch = $have > 0 ? min(1.3, max(1.0, $total / $have)) : 1.0;
        $slow = $stretch > 1.0 ? sprintf('setpts=%.4f*PTS,fps=%d,', $stretch, $fps) : '';
        $filters[] = $labels.'concat=n='.count($clips).':v=1:a=0,'.$slow.'tpad=stop_mode=clone:stop_duration='.ceil($total).'[v]';

        array_push($cmd, '-filter_complex', implode(';', $filters), '-map', '[v]', '-t', (string) $total,
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '16', '-pix_fmt', 'yuv420p', $out);
        $this->run($cmd, 600);
    }

    /**
     * Hikâye videosu: kesintisiz arka plan üzerine anlatımla eş zamanlı altyazılar.
     *
     * @param  array<int, array{overlay:string, animated:bool, start:float, duration:float, voice:?string}>  $segments
     * @return float toplam süre
     */
    public function story(array $segments, string $background, string $output, string $workDir, int $w, int $h, ?string $musicPath): float
    {
        $fps = (int) config('content.video.fps');
        $total = round(array_sum(array_column($segments, 'duration')), 3);

        $cmd = [config('content.ffmpeg'), '-y', '-hide_banner', '-loglevel', 'error'];
        $filters = [];
        $labels = '';
        $voices = [];
        foreach ($segments as $i => $seg) {
            $clip = "{$workDir}/seg_{$i}.mp4";
            $this->renderClip($background, $seg['overlay'], $seg['animated'], $seg['duration'], 'none', 0, $clip, $w, $h, $fps, true, $seg['start']);
            array_push($cmd, '-i', $clip);
            $labels .= "[{$i}:v]";
            if ($seg['voice']) {
                $voices[] = ['path' => $seg['voice'], 'at' => $seg['start'] + 0.1];
            }
        }
        $filters[] = $labels.'concat=n='.count($segments).':v=1:a=0[vout]';
        $this->mixAudio($cmd, $filters, count($segments), $voices, $musicPath, $total);

        array_push($cmd,
            '-filter_complex', implode(';', $filters),
            '-map', '[vout]', '-map', '[aout]',
            '-c:v', 'libx264', '-preset', 'medium', '-crf', '20', '-profile:v', 'high', '-pix_fmt', 'yuv420p', '-r', (string) $fps,
            '-c:a', 'aac', '-b:a', '192k', '-ar', '44100',
            '-t', (string) $total,
            '-movflags', '+faststart',
            $output,
        );
        $this->run($cmd, 900);

        foreach (array_keys($segments) as $i) {
            @unlink("{$workDir}/seg_{$i}.mp4");
        }

        return $total;
    }

    public function audioDuration(string $path): float
    {
        $result = Process::timeout(30)->run([
            config('content.ffprobe'), '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nw=1:nk=1', $path,
        ]);

        return $result->successful() ? (float) trim($result->output()) : 0.0;
    }

    /** Tek sahnelik klip (şablon animasyon önizlemesi için de kullanılır). */
    public function renderClip(string $bg, string $overlay, bool $animated, float $duration, string $motion, float $z, string $out, int $w, int $h, int $fps, bool $bgIsVideo = false, float $bgOffset = 0): void
    {
        $frames = (int) ceil($duration * $fps);

        // zoompan yuvarlama titremesini azaltmak için görsel 2x büyütülür
        [$zoom, $x, $y] = match ($motion) {
            'zoom_in' => ["1+{$z}*on/{$frames}", 'iw/2-(iw/zoom/2)', 'ih/2-(ih/zoom/2)'],
            'zoom_out' => ['1+'.$z."-{$z}*on/{$frames}", 'iw/2-(iw/zoom/2)', 'ih/2-(ih/zoom/2)'],
            // hızlı "vuruş": büyük başlayıp hızla oturur, sonra yavaşça devam eder
            'punch_in' => ['1.04+0.26*pow(max(0,1-on/'.(int) ($fps * 0.6).'),3)+0.06*on/'.$frames, 'iw/2-(iw/zoom/2)', 'ih/2-(ih/zoom/2)'],
            'pan_right' => [(string) (1 + $z * 0.8), "(iw-iw/zoom)*on/{$frames}", 'ih/2-(ih/zoom/2)'],
            'none' => ['1', '0', '0'],
            'pan_left' => [(string) (1 + $z * 0.8), "(iw-iw/zoom)*(1-on/{$frames})", 'ih/2-(ih/zoom/2)'],
        };

        // Animasyonlu katman: kare dizisi, son kare sahne sonuna kadar tutulur
        $ovFilter = $animated
            ? "[1:v]format=rgba,tpad=stop_mode=clone:stop_duration={$duration}[ov]"
            : '[1:v]format=rgba,fade=t=in:st=0.2:d=0.45:alpha=1[ov]';
        $ovInput = $animated
            ? ['-framerate', (string) $fps, '-start_number', '0', '-i', $overlay]
            : ['-loop', '1', '-framerate', (string) $fps, '-t', (string) $duration, '-i', $overlay];

        // Hareketli (YZ video) arka plan: kırp, kare hızını eşitle, kısa kalırsa döngüye al
        $bgFilter = $bgIsVideo
            ? sprintf('[0:v]scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,fps=%d,setsar=1[bg]', $w, $h, $w, $h, $fps)
            : sprintf("[0:v]scale=%d:%d,zoompan=z='%s':x='%s':y='%s':d=%d:s=%dx%d:fps=%d,setsar=1[bg]", $w * 2, $h * 2, $zoom, $x, $y, $frames, $w, $h, $fps);

        $filter = "{$bgFilter};{$ovFilter};[bg][ov]overlay=0:0:format=auto,format=yuv420p[v]";

        $this->run([
            config('content.ffmpeg'), '-y', '-hide_banner', '-loglevel', 'error',
            ...match (true) {
                $bgIsVideo && $bgOffset > 0 => ['-ss', (string) round($bgOffset, 3), '-an', '-i', $bg],
                $bgIsVideo => ['-stream_loop', '-1', '-an', '-i', $bg],
                default => ['-i', $bg],
            },
            ...$ovInput,
            '-filter_complex', $filter,
            '-map', '[v]', '-frames:v', (string) $frames,
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '16', '-pix_fmt', 'yuv420p',
            $out,
        ], 300);
    }

    private function run(array $cmd, int $timeout): void
    {
        $result = Process::timeout($timeout)->run($cmd);
        if ($result->failed()) {
            throw new RuntimeException('FFmpeg hatası: '.mb_substr(trim($result->errorOutput()), -1500));
        }
    }
}
