<script setup>
import InputError from '@/Components/InputError.vue';
import { usePage } from '@inertiajs/vue3';
import { t } from '@/i18n';

// Who represents the unit's owner and how (ЗУЕС чл. 14): the name, who that person is, in which form the authorization was given and — for someone
// outside the owners and the household — how it was certified; a written or electronic authorization names its document (a copy goes with the protocol).
const props = defineProps({ row: Object, index: Number, options: Object, compact: Boolean });

const errors = () => usePage().props.errors;
const err = (key) => errors()[`entries.${props.index}.${key}`];
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
const small = 'h-9 w-full rounded-md border-control bg-paper-2 py-1 text-xs text-ink placeholder:text-muted';
const cls = props.compact ? small : field;

// Someone outside the owners and the household may only hold a written authorization (ал. 3): do not leave an oral or e-mailed form selected.
const kindChanged = () => {
    if (props.row.proxy_kind === 'third_party' && props.row.proxy_form !== 'written') props.row.proxy_form = 'written';
};
</script>

<template>
    <div class="grid gap-2" :class="compact ? 'w-56' : ''">
        <input v-model="row.proxy_name" :placeholder="t('assemblies.proxy')" :aria-label="t('assemblies.proxy')" :class="cls" />
        <InputError :message="err('proxy_name')" />

        <template v-if="row.proxy_name">
            <select v-model="row.proxy_kind" :aria-label="t('assemblies.proxy_kind')" :class="cls" @change="kindChanged">
                <option value="">{{ t('assemblies.proxy_kind') }}</option>
                <option v-for="k in options.kinds" :key="k.value" :value="k.value">{{ k.label }}</option>
            </select>
            <InputError :message="err('proxy_kind')" />

            <select v-model="row.proxy_form" :aria-label="t('assemblies.proxy_form')" :class="cls">
                <option value="">{{ t('assemblies.proxy_form') }}</option>
                <option v-for="f in options.forms" :key="f.value" :value="f.value" :disabled="row.proxy_kind === 'third_party' && f.value !== 'written'">{{ f.label }}</option>
            </select>
            <InputError :message="err('proxy_form')" />

            <template v-if="row.proxy_kind === 'third_party'">
                <select v-model="row.proxy_certification" :aria-label="t('assemblies.proxy_certification')" :class="cls">
                    <option value="">{{ t('assemblies.proxy_certification') }}</option>
                    <option v-for="c in options.certifications" :key="c.value" :value="c.value">{{ c.label }}</option>
                </select>
                <InputError :message="err('proxy_certification')" />
            </template>

            <template v-if="row.proxy_form && row.proxy_form !== 'oral'">
                <input v-model="row.proxy_document" :placeholder="t('assemblies.proxy_document')" :aria-label="t('assemblies.proxy_document')" :class="cls" />
                <InputError :message="err('proxy_document')" />
            </template>
            <p v-else-if="row.proxy_form === 'oral'" class="text-xs text-ink-2">{{ t('assemblies.proxy_oral_note') }}</p>
        </template>
    </div>
</template>
