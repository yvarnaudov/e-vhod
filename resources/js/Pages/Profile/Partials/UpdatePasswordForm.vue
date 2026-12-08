<script setup>
import FormField from '@/Components/FormField.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { t } from '@/i18n';

const passwordInput = ref(null);
const currentPasswordInput = ref(null);

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const updatePassword = () => {
    form.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onError: () => {
            if (form.errors.password) {
                form.reset('password', 'password_confirmation');
                passwordInput.value.focus();
            }
            if (form.errors.current_password) {
                form.reset('current_password');
                currentPasswordInput.value.focus();
            }
        },
    });
};
</script>

<template>
    <section>
        <p class="text-sm text-ink-2">{{ t('profile.password_lead') }}</p>

        <form class="mt-4 space-y-4" @submit.prevent="updatePassword">
            <FormField for="current_password" :label="t('profile.current_password')" :error="form.errors.current_password">
                <TextInput id="current_password" ref="currentPasswordInput" v-model="form.current_password" type="password" class="block w-full" autocomplete="current-password" />
            </FormField>

            <FormField for="password" :label="t('auth.password_new')" :error="form.errors.password">
                <TextInput id="password" ref="passwordInput" v-model="form.password" type="password" class="block w-full" autocomplete="new-password" />
            </FormField>

            <FormField for="password_confirmation" :label="t('auth.password_confirmation')" :error="form.errors.password_confirmation">
                <TextInput id="password_confirmation" v-model="form.password_confirmation" type="password" class="block w-full" autocomplete="new-password" />
            </FormField>

            <div class="flex flex-wrap items-center gap-4">
                <PrimaryButton :disabled="form.processing">{{ t('common.save') }}</PrimaryButton>
                <p v-if="form.recentlySuccessful" role="status" class="text-sm text-success-ink">{{ t('profile.saved') }}</p>
            </div>
        </form>
    </section>
</template>
