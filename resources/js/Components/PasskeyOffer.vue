<script>
// Kept for the whole visit, not per layout (which is mounted again on every page): one try per sign-in, wherever the user lands.
let tried = false;
</script>

<script setup>
// Right after a sign-in with the password (and the code), the password manager is asked to save a passkey on its own: no dialog,
// no button. If it cannot or will not, nothing is shown. The server allows this once per sign-in (the `passkeyOffer` prop).
import { router, usePage } from '@inertiajs/vue3';
import { watch } from 'vue';
import { canConditionalCreate, createPasskey, postJson, signalUnknownPasskey } from '@/passkeys';

const page = usePage();

const offer = async () => {
    const user = page.props.auth.user?.id;
    if (!user || !(await canConditionalCreate())) return;

    const { ok, status, data } = await postJson(route('passkeys.offer.options'));
    if (!ok || status === 204) return; // 204: already asked in this sign-in (a reload in between), or nothing to offer

    let credential;
    try {
        credential = await createPasskey(data, { conditional: true });
    } catch (err) {
        // Already has one here, declined, or not now: none of it is the user's concern.
        if (!['InvalidStateError', 'NotAllowedError', 'AbortError'].includes(err.name)) console.warn('passkey offer:', err);
        return;
    }
    // Still the same person (the browser may have taken its time): otherwise the answer is for nobody here.
    if (!credential || page.props.auth.user?.id !== user) return;

    const encoded = credential.toJSON();
    const saved = await postJson(route('passkeys.offer.store'), { credential: JSON.stringify(encoded) }).catch(() => ({ ok: false }));
    if (!saved.ok) {
        // We did not keep it: the password manager should not keep offering it (rpId from the server's options, never the address bar).
        signalUnknownPasskey(data.rp?.id, encoded.id);
        return;
    }
    router.reload({ only: ['flash', 'passkeys'] }); // the notice; and the list, if this is the profile
};

watch(
    () => page.props.passkeyOffer,
    (value) => {
        if (!value) {
            tried = false; // used up (or never given): the next sign-in in this tab gets its own try
            return;
        }
        if (tried) return;
        tried = true;
        offer();
    },
    { immediate: true },
);
</script>

<template></template>
