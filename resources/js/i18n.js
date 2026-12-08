import { usePage } from '@inertiajs/vue3';

/**
 * Translate a UI key from lang/{locale}/ui.php (shared by the server as `translations`).
 *   t('buildings.add')            -> 'Добави сграда'
 *   t('assemblies.quorum_needed', { pct: 51 }) -> 'нужен: поне 51 %'
 */
export function t(key, replacements = {}) {
    const dict = usePage().props.translations ?? {};
    const value = key.split('.').reduce((node, part) => (node == null ? node : node[part]), dict);

    if (typeof value !== 'string') {
        return key;
    }

    return Object.entries(replacements).reduce(
        (text, [name, replacement]) => text.replaceAll(`:${name}`, replacement),
        value,
    );
}

/** Raw (non-string) entry of the dictionary, e.g. a list of sections. */
export function tr(key) {
    const dict = usePage().props.translations ?? {};

    return key.split('.').reduce((node, part) => (node == null ? node : node[part]), dict);
}

export const i18nPlugin = {
    install(app) {
        app.config.globalProperties.$t = t;
    },
};
