<script setup>
import BrandMark from '@/Components/BrandMark.vue';
import { Link } from '@inertiajs/vue3';

// The shell of every page a visitor sees before signing in: the app's name, one surface, the page's own title and the lead under it.
defineProps({ title: String, lead: String, wide: Boolean });
</script>

<template>
    <div class="guest-shell min-h-screen bg-paper text-ink">
        <div class="mx-auto flex min-h-screen w-full flex-col px-4 py-6 sm:justify-center sm:py-10" :class="wide ? 'max-w-2xl' : 'max-w-md'">
            <Link href="/" class="inline-flex min-h-11 items-center gap-3 self-start rounded-md pe-2 text-ink">
                <span class="inline-flex size-11 items-center justify-center rounded-(--radius-field) bg-brand text-on-brand">
                    <BrandMark class="size-7" />
                </span>
                <span class="font-display text-2xl font-extrabold">{{ $t('app.name') }}</span>
            </Link>

            <main class="mt-5 rounded-lg bg-paper-2 p-5 shadow-panel sm:p-8">
                <h1 v-if="title" id="guest-title" class="font-display text-[1.75rem] font-extrabold leading-[1.15] text-ink">{{ title }}</h1>
                <p v-if="lead" id="guest-lead" class="mt-1 text-sm text-ink-2">{{ lead }}</p>
                <div :class="title || lead ? 'mt-5' : ''"><slot /></div>
            </main>

            <div v-if="$slots.footer" class="mt-4 flex flex-wrap items-center gap-x-5 gap-y-1 text-sm text-ink-2"><slot name="footer" /></div>
        </div>
    </div>
</template>
