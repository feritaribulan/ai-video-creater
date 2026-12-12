<?php

namespace App\Services;

use App\Models\Content;
use App\Models\Template;
use App\Services\Ai\ElevenLabsClient;
use App\Services\Ai\OpenAiClient;
use App\Services\Ai\ReplicateClient;
use App\Services\Ai\StoryWriter;
use App\Services\Render\SceneComposer;
use App\Services\Render\VideoRenderer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * Çizgi film hikâyesi: tek açılış karesi → anlatım → zincirleme (kesintisiz) animasyon → altyazılı video.
 * Her çekim bir öncekinin son karesinden başlar; böylece görüntü tek sahne gibi akar.
 */
class StoryPipeline
{
    public const VISUAL_STYLES = [
        '3d' => 'cute 3D animated movie style, Pixar-like characters, big expressive eyes, vibrant saturated colors, soft global illumination',
        '2d' => 'flat 2D cartoon animation style, bold clean outlines, bright cheerful colors, simple shapes',
        'anime' => 'colorful anime style, soft cel shading, dreamy lighting, expressive characters',
        'clay' => 'claymation stop-motion style, handmade clay characters, tactile textures, warm studio lighting',
    ];

    public function __construct(
        private StoryWriter $writer,
        private OpenAiClient $openai,
        private ElevenLabsClient $elevenlabs,
        private ReplicateClient $replicate,
        private SceneComposer $composer,
        private VideoRenderer $video,
    ) {}

    /** @param  bool  $keepVideo  true: yeni görsel/klip üretme, mevcut animasyonla yeniden birleştir (ör. ses değişimi) */
    public function run(Content $content, bool $keepVideo = false): void
    {
        Storage::disk('public')->makeDirectory($content->dir());

        if (! $keepVideo) {
            $this->script($content);
            $this->openingFrame($content);
        }
        $this->narration($content);
        $keepVideo ? $this->useExistingShots($content) : $this->animate($content);
        $this->render($content);
    }

    private function useExistingShots(Content $content): void
    {
        $script = $content->script;
        $disk = Storage::disk('public');
        $used = 0;
        foreach ($script['shots'] ?? [] as $shot) {
            if (empty($shot['video_path']) || ! $disk->exists($shot['video_path'])) {
                break;
            }
            $used++;
        }
        if ($used === 0) {
            $this->animate($content); // hiç klip yoksa normal akış

            return;
        }
        $script['shots_used'] = $used;
        $content->forceFill(['script' => $script])->save();
    }

    private function script(Content $content): void
    {
        if (! empty($content->script['narration'])) {
            return;
        }

        $content->setStage('scripting', 5);
        $data = $this->writer->write(
            $content->topic,
            $content->brief,
            $this->style($content),
            (int) $content->option('scene_count', 4),
            $this->visualStyle($content),
        );

        $content->forceFill([
            'title' => $data['title'] ?? $content->topic,
            'script' => [
                'mode' => 'story',
                'character' => $data['character'],
                'setting' => $data['setting'],
                'opening_image_prompt' => $data['opening_image_prompt'],
                'narration' => $data['narration'],
                'shots' => $data['shots'],
            ],
            'caption' => $data['caption'] ?? '',
            'hashtags' => $data['hashtags'] ?? [],
            'progress' => 12,
        ])->save();
    }

    private function openingFrame(Content $content): void
    {
        $script = $content->script;
        $disk = Storage::disk('public');
        if (! empty($script['image_path']) && $disk->exists($script['image_path'])) {
            return;
        }

        $content->setStage('imaging', 15);
        $path = $content->dir().'/opening_'.substr(md5(uniqid()), 0, 6).'.png';

        if (config('content.fake')) {
            $this->composer->savePng($this->composer->placeholder($this->style($content), $content->id, 1024, 1536), $disk->path($path));
        } else {
            $prompt = "{$script['opening_image_prompt']}\n\nMain character (keep exactly): {$script['character']}\nSetting: {$script['setting']}\n"
                .'Style: '.$this->visualStyle($content).'. Vertical 9:16 composition, character in the upper-middle of the frame, keep the bottom third simple. No text, letters, logos or watermarks.';
            $disk->put($path, $this->openai->image($prompt, '1024x1536'));
        }

        // Açılış karesi değiştiyse animasyon zinciri baştan üretilmeli
        $this->forgetShots($script);
        $script['image_path'] = $path;
        $content->forceFill(['script' => $script, 'progress' => 25])->save();
    }

