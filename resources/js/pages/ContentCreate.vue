<script setup>
import { onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorMessage } from '../api';
import { meta, loadMeta } from '../meta';

const router = useRouter();
const templates = ref([]);
const music = ref([]);
const saving = ref(false);
const error = ref('');

const form = reactive({
    type: 'story',
    topic: '',
    brief: '',
    template_id: null,
    music_track_id: null,
    scene_count: 4,
    voiceover: true,
    voice: 'nova',
    tts_provider: 'openai',
    motion: 'static',
    story_style: '3d',
});

const storyStyles = [
    { v: '3d', t: '3D animasyon film' },
    { v: '2d', t: '2D çizgi film' },
    { v: 'anime', t: 'Anime' },
    { v: 'clay', t: 'Kil animasyon' },
];

function setType(t) {
    form.type = t;
    form.scene_count = t === 'story' ? 4 : 6;
}

const elVoices = ref([]);
const elVoicesLoading = ref(false);
const elVoicesError = ref('');
const playing = ref(null);
let audio;

async function selectProvider(p) {
    form.tts_provider = p;
    if (p === 'openai') {
        form.voice = 'nova';
        return;
    }
    form.voice = elVoices.value[0]?.id || null;
    if (elVoices.value.length) return;
    elVoicesLoading.value = true;
    elVoicesError.value = '';
    try {
        const { data } = await api.get('/voices/elevenlabs');
        elVoices.value = data.voices;
        form.voice = data.voices[0]?.id || null;
    } catch (e) {
        elVoicesError.value = errorMessage(e);
    } finally {
        elVoicesLoading.value = false;
    }
}

function playPreview(v) {
    audio?.pause();
    if (playing.value === v.id) {
        playing.value = null;
        return;
    }
    audio = new Audio(v.preview_url);
    audio.onended = () => (playing.value = null);
    audio.play();
    playing.value = v.id;
}

const niche = ref('');
const ideas = ref([]);
const ideasLoading = ref(false);
const ideasError = ref('');

onMounted(async () => {
    await loadMeta();
    const [t, m] = await Promise.all([api.get('/templates'), api.get('/music')]);
    templates.value = t.data;
    music.value = m.data;
    if (templates.value.length) form.template_id = templates.value[0].id;
    if (meta.status.elevenlabs) selectProvider('elevenlabs');
});

