import { computed, onMounted, onUnmounted, ref, type Ref } from 'vue'
import type { NightBoard } from '@/lib/nightView'

const REFRESH_MS = 15_000
const RETRY_MS = 5_000
const TIMEOUT_MS = 10_000
/** No answer for this long, whatever the reason (a laptop that slept), and the page stops being trusted. */
const STALE_MS = 45_000

/**
 * Keeps the night view right while it stays open: asks for the board every 15 seconds, at once
 * when the tab comes back or the network returns, and says when Up no longer answers.
 *
 * Polling rather than the websocket on purpose: the page may stay open for days, and a request
 * that fails is a proof the connection is lost, where a silent socket is not.
 */
export function useNightBoard(initial: NightBoard): {
    board: Ref<NightBoard>
    now: Ref<number>
    lost: Ref<boolean>
    signedOut: Ref<boolean>
    busy: Ref<boolean>
    failed: Ref<boolean>
    acknowledge: (alertId: number) => Promise<void>
} {
    const board = ref(initial) as Ref<NightBoard>
    const now = ref(Date.now())
    const answeredAt = ref(Date.now())
    const failures = ref(0)
    const offline = ref(false)
    const signedOut = ref(false)
    const busy = ref(false)
    const failed = ref(false)

    // One failed request can be a hiccup, and is retried within seconds; two in a row are not.
    const lost = computed(() =>
        signedOut.value || offline.value || failures.value >= 2 || now.value - answeredAt.value > STALE_MS,
    )

    let nextAt = Date.now() + REFRESH_MS
    let inflight: AbortController | null = null
    let timer: ReturnType<typeof setInterval> | undefined

    /** Sends a request that answers with the board. False when it failed or was superseded. */
    async function send(url: string, init: RequestInit = {}): Promise<boolean> {
        inflight?.abort()
        const request = new AbortController()
        inflight = request
        const timeout = setTimeout(() => request.abort(), TIMEOUT_MS)
        nextAt = Infinity

        try {
            const response = await fetch(url, {
                cache: 'no-store',
                credentials: 'same-origin',
                ...init,
                headers: { Accept: 'application/json', ...init.headers },
                signal: request.signal,
            })
            if (response.status === 401 || response.status === 419) signedOut.value = true
            if (!response.ok) throw new Error(`HTTP ${response.status}`)
            const next = (await response.json()) as NightBoard
            if (inflight !== request) return false
            board.value = next
            signedOut.value = false
            failures.value = 0
            now.value = answeredAt.value = Date.now()
            return true
        } catch {
            if (inflight === request) failures.value++
            return false
        } finally {
            clearTimeout(timeout)
            if (inflight === request) {
                inflight = null
                nextAt = Date.now() + (failures.value > 0 ? RETRY_MS : REFRESH_MS)
            }
        }
    }

    const refresh = () => (busy.value ? Promise.resolve(false) : send('/night'))

    async function acknowledge(alertId: number): Promise<void> {
        if (busy.value) return
        busy.value = true
        failed.value = false
        // The endpoint redirects back here, so its answer is the board after the change.
        const ok = await send(`/insights/${alertId}/acknowledge`, {
            method: 'POST',
            headers: { 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') },
        })
        busy.value = false
        failed.value = !ok
    }

    const tick = () => {
        now.value = Date.now()
        if (document.visibilityState === 'visible' && now.value >= nextAt) void refresh()
    }
    const onVisibility = () => {
        if (document.visibilityState !== 'visible') return
        now.value = Date.now()
        void refresh()
    }
    const onOffline = () => { offline.value = true }
    const onOnline = () => {
        offline.value = false
        void refresh()
    }

    onMounted(() => {
        offline.value = navigator.onLine === false
        timer = setInterval(tick, 1000)
        document.addEventListener('visibilitychange', onVisibility)
        window.addEventListener('offline', onOffline)
        window.addEventListener('online', onOnline)
    })
    onUnmounted(() => {
        clearInterval(timer)
        document.removeEventListener('visibilitychange', onVisibility)
        window.removeEventListener('offline', onOffline)
        window.removeEventListener('online', onOnline)
        const request = inflight
        inflight = null
        request?.abort()
    })

    return { board, now, lost, signedOut, busy, failed, acknowledge }
}
