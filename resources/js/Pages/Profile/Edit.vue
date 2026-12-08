<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DeleteUserForm from './Partials/DeleteUserForm.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import UpdatePasswordForm from './Partials/UpdatePasswordForm.vue';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm.vue';
import PasskeysPanel from './Partials/PasskeysPanel.vue';
import TwoFactorForm from './Partials/TwoFactorForm.vue';
import { Head } from '@inertiajs/vue3';
import { t } from '@/i18n';

defineProps({ mustVerifyEmail: Boolean, status: String, twoFactor: Object, recoveryCodes: { type: Array, default: null }, passkeys: Object });
</script>

<template>
    <Head :title="t('profile.title')" />

    <AuthenticatedLayout>
        <template #header><PageHeader>{{ t('profile.title') }}</PageHeader></template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel :title="t('profile.info_title')">
                <UpdateProfileInformationForm :must-verify-email="mustVerifyEmail" :status="status" />
            </Panel>

            <Panel :title="t('profile.password_title')">
                <UpdatePasswordForm />
            </Panel>

            <Panel :title="t('two_factor.title')">
                <TwoFactorForm :state="twoFactor" :recovery-codes="recoveryCodes" />
            </Panel>

            <Panel :title="t('passkeys.title')">
                <PasskeysPanel :state="passkeys" :impersonating="twoFactor.impersonating" />
            </Panel>

            <Panel :title="t('profile.delete_title')">
                <DeleteUserForm />
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
