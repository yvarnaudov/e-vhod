<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useAttrs, useId, watch } from 'vue';
import { t } from '@/i18n';

// A date (or month, or date and time) field written and read the Bulgarian way: 05.12.2026, 12.2026, 05.12.2026 18:30. The browser's own
// date field shows the browser's format (mm/dd/yyyy in an English one) whatever the page's language, so it is not used. The value is the
// same as before (2026-12-05, 2026-12, 2026-12-05T18:30), so the forms and the server do not change.
//
// The date can be typed (05.12.2026, 5.12.26, 05122026, 2026-12-05…) or picked in the calendar next to it. What cannot be read as a date is
// kept as typed, so the server says it is not a date, under the field. `change` comes once a new value is settled (the field is left,
// Enter, or a day is picked), not on every key.
defineOptions({ inheritAttrs: false });
const props = defineProps({
    modelValue: { type: String, default: '' },
    type: { type: String, default: 'date' }, // date | month | datetime-local
    min: String,
    max: String,
    disabled: Boolean,
    required: Boolean,
});
const emit = defineEmits(['update:modelValue', 'change']);
const attrs = useAttrs();
const uid = useId();

const isMonth = computed(() => props.type === 'month');
const withTime = computed(() => props.type === 'datetime-local');
const inputAttrs = computed(() => {
    const { class: _class, style: _style, ...rest } = attrs;
    return rest;
});

// ---- reading and writing -------------------------------------------------------------------------------------------------------

const pad = (n) => String(n).padStart(2, '0');
const isoDay = (y, m, d) => `${y}-${pad(m)}-${pad(d)}`;
const valid = (y, m, d) => {
    const date = new Date(y, m - 1, d);
    return y >= 1000 && y <= 9999 && date.getFullYear() === y && date.getMonth() === m - 1 && date.getDate() === d;
};
const year = (y) => (y.length === 2 ? 2000 + Number(y) : Number(y));

/** "05.12.2026", "5/12/26", "05122026", "2026-12-05" → "2026-12-05"; null when it is not a date. */
function parseDay(text) {
    const s = text.trim();
    let m = s.match(/^(\d{4})-(\d{1,2})-(\d{1,2})$/);
    if (m) return valid(+m[1], +m[2], +m[3]) ? isoDay(+m[1], +m[2], +m[3]) : null;
    m = s.match(/^(\d{1,2})\s*[./,\- ]\s*(\d{1,2})\s*[./,\- ]\s*(\d{4}|\d{2})\s*(г\.?)?$/) ?? s.match(/^(\d{2})(\d{2})(\d{4}|\d{2})$/);
    if (m) return valid(year(m[3]), +m[2], +m[1]) ? isoDay(year(m[3]), +m[2], +m[1]) : null;

    return null;
}

/** "12.2026", "12/26", "2026-12" → "2026-12". */
function parseMonth(text) {
    const s = text.trim();
    let m = s.match(/^(\d{4})-(\d{1,2})$/);
    if (m) return +m[2] >= 1 && +m[2] <= 12 ? `${m[1]}-${pad(+m[2])}` : null;
    m = s.match(/^(\d{1,2})\s*[./,\- ]\s*(\d{4}|\d{2})\s*(г\.?)?$/);
    if (m) return +m[1] >= 1 && +m[1] <= 12 ? `${year(m[2])}-${pad(+m[1])}` : null;

    return null;
}

/** "9:30", "09.30", "930", "9" → "09:30". */
function parseTime(text) {
    const s = text.trim();
    const m = s.match(/^(\d{1,2})(?:\s*[:.,]\s*(\d{2}))?$/) ?? s.match(/^(\d{1,2})(\d{2})$/);
    if (!m) return null;
    const [h, min] = [Number(m[1]), Number(m[2] ?? 0)];

    return h <= 23 && min <= 59 ? `${pad(h)}:${pad(min)}` : null;
}

