<script setup>
import { onMounted, ref } from 'vue';
import api, { errorMessage } from '../api';

const items = ref([]);
const name = ref('');
const file = ref(null);
const uploading = ref(false);
const error = ref('');

const load = async () => (items.value = (await api.get('/music')).data);
onMounted(load);

async function upload() {
    if (!file.value) return;
    uploading.value = true;
    error.value = '';
    try {
        const fd = new FormData();
        fd.append('file', file.value);
        if (name.value) fd.append('name', name.value);
        await api.post('/music', fd);
        name.value = '';
        file.value = null;
        document.getElementById('music-file').value = '';
        await load();
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        uploading.value = false;
    }
}

async function remove(m) {
    if (!confirm(`"${m.name}" silinsin mi?`)) return;
    await api.delete(`/music/${m.id}`);
    await load();
}
</script>

<template>
    <div class="mx-auto max-w-3xl p-6 lg:p-10">
        <h1 class="text-2xl font-bold">Müzik kütüphanesi</h1>
        <p class="mt-1 text-sm text-zinc-400">Reels'lerde arka plan müziği olarak kullanılır. Telifsiz/lisanslı müzik yüklediğinden emin ol.</p>

        <form class="card mt-6 flex flex-wrap items-end gap-3 p-5" @submit.prevent="upload">
            <div class="min-w-48 flex-1">
                <label class="field-label">Ad (opsiyonel)</label>
                <input v-model="name" class="input" placeholder="Enerjik pop" />
            </div>
            <div class="min-w-48 flex-1">
                <label class="field-label">Dosya (mp3, m4a, wav)</label>
                <input id="music-file" type="file" accept="audio/*" class="input !py-2" @change="file = $event.target.files[0]" />
            </div>
            <button class="btn-primary" :disabled="!file || uploading">{{ uploading ? 'Yükleniyor…' : 'Yükle' }}</button>
            <div v-if="error" class="w-full text-sm text-red-300">{{ error }}</div>
        </form>

        <div class="mt-6 space-y-2">
            <div v-for="m in items" :key="m.id" class="card flex flex-wrap items-center gap-4 p-4">
                <div class="min-w-40 flex-1">
                    <div class="font-medium">{{ m.name }}</div>
                    <div class="text-xs text-zinc-500">{{ m.duration ? Math.round(m.duration) + ' sn' : '' }}</div>
                </div>
                <audio :src="m.url" controls class="h-9" />
                <button class="btn-danger !py-1.5" @click="remove(m)">Sil</button>
            </div>
            <div v-if="!items.length" class="py-10 text-center text-sm text-zinc-500">Henüz müzik yok.</div>
        </div>
    </div>
</template>
