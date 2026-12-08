import { reactive } from 'vue';

/**
 * The site's confirmation: a small modal (ConfirmDialog, mounted once next to the app) instead of the browser's confirm().
 *   ask(t('common.confirm_delete'), { danger: true }).then((ok) => ok && router.delete(...))
 * `danger` turns the button red and calls it «Изтрий» unless `confirmLabel` says otherwise.
 */
export const confirmState = reactive({ open: false, message: '', confirmLabel: null, danger: false, resolve: null });

export function ask(message, { confirmLabel = null, danger = false } = {}) {
    confirmState.resolve?.(false); // a second question replaces an unanswered one

    return new Promise((resolve) => Object.assign(confirmState, { open: true, message, confirmLabel, danger, resolve }));
}

export function answer(ok) {
    const resolve = confirmState.resolve;
    Object.assign(confirmState, { open: false, resolve: null });
    resolve?.(ok);
}
