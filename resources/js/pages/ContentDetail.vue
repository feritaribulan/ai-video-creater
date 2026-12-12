<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorMessage, storageUrl } from '../api';
import StatusPill from '../components/StatusPill.vue';
import VoicePanel from '../components/VoicePanel.vue';

const props = defineProps({ id: String });
const router = useRouter();

const content = ref(null);
const templates = ref([]);
const music = ref([]);
const scenes = ref([]);
const caption = ref('');
const hashtags = ref('');
const busy = ref(false);
const notice = ref('');
const error = ref('');
let timer;

const fullCaption = computed(() => `${caption.value.trim()}\n\n${hashtags.value.trim()}`.trim());
const dirty = computed(() => {
    if (!content.value?.script) return false;
    return JSON.stringify(scenes.value.map(pick)) !== JSON.stringify((content.value.script.scenes || []).map(pick));
});

function pick(s) {
    return { text: s.text, voiceover: s.voiceover || '', duration: Number(s.duration), motion: s.motion_prompt || '' };
}

function hydrate(data, resetForm) {
    const wasBusy = content.value?.is_busy;
    content.value = data;
    if (resetForm || (wasBusy && !data.is_busy) || (!scenes.value.length && data.script?.scenes?.length)) {
        scenes.value = (data.script?.scenes || []).map((s) => ({ ...s }));
        caption.value = data.caption || '';
        hashtags.value = (data.hashtags || []).join(' ');
    }
}

async function load(resetForm = false) {
    const { data } = await api.get(`/contents/${props.id}`);
    hydrate(data, resetForm || !content.value);
    clearTimeout(timer);
    if (data.is_busy) timer = setTimeout(load, 2500);
}

onMounted(async () => {
    await load(true);
    const [t, m] = await Promise.all([api.get('/templates'), api.get('/music')]);
    templates.value = t.data;
    music.value = m.data;
});
onUnmounted(() => clearTimeout(timer));
watch(() => props.id, () => load(true));

