<?php

namespace App\Services;

use App\Models\Content;
use App\Models\Template;
use App\Services\Ai\ElevenLabsClient;
use App\Services\Ai\OpenAiClient;
use App\Services\Ai\ReplicateClient;
use App\Services\Ai\ScriptWriter;
use App\Services\Render\SceneComposer;
use App\Services\Render\VideoRenderer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Senaryo → görseller → seslendirme → render.
 * Her adım yalnızca eksik olanı üretir; böylece yeniden render veya tek sahne yenileme ucuzdur.
 */
class ContentPipeline
{
    public function __construct(
        private ScriptWriter $writer,
        private OpenAiClient $openai,
        private SceneComposer $composer,
        private VideoRenderer $video,
        private ReplicateClient $replicate,
        private ElevenLabsClient $elevenlabs,
    ) {}

    public function run(Content $content, bool $renderOnly = false): void
    {
        $disk = Storage::disk('public');
        $disk->makeDirectory($content->dir());

        if (! $renderOnly) {
            $this->script($content);
            $this->images($content);
            $this->animate($content);
        }
        $this->voices($content); // yalnızca eksik sesler üretilir

        $this->render($content);
    }

    private function script(Content $content): void
    {
        if (! empty($content->script['scenes'])) {
            return;
        }

        $content->setStage('scripting', 5);
        $style = $this->style($content);

        $data = $this->writer->write(
            $content->topic,
            $content->brief,
            $style,
            $content->type,
            (int) $content->option('scene_count', 6),
            $this->wantsVoice($content),
        );

        $content->forceFill([
            'title' => $data['title'] ?? $content->topic,
            'script' => ['hook' => $data['hook'] ?? '', 'scenes' => $data['scenes']],
            'caption' => $data['caption'] ?? '',
            'hashtags' => $data['hashtags'] ?? [],
            'progress' => 15,
        ])->save();
    }

    private function images(Content $content): void
    {
        $script = $content->script;
        $scenes = $script['scenes'];
        $style = $this->style($content);
        $format = config("content.formats.{$content->type}");
        $disk = Storage::disk('public');
        $total = count($scenes);

        $content->setStage('imaging', 15);

        foreach ($scenes as $i => $scene) {
            if (! empty($scene['image_path']) && $disk->exists($scene['image_path'])) {
                continue;
            }
            $content->ensureRunning();

            $path = $content->dir()."/scene_{$i}_".substr(md5(uniqid()), 0, 6).'.png';

            if (config('content.fake')) {
                $this->composer->savePng(
                    $this->composer->placeholder($style, $content->id * 100 + $i, 1024, 1536),
                    $disk->path($path)
                );
            } else {
                $prompt = $scene['image_prompt']."\n\nStyle: {$style['image_style']}. Vertical composition. No text, letters, logos or watermarks.";
                $disk->put($path, $this->openai->image($prompt, $format['image_size']));
            }

            $scenes[$i]['image_path'] = $path;
            // Görsel değiştiyse eski hareketli klip geçersiz
            if (! empty($scenes[$i]['video_path'])) {
                $disk->delete($scenes[$i]['video_path']);
            }
            unset($scenes[$i]['video_path']);
            $script['scenes'] = $scenes;
            $content->forceFill([
                'script' => $script,
                'progress' => 15 + (int) (30 * ($i + 1) / $total),
            ])->save();
        }
    }

    /** Hareketli modda her sahne görselini Replicate ile kısa bir klibe çevirir (paralel). */
    private function animate(Content $content): void
    {
        if (! $this->wantsMotion($content) || config('content.fake')) {
            return;
        }

        $script = $content->script;
        $disk = Storage::disk('public');
        $content->setStage('animating', 45);

        $ids = [];
        try {
            foreach ($script['scenes'] as $i => $scene) {
                if (! empty($scene['video_path']) && $disk->exists($scene['video_path'])) {
                    continue;
                }
                $content->ensureRunning();
                $prompt = trim(($scene['motion_prompt'] ?? '') ?: 'Subtle lively character animation, gentle camera push-in.');
                $prompt .= ' Animated cartoon style, smooth motion, keep the art style consistent. No text.';
                $ids[$i] = $this->replicate->startImageToVideo($disk->path($scene['image_path']), $prompt, (float) $scene['duration']);
            }
        } catch (\Throwable $e) {
            $this->replicate->cancel($ids);
            throw $e;
        }

        if (! $ids) {
            return;
        }

        $done = 0;
        $total = count($ids);
        $this->replicate->waitAll($ids, function ($i, string $mp4) use ($content, $disk, &$done, $total) {
            $path = $content->dir()."/motion_{$i}_".substr(md5(uniqid()), 0, 6).'.mp4';
            $disk->put($path, $mp4);

            $script = $content->fresh()->script;
            $script['scenes'][$i]['video_path'] = $path;
            $done++;
            $content->forceFill(['script' => $script, 'progress' => 45 + (int) (17 * $done / $total)])->save();
        }, tick: fn () => $content->ensureRunning());
    }