    /** Ses, videonun başından bu kadar sonra başlar (sn). */
    private const VOICE_LEAD = 0.1;

    /**
     * Anlatımın tamamı tek seferde, kesintisiz seslendirilir (doğal tonlama, cümle aralarında kopma yok).
     * Her cümlenin sesteki başlangıcı zaman damgalarından bulunur; altyazılar buna göre yerleşir.
     */
    private function narration(Content $content): void
    {
        $script = $content->script;
        $disk = Storage::disk('public');
        $useVoice = (bool) $content->option('voiceover', true) && ! config('content.fake');
        $provider = $content->option('tts_provider', 'elevenlabs');
        $voice = $content->option('voice', 'nova');
        // Hikâyede varsayılan: duygu işaretlerini anlayan Eleven v3
        $model = $provider === 'elevenlabs' ? ($content->option('tts_model') ?: 'eleven_v3') : null;

        $content->setStage('voicing', 27);

        if (! $useVoice) {
            // Seslendirme yoksa okuma süresine göre (kelime başı ~0.42 sn)
            foreach ($script['narration'] as $i => $line) {
                $words = count(preg_split('/\s+/u', $this->plain($line['text'])));
                $script['narration'][$i]['duration'] = max(1.6, $words * 0.42 + 0.4);
            }
            unset($script['voice_path']);
            $content->forceFill(['script' => $script])->save();

            return;
        }
        if (! empty($script['voice_path']) && $disk->exists($script['voice_path'])) {
            return;
        }

        $tags = $provider === 'elevenlabs' && ElevenLabsClient::supportsAudioTags($model);

        // Duygu işareti olmayan (eski) anlatıma Eleven v3 için işaret ekle
        if ($tags && ! collect($script['narration'])->contains(fn ($l) => preg_match('/\[[^\]]+\]/u', $l['text']))) {
            $content->ensureRunning();
            foreach ($this->writer->addEmotionTags(array_column($script['narration'], 'text')) as $i => $text) {
                $script['narration'][$i]['text'] = $text;
            }
        }

        // Tek metin: cümleler arasında boşluk; her cümlenin metindeki konumu tutulur
        $full = '';
        $ranges = [];
        foreach ($script['narration'] as $i => $line) {
            $text = trim(str_replace('*', '', $line['text']));
            $text = $tags ? $text : ElevenLabsClient::stripTags($text);
            $full .= ($full === '' ? '' : ' ');
            $ranges[$i] = [mb_strlen($full), mb_strlen($full) + mb_strlen($text)];
            $full .= $text;
        }

        $content->ensureRunning();
        $path = $content->dir().'/narration_'.substr(md5($provider.$voice.$model.$full), 0, 8).'.mp3';
        $starts = null;

        if ($provider === 'elevenlabs') {
            $result = $this->elevenlabs->speechWithTimestamps($full, $voice, $model);
            $disk->put($path, $result['audio']);
            if (count($result['chars']) === mb_strlen($full)) {
                // Her cümlenin ilk harfinin sesteki zamanı
                $starts = array_map(fn ($r) => (float) ($result['starts'][$r[0]] ?? 0), $ranges);
            }
        } else {
            $disk->put($path, $this->openai->speech($full, $voice, 'Türkçe konuş. Sıcak, duygulu bir çizgi film anlatıcısı gibi; heyecanlı yerlerde coş, gizemli yerlerde sesini alçalt, cümleler arasında doğal duraksamalar yap.'));
        }

        $audioLength = $this->video->audioDuration($disk->path($path));

        if ($starts === null) {
            // Zaman damgası yoksa: cümleleri harf sayısına göre sese yay
            $lengths = array_map(fn ($l) => max(1, mb_strlen($this->plain($l['text']))), $script['narration']);
            $sum = array_sum($lengths);
            $acc = 0;
            $starts = [];
            foreach ($lengths as $i => $len) {
                $starts[$i] = $audioLength * $acc / $sum;
                $acc += $len;
            }
        }

        // Altyazı bölümleri: her cümle kendi sesi başlamadan hemen önce görünür
        $n = count($script['narration']);
        $boundaries = [0.0];
        for ($i = 1; $i < $n; $i++) {
            $boundaries[$i] = max($boundaries[$i - 1] + 0.5, self::VOICE_LEAD + $starts[$i] - 0.08);
        }
        $end = self::VOICE_LEAD + $audioLength + 0.6;
        foreach ($script['narration'] as $i => $line) {
            $script['narration'][$i]['duration'] = round(($boundaries[$i + 1] ?? max($end, $boundaries[$i] + 0.5)) - $boundaries[$i], 3);
            unset($script['narration'][$i]['voice_path']);
        }

        $script['voice_path'] = $path;
        $content->forceFill(['script' => $script, 'progress' => 37])->save();
    }

