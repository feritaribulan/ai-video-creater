<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Template extends Model
{
    protected $fillable = ['name', 'reference_image', 'logo_path', 'style'];

    protected $appends = ['reference_image_url', 'logo_url'];

    protected function casts(): array
    {
        return ['style' => 'array'];
    }

    public static function defaultStyle(): array
    {
        return [
            'palette' => [
                'primary' => '#111827',
                'accent' => '#F59E0B',
                'text' => '#FFFFFF',
                'highlight_text' => '#111827',
            ],
            'font' => 'Poppins-ExtraBold',
            'secondary_font' => 'Poppins-SemiBold',
            'text_position' => 'bottom',   // top | center | bottom
            'text_align' => 'center',      // left | center
            'box_style' => 'gradient',     // none | solid | rounded | gradient | outline_text | highlight
            'box_opacity' => 0.75,
            'font_scale' => 1.0,
            'uppercase' => false,
            'highlight_keywords' => true,  // senaryodaki *vurgulu* kelimeleri accent renkle boyar
            'show_progress' => true,
            'transition' => 'mixed',
            'text_animation' => 'pop',     // pop | rise | typewriter | fade | none
            'tempo' => 'energetic',        // energetic | calm       // mixed | fade | smoothleft | smoothup | fadeblack | circleopen | slideleft
            'handle' => '',
            'image_style' => 'cinematic photography, soft natural light, high detail',
            'mood' => 'modern ve enerjik',
            'tone' => 'samimi, merak uyandıran',
        ];
    }

    /** Eksik anahtarları varsayılanla tamamlar. */
    public function resolvedStyle(): array
    {
        return array_replace_recursive(self::defaultStyle(), $this->style ?? []);
    }

    public function contents(): HasMany
    {
        return $this->hasMany(Content::class);
    }

    public function getReferenceImageUrlAttribute(): ?string
    {
        return $this->reference_image ? Storage::disk('public')->url($this->reference_image) : null;
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }
}
