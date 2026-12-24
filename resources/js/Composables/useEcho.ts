import { onMounted, onUnmounted } from 'vue'

type EchoListener = (echo: any) => void

const waiting = new Set<EchoListener>()

/**
 * Run `callback` with the Echo instance, now or as soon as useEcho creates it.
 * Returns a function that cancels the wait.
 */
export function whenEchoReady(callback: EchoListener): () => void {
    const echo = (window as any).Echo
    if (echo) {
        callback(echo)
        return () => {}
    }

    waiting.add(callback)
    return () => { waiting.delete(callback) }
}

/** Head start left to the first paint: a page can go idle before it has painted. */
const PAINT_MS = 1000

// Safari has no requestIdleCallback. The timeout keeps a busy page from
// postponing the connection for ever.
function afterLoadAndIdle(task: () => void): void {
    const whenIdle = () => {
        if (window.requestIdleCallback) window.requestIdleCallback(() => task(), { timeout: 4000 })
        else setTimeout(task, 200)
    }

    const whenPainted = () => setTimeout(whenIdle, PAINT_MS)

    if (document.readyState === 'complete') whenPainted()
    else window.addEventListener('load', whenPainted, { once: true })
}

/**
 * Lazy-loads Laravel Echo + Pusher once the page has loaded and gone idle, so
 * the download does not compete with the first paint.
 * Only call this composable from AppLayout (authenticated routes).
 * Subscribers wait for the instance with whenEchoReady().
 */
export function useEcho(): void {
    let unmounted = false

    const connect = async () => {
        // Unmounted while waiting, or already initialised (HMR, second mount)
        if (unmounted || (window as any).Echo) return

        try {
            const [{ default: Echo }, { default: Pusher }] = await Promise.all([
                import('laravel-echo'),
                import('pusher-js'),
            ])

            if (unmounted || (window as any).Echo) return

            ;(window as any).Pusher = Pusher
            ;(window as any).Echo = new Echo({
                broadcaster: 'reverb',
                key: import.meta.env.VITE_REVERB_APP_KEY,
                wsHost: import.meta.env.VITE_REVERB_HOST,
                wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
                wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
                forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
                enabledTransports: ['ws', 'wss'],
            })
        } catch {
            // No live updates; the pages keep working without them.
            return
        }

        waiting.forEach((callback) => callback((window as any).Echo))
        waiting.clear()
    }

    onMounted(() => {
        if (!import.meta.env.VITE_REVERB_APP_KEY) return

        afterLoadAndIdle(connect)
    })

    onUnmounted(() => {
        unmounted = true
        // AppLayout is only unmounted on full page unload — disconnect cleanly
        ;(window as any).Echo?.disconnect()
        ;(window as any).Echo = undefined
    })
}
