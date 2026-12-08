/**
 * Passkeys in the browser: the native WebAuthn calls (navigator.credentials.create/get), nothing wrapped.
 * `webauthn-polyfills` (parse*FromJSON, toJSON, getClientCapabilities for browsers that lack them) is loaded only when a page needs it.
 * The rpId always comes from the server's options or props, never from window.location.
 */

let polyfills = null;

/** Whether this browser has WebAuthn at all (the polyfills are loaded on the first call). */
export async function webauthnAvailable() {
    if (typeof window === 'undefined' || !window.PublicKeyCredential) {
        return false;
    }
    polyfills ??= import('webauthn-polyfills').then(() => true, () => false);

    return polyfills;
}

async function capabilities() {
    if (!(await webauthnAvailable()) || !PublicKeyCredential.getClientCapabilities) {
        return {};
    }
    try {
        return await PublicKeyCredential.getClientCapabilities();
    } catch {
        return {};
    }
}

/** A passkey can be made on this device (its own lock or a password manager). */
export async function canCreatePasskey() {
    return Boolean((await capabilities()).passkeyPlatformAuthenticator);
}

/** The browser can offer passkeys in the e-mail field's autofill (conditional mediation). */
export async function canAutofillPasskey() {
    return Boolean((await capabilities()).conditionalGet);
}

/** The password manager can save a passkey on its own, without a dialog, right after a sign-in with the password (conditional create). */
export async function canConditionalCreate() {
    return Boolean((await capabilities()).conditionalCreate);
}

function xsrfToken() {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** POST for the JSON steps (the options); the answers go through Inertia like any form. */
export async function postJson(url, body = {}) {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken() },
        body: JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));

    return { ok: response.ok, status: response.status, data };
}

/**
 * Makes a passkey from the server's creation options; returns the credential (call .toJSON() before sending). Throws the WebAuthn error.
 * `conditional`: the password manager decides on its own, without a dialog (only right after a sign-in with the password).
 */
export async function createPasskey(optionsJSON, { conditional = false } = {}) {
    await webauthnAvailable();
    const publicKey = PublicKeyCredential.parseCreationOptionsFromJSON(optionsJSON);

    return navigator.credentials.create({ publicKey, ...(conditional ? { mediation: 'conditional' } : {}) });
}

/** Asks for a passkey; `conditional` waits silently for the user to pick one in the autofill. Throws the WebAuthn error. */
export async function getPasskey(optionsJSON, { conditional = false, signal } = {}) {
    await webauthnAvailable();
    const publicKey = PublicKeyCredential.parseRequestOptionsFromJSON(optionsJSON);

    return navigator.credentials.get({ publicKey, signal, ...(conditional ? { mediation: 'conditional' } : {}) });
}

// Unpadded base64url, as the browser checks it in native code (anything else throws).
function isBase64Url(value) {
    return typeof value === 'string' && value.length > 0 && value.length % 4 !== 1 && /^[A-Za-z0-9_-]+$/.test(value);
}

/** Tells the password manager to forget a passkey this site does not know (gone from the account, or never saved). */
export async function signalUnknownPasskey(rpId, credentialId) {
    if (!window.PublicKeyCredential?.signalUnknownCredential || !rpId || !isBase64Url(credentialId)) {
        return;
    }
    try {
        await PublicKeyCredential.signalUnknownCredential({ rpId, credentialId });
    } catch (e) {
        console.warn('signalUnknownCredential:', e);
    }
}

/** Tells the password manager which passkeys of this account still count, so removed ones disappear from it too. */
export async function signalAcceptedPasskeys(rpId, userId, credentialIds) {
    if (!window.PublicKeyCredential?.signalAllAcceptedCredentials) {
        return;
    }
    if (!rpId || !isBase64Url(userId) || !credentialIds.every(isBase64Url)) {
        console.warn('signalAllAcceptedCredentials skipped: the server rpId and base64url ids are required.');

        return;
    }
    try {
        await PublicKeyCredential.signalAllAcceptedCredentials({ rpId, userId, allAcceptedCredentialIds: credentialIds });
    } catch (e) {
        console.warn('signalAllAcceptedCredentials:', e);
    }
}
