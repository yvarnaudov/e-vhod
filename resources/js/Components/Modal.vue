<script>
// One lock for every open modal: a confirmation over the building modal must not let the page scroll again when it closes. The lock is on
// <html>, the element that scrolls (hiding the overflow of <body> does not stop it). The page gets the scrollbar's width as padding while
// the bar is gone, so it does not shift sideways (the modal itself is in the top layer and still reaches the edge of the screen).
let openModals = 0;
const lockScroll = () => {
    if (openModals++ > 0) return;
    const bar = window.innerWidth - document.documentElement.clientWidth;
    document.documentElement.style.overflow = 'hidden';
    document.body.style.paddingInlineEnd = bar > 0 ? `${bar}px` : '';
};
const unlockScroll = () => {
    if (openModals === 0 || --openModals > 0) return;
    document.documentElement.style.overflow = '';
    document.body.style.paddingInlineEnd = '';
};
</script>

<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    maxWidth: {
        type: String,
        default: '2xl',
    },
    closeable: {
        type: Boolean,
        default: true,
    },
    label: {
        type: String,
        default: undefined,
    },
    // A modal with a fixed header and footer: constant height, and the content manages its own scrolling (see BuildingModal).
    fixedParts: {
        type: Boolean,
        default: false,
    },
    // A panel docked to the right, half the screen wide and the full height of it; the whole screen on a phone or a small tablet.
    // Like fixedParts, its header and footer stay put and the content manages its own scrolling.
    drawer: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['close']);
const dialog = ref();
const showSlot = ref(props.show);

// The page behind does not scroll while a modal is open (see scrollLock below); this one's share of the lock.
const locked = ref(false);
const setLocked = (value) => {
    if (locked.value === value) return;
    locked.value = value;
    value ? lockScroll() : unlockScroll();
};

watch(
    () => props.show,
    () => {
        if (props.show) {
            setLocked(true);
            showSlot.value = true;

            dialog.value?.showModal();
        } else {
            setLocked(false);

            setTimeout(() => {
                dialog.value?.close();
                showSlot.value = false;
            }, 200);
        }
    },
);

const close = () => {
    if (props.closeable) {
        emit('close');
    }
};

// Escape is heard on the dialog itself, not the document: with a modal over another (a confirmation over a form) only the top one closes.
const closeOnEscape = () => props.show && close();

onUnmounted(() => setLocked(false));

// A drawer slides in from the right edge; anything else rises a little (on a phone) or grows (on a larger screen) into place.
const motion = computed(() => props.drawer ? {
    enterActiveClass: 'ease-out duration-200 transition-[opacity,transform] motion-reduce:transition-opacity',
    enterFromClass: 'opacity-0 translate-x-full motion-reduce:translate-x-0',
    enterToClass: 'opacity-100 translate-x-0',
    leaveActiveClass: 'ease-in duration-150 transition-[opacity,transform] motion-reduce:transition-opacity',
    leaveFromClass: 'opacity-100 translate-x-0',
    leaveToClass: 'opacity-0 translate-x-full motion-reduce:translate-x-0',
} : {
    enterActiveClass: 'ease-out duration-200 transition-[opacity,transform]',
    enterFromClass: 'opacity-0 translate-y-6 sm:translate-y-0 sm:scale-95',
    enterToClass: 'opacity-100 translate-y-0 sm:scale-100',
    leaveActiveClass: 'ease-in duration-150 transition-[opacity,transform]',
    leaveFromClass: 'opacity-100 translate-y-0 sm:scale-100',
    leaveToClass: 'opacity-0 translate-y-6 sm:translate-y-0 sm:scale-95',
});

const maxWidthClass = computed(() => {
    return {
        sm: 'sm:max-w-sm',
        md: 'sm:max-w-md',
        lg: 'sm:max-w-lg',
        xl: 'sm:max-w-xl',
        '2xl': 'sm:max-w-2xl',
    }[props.maxWidth];
});
</script>

<template>
    <dialog
        class="z-50 m-0 size-full max-h-none max-w-none overflow-visible bg-transparent backdrop:bg-transparent"
        ref="dialog"
        :aria-label="label"
        @keydown.esc.prevent.stop="closeOnEscape"
    >
        <!-- Mobile first: a sheet that rises from the bottom of the phone; from `sm:` a panel in the middle. A drawer slides in from the right. -->
        <div class="fixed inset-0 z-50 flex" :class="drawer ? 'justify-end' : 'items-end justify-center sm:items-center sm:p-6'" scroll-region>
            <Transition
                enter-active-class="ease-out duration-200 transition-opacity"
                enter-from-class="opacity-0"
                enter-to-class="opacity-100"
                leave-active-class="ease-in duration-150 transition-opacity"
                leave-from-class="opacity-100"
                leave-to-class="opacity-0"
            >
                <!-- A click beside the modal does not close it (a draft would be lost by a slip of the mouse): its buttons or Escape do. -->
                <div v-show="show" class="fixed inset-0 bg-scrim/50" aria-hidden="true" />
            </Transition>

            <Transition v-bind="motion">
                <div
                    v-show="show"
                    class="relative flex w-full flex-col overflow-hidden bg-paper-2 text-ink shadow-panel"
                    :class="drawer ? 'h-dvh md:w-1/2 md:min-w-[40rem] md:rounded-s-lg' : ['rounded-t-xl sm:rounded-lg', maxWidthClass, fixedParts ? 'h-[92dvh] sm:h-[min(46rem,90dvh)]' : 'max-h-[92dvh]']"
                >
                    <div class="flex min-h-0 flex-1 flex-col" :class="fixedParts || drawer ? '' : 'overflow-y-auto'">
                        <slot v-if="showSlot" />
                    </div>
                </div>
            </Transition>
        </div>
    </dialog>
</template>
