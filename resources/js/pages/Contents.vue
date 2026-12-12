<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import api from '../api';
import StatusPill from '../components/StatusPill.vue';

const items = ref([]);
const loading = ref(true);
let timer;

async function load() {
    const { data } = await api.get('/contents');
    items.value = data.data;
    loading.value = false;
    clearTimeout(timer);
    if (items.value.some((c) => c.is_busy)) timer = setTimeout(load, 3000);
}

onMounted(load);
onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <div class="mx-auto max-w-7xl p-6 lg:p-10">
        <div class="mb-8 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold">İçerikler</h1>
                <p class="mt-1 text-sm text-zinc-400">Üretilen reels ve carousel gönderilerin</p>
            </div>
            <router-link to="/new" class="btn-primary">+ Yeni içerik üret</router-link>
        </div>

        <div v-if="loading" class="text-zinc-500">Yükleniyor…</div>

        <div v-else-if="!items.length" class="card grid place-items-center gap-4 px-6 py-20 text-center">
            <div class="text-5xl">🎬</div>
            <div>
                <div class="text-lg font-semibold">Henüz içerik yok</div>
                <p class="mt-1 text-sm text-zinc-400">Önce örnek tasarımından bir şablon oluştur, ardından ilk reels'ini üret.</p>
            </div>
            <div class="flex gap-2">
                <router-link to="/templates/new" class="btn-ghost">Şablon oluştur</router-link>
                <router-link to="/new" class="btn-primary">İçerik üret</router-link>
            </div>
        </div>

        <div v-else class="grid grid-cols-2 gap-5 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
            <router-link v-for="c in items" :key="c.id" :to="`/contents/${c.id}`" class="group">
                <div class="relative aspect-[9/16] overflow-hidden rounded-2xl border border-white/10 bg-zinc-900">
                    <img v-if="c.cover_url" :src="c.cover_url" class="h-full w-full object-cover transition duration-500 group-hover:scale-105" />
                    <div v-else class="grid h-full place-items-center p-4 text-center text-sm text-zinc-500">{{ c.topic }}</div>
                    <div class="absolute top-2 left-2 rounded-md bg-black/60 px-2 py-0.5 text-[11px] font-semibold tracking-wide uppercase backdrop-blur">
                        {{ { story: 'Çizgi film', reel: 'Reels', carousel: 'Carousel' }[c.type] }}
                    </div>
                    <div v-if="c.is_busy" class="absolute inset-x-0 bottom-0 h-1 bg-white/10">
                        <div class="h-full bg-gradient-to-r from-brand-500 to-orange-400 transition-all" :style="{ width: c.progress + '%' }" />
                    </div>
                </div>
                <div class="mt-2.5 space-y-1.5">
                    <div class="line-clamp-2 text-sm font-medium">{{ c.title || c.topic }}</div>
                    <StatusPill :status="c.status" :progress="c.progress" />
                </div>
            </router-link>
        </div>
    </div>
</template>
