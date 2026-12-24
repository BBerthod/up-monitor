import { onMounted, onUnmounted, readonly, ref, type Ref } from 'vue'

/** Longest wait, for a browser that never reports its first paint. */
const MAX_WAIT_MS = 1000

/**
 * False until the browser reports its first paint, then true: lets a long page
 * show its first screen before it downloads and draws the blocks below. It is
 * true at once for a page opened from another one, which is already painted.
 */
export function useAfterFirstPaint(): Readonly<Ref<boolean>> {
    const painted = ref(performance.getEntriesByName('first-contentful-paint').length > 0)
    let observer: PerformanceObserver | undefined
    let timer: ReturnType<typeof setTimeout> | undefined

    const stop = () => {
        observer?.disconnect()
        clearTimeout(timer)
    }

    const show = () => {
        stop()
        painted.value = true
    }

    onMounted(() => {
        if (painted.value) return

        timer = setTimeout(show, MAX_WAIT_MS)
        // Not requestAnimationFrame: it runs before the frame reaches the screen.
        observer = new PerformanceObserver((list) => {
            if (list.getEntriesByName('first-contentful-paint').length > 0) show()
        })
        observer.observe({ type: 'paint', buffered: true })
    })

    onUnmounted(stop)

    return readonly(painted)
}
