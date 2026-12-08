<script setup>
import DangerButton from '@/Components/DangerButton.vue';
import FormField from '@/Components/FormField.vue';
import Modal from '@/Components/Modal.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { nextTick, ref } from 'vue';
import { t } from '@/i18n';

const confirmingUserDeletion = ref(false);
const passwordInput = ref(null);

const form = useForm({ password: '' });

const confirmUserDeletion = () => {
    confirmingUserDeletion.value = true;

    nextTick(() => passwordInput.value.focus());
};

const deleteUser = () => {
    form.delete(route('profile.destroy'), {
        preserveScroll: true,
        onSuccess: () => closeModal(),
        onError: () => passwordInput.value.focus(),
        onFinish: () => form.reset(),
    });
};

const closeModal = () => {
    confirmingUserDeletion.value = false;

    form.clearErrors();
    form.reset();
};
</script>

<template>
    <section>
        <p class="max-w-xl text-sm text-ink-2">{{ t('profile.delete_lead') }}</p>

        <DangerButton class="mt-4" @click="confirmUserDeletion">{{ t('profile.delete_title') }}</DangerButton>

        <Modal :show="confirmingUserDeletion" max-width="md" :label="t('profile.delete_confirm_title')" @close="closeModal">
            <div class="p-5 sm:p-6">
                <h2 class="modal-title text-lg font-semibold text-ink">{{ t('profile.delete_confirm_title') }}</h2>
                <p class="mt-1 text-sm text-ink-2">{{ t('profile.delete_confirm_lead') }}</p>

                <div class="mt-5">
                    <FormField for="delete_password" :label="t('auth.password')" :error="form.errors.password">
                        <TextInput id="delete_password" ref="passwordInput" v-model="form.password" type="password" class="block w-full" autocomplete="current-password" @keyup.enter="deleteUser" />
                    </FormField>
                </div>

                <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                    <SecondaryButton @click="closeModal">{{ t('common.cancel') }}</SecondaryButton>
                    <DangerButton :disabled="form.processing" @click="deleteUser">{{ t('profile.delete_title') }}</DangerButton>
                </div>
            </div>
        </Modal>
    </section>
</template>

<style scoped>
.modal-title { min-width: 0; overflow-wrap: break-word; }
</style>
