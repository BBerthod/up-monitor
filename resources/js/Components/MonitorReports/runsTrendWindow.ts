// How many runs the "Problems over time" bar chart draws in a given width.
//
// The design system thins the date labels and the value labels of GraphBarres itself. It cannot widen the bars:
// each run is three focusable bars and a gap, and each of those slots keeps the 24 px of WCAG 2.5.8
// (POINT_SLOT_PX). Past the runs that fit, the chart draws only the latest ones and says so (the older ones stay
// in the accessible summary).
import type { TrendPoint } from '@/Types/monitorReports'
import { POINT_SLOT_PX } from '@/lib/chartBuckets'

/** Left and right margins of the chart's drawing area (52 + 18 px), plus its own 12 px padding on each side. */
const PLOT_MARGINS = 52 + 18 + 24
/** The three bars of a run and the gap that follows them. */
const SLOTS_PER_RUN = 4
/** Width one run needs: four slots of 24 px. */
export const RUN_WIDTH = SLOTS_PER_RUN * POINT_SLOT_PX
/** The chart is only drawn from two runs; three keep a trend readable on a phone. */
export const MIN_RUNS = 3

const integer = new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 })
export const formatRunCount = (v: number): string => integer.format(v)

/**
 * Number of runs kept for a container of `containerWidth` px: as many as fit, never more than `total`, never
 * fewer than MIN_RUNS (or `total` when smaller).
 */
export function keptRunCount(total: number, containerWidth: number): number {
    const fit = Math.floor((containerWidth - PLOT_MARGINS) / RUN_WIDTH)
    return Math.min(total, Math.max(MIN_RUNS, fit))
}

/** The latest runs that fit in `containerWidth` px, oldest first like the trend. */
export function latestRunsThatFit(trend: readonly TrendPoint[], containerWidth: number): TrendPoint[] {
    return trend.slice(trend.length - keptRunCount(trend.length, containerWidth))
}
