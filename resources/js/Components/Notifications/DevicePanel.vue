<script setup>
import Panel from '@/Components/Panel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { currentSubscription, isIos, isStandalone, pushSupported, sendTest, subscribe, unsubscribe } from '@/push';
import { t } from '@/i18n';

// This device: install the app, and receive notifications as messages on the phone. The choice of WHAT to receive is the matrix below.
const props = defineProps({ push: Object });

const ready = ref(false);
const on = ref(false);          // this browser holds a subscription
const permission = ref('default');
const devices = ref(props.push?.devices ?? 0);
const busy = ref(false);
const note = ref('');
const failed = ref(false);

const supported = pushSupported();
const standalone = isStandalone();
const ios = isIos();
const installable = ref(!!window.installPrompt);
const syncInstall = () => (installable.value = !!window.installPrompt);

onMounted(async () => {
    window.addEventListener('installprompt-ready', syncInstall);
    if (supported) {
        permission.value = Notification.permission;
        on.value = !!(await currentSubscription().catch(() => null)) && permission.value === 'granted';
    }
    ready.value = true;
});
onUnmounted(() => window.removeEventListener('installprompt-ready', syncInstall));

// What the user is told, in order of what is in their way.
const state = computed(() => {
    if (!props.push) return 'server';
    if (!supported) return ios && !standalone ? 'ios' : 'unsupported';
    if (permission.value === 'denied') return 'denied';

    return on.value ? 'on' : 'off';
});

const run = async (job) => {
    busy.value = true;
    note.value = '';
    failed.value = false;
    try {
        await job();
    } catch {
        failed.value = true;
        note.value = t('notifications.device_error');
    } finally {
        busy.value = false;
        permission.value = supported ? Notification.permission : 'default';
    }
};

const enable = () => run(async () => {
    const count = await subscribe(props.push.public_key);
    if (count !== null) {
        on.value = true;
        devices.value = count;
    }
});
const disable = () => run(async () => {
    const count = await unsubscribe();
    on.value = false;
    if (count !== null) devices.value = count;
});
const test = () => run(async () => {
    const { sent } = await sendTest();
    failed.value = sent === 0;
    note.value = sent ? t('notifications.device_test_sent') : t('notifications.device_test_failed');
});
const install = async () => {
    const prompt = window.installPrompt;
    if (!prompt) return;
    prompt.prompt();
    await prompt.userChoice;
    window.installPrompt = null;
    syncInstall();
};
</script>

<template>
    <Panel :title="t('notifications.device_title')">
        <p class="text-sm text-ink-2">{{ t('notifications.device_intro') }}</p>

        <div class="mt-3 space-y-3" :aria-busy="busy">
            <!-- Push on this device -->
            <p v-if="state === 'server'" class="rounded-md bg-paper-3 p-3 text-sm text-ink-2">{{ t('notifications.push_unavailable') }}</p>
            <p v-else-if="state === 'ios'" class="rounded-md bg-warn-tint p-3 text-sm text-warn-ink">{{ t('notifications.device_ios') }}</p>
            <p v-else-if="state === 'unsupported'" class="rounded-md bg-paper-3 p-3 text-sm text-ink-2">{{ t('notifications.device_unsupported') }}</p>
            <p v-else-if="state === 'denied'" class="rounded-md bg-warn-tint p-3 text-sm text-warn-ink">{{ t('notifications.device_denied') }}</p>
            <template v-else-if="ready">
                <p class="text-sm font-medium" :class="state === 'on' ? 'text-success-ink' : 'text-ink'">{{ state === 'on' ? t('notifications.device_on') : t('notifications.device_off') }}</p>
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
                    <PrimaryButton v-if="state === 'off'" type="button" :disabled="busy" @click="enable">{{ t('notifications.device_enable') }}</PrimaryButton>
                    <template v-else>
                        <SecondaryButton type="button" :disabled="busy" @click="test">{{ t('notifications.device_test') }}</SecondaryButton>
                        <SecondaryButton type="button" :disabled="busy" @click="disable">{{ t('notifications.device_disable') }}</SecondaryButton>
                    </template>
                </div>
                <p v-if="devices" class="figure text-[0.8125rem] text-muted">{{ t('notifications.device_count', { count: devices }) }}</p>
            </template>
            <p v-if="note" class="text-sm" :class="failed ? 'text-error' : 'text-success-ink'" role="status">{{ note }}</p>

            <!-- Installing the app -->
            <div class="border-t border-rule pt-3">
                <p class="text-sm font-medium text-ink">{{ t('notifications.install_title') }}</p>
                <p v-if="standalone" class="mt-1 text-sm text-success-ink">{{ t('notifications.installed') }}</p>
                <template v-else>
                    <p class="mt-1 text-sm text-ink-2">{{ t('notifications.install_intro') }}</p>
                    <SecondaryButton v-if="installable" type="button" class="mt-2 w-full sm:w-auto" @click="install">{{ t('notifications.install') }}</SecondaryButton>
                    <p v-else-if="ios" class="mt-1 text-sm text-ink-2">{{ t('notifications.install_ios') }}</p>
                </template>
            </div>
        </div>
    </Panel>
</template>
