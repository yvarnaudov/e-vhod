<?php

/*
 * Web Push (notifications to a phone or browser that has the app installed or open). Generate the key pair once with `php artisan webpush:vapid`
 * and keep it: changing it silently disconnects every subscribed device. Without keys the app works as before and simply offers no push.
 */
return [
    'vapid' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        // A contact the push services can reach if the app misbehaves: mailto: or the https URL of the app.
        'subject' => env('VAPID_SUBJECT', env('MAIL_FROM_ADDRESS') ? 'mailto:'.env('MAIL_FROM_ADDRESS') : env('APP_URL')),
    ],

    // How long (seconds) a push service keeps a message for a device that is switched off.
    'ttl' => (int) env('WEBPUSH_TTL', 86400),
];
