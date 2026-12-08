<script setup>
// The result of a survey, one block per question: each option with its count and share, or the free texts. Used by the manager and the owner.
import { t } from '@/i18n';

defineProps({ results: Array });
</script>

<template>
    <div class="space-y-5">
        <section v-for="(q, i) in results" :key="q.id">
            <h3 class="font-medium text-ink">{{ i + 1 }}. {{ q.text }}</h3>
            <p class="figure text-[0.8125rem] text-muted">{{ t('surveys.answers_n', { count: q.answered }) }}</p>

            <ul v-if="q.options" class="mt-2 space-y-2">
                <li v-for="o in q.options" :key="o.id">
                    <div class="flex items-baseline justify-between gap-3 text-sm"><span class="min-w-0 break-words text-ink">{{ o.label }}</span><span class="figure shrink-0 text-ink-2">{{ o.count }} · {{ o.percent }}&nbsp;%</span></div>
                    <div class="mt-1 h-2 overflow-hidden rounded-full bg-paper-3" aria-hidden="true"><div class="h-full origin-left rounded-full bg-accent" :style="{ transform: `scaleX(${o.percent / 100})` }"></div></div>
                </li>
            </ul>

            <template v-else-if="q.texts">
                <p v-if="!q.texts.length" class="mt-2 text-sm text-ink-2">{{ t('surveys.no_answers') }}</p>
                <ul v-else class="mt-2 space-y-2">
                    <li v-for="(text, k) in q.texts" :key="k" class="whitespace-pre-line break-words rounded-md bg-paper-3 px-3 py-2 text-sm text-ink">{{ text }}</li>
                </ul>
            </template>
        </section>
    </div>
</template>
