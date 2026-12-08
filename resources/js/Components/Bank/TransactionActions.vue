<script setup>
import { reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import RowAction from '@/Components/RowAction.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SelectInput from '@/Components/SelectInput.vue';
import StatusChip from '@/Components/StatusChip.vue';
import UnitPicker from '@/Components/UnitPicker.vue';
import { t } from '@/i18n';

// What can be done with one bank movement: confirm the suggested unit, pick another, link or create an expense, ignore, restore.
// It keeps its own little state, so a list can show it in a card or in a table cell without sharing anything.
const props = defineProps({ tx: Object, units: Array, funds: Array, categories: Array, suppliers: Array, can: Object });

const unitChoice = ref('');
const expenseChoice = ref('');
const creating = ref(false);
const newExpense = reactive({ fund_id: props.funds[0]?.id ?? '', category_id: props.categories[0]?.id ?? '', supplier_id: '', description: '' });

const post = (name, body = {}) => router.post(route(name, { bankTransaction: props.tx.id }), body, { preserveScroll: true });
const confirmMatch = (unitId) => unitId && post('tenant.bank-transactions.match', { unit_id: unitId });
const linkExpense = () => expenseChoice.value && post('tenant.bank-transactions.link-expense', { expense_id: expenseChoice.value });
const createExpense = () => router.post(route('tenant.bank-transactions.create-expense', { bankTransaction: props.tx.id }), { ...newExpense, supplier_id: newExpense.supplier_id || null, description: newExpense.description || props.tx.reference }, { preserveScroll: true, onSuccess: () => (creating.value = false) });

const tone = { high: 'success', medium: 'warn', low: 'neutral' };
const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';
</script>

<template>
    <div class="space-y-2">
        <template v-if="tx.status === 'unmatched' && can.match">
            <template v-if="tx.incoming">
                <div v-if="tx.suggestion" class="space-y-1 rounded-md bg-paper-3 p-3">
                    <p class="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <StatusChip :tone="tone[tx.suggestion.confidence] ?? 'neutral'">{{ t('bank.confidence') }}: {{ tx.suggestion.confidence_label }}</StatusChip>
                        <span class="text-sm font-medium text-ink">{{ tx.suggestion.unit }}</span>
                    </p>
                    <p class="text-[0.8125rem] text-ink-2">{{ tx.suggestion.reasons.join(', ') }}</p>
                    <PrimaryButton type="button" class="w-full sm:w-auto" @click="confirmMatch(tx.suggestion.unit_id)">{{ t('bank.confirm') }}</PrimaryButton>
                </div>
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <UnitPicker v-model="unitChoice" :units="units" :placeholder="t('bank.choose_unit')" class="min-w-0 sm:w-56" />
                    <SecondaryButton type="button" :disabled="!unitChoice" @click="confirmMatch(unitChoice)">{{ t('bank.match_to') }}</SecondaryButton>
                </div>
            </template>

            <template v-else-if="can.expense">
                <div v-if="tx.expense_candidates.length" class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <SelectInput v-model="expenseChoice" :aria-label="t('bank.choose_expense')" class="min-w-0 sm:w-56">
                        <option value="">{{ t('bank.choose_expense') }}</option>
                        <option v-for="e in tx.expense_candidates" :key="e.id" :value="e.id">{{ e.label }}</option>
                    </SelectInput>
                    <SecondaryButton type="button" :disabled="!expenseChoice" @click="linkExpense">{{ t('bank.link_expense') }}</SecondaryButton>
                </div>
                <RowAction class="-ms-3" @click="creating = !creating">{{ t('bank.create_expense') }}</RowAction>
                <form v-if="creating" class="grid gap-2 rounded-md bg-paper-3 p-3" @submit.prevent="createExpense">
                    <SelectInput v-model="newExpense.fund_id" :aria-label="t('bank.fund')"><option v-for="fd in funds" :key="fd.id" :value="fd.id">{{ t('bank.fund') }}: {{ fd.name }}</option></SelectInput>
                    <SelectInput v-model="newExpense.category_id" :aria-label="t('expenses.category')"><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></SelectInput>
                    <SelectInput v-model="newExpense.supplier_id" :aria-label="t('bank.supplier')"><option value="">{{ t('bank.supplier') }}</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></SelectInput>
                    <input v-model="newExpense.description" :placeholder="tx.reference" :aria-label="t('expenses.description')" :class="field" />
                    <PrimaryButton class="w-full sm:w-auto">{{ t('bank.create_expense') }}</PrimaryButton>
                </form>
            </template>

            <RowAction tone="neutral" class="-ms-3" @click="post('tenant.bank-transactions.ignore')">{{ t('bank.ignore') }}</RowAction>
        </template>

        <RowAction v-else-if="tx.status === 'ignored' && can.match" class="-ms-3" @click="post('tenant.bank-transactions.restore')">{{ t('bank.restore') }}</RowAction>
    </div>
</template>
