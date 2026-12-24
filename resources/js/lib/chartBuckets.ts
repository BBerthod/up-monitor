import type { Periode } from '../../theme/src/vue/graphiques'

export interface BucketInput {
    timestamp: number
    value: number
    /** Positive weight for weighted averaging (defaults to 1). */
    weight?: number
    /** Known maximum for this point when already aggregated (defaults to `value`). */
    max?: number
    /** Whether this point represents a down / failed state. */
    down?: boolean
}

export interface ChartBucket {
    /** Unique label for the X axis and GraphAire position lookup. */
    nom: string
    /** Weighted average value of the points in this bucket. */
    value: number
    /** Maximum value across the points in this bucket. */
    max: number
    /** True if any point in this bucket is down. */
    down: boolean
    /** Timestamp of the first point in this bucket. */
    startTimestamp: number
    /** Timestamp of the last point in this bucket. */
    endTimestamp: number
    /** Number of input points grouped into this bucket. */
    count: number
}

/** Room kept per plotted point: the 24 px spacing of WCAG 2.5.8 between two focusable targets. */
export const POINT_SLOT_PX = 24
/** Narrowest margins of the design system's plot: 52 px of value axis on the left, 18 px on the right. */
const PLOT_MARGINS_PX = 52 + 18

/**
 * Maximum number of points to plot across a chart `width` px wide.
 *
 * The design system thins its X-axis labels itself, so the cap no longer follows the labels. It follows the
 * points: GraphAire makes every datum of every series a focusable circle with its tooltip, and one point per
 * 24 px of plot keeps those targets apart, the tab order short and the DOM bounded on a long period.
 */
export function maxBucketsForWidth(width: number, minBucketPx = POINT_SLOT_PX): number {
    if (!Number.isFinite(width) || width <= 0 || !Number.isFinite(minBucketPx) || minBucketPx <= 0) {
        return 2
    }
    return Math.max(2, Math.floor((width - PLOT_MARGINS_PX) / minBucketPx))
}

/** Invisible padding character used as a last resort to keep two identical labels distinct. */
const INVISIBLE_PAD = '\u200B'

/**
 * Make a list of labels strictly unique while keeping the first occurrence untouched.
 * Repeated labels are padded with invisible zero-width spaces (never a visible suffix) so
 * GraphAire's `nom`-based lookups stay unambiguous while the axis and tooltip read cleanly.
 */
export function ensureUniqueLabels(labels: readonly string[]): string[] {
    const used = new Set<string>()
    return labels.map((base) => {
        let candidate = base
        while (used.has(candidate)) {
            candidate += INVISIBLE_PAD
        }
        used.add(candidate)
        return candidate
    })
}

function summarizeSlice(slice: readonly BucketInput[]): Omit<ChartBucket, 'nom'> {
    let weightedSum = 0
    let totalWeight = 0
    let max = -Infinity
    let down = false

    for (const point of slice) {
        const w = point.weight !== undefined && Number.isFinite(point.weight) && point.weight > 0 ? point.weight : 1
        weightedSum += point.value * w
        totalWeight += w
        const pointMax = point.max !== undefined && Number.isFinite(point.max) ? point.max : point.value
        if (pointMax > max) max = pointMax
        if (point.down) down = true
    }

    return {
        value: totalWeight > 0 ? weightedSum / totalWeight : 0,
        max: Number.isFinite(max) ? max : 0,
        down,
        startTimestamp: slice[0]!.timestamp,
        endTimestamp: slice[slice.length - 1]!.timestamp,
        count: slice.length,
    }
}

/**
 * Group consecutive points into at most `maxBuckets` buckets when `points.length > maxBuckets`.
 * When `points.length <= maxBuckets`, no grouping occurs and each point is preserved as-is.
 */
export function bucketPoints(
    points: readonly BucketInput[],
    maxBuckets: number,
    formatLabel: (timestamp: number) => string,
    formatFineLabel?: (timestamp: number) => string,
): ChartBucket[] {
    if (points.length === 0) return []

    const cap = Number.isFinite(maxBuckets) ? Math.max(2, Math.floor(maxBuckets)) : 2

    const rawBuckets: Omit<ChartBucket, 'nom'>[] = []

    if (points.length <= cap) {
        for (const point of points) {
            rawBuckets.push({
                value: point.value,
                max: point.max !== undefined && Number.isFinite(point.max) ? point.max : point.value,
                down: Boolean(point.down),
                startTimestamp: point.timestamp,
                endTimestamp: point.timestamp,
                count: 1,
            })
        }
    } else {
        const total = points.length
        for (let i = 0; i < cap; i += 1) {
            const start = Math.floor((i * total) / cap)
            const end = Math.floor(((i + 1) * total) / cap)
            const slice = points.slice(start, end)
            if (slice.length > 0) {
                rawBuckets.push(summarizeSlice(slice))
            }
        }
    }

    const baseNames = rawBuckets.map((b) => formatLabel(b.startTimestamp))
    if (formatFineLabel) {
        // Only the colliding buckets are reformatted with the finer formatter.
        const counts = new Map<string, number>()
        for (const name of baseNames) counts.set(name, (counts.get(name) ?? 0) + 1)
        rawBuckets.forEach((bucket, index) => {
            if ((counts.get(baseNames[index]!) ?? 0) > 1) {
                baseNames[index] = formatFineLabel(bucket.startTimestamp)
            }
        })
    }
    const uniqueNames = ensureUniqueLabels(baseNames)
    return rawBuckets.map((bucket, index) => ({
        ...bucket,
        nom: uniqueNames[index]!,
    }))
}

/**
 * Group consecutive down buckets into unlabeled GraphAire `Periode` bands.
 * Each band spans from the first down bucket's `nom` to the last consecutive down bucket's `nom`.
 */
export function downPeriods(buckets: readonly ChartBucket[]): Periode[] {
    const periods: Periode[] = []
    let runStart: string | null = null
    let runEnd: string | null = null

    for (const bucket of buckets) {
        if (bucket.down) {
            if (runStart === null) runStart = bucket.nom
            runEnd = bucket.nom
        } else if (runStart !== null && runEnd !== null) {
            periods.push({ debut: runStart, fin: runEnd })
            runStart = null
            runEnd = null
        }
    }

    if (runStart !== null && runEnd !== null) {
        periods.push({ debut: runStart, fin: runEnd })
    }

    return periods
}
