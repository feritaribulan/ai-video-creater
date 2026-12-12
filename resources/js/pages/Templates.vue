<script setup>
import { onMounted, ref } from 'vue';
import api from '../api';

const items = ref([]);
onMounted(async () => (items.value = (await api.get('/templates')).data));
</script>

<template>
    <div class="mx-auto max-w-7xl p-6 lg:p-10">
        <div class="mb-8 flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold">Tasarım şablonları</h1>
                <p class="mt-1 text-sm text-zinc-400">Örnek tasarımını yükle; Claude renkleri, yazı tipini ve yerleşimi çıkarsın.</p>
            </div>
            <router-link to="/templates/new" class="btn-primary">+ Yeni şablon</router-link>
        </div>

        <div v-if="!items.length" class="card px-6 py-16 text-center text-sm text-zinc-400">
            Henüz şablon yok. Elindeki örnek Instagram tasarımını yükleyerek başla.
        </div>

        <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            <router-link v-for="t in items" :key="t.id" :to="`/templates/${t.id}`" class="card group overflow-hidden transition hover:border-brand-500/40">
                <div class="relative aspect-[4/5] bg-zinc-800">
                    <img v-if="t.reference_image_url" :src="t.reference_image_url" class="h-full w-full object-cover" />
                    <div class="absolute right-3 bottom-3 flex gap-1">
                        <span v-for="c in t.style.palette" :key="c" class="h-5 w-5 rounded-full border border-white/30" :style="{ background: c }" />
                    </div>
                </div>
                <div class="p-4">
                    <div class="font-semibold">{{ t.name }}</div>
                    <div class="mt-0.5 text-xs text-zinc-500">{{ t.style.font }} · {{ t.style.box_style }} · {{ t.contents_count }} içerik</div>
                </div>
            </router-link>
        </div>
    </div>
</template>
