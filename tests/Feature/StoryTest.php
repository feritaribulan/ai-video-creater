<?php

namespace Tests\Feature;

use App\Jobs\GenerateContentJob;
use App\Models\Content;
use App\Services\Ai\ElevenLabsClient;
use App\Services\ContentPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_story_renders_one_continuous_video_with_captions(): void
    {
        Storage::fake('public');
        Queue::fake();
        config(['content.fake' => true]);

        $this->postJson('/api/contents', ['topic' => 'Cesur tilki', 'type' => 'story', 'scene_count' => 3, 'story_style' => '2d'])
            ->assertCreated()
            ->assertJsonPath('options.motion', 'animated');

        $content = Content::first();
        (new GenerateContentJob($content->id, false, $content->option('run_id')))->handle(app(ContentPipeline::class));
        $content->refresh();

        $this->assertSame('done', $content->status, (string) $content->error);
        $disk = Storage::disk('public');
        $this->assertTrue($disk->exists($content->video_path));

        // Süre = anlatım cümlelerinin toplamı; çekimler anlatımı kaplayacak kadar zincirlendi
        $narration = array_sum(array_column($content->script['narration'], 'duration'));
        $this->assertEqualsWithDelta($narration, $content->duration, 0.05);
        $shots = array_slice($content->script['shots'], 0, $content->script['shots_used']);
        $this->assertGreaterThanOrEqual($narration, array_sum(array_column($shots, 'clip_duration')));

        $probe = Process::run([config('content.ffprobe'), '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'csv=p=0', $disk->path($content->video_path)]);
        $this->assertSame('1080,1920', trim($probe->output()));
    }

    public function test_revoice_keeps_image_and_clips_and_rerenders_video(): void
    {
        Storage::fake('public');
        Queue::fake();
        config(['content.fake' => true]);

        $this->postJson('/api/contents', ['topic' => 'Ayı', 'type' => 'story', 'scene_count' => 2])->assertCreated();
        $content = Content::first();
        $run = fn () => (new GenerateContentJob($content->id, false, $content->fresh()->option('run_id')))->handle(app(ContentPipeline::class));
        $run();
        $before = $content->fresh();
        $this->assertSame('done', $before->status, (string) $before->error);

        $this->postJson("/api/contents/{$content->id}/voice", ['voiceover' => true, 'tts_provider' => 'elevenlabs', 'voice' => 'abc', 'tts_model' => 'eleven_v3'])
            ->assertOk()
            ->assertJsonPath('options.tts_model', 'eleven_v3');

        Queue::assertPushed(GenerateContentJob::class, fn ($job) => $job->renderOnly);
        (new GenerateContentJob($content->id, true, $content->fresh()->option('run_id')))->handle(app(ContentPipeline::class));
        $after = $content->fresh();

        $this->assertSame('done', $after->status, (string) $after->error);
        $this->assertSame($before->script['image_path'], $after->script['image_path']);
        $this->assertSame(array_column($before->script['shots'], 'video_path'), array_column($after->script['shots'], 'video_path'));
        $this->assertNotSame($before->video_path, $after->video_path);
        Storage::disk('public')->assertExists($after->video_path);
    }

    public function test_revoice_rejects_unknown_model(): void
    {
        $content = Content::create(['topic' => 'x', 'type' => 'story', 'status' => 'done', 'script' => ['mode' => 'story', 'narration' => []]]);
        $this->postJson("/api/contents/{$content->id}/voice", ['voiceover' => true, 'tts_provider' => 'elevenlabs', 'voice' => 'a', 'tts_model' => 'nope'])
            ->assertUnprocessable();
    }

    public function test_narration_is_voiced_in_one_piece_and_captions_follow_timestamps(): void
    {
        Storage::fake('public');
        Queue::fake();
        config(['content.fake' => true]);
        $this->postJson('/api/contents', ['topic' => 'Ayı', 'type' => 'story', 'scene_count' => 2])->assertCreated();
        $content = Content::first();
        (new GenerateContentJob($content->id, false, $content->fresh()->option('run_id')))->handle(app(ContentPipeline::class));

        // Anlatımı duygu işaretli hâle getir, sonra gerçek (sahte HTTP) ElevenLabs ile sesi değiştir
        $content->refresh();
        $script = $content->script;
        $script['narration'] = [['text' => '[excited] Bir *ayı* varmış!'], ['text' => '[whispers] Çok utangaçmış.']];
        $content->forceFill(['script' => $script])->save();

        $full = '[excited] Bir ayı varmış! [whispers] Çok utangaçmış.';
        $second = mb_strpos($full, '[whispers]');
        $mp3 = tempnam(sys_get_temp_dir(), 'n').'.mp3';
        Process::run([config('content.ffmpeg'), '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'sine=d=4', $mp3])->throw();
        $chars = mb_str_split($full);
        $starts = array_map(fn ($k) => $k < $second ? $k * 0.04 : 2.0 + ($k - $second) * 0.04, array_keys($chars));

        Http::fake(['api.elevenlabs.io/v1/text-to-speech/*' => Http::response([
            'audio_base64' => base64_encode(file_get_contents($mp3)),
            'alignment' => ['characters' => $chars, 'character_start_times_seconds' => $starts, 'character_end_times_seconds' => $starts],
        ])]);
        config(['content.fake' => false, 'content.elevenlabs.key' => 'k']);

        $this->postJson("/api/contents/{$content->id}/voice", ['voiceover' => true, 'tts_provider' => 'elevenlabs', 'voice' => 'v1', 'tts_model' => 'eleven_v3'])->assertOk();
        (new GenerateContentJob($content->id, true, $content->fresh()->option('run_id')))->handle(app(ContentPipeline::class));
        $content->refresh();

        $this->assertSame('done', $content->status, (string) $content->error);
        Http::assertSentCount(1); // tek parça seslendirme
        Http::assertSent(fn ($r) => str_contains($r->url(), 'with-timestamps') && $r['text'] === $full && $r['model_id'] === 'eleven_v3');
        // 2. cümle seste 2.0 sn'de başlıyor: altyazısı ondan hemen önce
        $this->assertEqualsWithDelta(2.0 + 0.1 - 0.08, $content->script['narration'][0]['duration'], 0.01);
        $this->assertNotEmpty($content->script['voice_path']);
        @unlink($mp3);
    }

    public function test_tags_are_stripped_for_models_without_tag_support(): void
    {
        $this->assertSame('Bir ayı varmış!', ElevenLabsClient::stripTags('[excited] Bir ayı [laughs] varmış!'));
    }
}
