<?php

namespace Tests\Feature;

use App\Jobs\GenerateContentJob;
use App\Models\Content;
use App\Services\ContentPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CancelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_cancel_marks_content_and_old_job_does_nothing(): void
    {
        Queue::fake();
        $content = Content::create(['topic' => 'x', 'type' => 'reel', 'options' => ['scene_count' => 3]]);
        $content->startRun();
        $runId = $content->option('run_id');

        $this->postJson("/api/contents/{$content->id}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error', 'İptal edildi.');

        // İptal edilen çalışmanın işi geç uyansa bile hiçbir şey yapmamalı
        config(['content.fake' => true]);
        (new GenerateContentJob($content->id, false, $runId))->handle(app(ContentPipeline::class));
        $this->assertSame('failed', $content->fresh()->status);
        $this->assertNull($content->fresh()->video_path);
    }

    public function test_guard_stops_pipeline_mid_run(): void
    {
        Queue::fake();
        config(['content.fake' => true]);
        $content = Content::create(['topic' => 'x', 'type' => 'reel', 'options' => ['scene_count' => 3]]);
        $content->startRun();
        $job = new GenerateContentJob($content->id, false, $content->option('run_id'));

        // Başka bir istek çalışmayı iptal etmiş olsun
        Content::find($content->id)->cancelRun();

        $job->handle(app(ContentPipeline::class));
        $this->assertSame('failed', $content->fresh()->status);
    }

    public function test_stale_busy_content_is_marked_interrupted(): void
    {
        $content = Content::create(['topic' => 'x', 'type' => 'reel', 'status' => 'imaging', 'progress' => 30, 'options' => ['run_id' => 'abc']]);
        Content::whereKey($content->id)->update(['updated_at' => now()->subMinutes(Content::STALE_MINUTES + 1)]);

        $this->getJson("/api/contents/{$content->id}")
            ->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('is_busy', false);

        $this->assertStringContainsString('yarıda kesildi', $content->fresh()->error);
    }

    public function test_recent_busy_content_is_not_marked_stale(): void
    {
        $content = Content::create(['topic' => 'x', 'type' => 'reel', 'status' => 'animating', 'progress' => 50]);

        $this->getJson("/api/contents/{$content->id}")->assertJsonPath('status', 'animating');
    }
}
