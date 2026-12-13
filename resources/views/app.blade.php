<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">

        <title data-inertia>{{ config('app.name', 'Laravel') }}</title>

        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="icon" href="/favicon.ico" sizes="48x48">

        <!-- Installable app (PWA): manifest, the colour of the system bars, the icon iOS puts on the home screen -->
        <link rel="manifest" href="/manifest.webmanifest">
        <meta name="theme-color" content="#f6f7fb" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#0e1020" media="(prefers-color-scheme: dark)">
        <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="{{ config('pwa.short_name') }}">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">

        <!-- The chosen colour mode, set before first paint so a dark page never flashes light. -->
        <script>try{var m=localStorage.getItem('mode');if(m==='dark'||m==='light')document.documentElement.dataset.mode=m}catch(e){}</script>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|manrope:700,800|jetbrains-mono:400&subset=cyrillic,latin&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @routes
        @vite(['resources/js/app.js', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
