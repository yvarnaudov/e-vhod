<script setup>
import BrandMark from '@/Components/BrandMark.vue';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import FlashMessages from '@/Components/FlashMessages.vue';
import PasskeyOffer from '@/Components/PasskeyOffer.vue';
import BuildingSwitcher from '@/Components/Buildings/BuildingSwitcher.vue';
import CountBadge from '@/Components/CountBadge.vue';
import ThemeToggle from '@/Components/ThemeToggle.vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { t } from '@/i18n';

const page = usePage();
const menuOpen = ref(false);

const tenant = computed(() => page.props.auth.tenant);
const can = (permission) => page.props.auth.can.includes(permission);

// Navigation entries; only those the user is allowed to see in the current tenant.
const adminLink = computed(() =>
    page.props.auth.user.is_platform_admin && !page.props.impersonating
        ? { label: t('nav.admin'), href: route('admin.tenants.index'), active: route().current('admin.*'), icon: 'admin' }
        : null,
);

const icons = {
    dashboard: 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z',
    home: 'M4 21V8l8-5 8 5v13M9 21v-6h6v6',
    assemblies: 'M5 5h14v15H5zM5 10h14M9 3v4M15 3v4',
    persons: 'M9 11a3.5 3.5 0 100-7 3.5 3.5 0 000 7zM2.5 20c0-3.3 2.9-5.5 6.5-5.5s6.5 2.2 6.5 5.5M17 4.2a3.5 3.5 0 010 6.6M18.5 14.7c2 .6 3 2.3 3 5.3',
    fees: 'M20 12l-8 8-9-9V3h8zM7.5 7.5h.01',
    campaigns: 'M5 21V4M5 4h11l-2 4 2 4H5',
    charges: 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6',
    payments: 'M3 6h18v12H3zM3 10h18M7 15h3',
    epay: 'M3 7h16a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2zM3 7l2-3h12v3M16 13.5h.01',
    reports: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    bank: 'M3 10l9-6 9 6M5 10v8M9 10v8M15 10v8M19 10v8M3 20h18',
    signals: 'M12 4l9 16H3zM12 10v4M12 17h.01',
    expenses: 'M4 7h14a2 2 0 012 2v9a2 2 0 01-2 2H4zM4 7l12-3v3M16 13h2',
    passport: 'M8 4h8l1 2h2v15H5V6h2zM9 4h6M9 14l2 2 4-4',
    contracts: 'M7 3h7l5 5v13H7zM14 3v5h5M10 15c1-2 2 2 3 0s2 1 3-1',
    announcements: 'M4 10v4l12 4V6zM16 9a3 3 0 010 6M7 15v4',
    surveys: 'M6 3h12v18H6zM9 8h6M9 12h6M9 16h3',
    documents: 'M7 3h7l5 5v13H7zM14 3v5h5M10 13h6M10 17h6',
    members: 'M12 12a4 4 0 100-8 4 4 0 000 8zM4 21c0-4 3.6-6 8-6s8 2 8 6',
    roles: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z',
    privacy: 'M6 11h12v9H6zM9 11V8a3 3 0 016 0v3',
    audit: 'M12 8v4l3 2M21 12a9 9 0 11-3-6.7M21 4v5h-5',
    settings: 'M4 7h9M17 7h3M4 17h3M11 17h9M15 5v4M9 15v4',
    admin: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6zM9 12l2 2 4-4',
    menu: 'M4 7h16M4 12h16M4 17h16',
    organization: 'M4 8h16v11H4zM9 8V5h6v3M4 13h16',
    organizations: 'M4 21V4h10v17M14 9h6v12M2 21h20M8 8h2M8 12h2M8 16h2',
    logout: 'M10 4H5v16h5M15 8l4 4-4 4M19 12H9',
};

const item = (permission, label, name, pattern, icon) =>
    (Array.isArray(permission) ? permission.some(can) : can(permission)) && { label: t(label), href: route(name), active: route().current(pattern), icon };

