import { timeAgo } from '@/lib/format'
import type { StateView, Tone } from '@/lib/state'

/** Effective alert levels of a server in percent, as `Server::thresholds()` returns them (extra keys ignored). */
export interface ResourceThresholds {
    cpu_warning: number
    cpu_critical: number
    ram_warning: number
    ram_critical: number
    disk_warning: number
    disk_critical: number
}

export type Resource = 'cpu' | 'ram' | 'disk'

export const RESOURCES: { key: Resource; label: string }[] = [
    { key: 'cpu', label: 'CPU' },
    { key: 'ram', label: 'RAM' },
    { key: 'disk', label: 'Disk' },
]

/** Past this age the last reading says nothing about now. Same delay as the dashboard's silent servers. */
export const SILENT_AFTER_MINUTES = 15

export interface ServerStatus {
    is_active: boolean
    has_monitoring: boolean
    thresholds: ResourceThresholds
    latest: { cpu: number; ram: number; disk: number; captured_at: string | null } | null
}

export function isSilent(server: ServerStatus, now = Date.now()): boolean {
    const at = server.latest?.captured_at
    return !!at && now - new Date(at).getTime() > SILENT_AFTER_MINUTES * 60_000
}

export function resourceTone(server: ServerStatus, resource: Resource): Tone {
    if (!server.latest) return 'muted'
    const value = server.latest[resource]
    if (value >= server.thresholds[`${resource}_critical`]) return 'danger'
    return value >= server.thresholds[`${resource}_warning`] ? 'warning' : 'ok'
}

/** One state and one short sentence per server: what is wrong first, otherwise that all is well. */
export function serverState(server: ServerStatus, now = Date.now()): StateView {
    if (!server.is_active) return { tone: 'muted', label: 'Paused' }
    if (!server.has_monitoring) return { tone: 'neutral', label: 'No agent installed' }
    if (!server.latest) return { tone: 'neutral', label: 'Waiting for the first measures' }
    if (isSilent(server, now)) return { tone: 'warning', label: `Silent, last reading ${timeAgo(server.latest.captured_at)}` }

    for (const tone of ['danger', 'warning'] as const) {
        const over = RESOURCES.filter((r) => resourceTone(server, r.key) === tone)
        if (over.length) {
            const list = over.map((r) => `${r.label} at ${Math.round(server.latest![r.key])}%`).join(', ')
            return { tone, label: `${list}, ${tone === 'danger' ? 'critical' : 'high'}` }
        }
    }
    return { tone: 'ok', label: 'All resources normal' }
}

const RANK: Record<Tone, number> = { danger: 0, warning: 1, info: 2, ok: 2, neutral: 3, muted: 4 }

/** Critical, then warnings and silent servers, then the healthy ones, then those that report nothing yet. */
export function worstServerFirst<T extends ServerStatus>(servers: T[], now = Date.now()): T[] {
    return [...servers].sort((a, b) => RANK[serverState(a, now).tone] - RANK[serverState(b, now).tone])
}

export const serverNeedsAttention = (server: ServerStatus, now = Date.now()): boolean =>
    RANK[serverState(server, now).tone] < 2