    private function voices(Content $content): void
    {
        if (! $this->wantsVoice($content) || config('content.fake')) {
            return;
        }

        $script = $content->script;
        $disk = Storage::disk('public');
        $provider = $content->option('tts_provider', 'openai');
        $voice = $content->option('voice', 'nova');
        $model = $content->option('tts_model');
        $content->setStage('voicing', 62);

        foreach ($script['scenes'] as $i => $scene) {
            $text = trim($scene['voiceover'] ?? '');
            if ($text === '' || (! empty($scene['voice_path']) && $disk->exists($scene['voice_path']))) {
                continue;
            }

            $content->ensureRunning();
            $path = $content->dir()."/voice_{$i}_".substr(md5($provider.$text.$voice.$model), 0, 6).'.mp3';
            $audio = $provider === 'elevenlabs'
                ? $this->elevenlabs->speech($text, $voice, $model)
                : $this->openai->speech($text, $voice, 'Türkçe konuş. Doğal, enerjik ve samimi bir sosyal medya anlatıcısı gibi, akıcı bir tempoda.');
            $disk->put($path, $audio);

            $script['scenes'][$i]['voice_path'] = $path;
            $script['scenes'][$i]['voice_duration'] = $this->video->audioDuration($disk->path($path));
            $content->forceFill(['script' => $script])->save();
        }
    }

    private function render(Content $content): void
    {
        $content->setStage('rendering', 70);

        $disk = Storage::disk('public');
        $style = $this->style($content);
        $template = $content->template;
        $logo = $template?->logo_path ? $disk->path($template->logo_path) : null;
        $format = config("content.formats.{$content->type}");
        [$w, $h] = [$format['width'], $format['height']];
        $isReel = $content->type === 'reel';
        $scenes = $content->script['scenes'];
        $total = count($scenes);

        $work = $disk->path($content->dir().'/work');
        File::ensureDirectoryExists($work);
        File::cleanDirectory($work);

        // Eski çıktıları temizle
        foreach (array_filter([$content->video_path, $content->cover_path, ...($content->slides ?? [])]) as $old) {
            $disk->delete($old);
        }

        $stamp = substr(md5(uniqid()), 0, 6);
        $renderScenes = [];
        $slides = [];
        $coverPath = null;

        foreach ($scenes as $i => $scene) {
            $content->ensureRunning();
            $bg = $this->composer->background($disk->path($scene['image_path']), $w, $h);
            $overlay = $this->composer->overlay($style, $scene['text'], $w, $h, $i, $total, $logo, $isReel);

            if ($i === 0) {
                $coverPath = $content->dir()."/cover_{$stamp}.jpg";
                $this->composer->saveJpg($this->composer->composite($bg, $overlay), $disk->path($coverPath));
            }

            if ($isReel) {
                $bgFile = "{$work}/bg_{$i}.png";
                $this->composer->savePng($bg, $bgFile);

                // Kelime animasyonu: yazı katmanı kare kare çizilir
                $seq = $this->composer->overlayFrames($style, $scene['text'], $w, $h, $i, $total, $logo, true, $work, "ov_{$i}", (int) config('content.video.fps'));
                $animated = $seq['frames'] > 1;
                $ovFile = $animated ? $seq['pattern'] : "{$work}/ov_{$i}.png";
                if (! $animated) {
                    $this->composer->savePng($overlay, $ovFile);
                }

                $voice = ! empty($scene['voice_path']) && $disk->exists($scene['voice_path']) ? $disk->path($scene['voice_path']) : null;
                $duration = (float) $scene['duration'];
                if ($voice) {
                    // Seslendirme bir sonraki geçiş başlamadan bitsin
                    $tail = $i === $total - 1 ? 0.8 : 0.35;
                    $duration = max($duration, (float) ($scene['voice_duration'] ?? 0) + VideoRenderer::transitionDuration($style['tempo']) + $tail);
                }

                $motionClip = ! empty($scene['video_path']) && $disk->exists($scene['video_path']) ? $disk->path($scene['video_path']) : null;
                $renderScenes[] = ['bg' => $motionClip ?? $bgFile, 'bg_video' => (bool) $motionClip, 'overlay' => $ovFile, 'animated' => $animated, 'duration' => round($duration, 2), 'voice' => $voice];
            } else {
                $slide = $content->dir()."/slide_{$i}_{$stamp}.jpg";
                $this->composer->saveJpg($this->composer->composite($bg, $overlay), $disk->path($slide));
                $slides[] = $slide;
            }

            imagedestroy($bg);
            imagedestroy($overlay);
            $content->forceFill(['progress' => 70 + (int) (($isReel ? 10 : 28) * ($i + 1) / $total)])->save();
        }

        $videoPath = null;
        $duration = null;
        if ($isReel) {
            $videoPath = $content->dir()."/reel_{$stamp}.mp4";
            $music = $content->musicTrack ? $disk->path($content->musicTrack->path) : null;
            $duration = $this->video->render($renderScenes, $disk->path($videoPath), $work, $w, $h, $music, $style['transition'] ?? 'mixed', $style['tempo']);
        }

        File::deleteDirectory($work);
        $content->ensureRunning();

        $content->forceFill([
            'video_path' => $videoPath,
            'cover_path' => $coverPath,
            'slides' => $slides ?: null,
            'duration' => $duration,
            'status' => 'done',
            'progress' => 100,
            'error' => null,
        ])->save();
    }

    private function style(Content $content): array
    {
        return $content->template?->resolvedStyle() ?? Template::defaultStyle();
    }

    private function wantsMotion(Content $content): bool
    {
        return $content->type === 'reel' && $content->option('motion', 'static') === 'animated';
    }

    private function wantsVoice(Content $content): bool
    {
        return $content->type === 'reel' && (bool) $content->option('voiceover', false);
    }
}
