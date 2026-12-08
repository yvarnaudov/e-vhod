<script setup>
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { ask } from '@/confirm';
import { t } from '@/i18n';

// Every modal that edits data looks and works the same: a panel on the right half of the screen (all of it on a phone), its title and
// (if it has them) tabs at the top, the content scrolling in between, and one footer always in view: "Close" and "Save". The modal keeps
// a draft; "Save" writes all of it and closes the panel once it is saved (on an error it stays, the error shown), "Close" asks first
// when something was changed and not saved.
const props = defineProps({ show: Boolean, title: { type: String, required: true }, dirty: Boolean, processing: Boolean });
const emit = defineEmits(['close', 'submit']);

const close = () => {
    if (!props.dirty) return emit('close');
    ask(t('drafts.discard_confirm'), { danger: true, confirmLabel: t('drafts.discard') }).then((ok) => ok && emit('close'));
};
</script>

<template>
    <Modal :show="show" drawer :label="title" @close="close">
        <form class="flex min-h-0 flex-1 flex-col" novalidate @submit.prevent="emit('submit')">
            <div class="flex shrink-0 items-center justify-between gap-3 px-4 pt-3 sm:px-6" :class="$slots.tabs ? '' : 'border-b border-rule pb-1'">
                <h2 class="drawer-title text-lg font-semibold text-ink">{{ title }}</h2>
                <button type="button" class="-me-2 inline-flex size-11 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule" :aria-label="t('common.close')" @click="close">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                </button>
            </div>

            <div v-if="$slots.tabs" class="shrink-0 border-b border-rule px-4 pt-1 sm:px-6"><slot name="tabs" /></div>

            <div class="min-h-0 flex-1 overflow-y-auto px-4 py-4 sm:px-6 sm:py-5"><slot /></div>

            <div class="flex shrink-0 items-center gap-3 border-t border-rule bg-paper-2 px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-6">
                <p class="me-auto text-sm text-ink-2" aria-live="polite">{{ dirty ? t('drafts.unsaved') : '' }}</p>
                <SecondaryButton type="button" @click="close">{{ t('common.close') }}</SecondaryButton>
                <PrimaryButton :disabled="processing">{{ t('common.save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>

<style scoped>
.drawer-title { min-width: 0; overflow-wrap: break-word; }
</style>
