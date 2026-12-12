<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Template;
use App\Services\Ai\DesignAnalyzer;
use App\Services\Render\SceneComposer;
use App\Services\Render\VideoRenderer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TemplateController extends Controller
{
    public function index()
    {
        return Template::withCount('contents')->latest()->get();
    }

    public function show(Template $template)
    {
        return $template;
    }

    public function store(Request $request, DesignAnalyzer $analyzer)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'reference_image' => ['nullable', 'image', 'max:10240'],
            'logo' => ['nullable', 'image', 'max:4096'],
            'style' => ['nullable', 'json'],
            'analyze' => ['nullable', 'boolean'],
        ]);

        $template = new Template([
            'name' => $data['name'],
            'style' => isset($data['style']) ? $this->cleanStyle(json_decode($data['style'], true)) : Template::defaultStyle(),
        ]);

        if ($request->hasFile('reference_image')) {
            $template->reference_image = $request->file('reference_image')->store('templates', 'public');
        }
        if ($request->hasFile('logo')) {
            $template->logo_path = $request->file('logo')->store('templates', 'public');
        }
        $template->save();

        $notes = null;
        if ($request->boolean('analyze') && $template->reference_image) {
            $notes = $this->runAnalysis($template, $analyzer)['notes'];
        }

        return response()->json([...$template->fresh()->toArray(), 'analysis_notes' => $notes], 201);
    }

    public function update(Request $request, Template $template)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'style' => ['sometimes', 'json'],
            'reference_image' => ['nullable', 'image', 'max:10240'],
            'logo' => ['nullable', 'image', 'max:4096'],
            'remove_logo' => ['nullable', 'boolean'],
        ]);

        if (isset($data['name'])) {
            $template->name = $data['name'];
        }
        if (isset($data['style'])) {
            $template->style = $this->cleanStyle(json_decode($data['style'], true));
        }
        if ($request->hasFile('reference_image')) {
            $template->reference_image && Storage::disk('public')->delete($template->reference_image);
            $template->reference_image = $request->file('reference_image')->store('templates', 'public');
        }
        if ($request->hasFile('logo')) {
            $template->logo_path && Storage::disk('public')->delete($template->logo_path);
            $template->logo_path = $request->file('logo')->store('templates', 'public');
        } elseif ($request->boolean('remove_logo') && $template->logo_path) {
            Storage::disk('public')->delete($template->logo_path);
            $template->logo_path = null;
        }

        $template->save();

        return $template;
    }

    public function destroy(Template $template)
    {
        Storage::disk('public')->delete(array_filter([$template->reference_image, $template->logo_path]));
        $template->delete();

        return response()->noContent();
    }

    /** Örnek tasarımı Claude ile analiz edip stili günceller. */
    public function analyze(Template $template, DesignAnalyzer $analyzer)
    {
        abort_unless($template->reference_image, 422, 'Önce örnek tasarım görseli yükleyin.');

        return $this->runAnalysis($template, $analyzer);
    }

    /** Stil ayarlarıyla örnek bir kare çizer (PNG). */
    public function preview(Request $request, SceneComposer $composer)
    {
        $data = $request->validate([
            'style' => ['required', 'array'],
            'template_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::in(['reel', 'carousel'])],
            'text' => ['nullable', 'string', 'max:200'],
        ]);

        $style = array_replace_recursive(Template::defaultStyle(), $this->cleanStyle($data['style']));
        $format = config('content.formats.'.($data['type'] ?? 'reel'));
        [$w, $h] = [$format['width'], $format['height']];

        $template = isset($data['template_id']) ? Template::find($data['template_id']) : null;
        $logo = $template?->logo_path ? Storage::disk('public')->path($template->logo_path) : null;

        $bg = $composer->placeholder($style, 7, $w, $h);
        $overlay = $composer->overlay($style, $data['text'] ?? 'Bu *3 alışkanlık* hayatını değiştirecek', $w, $h, 1, 5, $logo, ($data['type'] ?? 'reel') === 'reel');
        $img = $composer->composite($bg, $overlay);

        ob_start();
        imagejpeg($img, null, 85);

        return response(ob_get_clean(), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
    }

    /** Stil ayarlarıyla tek sahnelik animasyonlu MP4 önizleme. */
    public function previewVideo(Request $request, SceneComposer $composer, VideoRenderer $video)
    {
        $data = $request->validate([
            'style' => ['required', 'array'],
            'template_id' => ['nullable', 'integer'],
            'text' => ['nullable', 'string', 'max:200'],
        ]);
        set_time_limit(120);

        $style = array_replace_recursive(Template::defaultStyle(), $this->cleanStyle($data['style']));
        $template = isset($data['template_id']) ? Template::find($data['template_id']) : null;
        $logo = $template?->logo_path ? Storage::disk('public')->path($template->logo_path) : null;
        [$w, $h, $fps] = [1080, 1920, (int) config('content.video.fps')];

        $dir = storage_path('app/preview_'.Str::random(8));
        File::ensureDirectoryExists($dir);

        try {
            $composer->savePng($composer->placeholder($style, 7, $w, $h), "{$dir}/bg.png");
            $seq = $composer->overlayFrames($style, $data['text'] ?? 'Bu *3 alışkanlık* hayatını değiştirecek', $w, $h, 1, 5, $logo, true, $dir, 'ov', $fps);
            $motion = $style['tempo'] === 'calm' ? 'zoom_in' : 'punch_in';
            $video->renderClip("{$dir}/bg.png", $seq['pattern'], $seq['frames'] > 1, 2.8, $motion, $style['tempo'] === 'calm' ? 0.12 : 0.22, "{$dir}/preview.mp4", $w, $h, $fps);

            return response(file_get_contents("{$dir}/preview.mp4"), 200, ['Content-Type' => 'video/mp4', 'Cache-Control' => 'no-store']);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function runAnalysis(Template $template, DesignAnalyzer $analyzer): array
    {
        set_time_limit(300);
        $result = $analyzer->analyze(Storage::disk('public')->path($template->reference_image));
        $notes = $result['notes'] ?? null;
        unset($result['notes']);

        // Kullanıcının elle girdiği handle gibi alanları koru
        $template->style = array_replace_recursive($template->resolvedStyle(), $this->cleanStyle($result));
        $template->save();

        return ['template' => $template->fresh(), 'notes' => $notes];
    }

    /** Sadece bilinen stil anahtarlarını tutar. */
    private function cleanStyle(?array $style): array
    {
        $defaults = Template::defaultStyle();
        $style = array_intersect_key($style ?? [], $defaults);
        if (isset($style['palette'])) {
            $style['palette'] = array_intersect_key((array) $style['palette'], $defaults['palette']);
        }

        return $style;
    }
}
