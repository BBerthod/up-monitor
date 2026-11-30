export interface TreemapItem {
    id: string
    value: number
}

export interface TreemapRect {
    id: string
    x: number
    y: number
    w: number
    h: number
}

function worst(row: number[], side: number): number {
    if (row.length === 0 || side <= 0) return Infinity
    const sum = row.reduce((acc, v) => acc + v, 0)
    if (sum <= 0) return Infinity
    let mx = 0
    let mn = Infinity
    for (const v of row) {
        if (v > mx) mx = v
        if (v < mn) mn = v
    }
    if (mn <= 0) return Infinity
    const side2 = side * side
    const sum2 = sum * sum
    return Math.max((side2 * mx) / sum2, sum2 / (side2 * mn))
}

/**
 * Classic squarify (Bruls, Huizing, van Wijk). Items are sorted descending;
 * non-positive values are ignored. Rectangles fill `width` × `height`.
 */
export function squarify(
    items: TreemapItem[],
    width: number,
    height: number,
): TreemapRect[] {
    const valid = items
        .filter((item) => item.value > 0 && Number.isFinite(item.value))
        .sort((a, b) => b.value - a.value)

    if (valid.length === 0 || width <= 0 || height <= 0) return []

    const total = valid.reduce((acc, item) => acc + item.value, 0)
    const area = width * height
    const nodes = valid.map((item) => ({ id: item.id, value: (item.value / total) * area }))

    const out: TreemapRect[] = []
    let rect = { x: 0, y: 0, w: width, h: height }
    let rest = nodes

    while (rest.length > 0) {
        if (rect.w < 1e-6 || rect.h < 1e-6) break

        const side = Math.min(rect.w, rect.h)
        const row = [rest[0]]
        let i = 1
        while (
            i < rest.length
            && worst(row.concat([rest[i]]).map((n) => n.value), side)
                <= worst(row.map((n) => n.value), side)
        ) {
            row.push(rest[i])
            i += 1
        }
        rest = rest.slice(i)

        const sum = row.reduce((acc, n) => acc + n.value, 0)
        if (sum <= 0) break

        if (rect.w >= rect.h) {
            const colW = sum / rect.h
            let y = rect.y
            for (const node of row) {
                const h = node.value / colW
                out.push({ id: node.id, x: rect.x, y, w: colW, h })
                y += h
            }
            rect = { x: rect.x + colW, y: rect.y, w: rect.w - colW, h: rect.h }
        } else {
            const rowH = sum / rect.w
            let x = rect.x
            for (const node of row) {
                const w = node.value / rowH
                out.push({ id: node.id, x, y: rect.y, w, h: rowH })
                x += w
            }
            rect = { x: rect.x, y: rect.y + rowH, w: rect.w, h: rect.h - rowH }
        }
    }

    return out
}
