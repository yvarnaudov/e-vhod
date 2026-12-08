import { onMounted, onUnmounted, ref } from 'vue';

// A reactive "is the viewport at least this wide" (rem), right from the first render, for pages that render a phone layout or a table, never both.
export function useMinWidth(rem = 48) {
    const query = window.matchMedia(`(min-width: ${rem}rem)`);
    const wide = ref(query.matches);
    const follow = () => (wide.value = query.matches);

    onMounted(() => query.addEventListener('change', follow));
    onUnmounted(() => query.removeEventListener('change', follow));

    return wide;
}
