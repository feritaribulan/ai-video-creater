<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Content;
use App\Services\Ai\ElevenLabsClient;
use App\Services\Ai\ReplicateClient;
use App\Services\StoryPipeline;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ContentController extends Controller
{
    public function index(Request $request)
    {
        Content::markStale();

        return Content::with('template:id,name')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->paginate(24);
    }

    public function show(Content $content)
    {
        Content::markStale();
        $content->refresh();

        return $content->load('template:id,name', 'musicTrack:id,name');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'topic' => ['required', 'string', 'max:300'],
            'brief' => ['nullable', 'string', 'max:3000'],
            'type' => ['required', Rule::in(['reel', 'carousel', 'story'])],
            'template_id' => ['nullable', 'exists:templates,id'],
            'music_track_id' => ['nullable', 'exists:music_tracks,id'],
            'scene_count' => ['nullable', 'integer', 'min:2', 'max:10'],
            'voiceover' => ['nullable', 'boolean'],
            'tts_provider' => ['nullable', Rule::in(['openai', 'elevenlabs'])],
            'voice' => ['nullable', 'string', 'max:100'],
            'motion' => ['nullable', Rule::in(['static', 'animated'])],
            'story_style' => ['nullable', Rule::in(array_keys(StoryPipeline::VISUAL_STYLES))],
        ]);

        if ($data['type'] !== 'story' && ($data['scene_count'] ?? 3) < 3) {
            abort(422, 'Reels ve carousel için en az 3 sahne gerekir.');
        }
        if ($data['type'] === 'story') {
            $data['motion'] = 'animated';
            $data['scene_count'] = min(8, max(2, (int) ($data['scene_count'] ?? 4)));
        }

        if (($data['motion'] ?? 'static') === 'animated' && ! ReplicateClient::configured() && ! config('content.fake')) {
            abort(422, 'Hareketli video için .env dosyasına REPLICATE_API_TOKEN eklenmeli.');
        }

        $provider = $data['tts_provider'] ?? 'openai';
        if (! empty($data['voiceover'])) {
            if ($provider === 'elevenlabs' && ! ElevenLabsClient::configured() && ! config('content.fake')) {
                abort(422, 'ElevenLabs için .env dosyasına ELEVENLABS_API_KEY eklenmeli.');
            }
            if ($provider === 'elevenlabs' && empty($data['voice'])) {
                abort(422, 'Bir ElevenLabs sesi seçin.');
            }
            if ($provider === 'openai' && ! in_array($data['voice'] ?? 'nova', config('content.voices'), true)) {
                abort(422, 'Geçersiz OpenAI sesi.');
            }
        }

        $content = Content::create([
            'topic' => $data['topic'],
            'brief' => $data['brief'] ?? null,
            'type' => $data['type'],
            'template_id' => $data['template_id'] ?? null,
            'music_track_id' => $data['music_track_id'] ?? null,
            'options' => [
                'scene_count' => $data['scene_count'] ?? 6,
                'voiceover' => (bool) ($data['voiceover'] ?? false),
                'tts_provider' => $provider,
                'voice' => $data['voice'] ?? 'nova',
                'motion' => $data['motion'] ?? 'static',
                'story_style' => $data['story_style'] ?? '3d',
            ],
        ]);

        $content->startRun();

        return response()->json($content->fresh(), 201);
    }

    /** Metin, açıklama, hashtag, şablon veya müzik düzenleme. Görsel etkisi olan değişiklikler için ardından /render çağrılır. */
    public function update(Request $request, Content $content)
    {
        $data = $request->validate([
            'caption' => ['sometimes', 'nullable', 'string', 'max:2200'],
            'hashtags' => ['sometimes', 'array'],
            'hashtags.*' => ['string', 'max:100'],
            'template_id' => ['sometimes', 'nullable', 'exists:templates,id'],
            'music_track_id' => ['sometimes', 'nullable', 'exists:music_tracks,id'],
            'scenes' => ['sometimes', 'array'],
            'scenes.*.text' => ['required_with:scenes', 'string', 'max:300'],
            'scenes.*.voiceover' => ['nullable', 'string', 'max:600'],
            'scenes.*.image_prompt' => ['nullable', 'string', 'max:2000'],
            'scenes.*.motion_prompt' => ['nullable', 'string', 'max:1000'],
            'scenes.*.duration' => ['nullable', 'numeric', 'min:1.5', 'max:10'],
        ]);

        if (isset($data['scenes']) && $content->script) {
            $script = $content->script;
            foreach ($data['scenes'] as $i => $edit) {
                if (! isset($script['scenes'][$i])) {
                    continue;
                }
                $scene = &$script['scenes'][$i];
                $scene['text'] = $edit['text'];
                if (array_key_exists('voiceover', $edit) && ($edit['voiceover'] ?? '') !== ($scene['voiceover'] ?? '')) {
                    $scene['voiceover'] = $edit['voiceover'] ?? '';
                    $this->forget($scene, 'voice_path');
                }
                if (! empty($edit['image_prompt'])) {
                    $scene['image_prompt'] = $edit['image_prompt'];
                }
                if (! empty($edit['motion_prompt']) && $edit['motion_prompt'] !== ($scene['motion_prompt'] ?? '')) {
                    // Hareket tarifi değişti: klip bir sonraki render'da yeniden üretilir
                    $scene['motion_prompt'] = $edit['motion_prompt'];
                    $this->forget($scene, 'video_path');
                }
                if (! empty($edit['duration'])) {
                    $scene['duration'] = (float) $edit['duration'];
                }
                unset($scene);
            }
            $content->script = $script;
        }

        $content->fill(collect($data)->except('scenes')->all())->save();

        return $this->show($content);
    }

    public function destroy(Content $content)
    {
        Storage::disk('public')->deleteDirectory($content->dir());
        $content->delete();

        return response()->noContent();
    }

    /** Sadece sesi değiştirir: görseller ve animasyon klipleri korunur, video yeni sesle yeniden birleştirilir. */
    public function revoice(Request $request, Content $content)
    {
        abort_if($content->is_busy, 409, 'İçerik zaten işleniyor.');
        abort_if($content->type === 'carousel', 422, 'Carousel içeriklerde ses yok.');
        abort_unless($content->script, 422, 'Önce içerik üretilmeli.');

        $data = $request->validate([
            'voiceover' => ['required', 'boolean'],
            'tts_provider' => ['required_if:voiceover,true', Rule::in(['openai', 'elevenlabs'])],
            'voice' => ['required_if:voiceover,true', 'string', 'max:100'],
            'tts_model' => ['nullable', Rule::in(array_keys(ElevenLabsClient::MODELS))],
        ]);
        if ($data['voiceover'] && $data['tts_provider'] === 'openai' && ! in_array($data['voice'], config('content.voices'), true)) {
            abort(422, 'Geçersiz OpenAI sesi.');
        }
        if ($data['voiceover'] && $data['tts_provider'] === 'elevenlabs' && ! ElevenLabsClient::configured() && ! config('content.fake')) {
            abort(422, 'ElevenLabs için .env dosyasına ELEVENLABS_API_KEY eklenmeli.');
        }

        // Eski ses dosyalarını sil; yenileri bir sonraki çalışmada üretilir
        $script = $content->script;
        if (! empty($script['voice_path'])) {
            Storage::disk('public')->delete($script['voice_path']);
        }
        unset($script['voice_path']);
        $key = ($script['mode'] ?? null) === 'story' ? 'narration' : 'scenes';
        foreach ($script[$key] ?? [] as $i => $item) {
            if (! empty($item['voice_path'])) {
                Storage::disk('public')->delete($item['voice_path']);
            }
            unset($script[$key][$i]['voice_path'], $script[$key][$i]['voice_duration']);
        }

        $content->forceFill([
            'script' => $script,
            'options' => array_merge($content->options ?? [], [
                'voiceover' => $data['voiceover'],
                'tts_provider' => $data['tts_provider'] ?? $content->option('tts_provider'),
                'voice' => $data['voice'] ?? $content->option('voice'),
                'tts_model' => ($data['tts_provider'] ?? null) === 'elevenlabs' ? ($data['tts_model'] ?? null) : null,
            ]),
        ])->save();

        $content->startRun(renderOnly: true);

        return $content->fresh();
    }

    /** Devam eden üretimi durdurur. */
    public function cancel(Content $content)
    {
        abort_unless($content->is_busy, 409, 'İçerik zaten işlenmiyor.');
        $content->cancelRun();

        return $this->show($content);
    }

    /** Mevcut senaryo/görsellerle yeniden render (ör. metin veya şablon değişince). Eksik görsel/ses varsa onları da üretir. */
    public function render(Content $content)
    {
        abort_if($content->is_busy && $content->status !== 'pending', 409, 'İçerik zaten işleniyor.');
        abort_unless($content->script, 422, 'Önce senaryo üretilmeli.');

        $content->startRun();

        return $content->fresh();
    }

    /** Senaryodan başlayarak her şeyi baştan üretir. */
    public function regenerate(Content $content)
    {
        abort_if($content->is_busy && $content->status !== 'pending', 409, 'İçerik zaten işleniyor.');

        Storage::disk('public')->deleteDirectory($content->dir());
        $content->forceFill([
            'script' => null, 'caption' => null, 'hashtags' => null, 'title' => null,
            'video_path' => null, 'cover_path' => null, 'slides' => null, 'duration' => null,
        ]);
        $content->startRun();

        return $content->fresh();
    }

    /** Tek bir sahnenin görselini yeniden üretip render eder. */
    public function regenerateScene(Request $request, Content $content, int $index)
    {
        abort_if($content->is_busy && $content->status !== 'pending', 409, 'İçerik zaten işleniyor.');
        $data = $request->validate(['image_prompt' => ['nullable', 'string', 'max:2000']]);

        $script = $content->script;
        abort_unless(isset($script['scenes'][$index]), 404);

        if (! empty($script['scenes'][$index]['image_path'])) {
            Storage::disk('public')->delete($script['scenes'][$index]['image_path']);
        }
        unset($script['scenes'][$index]['image_path']);
        if (! empty($data['image_prompt'])) {
            $script['scenes'][$index]['image_prompt'] = $data['image_prompt'];
        }

        $content->script = $script;
        $content->startRun();

        return $content->fresh();
    }

    private function forget(array &$scene, string $key): void
    {
        if (! empty($scene[$key])) {
            Storage::disk('public')->delete($scene[$key]);
        }
        unset($scene[$key], $scene['voice_duration']);
    }
}
