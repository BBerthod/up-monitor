import { createApp, h, type DefineComponent } from 'vue'
import { createInertiaApp } from '@inertiajs/vue3'
import { route, ZiggyVue } from 'ziggy-js'
import AppLayout from './Layouts/AppLayout.vue'
import { startAppUpdate } from '@/lib/app-update'
import '@/Types/page'

// Echo + Pusher are lazy-loaded by useEcho composable in AppLayout
// to avoid shipping ~200 KB to unauthenticated / public pages.

// Registered here, not in a layout, so a layout restyle cannot drop it again.
// updateViaCache 'none' makes the browser re-fetch sw.js itself on each check.
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' }).catch(() => {})
}

// Templates get route() from ZiggyVue; scripts call this global. The route list comes from @routes.
globalThis.route = route

createInertiaApp({
    title: (title) => title ? `${title} - Up by Radiank` : 'Up by Radiank',

    resolve: async (name) => {
        const pages = import.meta.glob('./Pages/**/*.vue')
        const page = await pages[`./Pages/${name}.vue`]() as { default: DefineComponent }
        page.default.layout = page.default.layout ?? AppLayout
        return page.default
    },

    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el)

        // Version of the assets this tab loaded; empty in dev, where nothing is checked.
        startAppUpdate(props.initialPage.version)
    },

    progress: {
        color: 'var(--accent-trait)',
    },
})
