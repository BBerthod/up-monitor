import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { createNavigationTracker } from '@/lib/navigation'

const tracker = createNavigationTracker()
const isNavigating = ref(false)
const navigationId = ref(0)

let globalHandlersInstalled = false

// Installed once and never removed: a page that unmounts mid-navigation must not leave the
// `finish` of that visit unheard, or `isNavigating` would stay true.
function setupGlobalHandlers() {
    if (globalHandlersInstalled) return
    globalHandlersInstalled = true

    router.on('start', (event) => {
        if (!tracker.start(event.detail.visit)) return
        isNavigating.value = true
        navigationId.value++
    })

    router.on('finish', (event) => {
        if (!tracker.finish(event.detail.visit)) return
        isNavigating.value = false
    })
}

export function usePageLoading() {
    setupGlobalHandlers()

    // A page can mount while the visit that brought it is still in flight: it follows the
    // shared state, fed only by the visits counted at `start`.
    const isLoading = computed(() => isNavigating.value)

    return {
        isLoading,
        isNavigating,
    }
}

export { isNavigating, navigationId }
