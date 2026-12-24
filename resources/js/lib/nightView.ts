// Words of the night view. Pure functions: what the page says is decided and tested here.
// Run the unit tests with `npm test`.

export interface NightAlert {
    id: number
    acknowledged_at: string | null
    snoozed_until: string | null
}

export interface NightOutage {
    monitor_id: number
    name: string
    incident_id: number | null
    cause: string | null
    severity: string | null
    since: string | null
    is_priority: boolean
    alert: NightAlert | null
}

export interface NightBoard {
    monitors: { total: number; up: number; down: number; pending: number }
    outages: NightOutage[]
    alerts: {
        critical: number
        warnings: number
        items: Array<{ id: number; title: string; detected_at: string | null }>
    }
    checks: { last_at: string | null; stalled: boolean }
    generated_at: string
}

export type NightTone = 'danger' | 'warning' | 'ok' | 'neutral'

export interface NightSummary {
    tone: NightTone
    headline: string
    lines: string[]
}

const plural = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`

/** "03:07" in the visitor's time zone. */
export function clockTime(at: string | number | null | undefined): string {
    if (at == null) return ''
    return new Date(at).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' })
}

const isToday = (at: string | number, now: number) => new Date(at).toDateString() === new Date(now).toDateString()

/** "03:07", with the date when it is not today ("Dec 21, 03:07"): a tab can stay open for days. */
export function moment(at: string | number, now: number): string {
    if (isToday(at, now)) return clockTime(at)
    return `${new Date(at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}, ${clockTime(at)}`
}

/** "at 03:07" or "on Dec 21, 03:07". */
export const atTime = (at: string | number, now: number) => `${isToday(at, now) ? 'at' : 'on'} ${moment(at, now)}`

function upLine({ total, up, pending }: NightBoard['monitors'], down: number): string {
    const base = up === total
        ? (total === 1 ? 'The only monitor is up' : `All ${total} monitors are up`)
        : `${up} of ${plural(total, 'monitor')} ${up === 1 ? 'is' : 'are'} up`
    if (pending === 0) return base
    return down > 0 || up > 0 ? `${base}, ${pending} ${pending === 1 ? 'awaits' : 'await'} a first check` : 'Waiting for the first checks'
}

/**
 * The headline and the sentences under it. `lost` is true when Up has not answered: the last
 * known state is then dated instead of being told as the present.
 *
 * "Everything else can wait" is a promise. It is only made when no other critical alert is open,
 * the checks are running and the page is up to date.
 */
export function nightSummary(board: NightBoard, lost: boolean, now: number): NightSummary {
    const { monitors, alerts, checks } = board
    const down = monitors.down
    const stalled = checks.stalled && checks.last_at !== null
    const stalledLine = stalled ? `No check has run since ${moment(checks.last_at!, now)}, so newer outages would not show.` : ''

    if (down > 0) {
        const lines = [`${upLine(monitors, down)}.`]
        if (stalled) lines.push(stalledLine)
        if (alerts.critical > 0) {
            lines.push(`${plural(alerts.critical, 'other critical alert')} ${alerts.critical === 1 ? 'is' : 'are'} open.`)
        } else if (!stalled && !lost) {
            lines.push('Everything else can wait until morning.')
        }
        return { tone: 'danger', headline: `${down} down`, lines }
    }

    if (monitors.total === 0) {
        return { tone: 'neutral', headline: 'Nothing to watch', lines: ['Up starts watching as soon as you add a monitor.'] }
    }

    if (alerts.critical > 0) {
        const lines = [`${upLine(monitors, 0)}, but ${plural(alerts.critical, 'critical alert')} ${alerts.critical === 1 ? 'is' : 'are'} open.`]
        if (stalled) lines.push(stalledLine)
        return { tone: 'warning', headline: 'Nothing down', lines }
    }

    if (lost) {
        return {
            tone: 'warning',
            headline: 'No news',
            lines: [`Nothing was down ${atTime(board.generated_at, now)}. Up has not answered since.`],
        }
    }

    if (stalled) {
        return { tone: 'warning', headline: 'No news', lines: ['Nothing was down at the last check.', stalledLine] }
    }

    if (monitors.up === 0) {
        return { tone: 'neutral', headline: 'Not checked yet', lines: [`${plural(monitors.pending, 'monitor')} waiting for a first check.`] }
    }

    const lines = [`${upLine(monitors, 0)} and no critical alert is open.`]
    if (alerts.warnings > 0) lines.push(`${plural(alerts.warnings, 'warning')} can wait until morning.`)
    return { tone: 'ok', headline: 'All clear', lines }
}

/**
 * What "I'm on it" does, said before and after the click. It closes the alert, never the outage.
 * Null when the outage carries no alert: there is nothing to acknowledge.
 */
export function acknowledgeNote(alert: NightAlert | null, now: number): string | null {
    if (!alert) return null
    if (alert.acknowledged_at) {
        return `Someone is on it: the alert was closed ${atTime(alert.acknowledged_at, now)} for the whole team and will not be sent again. The outage stays here until it ends.`
    }
    const effect = '“I’m on it” closes this alert for the whole team, with no further reminder. The outage stays here until it ends.'
    if (alert.snoozed_until) return `This alert is snoozed until ${moment(alert.snoozed_until, now)}. ${effect}`
    return effect
}
