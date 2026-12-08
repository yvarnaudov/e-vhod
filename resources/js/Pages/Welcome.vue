<script setup>
import BrandMark from '@/Components/BrandMark.vue';
import { Head, Link } from '@inertiajs/vue3';
import PrimaryLink from '@/Components/PrimaryLink.vue';
import SecondaryLink from '@/Components/SecondaryLink.vue';
import ThemeToggle from '@/Components/ThemeToggle.vue';
import ThemedImage from '@/Components/ThemedImage.vue';
import { t } from '@/i18n';

defineProps({ canLogin: Boolean, canRegister: Boolean });

const more = ['bank', 'expenses', 'reports', 'communication', 'documents', 'privacy'];
</script>

<template>
    <Head :title="t('app.name')">
        <meta name="description" :content="t('welcome.description')" />
    </Head>

    <div class="guest-shell min-h-screen bg-paper text-ink">
        <header class="border-b border-rule">
            <nav class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-3 sm:px-6 lg:px-8" :aria-label="t('welcome.nav_label')">
                <Link href="/" class="inline-flex min-h-11 items-center gap-3 rounded-md pe-2 text-ink">
                    <span class="inline-flex size-9 items-center justify-center rounded-md bg-brand text-on-brand">
                        <BrandMark class="size-6" />
                    </span>
                    <span class="text-base font-semibold">{{ t('app.name') }}</span>
                </Link>
                <div class="flex items-center gap-2">
                    <ThemeToggle />
                    <SecondaryLink v-if="canLogin" :href="route('login')">{{ t('auth.login') }}</SecondaryLink>
                    <span class="hidden sm:contents"><PrimaryLink v-if="canRegister" :href="route('register')">{{ t('welcome.start') }}</PrimaryLink></span>
                </div>
            </nav>
        </header>

        <main>
            <!-- Hero: the headline, one sentence and the action; the real dashboard rises under them. -->
            <section class="mx-auto max-w-7xl px-4 pt-12 sm:px-6 sm:pt-16 lg:px-8 lg:pt-20">
                <h1 class="min-w-0 break-words max-w-3xl text-4xl font-semibold text-ink sm:text-5xl lg:text-6xl" style="letter-spacing: var(--tracking-display)">{{ t('welcome.hero_title') }}</h1>
                <p class="mt-4 max-w-2xl text-lg text-ink-2">{{ t('welcome.hero_lead') }}</p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:items-center">
                    <PrimaryLink v-if="canRegister" :href="route('register')">{{ t('welcome.start') }}</PrimaryLink>
                    <SecondaryLink v-if="canLogin" :href="route('login')">{{ t('auth.login') }}</SecondaryLink>
                    <p class="text-sm text-muted sm:ms-2">{{ t('welcome.hero_note') }}</p>
                </div>

                <figure class="mt-12 overflow-hidden rounded-t-lg shadow-panel" data-slot="hero" data-kind="product">
                    <ThemedImage name="hero" :width="2880" :height="1400" :alt="t('welcome.hero_alt')" eager />
                </figure>
            </section>

            <!-- Money -->
            <section class="mx-auto grid max-w-7xl items-center gap-8 px-4 py-16 sm:px-6 lg:grid-cols-12 lg:gap-12 lg:px-8 lg:py-24">
                <div class="lg:col-span-5">
                    <h2 class="min-w-0 break-words text-3xl font-semibold text-ink" style="letter-spacing: var(--tracking-display)">{{ t('welcome.money_title') }}</h2>
                    <p class="mt-4 text-ink-2">{{ t('welcome.money_body') }}</p>
                </div>
                <figure class="overflow-hidden rounded-lg shadow-panel lg:col-span-7" data-slot="money" data-kind="product">
                    <ThemedImage name="charges" :width="2032" :height="1440" :alt="t('welcome.money_alt')" />
                </figure>
            </section>

            <!-- Assemblies -->
            <section class="border-y border-rule bg-paper-3">
                <div class="mx-auto grid max-w-7xl items-center gap-8 px-4 py-16 sm:px-6 lg:grid-cols-12 lg:gap-12 lg:px-8 lg:py-24">
                    <figure class="overflow-hidden rounded-lg shadow-panel lg:col-span-7" data-slot="assembly" data-kind="product">
                        <ThemedImage name="assembly" :width="2032" :height="1440" :alt="t('welcome.assembly_alt')" />
                    </figure>
                    <div class="lg:col-span-5 lg:col-start-8">
                        <h2 class="min-w-0 break-words text-3xl font-semibold text-ink" style="letter-spacing: var(--tracking-display)">{{ t('welcome.assembly_title') }}</h2>
                        <p class="mt-4 text-ink-2">{{ t('welcome.assembly_body') }}</p>
                    </div>
                </div>
            </section>

            <!-- Portal -->
            <section class="mx-auto grid max-w-7xl items-center gap-10 px-4 py-16 sm:px-6 lg:grid-cols-12 lg:gap-12 lg:px-8 lg:py-24">
                <div class="lg:col-span-6 lg:col-start-2">
                    <h2 class="min-w-0 break-words text-3xl font-semibold text-ink" style="letter-spacing: var(--tracking-display)">{{ t('welcome.portal_title') }}</h2>
                    <p class="mt-4 max-w-xl text-ink-2">{{ t('welcome.portal_body') }}</p>
                </div>
                <figure class="mx-auto w-full max-w-xs overflow-hidden rounded-lg shadow-panel lg:col-span-4" data-slot="portal" data-kind="product">
                    <ThemedImage name="portal" :width="780" :height="1688" :alt="t('welcome.portal_alt')" />
                </figure>
            </section>

            <!-- The rest, in type -->
            <section class="border-t border-rule">
                <div class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8 lg:py-24">
                    <h2 class="min-w-0 break-words text-3xl font-semibold text-ink" style="letter-spacing: var(--tracking-display)">{{ t('welcome.more_title') }}</h2>
                    <dl class="mt-8 grid gap-x-12 sm:grid-cols-2">
                        <div v-for="key in more" :key="key" class="border-t border-rule py-5">
                            <dt class="text-base font-semibold text-ink">{{ t('welcome.more.' + key + '.name') }}</dt>
                            <dd class="mt-1 text-ink-2">{{ t('welcome.more.' + key + '.text') }}</dd>
                        </div>
                    </dl>
                </div>
            </section>

            <!-- Plans -->
            <section class="border-y border-rule bg-paper-3">
                <div class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8 lg:py-24">
                    <h2 class="min-w-0 break-words max-w-2xl text-3xl font-semibold text-ink" style="letter-spacing: var(--tracking-display)">{{ t('welcome.plans_title') }}</h2>
                    <div class="mt-8 grid gap-4 md:grid-cols-2 md:gap-6">
                        <div class="rounded-lg bg-paper-2 p-6 shadow-panel">
                            <h3 class="text-lg font-semibold text-ink">{{ t('welcome.plans_free') }}</h3>
                            <p class="mt-2 text-ink-2">{{ t('welcome.plans_free_text') }}</p>
                        </div>
                        <div class="rounded-lg bg-paper-2 p-6 shadow-panel">
                            <h3 class="text-lg font-semibold text-ink">{{ t('welcome.plans_paid') }}</h3>
                            <p class="mt-2 text-ink-2">{{ t('welcome.plans_paid_text') }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Close -->
            <section class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8 lg:py-24">
                <h2 class="min-w-0 break-words max-w-2xl text-3xl font-semibold text-ink sm:text-4xl" style="letter-spacing: var(--tracking-display)">{{ t('welcome.close_title') }}</h2>
                <p class="mt-4 max-w-xl text-lg text-ink-2">{{ t('welcome.close_lead') }}</p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:items-center">
                    <PrimaryLink v-if="canRegister" :href="route('register')">{{ t('welcome.start') }}</PrimaryLink>
                    <p v-if="canLogin" class="text-sm text-ink-2 sm:ms-2">{{ t('welcome.has_account') }} <Link :href="route('login')" class="font-medium text-link underline underline-offset-4">{{ t('auth.login') }}</Link></p>
                </div>
            </section>
        </main>

        <footer class="border-t border-rule">
            <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-x-6 gap-y-2 px-4 py-6 text-sm text-ink-2 sm:px-6 lg:px-8">
                <span class="font-medium text-ink">{{ t('app.name') }}</span>
                <Link :href="route('privacy')" class="inline-flex min-h-11 items-center underline underline-offset-4 hover:text-ink">{{ t('welcome.privacy') }}</Link>
            </div>
        </footer>
    </div>
</template>
