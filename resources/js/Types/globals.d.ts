/// <reference types="vite/client" />

import type { route as ziggyRoute } from 'ziggy-js'

declare global {
    // Ziggy's route helper, exposed globally by the ZiggyVue plugin.
    // eslint-disable-next-line no-var
    var route: typeof ziggyRoute
}

declare module 'vue' {
    interface ComponentCustomProperties {
        route: typeof ziggyRoute
    }
}
