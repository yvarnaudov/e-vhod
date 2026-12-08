<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import Modal from '@/Components/Modal.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { answer, confirmState as state } from '@/confirm';
import { t } from '@/i18n';
</script>

<template>
    <Modal :show="state.open" max-width="md" :label="state.message" @close="answer(false)">
        <div class="p-5 sm:p-6">
            <p class="break-words text-base text-ink">{{ state.message }}</p>
            <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                <SecondaryButton type="button" @click="answer(false)">{{ t('common.cancel') }}</SecondaryButton>
                <DangerButton v-if="state.danger" type="button" autofocus @click="answer(true)">{{ state.confirmLabel ?? t('common.delete') }}</DangerButton>
                <PrimaryButton v-else type="button" autofocus @click="answer(true)">{{ state.confirmLabel ?? t('common.proceed') }}</PrimaryButton>
            </div>
        </div>
    </Modal>
</template>
