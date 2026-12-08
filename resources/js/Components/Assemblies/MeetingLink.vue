<script setup>
import { ref } from 'vue';
import { t } from '@/i18n';

// The video conference of an assembly (ЗУЕС чл. 16, ал. 1): a button that opens it in a new tab, what is needed to get in, and a copy of the link.
const props = defineProps({ url: String, note: String });

const copied = ref(false);
const copy = async () => {
    try {
        await navigator.clipboard.writeText(props.url);
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    } catch {
        // no clipboard (insecure page, old browser): the link is on the button anyway
    }
};
</script>

<template>
    <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
        <a :href="url" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center justify-center rounded-md border border-transparent bg-primary px-4 text-sm font-medium text-on-primary transition-colors duration-(--dur-micro) hover:bg-primary-hover sm:min-h-10">{{ t('assemblies.video_join') }}</a>
        <button type="button" class="inline-flex min-h-11 items-center justify-center rounded-md border border-control bg-paper-2 px-4 text-sm font-medium text-ink transition-colors duration-(--dur-micro) hover:bg-paper-3 sm:min-h-10" @click="copy">{{ copied ? t('assemblies.video_copied') : t('assemblies.video_copy') }}</button>
        <p v-if="note" class="min-w-0 text-sm text-ink-2 sm:flex-1">{{ note }}</p>
    </div>
</template>
