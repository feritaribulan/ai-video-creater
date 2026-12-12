<?php

namespace App\Jobs;

use App\Exceptions\ContentCancelled;
use App\Models\Content;
use App\Services\ContentPipeline;
use App\Services\StoryPipeline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class GenerateContentJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public int $contentId, public bool $renderOnly = false, public ?string $runId = null) {}

    public function handle(ContentPipeline $pipeline): void
    {
        $content = Content::find($this->contentId);
        if (! $content || ! $this->isCurrent($content)) {
            return; // iptal edilmiş ya da yerine yenisi başlatılmış
        }

        try {
            $content->type === 'story'
                ? app(StoryPipeline::class)->run($content, $this->renderOnly)
                : $pipeline->run($content, $this->renderOnly);
        } catch (ContentCancelled) {
            // İptal: durum zaten iptal eden tarafından yazıldı
        }
    }

    public function failed(?Throwable $e): void
    {
        Log::error('İçerik üretimi başarısız', ['content' => $this->contentId, 'error' => $e?->getMessage()]);

        $content = Content::find($this->contentId);
        if (! $content || ! $this->isCurrent($content) || $e instanceof ContentCancelled) {
            return;
        }

        $content->forceFill([
            'status' => 'failed',
            'error' => mb_substr($e?->getMessage() ?? 'Bilinmeyen hata', 0, 2000),
        ])->save();
    }

    private function isCurrent(Content $content): bool
    {
        // Eski (kimliksiz) işler geriye dönük uyumluluk için geçerli sayılır
        return $this->runId === null || $content->option('run_id') === $this->runId;
    }
}
