import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import { readdirSync } from 'fs'
import { resolve } from 'path'

// Each page is an entry, so that the manifest always lists it: app.blade.php
// asks for the current page by name, and Vite can otherwise merge a page into a
// shared chunk that has no source name.
const pages = readdirSync(resolve(__dirname, 'resources/js/Pages'), { recursive: true, encoding: 'utf8' })
    .filter((file) => file.endsWith('.vue'))
    .map((file) => `resources/js/Pages/${file.replaceAll('\\', '/')}`)

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts', ...pages],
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
        tailwindcss(),
    ],
    resolve: {
        alias: {
            '@': resolve(__dirname, './resources/js'),
            'ziggy-js': resolve(__dirname, './vendor/tightenco/ziggy'),
        },
    },
    build: {
        rollupOptions: {
            output: {
                manualChunks: (id) => {
                    if (id.includes('node_modules/@vue/') || id.includes('node_modules/vue/')
                        || id.includes('node_modules/@inertiajs/')) {
                        return 'vue-vendor'
                    }
                    // echo + pusher are lazy-loaded by useEcho composable; no manual chunk needed
                },
            },
        },
    },
})
