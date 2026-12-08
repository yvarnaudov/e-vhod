<?php

/* How the app presents itself when installed on a phone or computer (served as /manifest.webmanifest). */
return [
    'name' => env('PWA_NAME', env('APP_NAME', 'еВход')),
    // Under the icon on the home screen: short, or the phone cuts it.
    'short_name' => env('PWA_SHORT_NAME', 'еВход'),
    'theme_color' => env('PWA_THEME_COLOR', '#4540c9'),
    'background_color' => env('PWA_BACKGROUND_COLOR', '#f6f7fb'),
];