    private function plain(string $text): string
    {
        return ElevenLabsClient::stripTags(str_replace('*', '', $text));
    }

    /** Zincirleme animasyon: her çekim, bir öncekinin son karesinden başlar. */
    private function animate(Content $content): void
    {
        $script = $content->script;
        $disk = Storage::disk('public');
        $needed = $this->totalDuration($script) + 0.5;
        $content->setStage('animating', 38);

        $have = 0.0;
        $i = 0;
        while ($have < $needed) {
            // Anlatım çekimlerden uzunsa son çekimin aksiyonu "devam ederek" tekrar kullanılır
            if (! isset($script['shots'][$i])) {
                $last = end($script['shots'])['motion_prompt'] ?? 'The character keeps moving playfully.';
                $script['shots'][$i] = ['motion_prompt' => 'Continuing smoothly: '.$last, 'extra' => true];
            }
            $shot = $script['shots'][$i];

            if (empty($shot['video_path']) || ! $disk->exists($shot['video_path'])) {
                $content->ensureRunning();
                $start = $i === 0
                    ? $disk->path($script['image_path'])
                    : $this->lastFramePath($content, $disk->path($script['shots'][$i - 1]['video_path']), $i);

                $path = $content->dir()."/shot_{$i}_".substr(md5(uniqid()), 0, 6).'.mp4';
                $disk->put($path, $this->clip($content, $start, $shot['motion_prompt'], $script));

                // Bu çekim değişti: sonrakiler artık bu çekimin son karesinden başlamalı
                $this->forgetShots($script, from: $i + 1);
                $script['shots'][$i]['video_path'] = $path;
                $script['shots'][$i]['clip_duration'] = $this->video->videoDuration($disk->path($path));
                $content->forceFill(['script' => $script, 'progress' => min(85, 38 + (int) (47 * ($have + $script['shots'][$i]['clip_duration']) / $needed))])->save();
            }

            $have += max(0.5, (float) ($script['shots'][$i]['clip_duration'] ?? 0) - ($i > 0 ? 1 / 30 : 0));
            $i++;
        }

        // Fazla çekimler (anlatım kısaldıysa) kullanılmaz
        $script['shots_used'] = $i;
        $content->forceFill(['script' => $script])->save();
    }

    private function clip(Content $content, string $startImage, string $motion, array $script): string
    {
        if (config('content.fake')) {
            // Sahte mod: başlangıç karesinden basit bir zoom klibi
            $tmp = tempnam(sys_get_temp_dir(), 'shot').'.mp4';
            Process::timeout(120)->run([config('content.ffmpeg'), '-y', '-loglevel', 'error', '-loop', '1', '-i', $startImage, '-t', '3',
                '-vf', 'scale=720:1280:force_original_aspect_ratio=increase,crop=720:1280,fps=16', '-pix_fmt', 'yuv420p', $tmp])->throw();
            $bytes = file_get_contents($tmp);
            @unlink($tmp);

            return $bytes;
        }

        $prompt = "{$motion} The same character ({$script['character']}) stays in the same place ({$script['setting']}). "
            .'Continuous single shot, no cuts, '.$this->visualStyle($content).', smooth expressive cartoon animation. No text.';

        $result = null;
        $id = $this->replicate->startImageToVideo($startImage, $prompt, 5);
        $this->replicate->waitAll([$id], function ($k, string $mp4) use (&$result) {
            $result = $mp4;
        }, tick: fn () => $content->ensureRunning());

        return $result;
    }

