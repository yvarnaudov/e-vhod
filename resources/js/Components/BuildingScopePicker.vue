<script setup>
import { t } from '@/i18n';

// "All buildings" or a chosen set. v-model is { restricted: bool, building_ids: [] }.
const model = defineModel({ type: Object, required: true });
defineProps({ buildings: Array, name: { type: String, default: 'scope' } });

const row = 'flex min-h-11 items-center gap-3 text-sm text-ink';
</script>

<template>
    <fieldset class="space-y-1">
        <legend class="sr-only">{{ t('members.scope') }}</legend>
        <label :class="row"><input type="radio" :name="name" :checked="!model.restricted" class="size-5" @change="model.restricted = false" /> {{ t('members.scope_all') }}</label>
        <label :class="row"><input type="radio" :name="name" :checked="model.restricted" class="size-5" @change="model.restricted = true" /> {{ t('members.scope_selected') }}</label>
        <div v-if="model.restricted" class="ms-8 grid gap-x-4 sm:grid-cols-2">
            <label v-for="b in buildings" :key="b.id" :class="row">
                <input v-model="model.building_ids" type="checkbox" :value="b.id" class="size-5 rounded" /> {{ b.name }}
            </label>
        </div>
    </fieldset>
</template>
