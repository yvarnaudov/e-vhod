import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    server: {
        watch: {
            // Vite watches the whole project by default; vendor/ alone is tens of thousands of files and exhausts the
            // host's inotify limit ("ENOSPC: System limit for number of file watchers reached"), especially with other
            // dev servers running. Nothing in these folders needs hot reload.
            ignored: ['**/vendor/**', '**/storage/**', '**/database/**', '**/tests/**', '**/e2e/**', '**/public/build/**', '**/test-results/**', '**/playwright-report/**'],
        },
    },
    plugins: [
        tailwindcss(),
        laravel({
            input: 'resources/js/app.js',
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
});
