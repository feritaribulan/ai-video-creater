<?php

namespace Tests\Feature;

use App\Jobs\GenerateContentJob;
use App\Models\Content;
use App\Models\Template;
use App\Services\ContentPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContentApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Testler gerçek medya klasörüne asla dokunmasın
        Storage::fake('public');
    }

    public function test_creating_content_queues_generation(): void
    {
        Queue::fake();
        $template = Template::create(['name' => 'T', 'style' => Template::defaultStyle()]);

        $this->postJson('/api/contents', [
            'topic' => 'Sabah rutini', 'type' => 'reel', 'template_id' => $template->id, 'scene_count' => 4,
        ])->assertCreated()->assertJsonPath('status', 'pending');

        Queue::assertPushed(GenerateContentJob::class);
        $this->assertSame(4, Content::first()->option('scene_count'));
    }

    public function test_validation_rejects_unknown_type(): void
    {
        $this->postJson('/api/contents', ['topic' => 'x', 'type' => 'tiktok'])->assertUnprocessable();
    }

    public function test_editing_voiceover_clears_cached_voice(): void
    {
        $content = Content::create([
            'topic' => 'x', 'type' => 'reel', 'status' => 'done',
            'script' => ['scenes' => [['text' => 'a', 'voiceover' => 'eski', 'voice_path' => 'contents/1/v.mp3', 'voice_duration' => 2, 'image_prompt' => 'p', 'duration' => 3]]],
        ]);

        $this->putJson("/api/contents/{$content->id}", ['scenes' => [['text' => 'yeni *metin*', 'voiceover' => 'yeni ses']]])
            ->assertOk();

        $scene = $content->fresh()->script['scenes'][0];
        $this->assertSame('yeni *metin*', $scene['text']);
        $this->assertArrayNotHasKey('voice_path', $scene);
    }

    public function test_template_preview_returns_jpeg(): void
    {
        $this->post('/api/templates/preview', ['style' => ['box_style' => 'highlight'], 'text' => 'Merhaba *dünya*'])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_full_pipeline_in_fake_mode_produces_video(): void
    {
        config(['content.fake' => true]);
        $content = Content::create(['topic' => 'Test', 'type' => 'reel', 'options' => ['scene_count' => 3]]);

        (new GenerateContentJob($content->id))->handle(app(ContentPipeline::class));

        $content->refresh();
        $this->assertSame('done', $content->status);
        Storage::disk('public')->assertExists($content->video_path);
        $this->assertEqualsWithDelta(8.3, $content->duration, 0.01); // enerjik tempo: 3×3sn − 2×0.35sn geçiş

    }

    public function test_animated_preview_video_is_mp4(): void
    {
        $this->postJson('/api/templates/preview-video', ['style' => ['text_animation' => 'pop', 'tempo' => 'energetic']])
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4');
    }
}