const showDay = (iso) => {
    const m = iso?.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    return m ? `${m[3]}.${m[2]}.${m[1]}` : (iso ?? '');
};
const showMonth = (iso) => {
    const m = iso?.match(/^(\d{4})-(\d{2})$/);
    return m ? `${m[2]}.${m[1]}` : (iso ?? '');
};

// What the value is made of: the date part (or the month) and, for date and time, the time.
const split = (value) => {
    if (!withTime.value) return [value ?? '', ''];
    const m = (value ?? '').match(/^([^T]*)T(.*)$/); // a half-written value too: "2026-12-10T", "T18:30"

    return m ? [m[1], m[2].slice(0, 5)] : [value ?? '', ''];
};

const dayText = ref('');
const timeText = ref('');
const parseMain = (text) => (isMonth.value ? parseMonth(text) : parseDay(text));
const showMain = (iso) => (isMonth.value ? showMonth(iso) : showDay(iso));

// The field follows the value, unless what is typed already means it (so typing "5.12.2026" is not rewritten under the cursor).
watch(() => props.modelValue, (value) => {
    const [main, time] = split(value);
    if ((parseMain(dayText.value) ?? dayText.value) !== main) dayText.value = showMain(main);
    if (withTime.value && (parseTime(timeText.value) ?? timeText.value) !== time) timeText.value = time;
}, { immediate: true });

/** The value of what is typed: '' when empty, the ISO form when it reads, else the text itself (the server then says it is not a date). */
function valueOf() {
    const main = dayText.value.trim() === '' ? '' : (parseMain(dayText.value) ?? dayText.value.trim());
    if (!withTime.value) return main;
    const time = timeText.value.trim() === '' ? '' : (parseTime(timeText.value) ?? timeText.value.trim());
    if (main === '' && time === '') return '';

    return `${main}T${time}`;
}

let settled = props.modelValue ?? '';
const update = () => {
    const value = valueOf();
    if (value !== (props.modelValue ?? '')) emit('update:modelValue', value);
};
/** The field was left (or Enter, or a pick): show what was read the usual way, and tell the page if the value is new. */
const commit = () => {
    update();
    const value = valueOf();
    const main = parseMain(dayText.value);
    if (main) dayText.value = showMain(main);
    const time = withTime.value ? parseTime(timeText.value) : null;
    if (time) timeText.value = time;
    if (value !== settled) {
        settled = value;
        emit('change', value);
    }
};
watch(() => props.modelValue, (value) => {
    if (document.activeElement !== mainInput.value && !open.value) settled = value ?? '';
});

// ---- the calendar --------------------------------------------------------------------------------------------------------------

const locale = 'bg-BG';
const monthName = (m) => new Intl.DateTimeFormat(locale, { month: 'long' }).format(new Date(2026, m - 1, 1));
const weekdays = Array.from({ length: 7 }, (_, i) => new Intl.DateTimeFormat(locale, { weekday: 'short' }).format(new Date(2026, 0, 5 + i))); // 05.01.2026 is a Monday
const longDay = (iso) => {
    const [y, m, d] = iso.split('-').map(Number);
    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'long', year: 'numeric', weekday: 'long' }).format(new Date(y, m - 1, d));
};
const todayIso = () => {
    const n = new Date();
    return isoDay(n.getFullYear(), n.getMonth() + 1, n.getDate());
};
const minDay = computed(() => props.min?.slice(0, isMonth.value ? 7 : 10) ?? null);
const maxDay = computed(() => props.max?.slice(0, isMonth.value ? 7 : 10) ?? null);
const outOfRange = (iso) => (minDay.value && iso < minDay.value) || (maxDay.value && iso > maxDay.value);

const open = ref(false);
const wrapper = ref(null);
const mainInput = ref(null);
const timeInput = ref(null);
const pop = ref(null);
const grid = ref(null);
const view = ref({ y: 2026, m: 1 }); // the month (or, for a month field, the year) shown
const focused = ref(''); // the day (or month) that has the keyboard: 2026-12-05 / 2026-12

