<script setup>
import { ref } from 'vue';
import CountBadge from '@/Components/CountBadge.vue';
import { t } from '@/i18n';

// The filters of a list. On a phone only the search (when the page has one) and a "Filters" button take room; the rest opens on demand
// and the button counts what is set. From `lg:` everything is in the row, as before. The form's own classes lay out the controls.
defineOptions({ inheritAttrs: false });
defineProps({ active: { type: Number, default: 0 } });
const open = ref(false);
const id = `filters-${Math.random().toString(36).slice(2, 8)}`;
</script>

<template>
    <form v-bind="$attrs">
        <div class="col-span-full flex items-center gap-2 lg:contents">
            <slot name="search" />
            <button type="button" class="inline-flex min-h-11 shrink-0 items-center gap-2 rounded-md border border-control bg-paper-2 px-3 text-sm font-medium text-ink transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-rule lg:hidden" :class="$slots.search ? '' : 'w-full justify-center'" :aria-expanded="open" :aria-controls="id" @click="open = !open">
                {{ t('common.filters') }}<CountBadge :count="active" class="!ms-0" />
                <svg class="size-4 transition-transform duration-(--dur-micro)" :class="open ? 'rotate-180' : ''" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5" /></svg>
            </button>
        </div>
        <div :id="id" class="contents" :class="open ? '' : 'max-lg:hidden'"><slot /></div>
    </form>
</template>