// Top-level navigation: single links and dropdown groups, each entry only when the user may use it.
const groups = computed(() => {
    if (!tenant.value) return adminLink.value ? [{ single: adminLink.value }] : [];

    const grouped = [
        { label: t('nav.group_properties'), items: [
            item('units.view', 'nav.units', 'tenant.units.index', 'tenant.units.*', 'home'),
            item('assemblies.view', 'nav.assemblies', 'tenant.assemblies.index', 'tenant.assemblies.*', 'assemblies'),
            item('announcements.view', 'nav.announcements', 'tenant.announcements.index', 'tenant.announcements.*', 'announcements'),
            item('surveys.view', 'nav.surveys', 'tenant.surveys.index', 'tenant.surveys.*', 'surveys'),
            item('signals.view', 'nav.signals', 'tenant.signals.index', 'tenant.signals.*', 'signals'),
            item('documents.view', 'nav.documents', 'tenant.documents.index', 'tenant.documents.*', 'documents'),
            page.props.features?.passport && item('buildings.view', 'nav.passport', 'tenant.passport.index', 'tenant.passport.*', 'passport'),
            item('persons.view', 'nav.persons', 'tenant.persons.index', 'tenant.persons.*', 'persons'),
        ] },
        { label: t('nav.group_finance'), items: [
            item(['fees.manage', 'charges.view'], 'nav.fees', 'tenant.fee-schedules.index', 'tenant.fee-schedules.*', 'fees'),
            page.props.entitlements?.['feature.campaigns'] !== false && item(['fees.manage', 'charges.view'], 'nav.campaigns', 'tenant.campaigns.index', 'tenant.campaigns.*', 'campaigns'),
            item('charges.view', 'nav.charges', 'tenant.charges.index', 'tenant.charges.*', 'charges'),
            item('payments.view', 'nav.payments', 'tenant.payments.index', 'tenant.payments.*', 'payments'),
            item('reports.view', 'nav.reports', 'tenant.reports.index', 'tenant.reports.*', 'reports'),
            item('payments.view', 'nav.epay', 'tenant.epay.index', 'tenant.epay.*', 'epay'),
            item('funds.view', 'nav.bank', 'tenant.bank-accounts.index', 'tenant.bank*', 'bank'),
            item('expenses.view', 'nav.expenses', 'tenant.expenses.index', 'tenant.expenses.*', 'expenses'),
            item(['suppliers.manage', 'expenses.view'], 'nav.contracts', 'tenant.contracts.index', 'tenant.contracts.*', 'contracts'),
        ] },
        { label: t('nav.group_organization'), items: [
            item('members.manage', 'nav.members', 'tenant.members.index', 'tenant.members.*', 'members'),
            item('roles.manage', 'nav.roles', 'tenant.roles.index', 'tenant.roles.*', 'roles'),
            item('privacy.manage', 'nav.privacy_requests', 'tenant.privacy-requests.index', 'tenant.privacy-requests.*', 'privacy'),
            item('audit.view', 'nav.audit', 'tenant.audit.index', 'tenant.audit.*', 'audit'),
            item('tenant.settings.manage', 'nav.settings', 'tenant.settings.edit', 'tenant.settings.*', 'settings'),
        ] },
    ].map((g) => ({ ...g, items: g.items.filter(Boolean) })).filter((g) => g.items.length);

    // Owner / resident portal: plain links for portal-only users, a dropdown for staff who also have a linked person record.
    const portal = page.props.auth.portal ? [
        { label: t('nav.portal_home'), href: route('tenant.portal.home'), active: route().current('tenant.portal.home') || route().current('tenant.portal.unit'), icon: 'home' },
        { label: t('nav.announcements'), href: route('tenant.portal.announcements.index'), active: route().current('tenant.portal.announcements.*'), badge: page.props.unreadAnnouncements, icon: 'announcements' },
        { label: t('nav.surveys'), href: route('tenant.portal.surveys.index'), active: route().current('tenant.portal.surveys.*'), icon: 'surveys' },
        { label: t('nav.documents'), href: route('tenant.portal.documents.index'), active: route().current('tenant.portal.documents.*'), icon: 'documents' },
        { label: t('nav.portal_signals'), href: route('tenant.portal.signals.index'), active: route().current('tenant.portal.signals.*'), icon: 'signals' },
        { label: t('nav.portal_privacy'), href: route('tenant.portal.privacy'), active: route().current('tenant.portal.privacy*'), icon: 'privacy' },
    ] : [];
    const portalOnly = portal.length && !page.props.auth.can.length;

    return [
        ...(portalOnly ? portal.map((single) => ({ single })) : [{ single: { label: t('nav.dashboard'), href: route('tenant.dashboard'), active: route().current('tenant.dashboard'), icon: 'dashboard' } }]),
        ...(portal.length && !portalOnly ? [{ label: t('persons.portal'), items: portal }] : []),
        ...grouped,
        ...(adminLink.value ? [{ single: adminLink.value }] : []),
    ];
});

