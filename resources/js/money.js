/** Format an amount string from the server ("12.50") for display: 12,50 € — and 2 633,29 €: the design system groups thousands from four digits, which bg-BG alone does not. */
export function money(value, currency = 'EUR') {
    const number = Number(value);

    return Number.isNaN(number)
        ? value
        : new Intl.NumberFormat('bg-BG', { style: 'currency', currency, useGrouping: 'always' }).format(number);
}

/** "2026-03-05" → "05.03.2026", "2026-03-05 19:00" → "05.03.2026 19:00". Anything else (null, already formatted) is returned as is. */
export function fdate(value) {
    const m = typeof value === 'string' && value.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2}))?/);

    return m ? `${m[3]}.${m[2]}.${m[1]}${m[4] ? ' ' + m[4] : ''}` : value;
}

/** A charge period "2026-12" → "12.2026". Anything else is returned as is. */
export function fperiod(value) {
    const m = typeof value === 'string' && value.match(/^(\d{4})-(\d{2})$/);

    return m ? `${m[2]}.${m[1]}` : value;
}

/** A decimal from the server ("64.00", "2.582728") in Bulgarian notation: 64,00 / 2,582728. */
export function num(value) {
    const n = Number(value);

    return value === null || value === undefined || value === '' || Number.isNaN(n)
        ? value
        : new Intl.NumberFormat('bg-BG', { minimumFractionDigits: String(value).split('.')[1]?.length ?? 0, maximumFractionDigits: 6 }).format(n);
}
