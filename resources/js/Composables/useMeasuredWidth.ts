import { onMounted, onUnmounted, ref } from 'vue'

/**
 * Width, in CSS pixels, of the element bound to `el`, kept current by a ResizeObserver.
 *
 * A hand-made SVG chart uses it as its `viewBox` width: one user unit is then one screen pixel, so a
 * `font-size: 11px` label really is 11 px on a phone. A fixed 800 unit `viewBox` squeezed into 330 px
 * shrinks every label to 4 px. `fallback` is the width before the first measure (and without
 * ResizeObserver).
 */
export function useMeasuredWidth(fallback: number) {
    const el = ref<HTMLElement | null>(null)
    const width = ref(fallback)
    let observer: ResizeObserver | null = null

    onMounted(() => {
        if (!el.value || typeof ResizeObserver === 'undefined') return
        observer = new ResizeObserver((entries) => {
            const measured = entries[0]?.contentRect.width
            if (measured && measured > 0) width.value = Math.round(measured)
        })
        observer.observe(el.value)
    })

    onUnmounted(() => {
        observer?.disconnect()
    })

    return { el, width }
}
