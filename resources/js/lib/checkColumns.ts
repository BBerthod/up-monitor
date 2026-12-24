/** Checks of a period sent as columns by MonitorShowService::getRawChartData. */
export interface CheckColumns {
    /** Unix time of the first check, in seconds. */
    start: number
    /** Seconds since the previous check, 0 for the first. */
    gaps: number[]
    ms: number[]
    /** Positions of the failed checks. */
    down: number[]
}

/** One object per check, oldest first. Data already sent as a list (daily or 10-minute points) goes through unchanged. */
export function readChecks(data: CheckColumns | Array<any>): Array<any> {
    if (Array.isArray(data)) return data

    const down = new Set(data.down)
    let time = data.start

    return data.gaps.map((gap, i) => {
        time += gap

        return {
            status: down.has(i) ? 'down' : 'up',
            response_time_ms: data.ms[i],
            checked_at: new Date(time * 1000).toISOString(),
        }
    })
}
