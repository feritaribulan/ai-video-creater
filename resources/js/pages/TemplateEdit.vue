<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorMessage } from '../api';
import { meta, loadMeta } from '../meta';

const props = defineProps({ id: String });
const router = useRouter();

const clone = (o) => JSON.parse(JSON.stringify(o));
const isNew = computed(() => !props.id);
const name = ref('');
const style = reactive({});
const template = ref(null);
const refFile = ref(null);
const refPreview = ref(null);
const logoFile = ref(null);
const saving = ref(false);
const analyzing = ref(false);
const notes = ref('');
const error = ref('');
const notice = ref('');
const previewUrl = ref(null);
const previewType = ref('reel');
const previewText = ref('Bu *3 alışkanlık* hayatını değiştirecek');

const boxStyles = [
    { v: 'gradient', t: 'Gradyan' },
    { v: 'solid', t: 'Düz şerit' },
    { v: 'rounded', t: 'Yuvarlak kutu' },
    { v: 'highlight', t: 'Vurgu etiketi' },
    { v: 'outline_text', t: 'Konturlu yazı' },
    { v: 'none', t: 'Sade (gölgeli)' },
];
const animations = [
    { v: 'pop', t: 'Zıplayarak (pop)' },
    { v: 'rise', t: 'Aşağıdan kayarak' },
    { v: 'typewriter', t: 'Kelime kelime' },
    { v: 'fade', t: 'Yumuşak belirme' },
    { v: 'none', t: 'Animasyonsuz' },
];
const imagePresets = [
    { t: '🧸 3D animasyon', v: 'cute 3D animated movie style, Pixar-like characters, big expressive eyes, vibrant saturated colors, soft global illumination, playful and joyful' },
    { t: '✏️ 2D çizgi film', v: 'flat 2D cartoon illustration, bold clean outlines, bright cheerful colors, simple shapes, Saturday-morning cartoon style' },
    { t: '🌸 Anime', v: 'colorful anime style illustration, Studio-anime inspired, soft cel shading, dreamy lighting, expressive characters' },
    { t: '🧱 Kil animasyon', v: 'claymation stop-motion style, handmade clay characters, tactile textures, warm studio lighting, playful' },
    { t: '📷 Fotoğraf', v: 'vibrant high-saturation lifestyle photography, dynamic action, natural light, shallow depth of field' },
];
const videoPreviewUrl = ref(null);
const videoLoading = ref(false);
const transitions = ['mixed', 'fade', 'fadewhite', 'zoomin', 'slideleft', 'slideup', 'smoothleft', 'circleopen', 'radial', 'fadeblack'];
const paletteLabels = { primary: 'Ana / kutu', accent: 'Vurgu', text: 'Metin', highlight_text: 'Vurgu üstü metin' };

onMounted(async () => {
    await loadMeta();
    if (isNew.value) {
        Object.assign(style, clone(meta.default_style));
    } else {
        const { data } = await api.get(`/templates/${props.id}`);
        applyTemplate(data);
    }
    renderPreview();
});

function applyTemplate(data) {
    template.value = data;
    name.value = data.name;
    Object.assign(style, clone({ ...meta.default_style, ...data.style, palette: { ...meta.default_style.palette, ...data.style.palette } }));
}

function onRefFile(e) {
    refFile.value = e.target.files[0] || null;
    refPreview.value = refFile.value ? URL.createObjectURL(refFile.value) : null;
}

// Canlı önizleme (sunucuda gerçek render motoruyla çizilir)
let previewTimer;
watch([style, previewType, previewText], () => {
    clearTimeout(previewTimer);
    previewTimer = setTimeout(renderPreview, 350);
}, { deep: true });

async function renderPreview() {
    if (!style.palette) return;
    try {
        const { data } = await api.post('/templates/preview', {
            style, type: previewType.value, text: previewText.value, template_id: template.value?.id,
        }, { responseType: 'blob' });
        if (previewUrl.value) URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = URL.createObjectURL(data);
    } catch { /* önizleme hatası formu engellemesin */ }
}

