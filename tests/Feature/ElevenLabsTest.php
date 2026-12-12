<?php

namespace Tests\Feature;

use App\Services\Ai\ElevenLabsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ElevenLabsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['content.elevenlabs.key' => 'test-key', 'content.elevenlabs.model' => 'eleven_multilingual_v2']);
    }

    public function test_speech_calls_tts_endpoint_with_key_and_model(): void
    {
        Http::fake(['api.elevenlabs.io/*' => Http::response('MP3DATA', 200, ['Content-Type' => 'audio/mpeg'])]);

        $mp3 = app(ElevenLabsClient::class)->speech('Merhaba dünya', 'voice123');

        $this->assertSame('MP3DATA', $mp3);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.elevenlabs.io/v1/text-to-speech/voice123?output_format=mp3_44100_128')
            && $r->hasHeader('xi-api-key', 'test-key')
            && $r['text'] === 'Merhaba dünya'
            && $r['model_id'] === 'eleven_multilingual_v2');
    }

    public function test_voices_endpoint_maps_fields(): void
    {
        Http::fake(['api.elevenlabs.io/v1/voices' => Http::response(['voices' => [
            ['voice_id' => 'v1', 'name' => 'Zeynep', 'labels' => ['gender' => 'female', 'accent' => 'turkish'], 'preview_url' => 'https://x/p.mp3'],
        ]])]);

        $this->getJson('/api/voices/elevenlabs')
            ->assertOk()
            ->assertJsonPath('voices.0.id', 'v1')
            ->assertJsonPath('voices.0.name', 'Zeynep')
            ->assertJsonPath('voices.0.description', 'female · turkish');
    }

    public function test_elevenlabs_voiceover_requires_voice(): void
    {
        Queue::fake();

        $this->postJson('/api/contents', ['topic' => 'x', 'type' => 'reel', 'voiceover' => true, 'tts_provider' => 'elevenlabs'])
            ->assertStatus(422);

        $this->postJson('/api/contents', ['topic' => 'x', 'type' => 'reel', 'voiceover' => true, 'tts_provider' => 'elevenlabs', 'voice' => 'v1'])
            ->assertCreated()
            ->assertJsonPath('options.tts_provider', 'elevenlabs');
    }
}
