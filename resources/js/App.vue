<script setup>
import { onMounted } from 'vue';
import { meta, loadMeta } from './meta';

const nav = [
    { to: '/', label: 'İçerikler', icon: 'M4 5h16M4 12h16M4 19h10' },
    { to: '/new', label: 'Yeni İçerik', icon: 'M12 5v14M5 12h14' },
    { to: '/templates', label: 'Tasarım Şablonları', icon: 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z' },
    { to: '/music', label: 'Müzik', icon: 'M9 18V5l12-2v13M9 18a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm12-2a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z' },
];

onMounted(loadMeta);
</script>

<template>
    <div class="flex h-full">
        <aside class="hidden w-64 shrink-0 flex-col border-r border-white/5 bg-zinc-950 p-5 md:flex">
            <router-link to="/" class="mb-8 flex items-center gap-3">
                <div class="grid h-10 w-10 place-items-center rounded-xl bg-gradient-to-br from-brand-500 to-orange-400 shadow-lg shadow-brand-500/30">
                    <svg viewBox="0 0 24 24" class="h-5 w-5 fill-white"><path d="M8 5v14l11-7z" /></svg>
                </div>
                <div>
                    <div class="font-bold leading-tight">Reels Studio</div>
                    <div class="text-xs text-zinc-500">YZ içerik üretici</div>
                </div>
            </router-link>

            <nav class="space-y-1">
                <router-link
                    v-for="item in nav"
                    :key="item.to"
                    :to="item.to"
                    class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm text-zinc-400 transition hover:bg-white/5 hover:text-zinc-100"
                    exact-active-class="!bg-white/10 !text-white"
                >
                    <svg viewBox="0 0 24 24" class="h-4.5 w-4.5 fill-none stroke-current" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path :d="item.icon" /></svg>
                    {{ item.label }}
                </router-link>
            </nav>

            <div class="mt-auto space-y-1.5 rounded-xl border border-white/5 bg-white/[0.02] p-3 text-xs">
                <div class="mb-2 font-medium text-zinc-400">Sistem durumu</div>
                <div v-if="meta.status.fake" class="rounded-lg bg-amber-500/10 px-2 py-1 text-amber-300">Sahte mod açık (AI_FAKE)</div>
                <div v-for="(ok, key) in { 'Claude (metin)': meta.status.anthropic, 'OpenAI (görsel/ses)': meta.status.openai, 'Replicate (hareket)': meta.status.replicate, FFmpeg: meta.status.ffmpeg }" :key="key" class="flex items-center justify-between">
                    <span class="text-zinc-500">{{ key }}</span>
                    <span :class="ok ? 'text-emerald-400' : 'text-red-400'">{{ ok ? 'hazır' : 'eksik' }}</span>
                </div>
            </div>
        </aside>

        <div class="flex min-w-0 flex-1 flex-col">
            <nav class="flex gap-1 overflow-x-auto border-b border-white/5 p-2 md:hidden">
                <router-link v-for="item in nav" :key="item.to" :to="item.to" class="whitespace-nowrap rounded-lg px-3 py-2 text-sm text-zinc-400" exact-active-class="!bg-white/10 !text-white">{{ item.label }}</router-link>
            </nav>
            <main class="flex-1 overflow-y-auto">
                <router-view />
            </main>
        </div>
    </div>
</template>