async function previewVideo() {
    videoLoading.value = true;
    try {
        const { data } = await api.post('/templates/preview-video', { style, text: previewText.value, template_id: template.value?.id }, { responseType: 'blob' });
        if (videoPreviewUrl.value) URL.revokeObjectURL(videoPreviewUrl.value);
        videoPreviewUrl.value = URL.createObjectURL(data);
    } catch (e) {
        error.value = 'Animasyon önizlemesi oluşturulamadı.';
    } finally {
        videoLoading.value = false;
    }
}

// Stil değişince eski video önizlemesini kaldır, görsel önizleme gösterilsin
watch(style, () => { videoPreviewUrl.value = null; }, { deep: true });

function formData(extra = {}) {
    const fd = new FormData();
    fd.append('name', name.value || 'Yeni şablon');
    fd.append('style', JSON.stringify(style));
    if (refFile.value) fd.append('reference_image', refFile.value);
    if (logoFile.value) fd.append('logo', logoFile.value);
    for (const [k, v] of Object.entries(extra)) fd.append(k, v);
    return fd;
}

async function save({ analyze = false } = {}) {
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        if (isNew.value) {
            const { data } = await api.post('/templates', formData(analyze ? { analyze: 1 } : {}));
            router.replace(`/templates/${data.id}`);
            applyTemplate(data);
            if (data.analysis_notes) notes.value = data.analysis_notes;
        } else {
            const { data } = await api.post(`/templates/${props.id}`, formData({ _method: 'PUT' }));
            applyTemplate(data);
            if (analyze) await runAnalyze();
        }
        refFile.value = null;
        logoFile.value = null;
        if (!analyze) notice.value = 'Şablon kaydedildi.';
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}

async function runAnalyze() {
    analyzing.value = true;
    try {
        const { data } = await api.post(`/templates/${template.value.id}/analyze`);
        applyTemplate(data.template);
        notes.value = data.notes;
    } finally {
        analyzing.value = false;
    }
}

async function analyze() {
    if (!refFile.value && !template.value?.reference_image) {
        error.value = 'Önce örnek tasarım görselini seç.';
        return;
    }
    analyzing.value = true;
    await save({ analyze: true });
    analyzing.value = false;
}

async function remove() {
    if (!confirm('Şablon silinsin mi? Bu şablonu kullanan içerikler varsayılan stile döner.')) return;
    await api.delete(`/templates/${props.id}`);
    router.push('/templates');
}

async function removeLogo() {
    const { data } = await api.post(`/templates/${props.id}`, formData({ _method: 'PUT', remove_logo: 1 }));
    applyTemplate(data);
}
</script>

