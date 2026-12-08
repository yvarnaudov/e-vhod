<script setup>
import { onMounted, ref } from 'vue';
import { t } from '@/i18n';

// Light or dark: the stored choice wins, the OS preference decides until there is one (the head script of app.blade.php applies it before first paint).
const dark = ref(false);
const currentMode = () => document.documentElement.dataset.mode || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
const toggle = () => {
    const next = dark.value ? 'light' : 'dark';
    document.documentElement.dataset.mode = next;
    dark.value = next === 'dark';
    try { localStorage.setItem('mode', next); } catch (e) { /* private window: the choice lasts until the next visit */ }
};

onMounted(() => { dark.value = currentMode() === 'dark'; });
</script>

<template>
    <button type="button" class="inline-flex size-11 items-center justify-center rounded-(--radius-field) border border-rule bg-paper-2 text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule" :aria-label="dark ? t('nav.theme_light') : t('nav.theme_dark')" @click="toggle">
        <svg v-if="dark" class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4" /><path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6l1.4 1.4M17 17l1.4 1.4M18.4 5.6L17 7M7 17l-1.4 1.4" /></svg>
        <svg v-else class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8 8 0 019.5 4 8 8 0 1020 14.5z" /></svg>
    </button>
</template>
