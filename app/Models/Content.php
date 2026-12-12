<?php

namespace App\Models;

use App\Exceptions\ContentCancelled;
use App\Jobs\GenerateContentJob;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Content extends Model
{
    public const STATUSES = ['pending', 'scripting', 'imaging', 'animating', 'voicing', 'rendering', 'done', 'failed'];

    protected $fillable = [
        'template_id', 'music_track_id', 'type', 'topic', 'brief', 'options', 'status', 'progress',
        'error', 'title', 'script', 'caption', 'hashtags', 'video_path', 'cover_path', 'slides', 'duration',
    ];

    protected $appends = ['video_url', 'cover_url', 'slide_urls', 'is_busy'];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'script' => 'array',
            'hashtags' => 'array',
            'slides' => 'array',
            'duration' => 'float',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    public function musicTrack(): BelongsTo
    {
        return $this->belongsTo(MusicTrack::class);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return data_get($this->options, $key, $default);
    }

    public function dir(): string
    {
        return "contents/{$this->id}";
    }

    /** Bu kadar süre ilerleme kaydetmeyen iş kesilmiş sayılır (dk). */
    public const STALE_MINUTES = 10;

    public function setStage(string $status, int $progress): void
    {
        $this->ensureRunning();
        $this->forceFill(['status' => $status, 'progress' => $progress, 'error' => null])->save();
    }

    /** Yeni bir üretim çalışması başlatır; önceki çalışmalar geçersiz olur. */
    public function startRun(bool $renderOnly = false): void
    {
        $runId = (string) Str::uuid();
        $this->forceFill([
            'options' => array_merge($this->options ?? [], ['run_id' => $runId]),
            'status' => 'pending',
            'progress' => 0,
            'error' => null,
        ])->save();

        GenerateContentJob::dispatch($this->id, $renderOnly, $runId);
    }

    public function cancelRun(string $reason = 'İptal edildi.'): void
    {
        $options = $this->options ?? [];
        unset($options['run_id']);
        $this->forceFill(['options' => $options, 'status' => 'failed', 'error' => $reason])->save();
    }

    /**
     * Uzun işlemler arasında çağrılır: iptal edildiyse durdurur, değilse "hayattayım" sinyali verir.
     */
    public function ensureRunning(): void
    {
        $runId = $this->option('run_id');
        if ($runId === null) {
            return; // eski tip çalışma
        }

        $current = static::query()->whereKey($this->id)->value('options');
        $current = is_string($current) ? json_decode($current, true) : $current;
        if (($current['run_id'] ?? null) !== $runId) {
            throw new ContentCancelled('Üretim iptal edildi.');
        }

        if ($this->updated_at === null || $this->updated_at->lt(now()->subSeconds(30))) {
            static::query()->whereKey($this->id)->update(['updated_at' => now()]);
            $this->updated_at = now();
        }
    }

    /** İşçi yeniden başlatıldığında yarıda kalan işleri tespit eder. */
    public static function markStale(): void
    {
        static::query()
            ->whereIn('status', ['scripting', 'imaging', 'animating', 'voicing', 'rendering'])
            ->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->get()
            ->each(fn (Content $c) => $c->cancelRun('İşlem yarıda kesildi (kuyruk işçisi durmuş ya da yeniden başlatılmış olabilir). Kaldığı yerden devam edebilirsin.'));
    }

    public function getIsBusyAttribute(): bool
    {
        return ! in_array($this->status, ['done', 'failed'], true);
    }

    public function getVideoUrlAttribute(): ?string
    {
        return $this->url($this->video_path);
    }

    public function getCoverUrlAttribute(): ?string
    {
        return $this->url($this->cover_path);
    }

    public function getSlideUrlsAttribute(): array
    {
        return array_map(fn ($p) => $this->url($p), $this->slides ?? []);
    }

    private function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        // Tarayıcı önbelleğini yeniden render sonrasında kırmak için
        return Storage::disk('public')->url($path).'?v='.$this->updated_at?->timestamp;
    }
}
