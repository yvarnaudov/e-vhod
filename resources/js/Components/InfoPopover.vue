<script setup>
import { nextTick, onBeforeUnmount, ref, useId } from 'vue';

// A small "i" button next to a field's title that opens an explanation in a popover. The popover is the browser's own (top layer, so it
// shows above a modal too; Esc and a click outside close it) and is placed under the button by script.
defineProps({ label: { type: String, required: true } });

const uid = useId();
const button = ref(null);
const pop = ref(null);
const open = ref(false);

const place = () => {
    if (!button.value || !pop.value) return;
    const b = button.value.getBoundingClientRect();
    const width = Math.min(pop.value.offsetWidth, window.innerWidth - 16);
    pop.value.style.left = `${Math.max(8, Math.min(b.left, window.innerWidth - width - 8))}px`;
    // under the button when it fits, else above it; when neither does, on the side with more room, scrolling inside
    pop.value.style.maxHeight = '';
    const height = pop.value.offsetHeight;
    const roomBelow = window.innerHeight - b.bottom - 14;
    const roomAbove = b.top - 14;
    const under = height <= roomBelow || roomBelow >= roomAbove;
    const room = under ? roomBelow : roomAbove;
    pop.value.style.maxHeight = `${room}px`;
    pop.value.style.top = `${under ? b.bottom + 6 : Math.max(8, b.top - 6 - Math.min(height, room))}px`;
};

const unlisten = () => {
    window.removeEventListener('scroll', place, true);
    window.removeEventListener('resize', place);
};

const onToggle = (event) => {
    open.value = event.newState === 'open';
    if (open.value) {
        nextTick(place);
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);
    } else {
        unlisten();
    }
};

onBeforeUnmount(unlisten);
</script>

<template>
    <span class="inline-flex">
        <button
            ref="button"
            type="button"
            :popovertarget="`${uid}-pop`"
            :aria-expanded="open"
            :aria-label="label"
            class="-my-2 inline-flex size-9 items-center justify-center rounded-full text-ink-2 hover:text-ink aria-expanded:text-ink sm:size-7"
        >
            <svg class="size-[1.125rem]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 11v5.5M12 7.75v.01" /></svg>
        </button>
        <div
            :id="`${uid}-pop`"
            ref="pop"
            popover
            role="note"
            class="info-pop z-50 w-[26rem] overflow-y-auto max-w-[calc(100vw-1rem)] rounded-lg bg-paper-2 p-4 text-[0.8125rem] leading-relaxed text-ink shadow-lg ring-1 ring-rule-2"
            @toggle="onToggle"
        >
            <slot />
        </div>
    </span>
</template>

<style scoped>
.info-pop { position: fixed; inset: auto; margin: 0; }
.info-pop:not(:popover-open) { display: none; }
</style>
