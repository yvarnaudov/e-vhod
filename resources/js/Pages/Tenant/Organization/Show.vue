<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import DescriptionItem from '@/Components/DescriptionItem.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Panel from '@/Components/Panel.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import { t } from '@/i18n';

const props = defineProps({ organization: Object, contacts: Array, can_edit: Boolean });

// What the organization has filled in, in the order of its settings page (the name is the title).
const fields = computed(() => ['legal_name', 'eik', 'vat_number', 'address', 'city', 'phone', 'email'].filter((f) => props.organization[f]));
const label = (f) => (f === 'manager_register' ? t('organization_info.manager_register') : t(`settings.${f}`));
const tel = (phone) => `tel:${phone.replace(/[^+\d]/g, '')}`;
</script>

<template>
    <Head :title="organization.name" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader>
                {{ organization.name }}
                <template v-if="can_edit" #actions><SecondaryLink :href="route('tenant.settings.edit')">{{ t('organization_info.edit') }}</SecondaryLink></template>
            </PageHeader>
        </template>

        <div class="max-w-7xl space-y-4 px-4 py-6 sm:space-y-6 sm:px-6 sm:py-8 lg:px-8">
            <Panel :title="t('organization_info.details')">
                <dl v-if="fields.length || organization.manager_register" class="grid gap-x-6 gap-y-3 sm:grid-cols-2 lg:grid-cols-3">
                    <DescriptionItem v-for="f in fields" :key="f" :label="label(f)">
                        <a v-if="f === 'phone'" :href="tel(organization.phone)" class="figure font-medium text-link hover:underline">{{ organization.phone }}</a>
                        <a v-else-if="f === 'email'" :href="`mailto:${organization.email}`" class="break-all font-medium text-link hover:underline">{{ organization.email }}</a>
                        <span v-else :class="['eik', 'vat_number'].includes(f) ? 'figure' : ''" class="font-medium text-ink">{{ organization[f] }}</span>
                    </DescriptionItem>
                    <DescriptionItem v-if="organization.manager_register" :label="label('manager_register')"><span class="font-medium text-ink">{{ organization.manager_register }}</span></DescriptionItem>
                </dl>
                <p v-else class="text-sm text-ink-2">{{ t('organization_info.empty') }}</p>
            </Panel>

            <Panel v-if="contacts.length" :title="t('organization_info.contacts')">
                <ul class="-my-3 divide-y divide-rule">
                    <li v-for="c in contacts" :key="c.building" class="py-3">
                        <p class="text-sm text-ink-2">{{ c.position }} · {{ c.building }}</p>
                        <p class="font-medium text-ink">{{ c.name }}</p>
                        <p class="mt-1 flex flex-wrap gap-x-5 text-sm">
                            <a v-if="c.phone" :href="tel(c.phone)" class="figure inline-flex min-h-11 items-center font-medium text-link hover:underline sm:min-h-8">{{ c.phone }}</a>
                            <a v-if="c.email" :href="`mailto:${c.email}`" class="inline-flex min-h-11 items-center break-all font-medium text-link hover:underline sm:min-h-8">{{ c.email }}</a>
                        </p>
                    </li>
                </ul>
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