const selected = computed(() => {
    const main = split(props.modelValue)[0];
    return parseMain(main) ? main : '';
});

const days = computed(() => {
    const { y, m } = view.value;
    const first = new Date(y, m - 1, 1);
    const lead = (first.getDay() + 6) % 7; // Monday first

    return Array.from({ length: 42 }, (_, i) => {
        const date = new Date(y, m - 1, 1 - lead + i);
        const iso = isoDay(date.getFullYear(), date.getMonth() + 1, date.getDate());

        return { iso, day: date.getDate(), inMonth: date.getMonth() === m - 1 };
    });
});
const months = computed(() => Array.from({ length: 12 }, (_, i) => ({ iso: `${view.value.y}-${pad(i + 1)}`, label: monthName(i + 1).replace(/^./, (c) => c.toUpperCase()), name: monthName(i + 1) })));
const heading = computed(() => (isMonth.value ? String(view.value.y) : `${monthName(view.value.m)} ${view.value.y}`));

const showView = (iso) => {
    const [y, m] = iso.split('-').map(Number);
    view.value = { y, m: m || 1 };
};

function place() {
    if (!wrapper.value || !pop.value) return;
    const box = wrapper.value.getBoundingClientRect();
    const { offsetWidth: w, offsetHeight: h } = pop.value;
    const below = window.innerHeight - box.bottom;
    const top = below >= h + 8 || box.top < h + 8 ? Math.min(box.bottom + 4, window.innerHeight - h - 4) : box.top - h - 4;
    const left = Math.max(4, Math.min(box.left, window.innerWidth - w - 4));
    Object.assign(pop.value.style, { top: `${Math.max(4, top)}px`, left: `${left}px` });
}

const outside = (event) => {
    if (!wrapper.value?.contains(event.target) && !pop.value?.contains(event.target)) close(false);
};

async function show() {
    if (props.disabled || open.value) return;
    const start = selected.value || (isMonth.value ? todayIso().slice(0, 7) : todayIso());
    focused.value = start;
    showView(start);
    open.value = true;
    await nextTick();
    pop.value?.showPopover?.();
    place();
    window.addEventListener('scroll', place, true);
    window.addEventListener('resize', place);
    document.addEventListener('pointerdown', outside, true);
    focusCell();
}

function close(returnFocus = true) {
    if (!open.value) return;
    open.value = false;
    pop.value?.hidePopover?.();
    window.removeEventListener('scroll', place, true);
    window.removeEventListener('resize', place);
    document.removeEventListener('pointerdown', outside, true);
    if (returnFocus) mainInput.value?.focus();
}
onBeforeUnmount(() => close(false));

const toggle = () => (open.value ? close() : show());

const focusCell = () => nextTick(() => grid.value?.querySelector('[tabindex="0"]')?.focus());

function pick(iso) {
    if (outOfRange(iso)) return;
    dayText.value = showMain(iso);
    commit();
    // A day without its hour is not yet a value: the hour is asked for next.
    if (withTime.value && !parseTime(timeText.value)) {
        close(false);
        timeInput.value?.focus();
    } else {
        close();
    }
}

function clear() {
    dayText.value = '';
    if (withTime.value) timeText.value = '';
    commit();
    close();
}

const pickToday = () => pick(isMonth.value ? todayIso().slice(0, 7) : todayIso());

const shift = (months) => {
    const date = new Date(view.value.y, view.value.m - 1 + months, 1);
    view.value = { y: date.getFullYear(), m: date.getMonth() + 1 };
};
const prev = () => shift(isMonth.value ? -12 : -1);
const next = () => shift(isMonth.value ? 12 : 1);

