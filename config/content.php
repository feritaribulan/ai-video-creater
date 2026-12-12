<?php

return [
    // Gerçek API çağrısı yapmadan tüm hattı denemek için: sahte senaryo + gradyan görseller, seslendirme yok.
    'fake' => env('AI_FAKE', false),

    'anthropic' => [
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-5'),
        'effort' => env('ANTHROPIC_EFFORT', 'medium'),
        'configured' => (bool) (env('ANTHROPIC_API_KEY') || env('ANTHROPIC_AUTH_TOKEN')),
    ],

    'openai' => [
        'key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'image_model' => env('OPENAI_IMAGE_MODEL', 'gpt-image-2'),
        'image_quality' => env('OPENAI_IMAGE_QUALITY', 'medium'),
        'tts_model' => env('OPENAI_TTS_MODEL', 'gpt-4o-mini-tts'),
    ],

    // ElevenLabs seslendirme (Türkçe için çok dilli model)
    'elevenlabs' => [
        'key' => env('ELEVENLABS_API_KEY'),
        'model' => env('ELEVENLABS_MODEL', 'eleven_multilingual_v2'),
    ],

    // Hareketli (çizgi film) sahneler için görselden videoya
    'replicate' => [
        'token' => env('REPLICATE_API_TOKEN'),
        'video_model' => env('REPLICATE_VIDEO_MODEL', 'wan-video/wan-2.2-i2v-fast'),
    ],

    'ffmpeg' => env('FFMPEG_PATH', 'ffmpeg'),
    'ffprobe' => env('FFPROBE_PATH', 'ffprobe'),

    'video' => [
        'fps' => 30,
        'transition' => 0.5, // saniye
        'min_scene' => 2.5,
        'max_scene' => 8.0,
    ],

    'voices' => ['alloy', 'ash', 'ballad', 'coral', 'echo', 'fable', 'nova', 'onyx', 'sage', 'shimmer'],

    // resources/fonts altındaki dosyalar: anahtar = şablonda kullanılan ad
    'fonts' => [
        'Poppins-ExtraBold' => 'Poppins-ExtraBold.ttf',
        'Poppins-Bold' => 'Poppins-Bold.ttf',
        'Poppins-SemiBold' => 'Poppins-SemiBold.ttf',
        'Poppins-Regular' => 'Poppins-Regular.ttf',
        'BebasNeue' => 'BebasNeue-Regular.ttf',
        'Anton' => 'Anton-Regular.ttf',
        'ArchivoBlack' => 'ArchivoBlack-Regular.ttf',
        'DMSerifDisplay' => 'DMSerifDisplay-Regular.ttf',
        'Pacifico' => 'Pacifico-Regular.ttf',
    ],

    'formats' => [
        'reel' => ['width' => 1080, 'height' => 1920, 'image_size' => '1024x1536'],
        'carousel' => ['width' => 1080, 'height' => 1350, 'image_size' => '1024x1536'],
    ],
];