async function action(fn, msg) {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        await fn();
        if (msg) notice.value = msg;
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

const saveTexts = () =>
    action(async () => {
        await api.put(`/contents/${props.id}`, {
            caption: caption.value,
            hashtags: hashtags.value.split(/\s+/).filter(Boolean),
        });
    }, 'Açıklama kaydedildi.');

const saveAndRender = () =>
    action(async () => {
        await api.put(`/contents/${props.id}`, {
            caption: caption.value,
            hashtags: hashtags.value.split(/\s+/).filter(Boolean),
            template_id: content.value.template_id,
            music_track_id: content.value.music_track_id,
            scenes: scenes.value.map((s) => ({ text: s.text, voiceover: s.voiceover || '', duration: s.duration, image_prompt: s.image_prompt, motion_prompt: s.motion_prompt })),
        });
        await api.post(`/contents/${props.id}/render`);
    });

const regenerateScene = (i) =>
    action(() => api.post(`/contents/${props.id}/scenes/${i}/image`, { image_prompt: scenes.value[i].image_prompt }));

const regenerateAll = () => {
    if (!confirm('Senaryo, görseller ve video baştan üretilecek. Emin misin?')) return;
    action(() => api.post(`/contents/${props.id}/regenerate`));
};

const cancel = () => {
    if (!confirm('Üretim durdurulsun mu? O ana kadar üretilen görseller saklanır, sonra kaldığı yerden devam edebilirsin.')) return;
    action(() => api.post(`/contents/${props.id}/cancel`), 'Üretim durduruldu.');
};

const remove = async () => {
    if (!confirm('Bu içerik ve tüm dosyaları silinecek.')) return;
    await api.delete(`/contents/${props.id}`);
    router.push('/');
};

async function copyCaption() {
    await navigator.clipboard.writeText(fullCaption.value);
    notice.value = 'Açıklama + hashtag panoya kopyalandı.';
}
</script>

<template>
    <div v-if="content" class="mx-auto max-w-7xl p-6 lg:p-10">
        <div class="mb-6 flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <router-link to="/" class="text-sm text-zinc-500 hover:text-zinc-300">← İçerikler</router-link>
                <h1 class="mt-1 text-2xl font-bold">{{ content.title || content.topic }}</h1>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-zinc-400">
                    <StatusPill :status="content.status" :progress="content.progress" />
                    <span class="rounded-full bg-white/5 px-2.5 py-1">{{ { story: 'Çizgi film', reel: 'Reels', carousel: 'Carousel' }[content.type] }}</span>
                    <span v-if="content.duration" class="rounded-full bg-white/5 px-2.5 py-1">{{ content.duration.toFixed(1) }} sn</span>
                    <span v-if="content.template" class="rounded-full bg-white/5 px-2.5 py-1">Şablon: {{ content.template.name }}</span>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button v-if="content.is_busy" class="btn-danger" :disabled="busy" @click="cancel">■ Üretimi durdur</button>
                <button class="btn-ghost" :disabled="busy || content.is_busy" @click="regenerateAll">↻ Baştan üret</button>
                <button class="btn-danger" :disabled="content.is_busy" @click="remove">Sil</button>
            </div>
        </div>

        <div v-if="content.status === 'failed'" class="mb-6 rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-200">
            <div class="font-semibold">{{ content.error?.startsWith('İptal') ? 'Üretim durduruldu' : 'Üretim tamamlanamadı' }}</div>
            <div class="mt-1 font-mono text-xs break-words whitespace-pre-wrap opacity-80">{{ content.error }}</div>
            <button v-if="content.script" class="btn-ghost mt-3" :disabled="busy" @click="action(() => api.post(`/contents/${id}/render`))">Kaldığı yerden devam et</button>
        </div>
        <div v-if="error" class="mb-4 rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-300">{{ error }}</div>
        <div v-if="notice" class="mb-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-300">{{ notice }}</div>

        <div class="grid gap-8 lg:grid-cols-[360px_1fr]">
            <!-- Önizleme -->
            <div class="space-y-4">
                <div class="relative overflow-hidden rounded-3xl border border-white/10 bg-black" :class="content.type !== 'carousel' ? 'aspect-[9/16]' : 'aspect-[4/5]'">
                    <video v-if="content.video_url && !content.is_busy" :key="content.video_url" :src="content.video_url" :poster="content.cover_url" controls playsinline class="h-full w-full object-cover" />
                    <img v-else-if="content.cover_url && !content.is_busy" :src="content.cover_url" class="h-full w-full object-cover" />
                    <div v-else class="grid h-full place-items-center p-8 text-center">
                        <div class="w-full space-y-3">
                            <div class="mx-auto h-10 w-10 animate-spin rounded-full border-2 border-white/10 border-t-brand-500" />
                            <StatusPill :status="content.status" :progress="content.progress" />
                            <div class="h-1.5 overflow-hidden rounded-full bg-white/10">
                                <div class="h-full bg-gradient-to-r from-brand-500 to-orange-400 transition-all duration-700" :style="{ width: content.progress + '%' }" />
                            </div>
                        </div>
                    </div>
                </div>

                <div v-if="!content.is_busy && content.status === 'done'" class="grid gap-2">
                    <a v-if="content.video_url" :href="content.video_url" :download="`reel-${content.id}.mp4`" class="btn-primary">⬇ Videoyu indir (MP4)</a>
                    <a v-if="content.cover_url" :href="content.cover_url" :download="`kapak-${content.id}.jpg`" class="btn-ghost">Kapak görselini indir</a>
                </div>

                <div v-if="content.slide_urls?.length" class="grid grid-cols-3 gap-2">
                    <a v-for="(s, i) in content.slide_urls" :key="s" :href="s" :download="`slayt-${content.id}-${i + 1}.jpg`" class="overflow-hidden rounded-xl border border-white/10" title="İndir">
                        <img :src="s" class="aspect-[4/5] w-full object-cover" />
                    </a>
                </div>
            </div>

            <!-- Düzenleme -->
            <div class="space-y-6">
                <section class="card space-y-3 p-5">
                    <div class="flex items-center justify-between">
                        <h2 class="font-semibold">Açıklama & hashtag</h2>
                        <button class="text-sm text-brand-400 hover:underline" :disabled="!caption" @click="copyCaption">Kopyala</button>
                    </div>
                    <textarea v-model="caption" rows="8" class="input" placeholder="Senaryo hazırlanınca dolacak…" />
                    <textarea v-model="hashtags" rows="2" class="input font-mono text-xs" placeholder="#hashtag" />
                    <div class="flex items-center justify-between text-xs text-zinc-500">
                        <span>{{ fullCaption.length }} / 2200 karakter</span>
                        <button class="btn-ghost !py-1.5" :disabled="busy" @click="saveTexts">Kaydet</button>
                    </div>
                </section>

                <VoicePanel v-if="content.script && content.type !== 'carousel'" :key="content.id" :content="content" :disabled="busy || content.is_busy" @started="action(async () => {}, 'Yeni ses üretiliyor; video birazdan hazır olur.')" />

                <section v-if="content.script?.mode === 'story'" class="card p-5">
                    <h2 class="font-semibold">Hikâye</h2>
                    <p class="text-xs text-zinc-500">Tek sahne, kesintisiz animasyon. Değiştirmek için "Baştan üret" kullan.</p>
                    <div class="mt-4 flex gap-4">
                        <img v-if="content.script.image_path" :src="storageUrl(content.script.image_path)" class="w-28 shrink-0 self-start rounded-lg" />
                        <ol class="list-decimal space-y-1.5 pl-5 text-sm text-zinc-300">
                            <li v-for="(n, i) in content.script.narration" :key="i">{{ n.text.replaceAll('*', '').replace(/\[[^\]]*\]\s*/g, '') }}</li>
                        </ol>
                    </div>
                    <div v-if="content.script.shots?.some((s) => s.video_path)" class="mt-4 flex gap-2 overflow-x-auto">
                        <video v-for="(s, i) in content.script.shots.filter((s) => s.video_path)" :key="i" :src="storageUrl(s.video_path)" autoplay loop muted playsinline class="w-20 rounded-lg" :title="s.motion_prompt" />
                    </div>
                </section>

                <section v-if="scenes.length" class="card p-5">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 class="font-semibold">{{ content.type === 'reel' ? 'Sahneler' : 'Slaytlar' }}</h2>
                            <p class="text-xs text-zinc-500">Ekran metninde *yıldız* içindeki kelimeler vurgulanır.</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <select v-model="content.template_id" class="input !w-auto !py-2">
                                <option :value="null">Varsayılan stil</option>
                                <option v-for="t in templates" :key="t.id" :value="t.id">{{ t.name }}</option>
                            </select>
                            <select v-if="content.type === 'reel'" v-model="content.music_track_id" class="input !w-auto !py-2">
                                <option :value="null">Müzik yok</option>
                                <option v-for="m in music" :key="m.id" :value="m.id">{{ m.name }}</option>
                            </select>
                            <button class="btn-primary !py-2" :disabled="busy || content.is_busy" @click="saveAndRender">
                                {{ dirty ? '● ' : '' }}Kaydet & render et
                            </button>
                        </div>
                    </div>

                    <div class="space-y-3">
                        <div v-for="(s, i) in scenes" :key="i" class="flex gap-4 rounded-xl border border-white/5 bg-white/[0.02] p-3">
                            <div class="w-24 shrink-0">
                                <div class="relative aspect-[2/3] overflow-hidden rounded-lg bg-zinc-800">
                                    <video v-if="s.video_path" :src="storageUrl(s.video_path)" autoplay loop muted playsinline class="h-full w-full object-cover" />
                                    <img v-else-if="s.image_path" :src="storageUrl(s.image_path)" class="h-full w-full object-cover" />
                                    <span class="absolute top-1 left-1 rounded bg-black/70 px-1.5 text-[10px] font-bold">{{ i + 1 }}</span>
                                </div>
                                <button class="mt-1.5 w-full text-[11px] text-zinc-400 hover:text-brand-400" :disabled="busy || content.is_busy" @click="regenerateScene(i)">↻ Görseli yenile</button>
                            </div>
                            <div class="min-w-0 flex-1 space-y-2">
                                <div class="flex gap-2">
                                    <input v-model="s.text" class="input font-medium" placeholder="Ekran metni" />
                                    <input v-if="content.type === 'reel'" v-model.number="s.duration" type="number" step="0.5" min="1.5" max="10" class="input !w-20" title="Süre (sn)" />
                                </div>
                                <textarea v-if="content.type === 'reel' && content.options?.voiceover" v-model="s.voiceover" rows="2" class="input text-xs" placeholder="Seslendirme metni" />
                                <details class="text-xs text-zinc-500">
                                    <summary class="cursor-pointer hover:text-zinc-300">Görsel promptu</summary>
                                    <textarea v-model="s.image_prompt" rows="3" class="input mt-2 font-mono text-xs" />
                                    <p class="mt-1">Promptu değiştirip “Görseli yenile”ye basarsan yalnızca bu sahne yeniden üretilir.</p>
                                </details>
                                <details v-if="content.options?.motion === 'animated'" class="text-xs text-zinc-500">
                                    <summary class="cursor-pointer hover:text-zinc-300">Hareket tarifi</summary>
                                    <textarea v-model="s.motion_prompt" rows="2" class="input mt-2 font-mono text-xs" />
                                    <p class="mt-1">Değiştirip “Kaydet & render et”e basarsan bu sahnenin klibi yeniden canlandırılır.</p>
                                </details>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>
</template>