/** Arrows move a day (a month), up and down a week (a row of three months), PageUp/PageDown a month (a year), Home/End the week's ends. */
function onGridKey(event) {
    const moves = isMonth.value
        ? { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -3, ArrowDown: 3, PageUp: -12, PageDown: 12 }
        : { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
    let target = null;

    if (isMonth.value && event.key in moves) {
        const [y, m] = focused.value.split('-').map(Number);
        const date = new Date(y, m - 1 + moves[event.key], 1);
        target = `${date.getFullYear()}-${pad(date.getMonth() + 1)}`;
    } else if (!isMonth.value) {
        const [y, m, d] = focused.value.split('-').map(Number);
        let date = null;
        if (event.key in moves) date = new Date(y, m - 1, d + moves[event.key]);
        else if (event.key === 'PageUp' || event.key === 'PageDown') {
            const step = (event.key === 'PageUp' ? -1 : 1) * (event.shiftKey ? 12 : 1);
            const last = new Date(y, m - 1 + step + 1, 0).getDate();
            date = new Date(y, m - 1 + step, Math.min(d, last));
        } else if (event.key === 'Home' || event.key === 'End') {
            const weekday = (new Date(y, m - 1, d).getDay() + 6) % 7;
            date = new Date(y, m - 1, d + (event.key === 'Home' ? -weekday : 6 - weekday));
        }
        if (date) target = isoDay(date.getFullYear(), date.getMonth() + 1, date.getDate());
    }

    if (!target) return;
    event.preventDefault();
    focused.value = target;
    showView(target);
    focusCell();
}

function onPopKey(event) {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    event.stopPropagation(); // the panel or dialog around the field must not close too
    close();
}

function onFieldKey(event) {
    if (event.key === 'Escape' && open.value) {
        event.preventDefault();
        event.stopPropagation();
        close();
    } else if (event.key === 'ArrowDown' && event.altKey) {
        event.preventDefault();
        show();
    } else if (event.key === 'Enter') {
        commit();
    }
}

const placeholder = computed(() => (isMonth.value ? t('dates.month_placeholder') : t('dates.day_placeholder')));
const popLabel = computed(() => (isMonth.value ? t('dates.pick_month') : t('dates.pick_day')));
</script>

<template>
    <div ref="wrapper" :class="['date-input inline-flex min-w-0 items-stretch gap-2', attrs.class]" :style="attrs.style">
        <div class="relative min-w-0 flex-1">
            <input
                ref="mainInput"
                v-bind="inputAttrs"
                v-model="dayText"
                type="text"
                inputmode="numeric"
                autocomplete="off"
                :placeholder="placeholder"
                :size="isMonth ? 8 : 11"
                :disabled="disabled"
                :required="required"
                aria-haspopup="dialog"
                class="h-11 w-full rounded-md border-control bg-paper-2 pe-11 text-sm text-ink tabular-nums placeholder:text-muted disabled:bg-paper-3 disabled:text-muted sm:h-10"
                @input="update"
                @blur="commit"
                @keydown="onFieldKey"
            />
            <button
                type="button"
                class="absolute inset-y-0 end-0 inline-flex w-11 items-center justify-center rounded-e-md text-ink-2 hover:text-ink disabled:text-muted"
                :aria-label="popLabel"
                :aria-expanded="open"
                :aria-controls="`${uid}-pop`"
                :disabled="disabled"
                @click="toggle"
            >
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="2" /><path d="M3.5 10h17M8 3v4M16 3v4" /></svg>
            </button>
        </div>
        <input
            v-if="withTime"
            ref="timeInput"
            v-model="timeText"
            type="text"
            inputmode="numeric"
            autocomplete="off"
            maxlength="5"
            size="5"
            :placeholder="t('dates.time_placeholder')"
            :aria-label="t('dates.time')"
            :disabled="disabled"
            class="h-11 w-[5.5rem] shrink-0 rounded-md border-control bg-paper-2 text-sm text-ink tabular-nums placeholder:text-muted disabled:bg-paper-3 disabled:text-muted sm:h-10"
            @input="update"
            @blur="commit"
            @keydown.enter="commit"
        />

        <div
            v-if="open"
            :id="`${uid}-pop`"
            ref="pop"
            popover="manual"
            role="dialog"
            :aria-label="popLabel"
            class="date-pop z-50 w-[19rem] rounded-lg bg-paper-2 p-3 text-ink shadow-lg ring-1 ring-rule-2"
            @keydown="onPopKey"
        >
            <div class="flex items-center justify-between gap-2">
                <button type="button" class="inline-flex size-10 items-center justify-center rounded-md text-ink-2 hover:bg-paper-3 hover:text-ink" :aria-label="isMonth ? t('dates.prev_year') : t('dates.prev_month')" @click="prev">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M15 6l-6 6 6 6" /></svg>
                </button>
                <p class="text-sm font-semibold first-letter:uppercase" aria-live="polite">{{ heading }}</p>
                <button type="button" class="inline-flex size-10 items-center justify-center rounded-md text-ink-2 hover:bg-paper-3 hover:text-ink" :aria-label="isMonth ? t('dates.next_year') : t('dates.next_month')" @click="next">
                    <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
                </button>
            </div>

            <div v-if="!isMonth" ref="grid" class="mt-2 grid grid-cols-7 gap-0.5 text-center" role="group" :aria-label="heading" @keydown="onGridKey">
                <span v-for="w in weekdays" :key="w" class="pb-1 text-[0.75rem] font-medium text-muted" aria-hidden="true">{{ w }}</span>
                <button
                    v-for="d in days"
                    :key="d.iso"
                    type="button"
                    class="day inline-flex h-9 items-center justify-center rounded-md text-sm tabular-nums"
                    :class="[
                        d.iso === selected ? 'bg-primary font-semibold text-on-primary' : d.inMonth ? 'text-ink hover:bg-paper-3' : 'text-muted hover:bg-paper-3',
                        d.iso === todayIso() && d.iso !== selected ? 'ring-1 ring-inset ring-accent' : '',
                    ]"
                    :tabindex="d.iso === focused ? 0 : -1"
                    :disabled="outOfRange(d.iso)"
                    :aria-label="longDay(d.iso)"
                    :aria-pressed="d.iso === selected"
                    :aria-current="d.iso === todayIso() ? 'date' : undefined"
                    @click="pick(d.iso)"
                    @focus="focused = d.iso"
                >{{ d.day }}</button>
            </div>

            <div v-else ref="grid" class="mt-2 grid grid-cols-3 gap-1" role="group" :aria-label="heading" @keydown="onGridKey">
                <button
                    v-for="m in months"
                    :key="m.iso"
                    type="button"
                    class="day inline-flex h-11 items-center justify-center rounded-md text-sm"
                    :class="m.iso === selected ? 'bg-primary font-semibold text-on-primary' : 'text-ink hover:bg-paper-3'"
                    :tabindex="m.iso === focused ? 0 : -1"
                    :disabled="outOfRange(m.iso)"
                    :aria-label="`${m.name} ${view.y}`"
                    :aria-pressed="m.iso === selected"
                    @click="pick(m.iso)"
                    @focus="focused = m.iso"
                >{{ m.label }}</button>
            </div>

            <div class="mt-2 flex items-center justify-between border-t border-rule pt-2">
                <button type="button" class="inline-flex min-h-10 items-center rounded-md px-2 text-sm font-medium text-link hover:bg-paper-3 disabled:text-muted" :disabled="outOfRange(isMonth ? todayIso().slice(0, 7) : todayIso())" @click="pickToday">{{ isMonth ? t('dates.this_month') : t('dates.today') }}</button>
                <button type="button" class="inline-flex min-h-10 items-center rounded-md px-2 text-sm font-medium text-ink-2 hover:bg-paper-3" @click="clear">{{ t('dates.clear') }}</button>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* The calendar is in the top layer (above a modal too), placed under the field by script; the browser's centring of a popover is undone. */
.date-pop { position: fixed; inset: auto; margin: 0; }
.date-pop:not(:popover-open) { display: none; }
.day:disabled { color: var(--color-muted); opacity: 0.45; cursor: not-allowed; background: none; }
.day:focus-visible { outline: 2px solid var(--color-focus); outline-offset: 1px; }
</style>