// The bar at the foot of a phone: the few places used every day, then the full menu. Each entry only when the user may use it.
const tabs = computed(() => {
    if (!tenant.value) return [];
    const portalOnly = page.props.auth.portal && !page.props.auth.can.length;
    if (portalOnly) {
        return [
            { icon: 'home', label: t('nav.dashboard'), href: route('tenant.portal.home'), active: route().current('tenant.portal.home') || route().current('tenant.portal.unit') },
            { icon: 'announcements', label: t('nav.announcements'), href: route('tenant.portal.announcements.index'), active: route().current('tenant.portal.announcements.*'), badge: page.props.unreadAnnouncements },
            { icon: 'documents', label: t('nav.documents'), href: route('tenant.portal.documents.index'), active: route().current('tenant.portal.documents.*') },
            { icon: 'signals', label: t('nav.signals'), href: route('tenant.portal.signals.index'), active: route().current('tenant.portal.signals.*') },
        ];
    }
    const daily = [
        ['charges.view', 'charges', 'nav.tab_charges', 'tenant.charges.index', 'tenant.charges.*'],
        ['payments.view', 'payments', 'nav.payments', 'tenant.payments.index', 'tenant.payments.*'],
        ['signals.view', 'signals', 'nav.signals', 'tenant.signals.index', 'tenant.signals.*'],
        ['expenses.view', 'expenses', 'nav.expenses', 'tenant.expenses.index', 'tenant.expenses.*'],
        ['announcements.view', 'announcements', 'nav.announcements', 'tenant.announcements.index', 'tenant.announcements.*'],
        ['documents.view', 'documents', 'nav.documents', 'tenant.documents.index', 'tenant.documents.*'],
    ].filter(([permission]) => can(permission)).slice(0, 3).map(([, icon, label, name, pattern]) => ({ icon, label: t(label), href: route(name), active: route().current(pattern) }));
    return [{ icon: 'dashboard', label: t('nav.dashboard'), href: route('tenant.dashboard'), active: route().current('tenant.dashboard') }, ...daily];
});
const tabClass = (active) => [
    'relative flex min-h-14 min-w-0 flex-1 flex-col items-center justify-center gap-0.5 px-1 text-xs font-medium transition-colors duration-(--dur-micro)',
    active ? 'text-link before:absolute before:inset-x-4 before:top-0 before:h-[3px] before:rounded-b-full before:bg-accent' : 'text-ink-2 hover:text-ink active:bg-paper-3',
];

const canSearch = computed(() => !!tenant.value && ['units.view', 'persons.view', 'documents.view'].some(can));
const searchTerm = ref('');
const search = () => searchTerm.value.trim() && router.get(route('tenant.search'), { q: searchTerm.value.trim() });

const homeHref = computed(() => (tenant.value ? route('tenant.dashboard') : route('home')));

const initial = computed(() => (page.props.auth.user.name || '?').trim().charAt(0).toUpperCase());

// The layout is mounted again on every visit, so the open menu starts at the page's own link, not at the top of the list.
// Staff always work in one building; the switcher in the sidebar chooses it, the topbar names it on a phone where the menu is closed.
const buildings = computed(() => page.props.buildingSwitcher?.options ?? []);
const ownerBuildings = computed(() => page.props.portalBuildings ?? []);
const activeBuildingName = computed(() => buildings.value.find((b) => b.id === page.props.buildingSwitcher?.active)?.name ?? (ownerBuildings.value.length ? ownerBuildings.value.join(', ') : null));

