// The lists a draft modal keeps (DrawerForm): the look of a row's field and of its add and remove buttons, a key for a row not saved
// yet, and what the server needs to know of a list besides its rows: the ids that were taken away (see app/Domain/Drafts/DraftEditor).
export const field = 'h-11 w-full rounded-md border-control bg-paper-2 text-sm text-ink placeholder:text-muted sm:h-10';

export const removeButton = 'inline-flex size-11 shrink-0 items-center justify-center justify-self-end rounded-md text-ink-2 transition-colors duration-(--dur-micro) hover:bg-error-tint hover:text-error active:bg-error-tint sm:size-10';

export const addButton = 'inline-flex min-h-11 items-center rounded-md px-3 text-sm font-medium text-link transition-colors duration-(--dur-micro) hover:bg-paper-3 active:bg-rule sm:min-h-10';

// A row that is not saved yet has no id; this tells it apart from the others until it gets one.
let next = 0;
export const newKey = () => `new-${++next}`;

export const clone = (value) => JSON.parse(JSON.stringify(value));

/** The ids of the rows that were loaded and are no longer in the list. */
export const removedIds = (loaded, rows) => {
    const kept = new Set((rows ?? []).map((r) => r.id).filter(Boolean));

    return (loaded ?? []).map((r) => r.id).filter((id) => id && !kept.has(id));
};
