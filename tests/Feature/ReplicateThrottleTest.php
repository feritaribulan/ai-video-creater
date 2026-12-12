<?php

namespace Tests\Feature;

use App\Services\Ai\ReplicateClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReplicateThrottleTest extends TestCase
{
    public function test_throttled_prediction_waits_and_retries(): void
    {
        config(['content.replicate.token' => 't', 'content.replicate.video_model' => 'owner/model']);
        $img = tempnam(sys_get_temp_dir(), 'img').'.png';
        imagepng(imagecreatetruecolor(8, 8), $img);

        Http::fake([
            'api.replicate.com/v1/models/owner/model' => Http::response(['latest_version' => ['openapi_schema' => ['components' => ['schemas' => ['Input' => ['properties' => ['start_image' => [], 'prompt' => []]]]]]]]),
            'api.replicate.com/v1/models/owner/model/predictions' => Http::sequence()
                ->push(['detail' => 'Request was throttled. Your rate limit resets in ~0s.'], 429)
                ->push(['id' => 'pred_1'], 201),
        ]);

        $id = app(ReplicateClient::class)->startImageToVideo($img, 'dog runs', 3);

        $this->assertSame('pred_1', $id);
        Http::assertSentCount(3); // şema + 429 + başarılı
        @unlink($img);
    }
}
