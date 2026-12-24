import { onMounted, onUnmounted } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { whenEchoReady } from './useEcho'

/** Grouping window before a reload; incidents never wait longer than this. */
const GROUP_MS = 500

/**
 * Subscribe an Inertia page to the team's broadcast channel and partial-reload
 * the listed props when relevant events land.
 *
 * Events are throttled: the first one reloads after a 500 ms grouping window,
 * then there is at most one reload per `minReloadMs`, asking for the union of
 * the pending props. Incidents only wait for the grouping window. A hidden tab
 * reloads nothing until it is visible again.
 *
 * Events can be FILTERED:
 * `monitorId` / `serverId` restrict monitor.checked, server.metric.received
 * and server.containers.received to one entity. Without the filter, a detail page reloaded its entire payload
 * every time ANY monitor of the team was checked — on Monitors/Show that was
 * eight heavy props re-fetched once a minute per sibling monitor.
 *
 * The channel itself is shared and long-lived: unmount detaches only the
 * listeners this composable attached (stopListening) instead of Echo.leave(),
 * which tore down the team channel on every page navigation and forced a
 * resubscribe + /broadcasting/auth POST on the next page.
 */
export function useRealtimeUpdates(options: {
    onMonitorChecked?: string[]
    onLighthouseCompleted?: string[]
    onWarmRunProgress?: string[]
    onIncidentCreated?: string[]
    onIncidentResolved?: string[]
    onServerMetricReceived?: string[]
    onInsightChanged?: string[]
    onContainersReceived?: string[]
    onRefresh?: () => void
    /** Only react to monitor.checked events for this monitor. */
    monitorId?: number
    /** Only react to server.metric.received / server.containers.received for this server. */
    serverId?: number
    /** Only react to monitor.checked events for these monitors (none when empty). */
    monitorIds?: number[] | (() => number[])
    /** Minimum delay between two reloads. */
    minReloadMs?: number
}): void {
    const {
        onMonitorChecked = [],
        onLighthouseCompleted = [],
        onWarmRunProgress,
        onIncidentCreated = [],
        onIncidentResolved = [],
        onServerMetricReceived = [],
        onInsightChanged = [],
        onContainersReceived = [],
        onRefresh,
        monitorId,
        serverId,
        monitorIds,
        minReloadMs = 10_000,
    } = options

    const teamId = (usePage().props as any).auth?.team?.id

    if (!teamId) return

    const pending = new Set<string>()
    let timer: ReturnType<typeof setTimeout> | undefined
    let dueAt = 0
    let lastReloadAt = -Infinity
    let channel: any
    let cancelWait: (() => void) | undefined
    // [event name, handler] pairs actually attached, so unmount can detach
    // exactly these and nothing else.
    const attached: Array<[string, (event: any) => void]> = []

    const flush = () => {
        clearTimeout(timer)
        timer = undefined
        if (document.hidden || pending.size === 0) return

        const only = [...pending]
        pending.clear()
        lastReloadAt = Date.now()
        onRefresh?.()
        router.reload({ only })
    }

    // A later event never pushes back a scheduled reload, it can only pull it
    // forward (incident), so a continuous stream cannot starve the page.
    const schedule = (props: string[], urgent: boolean) => {
        props.forEach((prop) => pending.add(prop))
        if (document.hidden) return

        const now = Date.now()
        const due = Math.max(now + GROUP_MS, urgent ? 0 : lastReloadAt + minReloadMs)
        if (timer !== undefined && dueAt <= due) return

        clearTimeout(timer)
        dueAt = due
        timer = setTimeout(flush, due - now)
    }

    const onVisibilityChange = () => {
        if (!document.hidden) flush()
    }

    const register = (
        event: string,
        props: string[] | undefined,
        accepts?: (event: any) => boolean,
        urgent = false,
    ) => {
        if (!props || props.length === 0) return

        const handler = (payload: any) => {
            if (accepts && !accepts(payload)) return
            schedule(props, urgent)
        }

        channel.listen(event, handler)
        attached.push([event, handler])
    }

    const acceptsMonitor = (e: any): boolean => {
        const id = e?.monitor?.id
        if (monitorId !== undefined && id !== monitorId) return false
        if (monitorIds === undefined) return true

        return (typeof monitorIds === 'function' ? monitorIds() : monitorIds).includes(id)
    }

    onMounted(() => {
        document.addEventListener('visibilitychange', onVisibilityChange)

        // Echo is created by the layout after the page has loaded.
        cancelWait = whenEchoReady((echo) => {
            channel = echo.private(`team.${teamId}`)

            register('.monitor.checked', onMonitorChecked, acceptsMonitor)
            // LighthouseAuditCompleted broadcasts a flat monitor_id, unlike
            // MonitorChecked's nested monitor.id.
            register('.lighthouse.completed', onLighthouseCompleted,
                monitorId !== undefined ? (e) => e?.monitor_id === monitorId : undefined)
            register('.incident.created', onIncidentCreated, undefined, true)
            register('.incident.resolved', onIncidentResolved, undefined, true)
            register('.server.metric.received', onServerMetricReceived,
                serverId !== undefined ? (e) => e?.server?.id === serverId : undefined)
            register('.insight.changed', onInsightChanged)
            register('.server.containers.received', onContainersReceived,
                serverId !== undefined ? (e) => e?.server?.id === serverId : undefined)
            register('.warm.run.progress', onWarmRunProgress,
                (e) => Boolean(e?.completed))
        })
    })

    onUnmounted(() => {
        cancelWait?.()
        clearTimeout(timer)
        document.removeEventListener('visibilitychange', onVisibilityChange)

        for (const [event, handler] of attached) {
            channel.stopListening(event, handler)
        }
    })
}
