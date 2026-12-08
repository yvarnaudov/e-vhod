// The building modal belongs to the sidebar's chooser (BuildingSwitcher); a page opens it for the active building on one of its tabs with this.
export const EDIT_BUILDING_EVENT = 'evhod:edit-building';

export const editActiveBuilding = (tab = 'basic') => window.dispatchEvent(new CustomEvent(EDIT_BUILDING_EVENT, { detail: { tab } }));
