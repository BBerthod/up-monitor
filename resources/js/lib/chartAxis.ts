/**
 * How many axis labels of about `labelPx` fit across `span` px: at most `max`, and never fewer than `min`
 * (the two ends of the axis). A phone gets 3 or 4 labels where a desktop gets 7.
 */
export function fitLabelCount(span: number, labelPx: number, max: number, min = 2): number {
    return Math.max(min, Math.min(max, Math.floor(span / labelPx)))
}

/**
 * `count` indexes spread evenly over `length` items, first and last included, without duplicates.
 * With `count >= length` every index is returned.
 */
export function evenIndices(length: number, count: number): number[] {
    if (length <= 0) return []
    if (count >= length) return Array.from({ length }, (_, i) => i)
    if (count <= 1) return [0]
    const out: number[] = []
    for (let i = 0; i < count; i += 1) {
        const index = Math.round((i * (length - 1)) / (count - 1))
        if (out[out.length - 1] !== index) out.push(index)
    }
    return out
}