const closeOnEscape = (e) => e.key === 'Escape' && (menuOpen.value = false);
// The top bar is flat at the top of the page; once the page scrolls under it, a hairline and a soft shade mark its edge.
const scrolled = ref(false);
const onScroll = () => (scrolled.value = window.scrollY > 4);
onMounted(() => {
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
    document.addEventListener('keydown', closeOnEscape);
    document.querySelector('#main-nav [aria-current="page"]')?.scrollIntoView({ block: 'nearest' });
});
onUnmounted(() => {
    window.removeEventListener('scroll', onScroll);
    document.removeEventListener('keydown', closeOnEscape);
});

// Mobile first: the base rules are the phone drawer, `lg:` turns it into the fixed sidebar.
const linkClass = (active) => [
    'relative flex min-h-11 items-center rounded-md px-3 py-2 text-[0.9375rem] transition-colors duration-(--dur-micro)',
    active
        ? 'bg-accent-tint-2 font-semibold text-accent'
        : 'font-medium text-ink-2 hover:bg-paper-3 hover:text-ink active:bg-rule',
];
</script>

<template>
    <div class="app-shell min-h-screen bg-paper text-ink">
        <div v-if="$page.props.impersonating" class="flex print:hidden flex-wrap items-center justify-center gap-x-4 gap-y-1 bg-warn-tint px-4 py-2 text-sm text-warn-ink">
            {{ t('admin.impersonating') }}
            <button type="button" class="min-h-8 font-semibold underline" @click="router.post(route('impersonation.stop'))">{{ t('admin.stop') }}</button>
        </div>

        <div class="lg:grid lg:grid-cols-[var(--sidebar-width)_minmax(0,1fr)] print:block">
            <div v-show="menuOpen" class="print:hidden fixed inset-0 z-(--z-sticky-nav) bg-scrim/50 lg:hidden" aria-hidden="true" @click="menuOpen = false"></div>

            <nav
                id="main-nav"
                :aria-label="t('nav.main')"
                class="print:hidden fixed inset-y-0 end-0 z-(--z-modal) flex w-[min(20rem,86vw)] flex-col overflow-hidden bg-paper-2 text-ink shadow-xl transition-[transform,visibility] duration-(--dur-short) ease-(--ease-out) lg:sticky lg:top-0 lg:z-auto lg:h-screen lg:border-e lg:border-rule lg:w-auto lg:translate-x-0 lg:visible lg:shadow-none"
                :class="menuOpen ? 'translate-x-0 visible' : 'translate-x-full invisible'"
            >
                <div class="flex min-h-16 shrink-0 items-center justify-between gap-2 py-3 ps-5 pe-2">
                    <!-- The system, not the organization: its mark and name (the organization is the one whose pages are open, see the building line below). -->
                    <Link :href="homeHref" class="flex min-w-0 items-center gap-3 rounded-md font-display text-2xl font-extrabold leading-snug tracking-tight text-ink">
                        <span class="inline-flex size-11 shrink-0 items-center justify-center rounded-(--radius-field) bg-brand text-on-brand">
                            <BrandMark class="size-6" />
                        </span>
                        <span class="min-w-0 truncate">{{ t('app.name') }}</span>
                    </Link>
                    <button type="button" class="inline-flex size-11 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule lg:hidden" :aria-label="t('nav.close_menu')" @click="menuOpen = false">
                        <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                    </button>
                </div>

                <BuildingSwitcher />
                <p v-if="ownerBuildings.length" class="flex shrink-0 items-center gap-3 px-5 py-3 text-sm text-ink-2" :title="t('nav.building')">
                    <svg class="size-5 shrink-0 text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" role="img" :aria-label="t('nav.building')"><path :d="icons.organizations" /></svg>
                    <span class="min-w-0 font-medium text-ink">{{ ownerBuildings.join(', ') }}</span>
                </p>

                <!-- Only the links scroll: the building chooser above them stays put. -->
                <div class="nav-scroll min-h-0 flex-1 space-y-1 overflow-y-auto px-3 pb-4 pt-2">
                    <template v-for="(group, i) in groups" :key="i">
                        <ul v-if="group.single">
                            <li>
                                <Link :href="group.single.href" :class="linkClass(group.single.active)" :aria-current="group.single.active ? 'page' : undefined"><svg class="me-3 size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icons[group.single.icon]" /></svg><span class="min-w-0 flex-1">{{ group.single.label }}</span><CountBadge :count="group.single.badge" /></Link>
                            </li>
                        </ul>
                        <div v-else class="pt-4">
                            <p class="px-3 pb-1.5 text-xs font-semibold uppercase tracking-[0.06em] text-muted">{{ group.label }}</p>
                            <ul class="space-y-0.5">
                                <li v-for="link in group.items" :key="link.href">
                                    <Link :href="link.href" :class="linkClass(link.active)" :aria-current="link.active ? 'page' : undefined"><svg class="me-3 size-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icons[link.icon]" /></svg><span class="min-w-0 flex-1">{{ link.label }}</span><CountBadge :count="link.badge" /></Link>
                                </li>
                            </ul>
                        </div>
                    </template>
                </div>
            </nav>

            <div class="min-w-0 pb-[calc(3.5rem+env(safe-area-inset-bottom))] lg:pb-0 print:pb-0">
                <nav :aria-label="t('nav.account')" class="print:hidden sticky top-0 z-(--z-sticky) flex h-16 items-center gap-1 bg-paper px-2 transition-shadow duration-(--dur-short) sm:gap-3 sm:px-6 lg:px-8" :class="scrolled && 'shadow-bar'">
                    <!-- Phone and tablet: the app's mark (the menu opens from the last tab at the foot); with no organization there is no tab bar, so the menu button stays. -->
                    <Link v-if="tenant" :href="homeHref" class="inline-flex size-11 shrink-0 items-center justify-center rounded-md lg:hidden" :aria-label="t('app.name')">
                        <span class="inline-flex size-9 items-center justify-center rounded-(--radius-field) bg-brand text-on-brand">
                            <BrandMark class="size-7" />
                        </span>
                    </Link>
                    <button v-else type="button" class="inline-flex size-11 shrink-0 items-center justify-center rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule lg:hidden" :aria-label="t('nav.open_menu')" aria-controls="main-nav" :aria-expanded="menuOpen" @click="menuOpen = true">
                        <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" /></svg>
                    </button>
                    <Link :href="homeHref" class="min-w-0 flex-1 leading-tight sm:hidden">
                        <span class="block truncate font-display text-base font-semibold tracking-tight text-ink">{{ activeBuildingName ?? t('app.name') }}</span>
                    </Link>

                    <form v-if="canSearch" role="search" class="relative hidden max-w-xl flex-1 sm:block" @submit.prevent="search">
                        <svg class="pointer-events-none absolute start-3.5 top-1/2 size-5 -translate-y-1/2 text-ink-2" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><circle cx="9" cy="9" r="5.5" /><path d="M13.5 13.5L17 17" /></svg>
                        <input v-model="searchTerm" type="search" :placeholder="t('search.go')" :aria-label="t('search.placeholder')" class="h-11 w-full border-rule! bg-paper-2! ps-10 text-[0.9375rem] placeholder:text-muted focus:border-accent! focus:ring-1 focus:ring-accent" />
                    </form>

                    <div class="ms-auto flex items-center gap-1 sm:gap-2">
                        <Link v-if="canSearch" :href="route('tenant.search')" class="inline-flex size-11 items-center justify-center rounded-(--radius-field) border border-rule bg-paper-2 text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule sm:hidden" :aria-label="t('search.title')">
                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5" /><path d="M16 16l4.5 4.5" /></svg>
                        </Link>
                        <ThemeToggle />
                        <Link v-if="tenant" :href="route('tenant.notifications.index')" class="relative inline-flex size-11 items-center justify-center rounded-(--radius-field) border border-rule bg-paper-2 text-ink-2 transition-colors duration-(--dur-micro) hover:bg-paper-3 hover:text-ink active:bg-rule" :aria-label="t('notifications.bell')">
                            <svg class="size-6" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" /></svg>
                            <span v-if="page.props.unreadNotifications" class="figure absolute end-1 top-1 inline-flex min-w-[1.1rem] items-center justify-center rounded-full bg-error px-1 text-[0.65rem] font-semibold leading-4 text-on-error">{{ page.props.unreadNotifications > 99 ? '99+' : page.props.unreadNotifications }}</span>
                        </Link>
                        <Dropdown align="right" width="48">
                            <template #trigger>
                                <button type="button" class="inline-flex min-h-11 items-center gap-2 whitespace-nowrap rounded-full border border-rule bg-paper-2 ps-1.5 pe-1.5 text-[0.9375rem] font-medium text-ink transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-rule md:pe-3" :aria-label="$page.props.auth.user.name">
                                    <span class="inline-flex size-8 items-center justify-center rounded-full bg-accent-tint font-display text-sm font-extrabold text-accent" aria-hidden="true">{{ initial }}</span>
                                    <!-- Wide screens: the name and, under it, the role in this organization; a phone shows them in the menu. -->
                                    <span class="hidden max-w-44 text-start leading-tight md:block">
                                        <span class="block truncate">{{ $page.props.auth.user.name }}</span>
                                        <span v-if="$page.props.auth.role" class="block truncate text-xs font-normal text-ink-2">{{ $page.props.auth.role }}</span>
                                    </span>
                                    <svg class="hidden size-4 md:block" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                                </button>
                            </template>

                            <template #content>
                                <div class="border-b border-rule px-4 py-2 text-sm md:hidden">
                                    <div class="font-medium text-ink">{{ $page.props.auth.user.name }}</div>
                                    <div class="truncate text-ink-2">{{ $page.props.auth.user.email }}</div>
                                    <div v-if="$page.props.auth.role" class="mt-1.5"><span class="inline-flex rounded-full bg-accent-tint px-2 py-0.5 text-xs font-medium text-accent">{{ $page.props.auth.role }}</span></div>
                                </div>
                                <DropdownLink :href="route('profile.edit')" :icon="icons.members">{{ t('nav.profile') }}</DropdownLink>
                                <DropdownLink v-if="tenant" :href="route('tenant.organization')" :icon="icons.organization">{{ t('nav.organization') }}</DropdownLink>
                                <DropdownLink v-if="!tenant || page.props.auth.organizations > 1" :href="route('tenants.index')" :icon="icons.organizations">{{ t('nav.organizations') }}</DropdownLink>
                                <DropdownLink :href="route('logout')" method="post" as="button" :icon="icons.logout">{{ t('nav.logout') }}</DropdownLink>
                            </template>
                        </Dropdown>
                    </div>
                </nav>

                <header v-if="$slots.header" class="mx-auto max-w-7xl px-4 pt-6 sm:px-6 sm:pt-8 lg:px-8 [&_h1]:font-display [&_h1]:text-[1.75rem] [&_h1]:font-extrabold [&_h1]:leading-[1.15] [&_h1]:text-ink sm:[&_h1]:text-[2rem]">
                    <slot name="header" />
                </header>

                <main id="main">
                    <FlashMessages />
                    <PasskeyOffer />
                    <div class="mx-auto max-w-7xl"><slot /></div>
                </main>
            </div>
        </div>

        <!-- Phone only: the places used every day within a thumb's reach, and the full menu behind the last one. -->
        <nav v-if="tenant" :aria-label="t('nav.tabs')" class="print:hidden fixed inset-x-0 bottom-0 z-(--z-sticky) flex border-t border-rule bg-paper-2 pb-[env(safe-area-inset-bottom)] lg:hidden">
            <Link v-for="tab in tabs" :key="tab.href" :href="tab.href" :class="tabClass(tab.active)" :aria-current="tab.active ? 'page' : undefined">
                <span class="relative">
                    <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icons[tab.icon]" /></svg>
                    <span v-if="tab.badge" class="absolute -end-3 -top-1"><CountBadge :count="tab.badge" class="!ms-0" /></span>
                </span>
                <span class="max-w-full truncate">{{ tab.label }}</span>
            </Link>
            <button type="button" :class="tabClass(menuOpen)" aria-controls="main-nav" :aria-expanded="menuOpen" @click="menuOpen = true">
                <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path :d="icons.menu" /></svg>
                <span>{{ t('nav.tab_menu') }}</span>
            </button>
        </nav>
    </div>
</template>