<template>
    <div class="mx-auto max-w-7xl p-6 lg:p-10">
        <router-link to="/templates" class="text-sm text-zinc-500 hover:text-zinc-300">← Şablonlar</router-link>
        <div class="mt-1 mb-6 flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">{{ isNew ? 'Yeni şablon' : name }}</h1>
            <div class="flex gap-2">
                <button v-if="!isNew" class="btn-danger" @click="remove">Sil</button>
                <button class="btn-primary" :disabled="saving" @click="save()">{{ saving && !analyzing ? 'Kaydediliyor…' : 'Kaydet' }}</button>
            </div>
        </div>

        <div v-if="error" class="mb-4 rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-300">{{ error }}</div>
        <div v-if="notice" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-300">{{ notice }}</div>

        <div v-if="style.palette" class="grid gap-6 lg:grid-cols-[1fr_340px]">
            <div class="space-y-6">
                <!-- Örnek tasarım -->
                <section class="card p-5">
                    <h2 class="mb-1 font-semibold">1. Örnek tasarım</h2>
                    <p class="mb-4 text-xs text-zinc-400">Beğendiğin bir gönderi/reels kapağı ya da kendi marka tasarımını yükle. Claude görseli inceleyip aşağıdaki ayarları otomatik doldurur.</p>
                    <div class="flex flex-wrap gap-5">
                        <div class="aspect-[4/5] w-40 shrink-0 overflow-hidden rounded-xl border border-dashed border-white/15 bg-zinc-950">
                            <img v-if="refPreview || template?.reference_image_url" :src="refPreview || template.reference_image_url" class="h-full w-full object-cover" />
                            <div v-else class="grid h-full place-items-center p-3 text-center text-xs text-zinc-600">Görsel seçilmedi</div>
                        </div>
                        <div class="min-w-60 flex-1 space-y-3">
                            <div>
                                <label class="field-label">Şablon adı</label>
                                <input v-model="name" class="input" placeholder="Örn: Marka - sarı vurgu" />
                            </div>
                            <input type="file" accept="image/*" class="input !py-2" @change="onRefFile" />
                            <button class="btn-primary w-full" :disabled="analyzing || saving" @click="analyze">
                                {{ analyzing ? 'Claude tasarımı inceliyor…' : '✨ Tasarımı YZ ile analiz et' }}
                            </button>
                            <div v-if="notes" class="rounded-xl border border-brand-500/20 bg-brand-500/5 p-3 text-xs text-zinc-300">{{ notes }}</div>
                        </div>
                    </div>
                </section>

                <!-- Stil -->
                <section class="card space-y-5 p-5">
                    <h2 class="font-semibold">2. Stil ayarları</h2>

                    <div>
                        <label class="field-label">Renk paleti</label>
                        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                            <label v-for="(label, key) in paletteLabels" :key="key" class="flex items-center gap-2 rounded-xl border border-white/10 p-2">
                                <input v-model="style.palette[key]" type="color" class="h-8 w-8 cursor-pointer rounded-lg border-0 bg-transparent" />
                                <span class="min-w-0">
                                    <span class="block text-xs text-zinc-400">{{ label }}</span>
                                    <span class="font-mono text-xs">{{ style.palette[key] }}</span>
                                </span>
                            </label>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="field-label">Başlık yazı tipi</label>
                            <select v-model="style.font" class="input"><option v-for="f in meta.fonts" :key="f">{{ f }}</option></select>
                        </div>
                        <div>
                            <label class="field-label">Küçük metin yazı tipi</label>
                            <select v-model="style.secondary_font" class="input"><option v-for="f in meta.fonts" :key="f">{{ f }}</option></select>
                        </div>
                    </div>

                    <div>
                        <label class="field-label">Metin kutusu</label>
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                            <button v-for="b in boxStyles" :key="b.v" type="button" class="rounded-xl border px-3 py-2 text-sm transition" :class="style.box_style === b.v ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" @click="style.box_style = b.v">{{ b.t }}</button>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-3">
                        <div>
                            <label class="field-label">Konum</label>
                            <select v-model="style.text_position" class="input">
                                <option value="top">Üst</option><option value="center">Orta</option><option value="bottom">Alt</option>
                            </select>
                        </div>
                        <div>
                            <label class="field-label">Hizalama</label>
                            <select v-model="style.text_align" class="input"><option value="center">Ortalı</option><option value="left">Sola</option></select>
                        </div>
                        <div>
                            <label class="field-label">Geçiş efekti</label>
                            <select v-model="style.transition" class="input"><option v-for="t in transitions" :key="t" :value="t">{{ t === 'mixed' ? 'Karışık' : t }}</option></select>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="field-label">Metin animasyonu</label>
                            <select v-model="style.text_animation" class="input"><option v-for="a in animations" :key="a.v" :value="a.v">{{ a.t }}</option></select>
                        </div>
                        <div>
                            <label class="field-label">Tempo</label>
                            <div class="grid grid-cols-2 gap-2">
                                <button v-for="t in [{ v: 'energetic', l: '⚡ Enerjik' }, { v: 'calm', l: '🌙 Sakin' }]" :key="t.v" type="button" class="rounded-xl border px-3 py-2.5 text-sm transition" :class="style.tempo === t.v ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" @click="style.tempo = t.v">{{ t.l }}</button>
                            </div>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="field-label">Yazı boyutu: {{ Number(style.font_scale).toFixed(2) }}x</label>
                            <input v-model.number="style.font_scale" type="range" min="0.6" max="1.5" step="0.05" class="w-full accent-pink-500" />
                        </div>
                        <div>
                            <label class="field-label">Kutu opaklığı: %{{ Math.round(style.box_opacity * 100) }}</label>
                            <input v-model.number="style.box_opacity" type="range" min="0" max="1" step="0.05" class="w-full accent-pink-500" />
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                        <label class="flex items-center gap-2"><input v-model="style.uppercase" type="checkbox" class="accent-pink-500" /> BÜYÜK HARF</label>
                        <label class="flex items-center gap-2"><input v-model="style.highlight_keywords" type="checkbox" class="accent-pink-500" /> Anahtar kelimeleri vurgula</label>
                        <label class="flex items-center gap-2"><input v-model="style.show_progress" type="checkbox" class="accent-pink-500" /> İlerleme çubuğu</label>
                    </div>
                </section>

                <!-- Marka -->
                <section class="card space-y-4 p-5">
                    <h2 class="font-semibold">3. Marka & içerik dili</h2>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="field-label">Instagram kullanıcı adı</label>
                            <input v-model="style.handle" class="input" placeholder="@markan" />
                        </div>
                        <div>
                            <label class="field-label">Logo (PNG, şeffaf önerilir)</label>
                            <div class="flex gap-2">
                                <input type="file" accept="image/*" class="input !py-2" @change="logoFile = $event.target.files[0]" />
                                <button v-if="template?.logo_url" class="btn-ghost shrink-0 !px-3" title="Logoyu kaldır" @click="removeLogo">✕</button>
                            </div>
                        </div>
                    </div>
                    <div>
                        <label class="field-label">Görsel üretim stili (İngilizce)</label>
                        <div class="mb-2 flex flex-wrap gap-1.5">
                            <button v-for="p in imagePresets" :key="p.t" type="button" class="rounded-lg border px-2.5 py-1 text-xs transition" :class="style.image_style === p.v ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/25'" @click="style.image_style = p.v">{{ p.t }}</button>
                        </div>
                        <textarea v-model="style.image_style" rows="2" class="input" placeholder="cinematic photography, soft natural light" />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="field-label">Genel his</label>
                            <input v-model="style.mood" class="input" />
                        </div>
                        <div>
                            <label class="field-label">Yazım tonu</label>
                            <input v-model="style.tone" class="input" />
                        </div>
                    </div>
                </section>
            </div>

            <!-- Canlı önizleme -->
            <aside class="h-fit space-y-3 lg:sticky lg:top-6">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-zinc-300">Canlı önizleme</h2>
                    <div class="flex rounded-lg border border-white/10 p-0.5 text-xs">
                        <button v-for="t in ['reel', 'carousel']" :key="t" class="rounded-md px-2.5 py-1" :class="previewType === t ? 'bg-white/10' : 'text-zinc-500'" @click="previewType = t">{{ t === 'reel' ? '9:16' : '4:5' }}</button>
                    </div>
                </div>
                <div class="overflow-hidden rounded-3xl border border-white/10 bg-zinc-900" :class="previewType === 'reel' ? 'aspect-[9/16]' : 'aspect-[4/5]'">
                    <video v-if="videoPreviewUrl && previewType === 'reel'" :src="videoPreviewUrl" autoplay loop muted playsinline class="h-full w-full object-cover" />
                    <img v-else-if="previewUrl" :src="previewUrl" class="h-full w-full object-cover" />
                </div>
                <button v-if="previewType === 'reel'" class="btn-ghost w-full" :disabled="videoLoading" @click="previewVideo">
                    {{ videoLoading ? 'Animasyon hazırlanıyor…' : '▶ Animasyonu önizle' }}
                </button>
                <input v-model="previewText" class="input text-xs" placeholder="Önizleme metni (*vurgu*)" />
                <p class="text-xs text-zinc-500">Önizleme, videoları üreten motorla aynı şekilde çizilir. Logo değişikliği kaydettikten sonra görünür.</p>
            </aside>
        </div>
    </div>
</template>
