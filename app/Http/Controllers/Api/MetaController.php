<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Template;
use App\Services\Ai\ElevenLabsClient;
use App\Services\Ai\IdeaGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;

class MetaController extends Controller
{
    public function meta()
    {
        $ffmpeg = Process::timeout(10)->run([config('content.ffmpeg'), '-version'])->successful();

        return [
            'fonts' => array_keys(config('content.fonts')),
            'voices' => config('content.voices'),
            'default_style' => Template::defaultStyle(),
            'status' => [
                'fake' => (bool) config('content.fake'),
                'anthropic' => (bool) config('content.anthropic.configured'),
                'openai' => (bool) config('content.openai.key'),
                'replicate' => (bool) config('content.replicate.token'),
                'elevenlabs' => (bool) config('content.elevenlabs.key'),
                'video_model' => config('content.replicate.video_model'),
                'ffmpeg' => $ffmpeg,
                'model' => config('content.anthropic.model'),
            ],
        ];
    }

    public function elevenlabsVoices(ElevenLabsClient $client)
    {
        return [
            'voices' => $client->voices(),
            'models' => collect(ElevenLabsClient::MODELS)->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values(),
            'default_model' => config('content.elevenlabs.model'),
        ];
    }

    public function ideas(Request $request, IdeaGenerator $ideas)
    {
        $data = $request->validate([
            'niche' => ['required', 'string', 'max:300'],
            'count' => ['nullable', 'integer', 'min:3', 'max:15'],
        ]);
        set_time_limit(180);

        return ['ideas' => $ideas->generate($data['niche'], $data['count'] ?? 8)];
    }
}
