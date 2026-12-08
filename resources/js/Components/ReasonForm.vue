<script setup>
import { onMounted, ref } from 'vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { t } from '@/i18n';

// A destructive step that needs a reason (voiding a charge or a payment): opens in place, takes the cursor, Esc cancels.
defineProps({ summary: String, placeholder: String, action: String });
const emit = defineEmits(['confirm', 'cancel']);

const reason = ref('');
const input = ref(null);
onMounted(() => input.value?.focus());
</script>

<template>
    <form class="space-y-3 bg-error-tint p-4" @submit.prevent="emit('confirm', reason)" @keydown.esc="emit('cancel')">
        <p v-if="summary" class="text-sm text-error">{{ summary }}</p>
        <input ref="input" v-model="reason" required :placeholder="placeholder" :aria-label="placeholder" class="h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10 sm:max-w-sm" />
        <div class="flex flex-wrap gap-2">
            <DangerButton>{{ action }}</DangerButton>
            <SecondaryButton type="button" @click="emit('cancel')">{{ t('common.cancel') }}</SecondaryButton>
        </div>
    </form>
</template>
