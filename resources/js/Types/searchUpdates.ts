import type { EvenementGraph } from '../../theme/src/graphiques/types'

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
export function searchUpdateEvents(updates: readonly SearchUpdate[] | undefined, dates: readonly string[]): EvenementGraph[] {
    const last = dates[dates.length - 1]
    if (!last) return []
    return (updates ?? []).map(update => ({
        debut: update.started_at.slice(0, 10),
        fin: update.ended_at?.slice(0, 10) ?? last,
        libelle: `Google · ${update.name} (${update.kind}) · ${searchUpdateStatus(update)}`,
    }))
}
