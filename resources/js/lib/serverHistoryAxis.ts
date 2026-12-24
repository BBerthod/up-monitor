export type HistoryPeriod = '24h' | '7d' | '30d'

export interface XLabel {
    x: number
    label: string
    anchor: 'start' | 'middle' | 'end'
}

export type MetricKey = 'cpu' | 'ram' | 'disk' | 'load1'

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

export interface LoadScale {
    max: number
    ticks: number[]
}

const LOAD_STEPS = [1, 2, 4, 5, 8]

/**
 * Y scale of the load chart: a round maximum (1, 2, 4, 5, 8, 10, 20, 40...) at or above the data, never under 1,
 * and 2 to 3 ticks that read as whole numbers (halves only when the scale is 1).
 */
export function loadScale(values: number[]): LoadScale {
    const top = Math.max(1, ...values.filter((v) => Number.isFinite(v)))
    let max = 1
    for (let power = 1; ; power *= 10) {
        const found = LOAD_STEPS.map((step) => step * power).find((candidate) => candidate >= top)
        if (found !== undefined) {
            max = found
            break
        }
    }
    const step = max === 1 ? 0.5 : Number.isInteger(max / 2) ? max / 2 : max
    const ticks: number[] = []
    for (let tick = 0; tick <= max + 1e-9; tick += step) ticks.push(tick)
    return { max, ticks }
}

/** Y label of a load tick: whole numbers, one decimal at most. */
export function formatLoadTick(value: number): string {
    return Number.isInteger(value) ? String(value) : value.toFixed(1)
}

/**
 * Top of the Y scale of a history chart. Percentages (cpu, ram, disk) always run 0-100 so the
 * gridlines and thresholds stay meaningful; load runs on its own round scale (`loadScale`).
 */
export function metricScaleMax(key: MetricKey, values: number[]): number {
    if (key === 'cpu' || key === 'ram' || key === 'disk') return 100
    return loadScale(values).max
}

/** Room taken by one X label, gap included: `HH:MM` for 24 h, a longer `Mon D` otherwise. */
export function xLabelSlot(period: HistoryPeriod): number {
    return period === '24h' ? 70 : 84
}

/** How many X labels fit in `chartW` px without touching: at least 2, at most `max`, never more than the points. */
export function xLabelCount(chartW: number, period: HistoryPeriod, pointCount: number, max = 8): number {
    if (pointCount <= 1) return pointCount
    const fit = Math.floor(chartW / xLabelSlot(period))
    return Math.min(pointCount, max, Math.max(2, fit))
}

/**
 * X axis labels of a history chart. The first one is anchored `start` and the last `end`, so neither is
 * clipped by the chart edges; the others are centred.
 */
export function buildXLabels(
    timestamps: number[],
    period: HistoryPeriod,
    chartW: number,
    padL: number,
): XLabel[] {
    if (timestamps.length === 0) return []
    const minTs = Math.min(...timestamps)
    const maxTs = Math.max(...timestamps)
    const count = xLabelCount(chartW, period, timestamps.length)
    const out: XLabel[] = []
    for (let i = 0; i < count; i++) {
        const ratio = count > 1 ? i / (count - 1) : 0.5
        const date = new Date(minTs + (maxTs - minTs) * ratio)
        const label = period === '24h'
            ? `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
            : `${MONTHS[date.getMonth()]} ${date.getDate()}`
        const anchor = count === 1 ? 'middle' : i === 0 ? 'start' : i === count - 1 ? 'end' : 'middle'
        out.push({ x: padL + chartW * ratio, label, anchor })
    }
    return out
}
