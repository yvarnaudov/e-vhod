<script setup>
import { ref } from 'vue';
import Panel from '@/Components/Panel.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { t } from '@/i18n';

// The number each unit pays under at an EasyPay desk. Staff hand them out (owners also see theirs in the portal), so the list prints on its own.
defineProps({ numbers: Array, merchantName: String });

const copied = ref('');
const print = () => window.print();
const copy = async (id, text) => {
    try { await navigator.clipboard.writeText(text); copied.value = id; setTimeout(() => (copied.value = ''), 1500); } catch { /* no clipboard: the number is on screen */ }
};
</script>

<template>
    <Panel :title="t('epay.numbers_title')">
        <template #actions><SecondaryButton type="button" class="print:hidden" @click="print">{{ t('epay.print') }}</SecondaryButton></template>
        <p class="-mt-1 mb-3 text-sm text-ink-2">{{ t('epay.numbers_hint', { name: merchantName }) }}</p>
        <ul class="grid gap-x-8 sm:grid-cols-2 lg:grid-cols-3">
            <li v-for="n in numbers" :key="n.id" class="flex min-h-11 items-center justify-between gap-3 border-b border-rule py-1 text-sm">
                <span class="min-w-0 break-words text-ink">{{ n.label }}</span>
                <button type="button" class="figure rounded-md px-2 py-1 text-base font-semibold tracking-wider text-ink hover:bg-paper-3 print:hover:bg-transparent" :title="t('portal.copy')" @click="copy(n.id, n.code)">{{ copied === n.id ? t('portal.copied') : n.code }}</button>
            </li>
        </ul>
    </Panel>
</template>
