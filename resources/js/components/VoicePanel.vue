<script setup>
import { onMounted, onUnmounted, reactive, ref } from 'vue';
import api, { errorMessage } from '../api';
import { meta, loadMeta } from '../meta';

const props = defineProps({ content: Object, disabled: Boolean });
const emit = defineEmits(['started']);

const open = ref(false);
const saving = ref(false);
const error = ref('');
const elVoices = ref([]);
const elModels = ref([]);
const loading = ref(false);
const playing = ref(null);
let audio;

const o = props.content.options || {};
const form = reactive({
    voiceover: o.voiceover ?? true,
    tts_provider: o.tts_provider || 'elevenlabs',
    voice: o.voice || null,
    tts_model: o.tts_model || null,
});

async function loadEleven() {
    if (elVoices.value.length) return;
    loading.value = true;
    try {
        const { data } = await api.get('/voices/elevenlabs');
        elVoices.value = data.voices;
        elModels.value = data.models;
        form.tts_model ||= props.content.type === 'story' ? 'eleven_v3' : data.default_model;
        if (!data.voices.some((v) => v.id === form.voice)) form.voice = data.voices[0]?.id || null;
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        loading.value = false;
    }
}

function setProvider(p) {
    form.tts_provider = p;
    if (p === 'openai') form.voice = meta.voices.includes(form.voice) ? form.voice : 'nova';
    else loadEleven();
}

function toggle() {
    open.value = !open.value;
    if (open.value && form.tts_provider === 'elevenlabs') loadEleven();
}

function playPreview(v) {
    audio?.pause();
    if (playing.value === v.id) return (playing.value = null);
    audio = new Audio(v.preview_url);
    audio.onended = () => (playing.value = null);
    audio.play();
    playing.value = v.id;
}

async function submit() {
    saving.value = true;
    error.value = '';
    try {
        await api.post(`/contents/${props.content.id}/voice`, form);
        open.value = false;
        emit('started');
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        saving.value = false;
    }
}

onMounted(loadMeta);
onUnmounted(() => audio?.pause());
</script>

<template>
    <section class="card p-5">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h2 class="font-semibold">🎙️ Ses</h2>
                <p class="text-xs text-zinc-500">
                    {{ content.options?.voiceover === false ? 'Seslendirme yok' : `${content.options?.tts_provider === 'elevenlabs' ? 'ElevenLabs' : 'OpenAI'}${content.options?.tts_model ? ' · ' + content.options.tts_model : ''}` }}
                    — görsel ve animasyon yeniden üretilmeden değiştirilebilir.
                </p>
            </div>
            <button class="btn-ghost !py-1.5" :disabled="disabled" @click="toggle">{{ open ? 'Kapat' : 'Sesi değiştir' }}</button>
        </div>

        <div v-if="open" class="mt-4 space-y-3">
            <label class="flex items-center gap-2 text-sm">
                <input v-model="form.voiceover" type="checkbox" class="accent-pink-500" /> Seslendirme olsun
            </label>

            <template v-if="form.voiceover">
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" class="rounded-xl border px-3 py-2 text-sm transition" :class="form.tts_provider === 'elevenlabs' ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" :disabled="!meta.status.elevenlabs" @click="setProvider('elevenlabs')">🎙️ ElevenLabs</button>
                    <button type="button" class="rounded-xl border px-3 py-2 text-sm transition" :class="form.tts_provider === 'openai' ? 'border-brand-500 bg-brand-500/10' : 'border-white/10 hover:border-white/20'" @click="setProvider('openai')">OpenAI TTS</button>
                </div>

                <select v-if="form.tts_provider === 'openai'" v-model="form.voice" class="input">
                    <option v-for="v in meta.voices" :key="v" :value="v">{{ v }}</option>
                </select>

                <template v-else>
                    <div v-if="loading" class="text-sm text-zinc-400">Sesler yükleniyor…</div>
                    <template v-else>
                        <div>
                            <label class="field-label">Ses modeli</label>
                            <select v-model="form.tts_model" class="input">
                                <option v-for="m in elModels" :key="m.id" :value="m.id">{{ m.label }}</option>
                            </select>
                        </div>
                        <div class="max-h-64 space-y-1 overflow-y-auto pr-1">
                            <label v-for="v in elVoices" :key="v.id" class="flex cursor-pointer items-center gap-3 rounded-lg border px-3 py-2 text-sm" :class="form.voice === v.id ? 'border-brand-500 bg-brand-500/10' : 'border-white/5 hover:border-white/15'">
                                <input v-model="form.voice" type="radio" :value="v.id" class="accent-pink-500" />
                                <span class="flex-1">
                                    <span class="font-medium">{{ v.name }}</span>
                                    <span class="block text-xs text-zinc-500">{{ v.description }}</span>
                                </span>
                                <button v-if="v.preview_url" type="button" class="rounded-lg bg-white/5 px-2 py-1 text-xs hover:bg-white/10" @click.prevent="playPreview(v)">{{ playing === v.id ? '■' : '▶' }}</button>
                            </label>
                        </div>
                    </template>
                </template>
            </template>

            <div v-if="error" class="text-sm text-red-400">{{ error }}</div>
            <button class="btn-primary w-full" :disabled="saving || (form.voiceover && !form.voice)" @click="submit">
                {{ saving ? 'Başlatılıyor…' : 'Sadece sesi yenile' }}
            </button>
            <p class="text-xs text-zinc-500">Yalnızca seslendirme yeniden üretilir ve video yeni sesle birleştirilir; görsellere ve animasyon kliplerine dokunulmaz. Yeni ses daha uzunsa animasyon hafifçe yavaşlatılır.</p>
        </div>
    </section>
</template>
