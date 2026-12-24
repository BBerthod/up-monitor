// Geometry and times of the "What broke together" ribbon. The sentences come from the server.

export interface TogetherRow {
    key: string
    label: string
    detail: string | null
    href: string
    /** Tied to an outage by its site, its application or its server; false is only the same period. */
    linked: boolean
    /** A null `from` began before the axis, a null `to` is still going on. */
    spans: { from: string | null; to: string | null }[]
    marks: { at: string; label: string }[]
}

export interface Together {
    from: string
    to: string
    hours: number
    facts: string[]
    linked: boolean
    note: string | null
    /** `loose` only happened in the same period, without a known link. */
    lanes: { key: 'sites' | 'containers' | 'deploys' | 'servers'; rows: TogetherRow[]; more: number; loose: TogetherRow[]; loose_more: number }[]
}

export type Axis = Pick<Together, 'from' | 'to'>

const ms = (iso: string) => new Date(iso).getTime()

export const clock = (at: string | number): string =>
    new Date(at).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })

/** Position of a date on the axis, in percent, kept inside it. */
export function position(at: string | number, axis: Axis): number {
    const share = (new Date(at).getTime() - ms(axis.from)) / (ms(axis.to) - ms(axis.from))
    return Math.round(Math.min(1, Math.max(0, share)) * 10_000) / 100
}

export function bar(span: TogetherRow['spans'][number], axis: Axis): { left: string; width: string } {
    const left = span.from ? position(span.from, axis) : 0
    const right = span.to ? position(span.to, axis) : 100
    // Drawn at least 8 px wide: one that has just started must not stick out on the right.
    return { left: `min(${left}%, 100% - 0.5rem)`, width: `${Math.max(0, right - left)}%` }
}

/** Centre of a 12 px mark, kept whole inside the axis at both ends. */
export const markLeft = (at: string, axis: Axis): string => `clamp(0.375rem, ${position(at, axis)}%, 100% - 0.375rem)`

/** Round local hours of the axis, every `step` hours; the last hour is left to "now". */
export function ticks(axis: Axis, step: number): { left: number; label: string }[] {
    const tick = new Date(axis.from)
    tick.setMinutes(0, 0, 0)
    const out: { left: number; label: string }[] = []
    for (; tick.getTime() <= ms(axis.to); tick.setHours(tick.getHours() + 1)) {
        const left = position(tick.getTime(), axis)
        if (tick.getTime() >= ms(axis.from) && tick.getHours() % step === 0 && left < 92) out.push({ left, label: clock(tick.getTime()) })
    }
    return out
}

/** When a row happened, in words: what the drawing shows, for those who do not see it. */
export function when(row: TogetherRow, axis: Axis): string {
    const last = row.spans[row.spans.length - 1]
    if (last) {
        const ongoing = row.spans.find((s) => s.to === null)
        if (ongoing) return ongoing.from ? `since ${clock(ongoing.from)}` : `since before ${clock(axis.from)}`
        return last.from ? `${clock(last.from)} to ${clock(last.to!)}` : `until ${clock(last.to!)}`
    }
    const times = row.marks.map((m) => clock(m.at))
    if (times.length <= 2) return times.join(' and ')
    // The detail already counts the events: a mark can hold several of them.
    return `${row.detail ? '' : `${times.length} times, `}last at ${times[times.length - 1]}`
}
