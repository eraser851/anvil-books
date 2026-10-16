import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            // theme-init.js is loaded as a plain script in the page head so the
            // light/dark mode is right before the first paint. It must stay free of imports.
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/theme-init.js'],
            refresh: true,
        }),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