async function submit() {
    saving.value = true;
    error.value = '';
    try {
        const { data } = await api.post('/contents', form);
        router.push(`/contents/${data.id}`);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}

async function generateIdeas() {
    if (!niche.value.trim()) return;
    ideasLoading.value = true;
    ideasError.value = '';
    try {
        const { data } = await api.post('/ideas', { niche: niche.value, count: 8 });
        ideas.value = data.ideas;
    } catch (e) {
        ideasError.value = errorMessage(e);
    } finally {
        ideasLoading.value = false;
    }
}

function useIdea(idea) {
    form.topic = idea.topic;
    form.brief = `Format: ${idea.angle}\nKanca: ${idea.hook}`;
}
</script>

<template>
    <div class="mx-auto grid max-w-6xl gap-6 p-6 lg:grid-cols-[1fr_380px] lg:p-10">
        <form class="card space-y-6 p-6" @submit.prevent="submit">
            <div>
                <h1 class="text-2xl font-bold">Yeni içerik üret</h1>
                <p class="mt-1 text-sm text-zinc-400">Konuyu yaz; senaryo, görseller ve video otomatik hazırlanır.</p>
            </div>

            <div class="grid grid-cols-3 gap-3">
                <button
                    v-for="opt in [{ v: 'story', t: '🎬 Çizgi film hikâye', d: 'Tek sahne, kesintisiz animasyon, anlatıcılı' }, { v: 'reel', t: 'Reels videosu', d: '9:16 · sahne sahne, geçişli' }, { v: 'carousel', t: 'Carousel', d: '4:5 · kaydırmalı görseller' }]"
                    :key="opt.v"
                    type="button"
                    class="rounded-xl border p-4 text-left transition"
                    :class="form.type === opt.v ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'"
                    @click="setType(opt.v)"
                >
                    <div class="font-semibold">{{ opt.t }}</div>
                    <div class="text-xs text-zinc-400">{{ opt.d }}</div>
                </button>
            </div>

            <div>
                <label class="field-label">Konu *</label>
                <input v-model="form.topic" class="input" placeholder="Örn: Evde kahve demlerken yapılan 5 hata" required />
            </div>

            <div>
                <label class="field-label">Ek bilgi / marka notları</label>
                <textarea v-model="form.brief" rows="4" class="input" placeholder="Hedef kitle, ürün, kampanya, kullanılmasını istediğin ifadeler…" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="field-label">Tasarım şablonu</label>
                    <select v-model="form.template_id" class="input">
                        <option :value="null">Varsayılan stil</option>
                        <option v-for="t in templates" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </select>
                </div>
                <div>
                    <template v-if="form.type === 'story'">
                        <label class="field-label">Uzunluk: ~{{ form.scene_count * 5 }} sn ({{ form.scene_count }} animasyon çekimi)</label>
                        <input v-model.number="form.scene_count" type="range" min="2" max="8" class="mt-3 w-full accent-pink-500" />
                    </template>
                    <template v-else>
                        <label class="field-label">{{ form.type === 'reel' ? 'Sahne' : 'Slayt' }} sayısı: {{ form.scene_count }}</label>
                        <input v-model.number="form.scene_count" type="range" min="3" max="10" class="mt-3 w-full accent-pink-500" />
                    </template>
                </div>
            </div>

            <div v-if="form.type === 'story'" class="space-y-3 rounded-xl border border-brand-500/20 bg-brand-500/5 p-4">
                <div>
                    <label class="field-label">Çizim stili</label>
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <button v-for="st in storyStyles" :key="st.v" type="button" class="rounded-xl border px-3 py-2 text-sm transition" :class="form.story_style === st.v ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" @click="form.story_style = st.v">{{ st.t }}</button>
                    </div>
                </div>
                <p class="text-xs text-zinc-400">
                    Claude kısa bir hikâye yazar, karakter bir kez çizilir ve her animasyon çekimi bir öncekinin bittiği kareden devam eder: sahne değişmez, tek parça bir film gibi akar. Anlatıcı hikâyeyi seslendirir, altyazılar anlatımla eş zamanlı çıkar.
                    <span v-if="!meta.status.replicate" class="block text-amber-400">.env içine REPLICATE_API_TOKEN eklenmeli.</span>
                </p>
            </div>

            <div v-if="form.type === 'reel'">
                <label class="field-label">Hareket</label>
                <div class="grid grid-cols-2 gap-3">
                    <button type="button" class="rounded-xl border p-3 text-left transition" :class="form.motion === 'static' ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" @click="form.motion = 'static'">
                        <div class="text-sm font-semibold">🖼️ Durağan</div>
                        <div class="text-xs text-zinc-400">Görseller zoom/kaydırma ile hareket eder · hızlı, ucuz</div>
                    </button>
                    <button type="button" class="rounded-xl border p-3 text-left transition disabled:opacity-50" :disabled="!meta.status.replicate" :class="form.motion === 'animated' ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" @click="form.motion = 'animated'">
                        <div class="text-sm font-semibold">🎞️ Hareketli (çizgi film)</div>
                        <div class="text-xs text-zinc-400">{{ meta.status.replicate ? 'Karakterler canlanır · birkaç dakika sürer, maliyeti yüksek' : '.env içine REPLICATE_API_TOKEN ekle' }}</div>
                    </button>
                </div>
            </div>

            <div v-if="form.type !== 'carousel'" class="grid gap-4 rounded-xl border border-white/5 bg-white/[0.02] p-4 sm:grid-cols-2">
                <div>
                    <label class="field-label">Arka plan müziği</label>
                    <select v-model="form.music_track_id" class="input">
                        <option :value="null">Müzik yok</option>
                        <option v-for="m in music" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
                    <router-link to="/music" class="mt-1 inline-block text-xs text-brand-400 hover:underline">Müzik yükle</router-link>
                </div>
                <div>
                    <label class="field-label">Seslendirme</label>
                    <label class="flex cursor-pointer items-center gap-2 rounded-xl border border-white/10 px-3 py-2.5 text-sm">
                        <input v-model="form.voiceover" type="checkbox" class="accent-pink-500" /> {{ form.type === 'story' ? 'Anlatıcı seslendirsin' : 'Sahneleri seslendir' }}
                    </label>
                </div>

                <div v-if="form.voiceover" class="space-y-3 sm:col-span-2">
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" class="rounded-xl border px-3 py-2 text-sm transition" :class="form.tts_provider === 'elevenlabs' ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" :disabled="!meta.status.elevenlabs" @click="selectProvider('elevenlabs')">
                            🎙️ ElevenLabs <span v-if="!meta.status.elevenlabs" class="block text-[11px] text-zinc-500">.env'e ELEVENLABS_API_KEY ekle</span>
                        </button>
                        <button type="button" class="rounded-xl border px-3 py-2 text-sm transition" :class="form.tts_provider === 'openai' ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" @click="selectProvider('openai')">
                            OpenAI TTS
                        </button>
                    </div>

                    <select v-if="form.tts_provider === 'openai'" v-model="form.voice" class="input">
                        <option v-for="v in meta.voices" :key="v" :value="v">{{ v }}</option>
                    </select>

                    <div v-else>
                        <div v-if="elVoicesLoading" class="text-xs text-zinc-500">Sesler yükleniyor…</div>
                        <div v-else-if="elVoicesError" class="text-xs text-red-300">{{ elVoicesError }}</div>
                        <div v-else class="max-h-64 space-y-1.5 overflow-y-auto pr-1">
                            <label v-for="v in elVoices" :key="v.id" class="flex cursor-pointer items-center gap-3 rounded-xl border px-3 py-2 transition" :class="form.voice === v.id ? 'border-brand-500 bg-brand-500/10' : 'border-white/5 hover:border-white/15'">
                                <input v-model="form.voice" type="radio" :value="v.id" class="accent-pink-500" />
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-medium">{{ v.name }}</span>
                                    <span class="block truncate text-xs text-zinc-500">{{ v.description }}</span>
                                </span>
                                <button v-if="v.preview_url" type="button" class="rounded-lg bg-white/5 px-2 py-1 text-xs hover:bg-white/10" @click.prevent="playPreview(v)">{{ playing === v.id ? '■' : '▶' }}</button>
                            </label>
                        </div>
                        <p class="mt-1 text-[11px] text-zinc-500">Önizlemeler İngilizcedir; ses Türkçe metinde aynı karakterle konuşur.</p>
                    </div>
                </div>
            </div>

            <div v-if="error" class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-300">{{ error }}</div>

            <button class="btn-primary w-full py-3" :disabled="saving || !form.topic">
                {{ saving ? 'Başlatılıyor…' : '✨ İçeriği üret' }}
            </button>
        </form>

        <aside class="card h-fit space-y-4 p-5">
            <div>
                <h2 class="font-semibold">💡 Fikir üretici</h2>
                <p class="text-xs text-zinc-400">Nişini yaz, Claude reels fikirleri önersin.</p>
            </div>
            <form class="flex gap-2" @submit.prevent="generateIdeas">
                <input v-model="niche" class="input" placeholder="Örn: butik kahve dükkanı" />
                <button class="btn-ghost shrink-0" :disabled="ideasLoading">{{ ideasLoading ? '…' : 'Üret' }}</button>
            </form>
            <div v-if="ideasError" class="text-xs text-red-300">{{ ideasError }}</div>
            <div v-if="ideasLoading" class="text-xs text-zinc-500">Fikirler düşünülüyor…</div>
            <div class="space-y-2">
                <button
                    v-for="(idea, i) in ideas"
                    :key="i"
                    type="button"
                    class="w-full rounded-xl border border-white/5 bg-white/[0.02] p-3 text-left transition hover:border-brand-500/50"
                    @click="useIdea(idea)"
                >
                    <div class="text-sm font-medium">{{ idea.topic }}</div>
                    <div class="mt-1 text-xs text-zinc-400">{{ idea.angle }} · <span class="text-zinc-300">“{{ idea.hook }}”</span></div>
                </button>
            </div>
        </aside>
    </div>
</template>
