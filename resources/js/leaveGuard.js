import { onMounted, onUnmounted } from 'vue';
import { router } from '@inertiajs/vue3';
import { ask } from '@/confirm';
import { t } from '@/i18n';

// A page form asks before what was typed is lost, as a modal does (DrawerForm): leaving it for another page, choosing another building
// in the switcher, or closing the tab while something is changed and not saved. The form's own save goes through; so do the partial
// reloads a page makes for itself (a list kept in a window, the counters…), which keep the form as it is.
//
// Usage, in a page's setup: `useLeaveGuard(form)` (or several forms).
export function useLeaveGuard(...forms) {
    const dirty = () => forms.some((f) => f.isDirty);
    let own = false; // the form's own submit is being sent
    let allowed = false; // the member said they may leave

    // The form's save starts a visit like any other: it is told apart while it is sent (the `before` event comes synchronously).
    for (const form of forms) {
        const submit = form.submit;
        form.submit = (...args) => {
            own = true;
            try {
                return submit.apply(form, args);
            } finally {
                own = false;
            }
        };
    }

    const onBefore = (event) => {
        const visit = event.detail.visit;
        const partial = visit.only.length > 0 || visit.except.length > 0;
        if (own || allowed || partial || visit.prefetch || !dirty()) return;

        event.preventDefault();
        ask(t('drafts.leave_confirm'), { danger: true, confirmLabel: t('drafts.leave') }).then((ok) => {
            if (!ok) return;
            allowed = true;
            const { url, method, data, preserveScroll, preserveState, replace, headers } = visit;
            router.visit(url, { method, data, preserveScroll, preserveState, replace, headers, onFinish: () => (allowed = false) });
        });
    };

    const onUnload = (event) => {
        if (!dirty() || allowed) return;
        event.preventDefault();
        event.returnValue = '';
    };

    let off = () => {};
    onMounted(() => {
        off = router.on('before', onBefore);
        window.addEventListener('beforeunload', onUnload);
    });
    onUnmounted(() => {
        off();
        window.removeEventListener('beforeunload', onUnload);
    });
}
