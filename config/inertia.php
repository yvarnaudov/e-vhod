<?php

// Only what differs from the package's config (vendor/inertiajs/inertia-laravel/config/inertia.php).
return [
    // No server-side rendering. Inertia 3 has it on by default and, whenever public/hot exists (npm run dev), sends every
    // page to the Vite dev server through the HTTP client first; in the tests that request used up Http::fake answers.
    'ssr' => [
        'enabled' => false,
    ],

    // The pages live in resources/js/Pages, with a capital P. Inertia 3 looks in js/pages, which a case-sensitive file
    // system (Linux, CI) does not find, so assertInertia() failed with "page component file does not exist".
    'pages' => [
        'ensure_pages_exist' => false,
        'paths' => [
            resource_path('js/Pages'),
        ],
        'extensions' => ['js', 'jsx', 'svelte', 'ts', 'tsx', 'vue'],
    ],
];
