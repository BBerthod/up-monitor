import type { Periode } from '../../theme/src/vue/graphiques'
import { datePosition } from './kpiHistory'

/** A dated event on a chart: a start day, an optional end day (a period), and its label. Same shape as the
 *  `EvenementGraph` of the design system's former ECharts factories; `searchUpdatePeriods` turns it into a
 *  band of GraphAire (design system 1.0.1). */
export interface ChartEvent {
    debut: string
    fin?: string
    libelle: string
}

export interface SearchUpdate {
    name: string
    kind: string
    started_at: string
    ended_at: string | null
    source_url: string | null
}

export function searchUpdateStatus(update: SearchUpdate): string {
    return update.ended_at ? 'completed' : 'ongoing'
}

/** Google updates are calendar-day periods; an ongoing update extends to the last plotted day. */
export function searchUpdateEvents(updates: readonly SearchUpdate[] | undefined, dates: readonly string[]): ChartEvent[] {
    const last = dates[dates.length - 1]
    if (!last) return []
    return (updates ?? []).map(update => ({
        debut: update.started_at.slice(0, 10),
        fin: update.ended_at?.slice(0, 10) ?? last,
        libelle: `Google · ${update.name} (${update.kind}) · ${searchUpdateStatus(update)}`,
    }))
}

/**
 * Bands of GraphAire for the events that overlap the plotted days. `days` are the days of the points drawn
 * (sorted): an event starting before the first one is cut to it, one ending after the last is cut to it, one
 * entirely outside is dropped. The positions are decimal indexes, so a start or an end between two sampled
 * points lands at the right place in time.
 */
export function searchUpdatePeriods(events: readonly ChartEvent[], days: readonly string[]): Periode[] {
    const first = days[0]
    const last = days[days.length - 1]
    if (!first || !last) return []
    return events.flatMap((event) => {
        const end = event.fin ?? event.debut
        if (end < first || event.debut > last) return []
        const debut = datePosition(days, event.debut < first ? first : event.debut)
        const fin = datePosition(days, end > last ? last : end)
        return debut === undefined || fin === undefined ? [] : [{ debut, fin, libelle: event.libelle }]
    })
}
