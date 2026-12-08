<?php

$appUrl = (string) env('APP_URL', 'http://localhost');
$parts = parse_url($appUrl) ?: [];
$origin = isset($parts['scheme'], $parts['host'])
    ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')
    : $appUrl;

return [
    /*
     * The relying party: the domain every passkey is bound to. A passkey made for one domain never works on another,
     * so after a change of domain users create new ones (password and two-factor sign-in keep working meanwhile).
     */
    'rp_id' => env('PASSKEY_RP_ID', $parts['host'] ?? 'localhost'),

    /* Where the browser may run the ceremony from (scheme://host[:port]), comma-separated. */
    'origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('PASSKEY_ORIGINS', $origin))))),

    /* How long the browser's passkey dialog, and the challenge behind it, stay good (milliseconds). */
    'timeout' => 300_000,
];