    private function render(Content $content): void
    {
        $content->setStage('rendering', 86);

        $disk = Storage::disk('public');
        $script = $content->script;
        $style = $this->captionStyle($content);
        $logo = $content->template?->logo_path ? $disk->path($content->template->logo_path) : null;
        [$w, $h, $fps] = [1080, 1920, (int) config('content.video.fps')];

        $work = $disk->path($content->dir().'/work');
        File::ensureDirectoryExists($work);
        File::cleanDirectory($work);
        foreach (array_filter([$content->video_path, $content->cover_path]) as $old) {
            $disk->delete($old);
        }

        $total = $this->totalDuration($script);
        $clips = array_map(fn ($s) => $disk->path($s['video_path']), array_slice($script['shots'], 0, $script['shots_used'] ?? count($script['shots'])));
        $background = "{$work}/background.mp4";
        $this->video->stitch($clips, $background, $w, $h, $total);

        // Altyazılar: her anlatım cümlesi kendi zamanında, kelime kelime belirir
        $segments = [];
        $at = 0.0;
        $n = count($script['narration']);
        foreach ($script['narration'] as $i => $line) {
            $content->ensureRunning();
            $seq = $this->composer->overlayFrames($style, ElevenLabsClient::stripTags($line['text']), $w, $h, $i, $n, $logo, true, $work, "cap_{$i}", $fps);
            $segments[] = [
                'overlay' => $seq['pattern'],
                'animated' => $seq['frames'] > 1,
                'start' => $at,
                'duration' => round($line['duration'], 3),
                // Tek parça anlatım ilk bölümle birlikte başlar ve kesintisiz sürer
                'voice' => $i === 0 && ! empty($script['voice_path']) && $disk->exists($script['voice_path']) ? $disk->path($script['voice_path']) : null,
            ];
            $at += $line['duration'];
        }

        $stamp = substr(md5(uniqid()), 0, 6);
        $videoPath = $content->dir()."/story_{$stamp}.mp4";
        $music = $content->musicTrack ? $disk->path($content->musicTrack->path) : null;
        $duration = $this->video->story($segments, $background, $disk->path($videoPath), $work, $w, $h, $music);

        // Kapak: açılış karesi + ilk altyazı
        $coverPath = $content->dir()."/cover_{$stamp}.jpg";
        $this->composer->saveJpg($this->composer->composite(
            $this->composer->background($disk->path($script['image_path']), $w, $h),
            $this->composer->overlay($style, ElevenLabsClient::stripTags($script['narration'][0]['text']), $w, $h, 0, $n, $logo, true)
        ), $disk->path($coverPath));

        File::deleteDirectory($work);
        $content->ensureRunning();

        $content->forceFill([
            'video_path' => $videoPath,
            'cover_path' => $coverPath,
            'slides' => null,
            'duration' => $duration,
            'status' => 'done',
            'progress' => 100,
            'error' => null,
        ])->save();
    }

    /** Şablon stiliyle, ama film izlemeyi bozmayacak altyazı ölçüsünde. */
    private function captionStyle(Content $content): array
    {
        $style = $this->style($content);

        return array_merge($style, [
            'text_position' => 'bottom',
            'text_align' => 'center',
            'font_scale' => min(0.85, (float) $style['font_scale']),
            'box_style' => in_array($style['box_style'], ['highlight', 'outline_text', 'rounded'], true) ? $style['box_style'] : 'highlight',
            'show_progress' => false,
            'text_animation' => ($style['text_animation'] ?? 'pop') === 'none' ? 'fade' : ($style['text_animation'] ?? 'pop'),
        ]);
    }

    private function lastFramePath(Content $content, string $clip, int $i): string
    {
        $png = Storage::disk('public')->path($content->dir()."/frame_{$i}.png");
        $this->video->lastFrame($clip, $png);

        return $png;
    }

    private function forgetShots(array &$script, int $from = 0): void
    {
        $disk = Storage::disk('public');
        foreach ($script['shots'] ?? [] as $k => $shot) {
            if ($k < $from) {
                continue;
            }
            if (! empty($shot['video_path'])) {
                $disk->delete($shot['video_path']);
            }
            unset($script['shots'][$k]['video_path'], $script['shots'][$k]['clip_duration']);
            if (! empty($shot['extra'])) {
                unset($script['shots'][$k]);
            }
        }
        $script['shots'] = array_values($script['shots'] ?? []);
    }

    private function totalDuration(array $script): float
    {
        return array_sum(array_map(fn ($l) => (float) ($l['duration'] ?? 2.5), $script['narration']));
    }

    private function visualStyle(Content $content): string
    {
        return self::VISUAL_STYLES[$content->option('story_style', '3d')] ?? self::VISUAL_STYLES['3d'];
    }

    private function style(Content $content): array
    {
        return $content->template?->resolvedStyle() ?? Template::defaultStyle();
    }
}
