import {
    CONTAINER_GROUP_LABELS,
    CONTAINER_GROUP_ORDER,
    formatMemMb,
    isContainerRunning,
    type ContainerGroup,
    type ContainerRow,
} from '@/Types/containers'

export interface DockBox {
    id: string
    x: number
    y: number
    h: number
    row: ContainerRow
}

export interface DockFloor {
    points: string
    group: ContainerGroup
}

export interface DockLabel {
    x: number
    y: number
    text: string
    group: ContainerGroup
}

export interface DockLayout {
    width: number
    height: number
    boxes: DockBox[]
    floors: DockFloor[]
    labels: DockLabel[]
}

const SX = 2.3
const ROW_STEP = 1.3
const COMPOSE_ROW_STEP = 1.75
const DOKPLOY_COLS = 4
const DATABASE_COLS = 7
const APPS_COLS = 12
const COMPOSE_MAX_COLS = 12
// Gap between the zone above and the Compose rows. The Compose zone label sits 0.55 above its first row
// and the zone above has its own label 0.18 under its floor: 1.8 keeps the two lines (about 18 px per
// grid unit once projected) clear of each other instead of printing one over the other.
const COMPOSE_GAP = 1.8

function boxHeight(row: ContainerRow): number {
    if (!isContainerRunning(row)) return 12
    return Math.min(100, Math.round(6 + 1.25 * Math.sqrt(Math.max(0, row.mem_used_mb))))
}

function byMemoryThenName(a: ContainerRow, b: ContainerRow): number {
    if (b.mem_used_mb !== a.mem_used_mb) return b.mem_used_mb - a.mem_used_mb
    return a.name.localeCompare(b.name)
}

function memSum(rows: ContainerRow[]): number {
    return rows.reduce((acc, row) => acc + Math.max(0, row.mem_used_mb), 0)
}

function zoneLabel(group: ContainerGroup, rows: ContainerRow[]): string {
    const name = CONTAINER_GROUP_LABELS[group]
    const mem = formatMemMb(memSum(rows))
    const stopped = rows.filter((row) => !isContainerRunning(row)).length
    const running = rows.length - stopped
    if (stopped > 0) return `${name} · ${running} + ${stopped} stopped · ${mem}`
    return `${name} · ${rows.length} · ${mem}`
}

function floorQuad(x0: number, y0: number, x1: number, y1: number): [number, number][] {
    return [[x0, y0], [x1, y0], [x1, y1], [x0, y1]]
}

/**
 * Isometric dock layout. Grid (GX, GY) → screen; a box is 60 px wide.
 * Roof diamond: 20,0 60,20 40,30 0,10. Render order: GX + GY ascending.
 */
export function layoutDock(
    containers: ContainerRow[],
    opts?: { tile?: number },
): DockLayout {
    const W = opts?.tile && opts.tile > 0 ? opts.tile : 20
    const H = W / 2

    const byGroup = new Map<ContainerGroup, ContainerRow[]>()
    for (const group of CONTAINER_GROUP_ORDER) byGroup.set(group, [])
    for (const row of containers) {
        const group = CONTAINER_GROUP_ORDER.includes(row.group) ? row.group : 'compose'
        byGroup.get(group)!.push(row)
    }
    for (const list of byGroup.values()) list.sort(byMemoryThenName)

    type RawBox = { id: string; gx: number; gy: number; h: number; row: ContainerRow }
    const raw: RawBox[] = []
    const floorsRaw: { pts: [number, number][]; group: ContainerGroup }[] = []
    const labelsRaw: { X: number; Y: number; text: string; group: ContainerGroup }[] = []

    const place = (row: ContainerRow, GX: number, GY: number) => {
        raw.push({
            id: String(row.id),
            gx: GX,
            gy: GY,
            h: boxHeight(row),
            row,
        })
    }

    const addZone = (
        group: ContainerGroup,
        rows: ContainerRow[],
        x0: number,
        y0: number,
        x1: number,
        y1: number,
    ) => {
        floorsRaw.push({ pts: floorQuad(x0, y0, x1, y1), group })
        labelsRaw.push({
            X: x0 + 0.2,
            Y: y1 + 0.18,
            text: zoneLabel(group, rows),
            group,
        })
    }

    const grid = (
        list: ContainerRow[],
        gy0: number,
        col0: number,
        perRow: number,
        rowStep: number,
    ): [number, number, number, number] => {
        const cols = Math.max(1, Math.min(perRow, list.length))
        list.forEach((row, i) => {
            place(row, (col0 + (i % cols)) * SX, gy0 + Math.floor(i / cols) * rowStep)
        })
        const rows = Math.max(1, Math.ceil(list.length / cols))
        return [
            col0 * SX - 0.15,
            gy0 - 0.15,
            (col0 + cols - 1) * SX + 2 + 0.15,
            gy0 + (rows - 1) * rowStep + 1 + 0.15,
        ]
    }

    const dokploy = byGroup.get('dokploy')!
    const databases = byGroup.get('databases')!
    const apps = byGroup.get('apps')!
    const compose = byGroup.get('compose')!

    let maxGy = 0

    if (dokploy.length > 0) {
        const extent = grid(dokploy, 0, 0, DOKPLOY_COLS, ROW_STEP)
        addZone('dokploy', dokploy, extent[0], extent[1], extent[2], extent[3])
        maxGy = Math.max(maxGy, extent[3])
    }

    if (databases.length > 0) {
        const col0 = dokploy.length > 0 ? Math.min(DOKPLOY_COLS, dokploy.length) + 1 : 0
        const extent = grid(databases, 0, col0, DATABASE_COLS, ROW_STEP)
        addZone('databases', databases, extent[0], extent[1], extent[2], extent[3])
        maxGy = Math.max(maxGy, extent[3])
    }

    let gyCursor = dokploy.length > 0 || databases.length > 0 ? maxGy + 0.75 : 0

    if (apps.length > 0) {
        const extent = grid(apps, gyCursor, 0, APPS_COLS, ROW_STEP)
        addZone('apps', apps, extent[0], extent[1], extent[2], extent[3])
        gyCursor = extent[3] + COMPOSE_GAP
    } else if (dokploy.length > 0 || databases.length > 0) {
        gyCursor = maxGy + COMPOSE_GAP
    }

    if (compose.length > 0) {
        const composeTop = gyCursor
        const projects = new Map<string, ContainerRow[]>()
        for (const row of compose) {
            const key = row.project && row.project.length > 0 ? row.project : 'standalone'
            const list = projects.get(key)
            if (list) list.push(row)
            else projects.set(key, [row])
        }

        const projectEntries = [...projects.entries()].sort((a, b) => {
            const mem = memSum(b[1]) - memSum(a[1])
            if (mem !== 0) return mem
            return a[0].localeCompare(b[0])
        })

        let gy = composeTop
        let col = 0
        for (const [name, items] of projectEntries) {
            let remaining = items
            let labeled = false
            while (remaining.length > 0) {
                if (col > 0 && col + remaining.length > COMPOSE_MAX_COLS) {
                    gy += COMPOSE_ROW_STEP
                    col = 0
                }
                const take = remaining.slice(0, Math.max(1, COMPOSE_MAX_COLS - col))
                take.forEach((row, i) => place(row, (col + i) * SX, gy))
                const x0 = col * SX - 0.12
                const x1 = (col + take.length - 1) * SX + 2 + 0.12
                floorsRaw.push({ pts: floorQuad(x0, gy - 0.12, x1, gy + 1.12), group: 'compose' })
                if (!labeled) {
                    labelsRaw.push({ X: x0 + 0.15, Y: gy + 1.22, text: name, group: 'compose' })
                    labeled = true
                }
                col += take.length
                remaining = remaining.slice(take.length)
                if (remaining.length > 0) {
                    gy += COMPOSE_ROW_STEP
                    col = 0
                }
            }
        }

        labelsRaw.push({
            X: -0.1,
            Y: composeTop - 0.55,
            text: zoneLabel('compose', compose),
            group: 'compose',
        })
    }

    const pj = (X: number, Y: number): [number, number] => [(X - Y) * W, (X + Y) * H]

    let minx = Infinity
    let miny = Infinity
    let maxx = -Infinity
    let maxy = -Infinity
    const grow = (x: number, y: number) => {
        minx = Math.min(minx, x)
        miny = Math.min(miny, y)
        maxx = Math.max(maxx, x)
        maxy = Math.max(maxy, y)
    }

    if (raw.length === 0 && floorsRaw.length === 0) {
        return { width: 120, height: 80, boxes: [], floors: [], labels: [] }
    }

    for (const box of raw) {
        const x = (box.gx - box.gy) * W - 20
        const y = (box.gx + box.gy) * H - box.h
        grow(x - 12, y - 12)
        grow(x + 72, y + 36 + box.h)
    }
    for (const floor of floorsRaw) {
        for (const [X, Y] of floor.pts) {
            const [px, py] = pj(X, Y)
            grow(px, py)
            grow(px, py + 16)
        }
    }
    for (const label of labelsRaw) {
        const [px, py] = pj(label.X, label.Y)
        const len = Math.min(260, 12 + label.text.length * 6.2)
        const rad = 26.57 * (Math.PI / 180)
        grow(px - 8, py - 14)
        grow(px + Math.cos(rad) * len, py + Math.sin(rad) * len + 8)
    }

    const ox = 24 - minx
    const oy = 16 - miny

    raw.sort((a, b) => (a.gx + a.gy) - (b.gx + b.gy))

    const boxes: DockBox[] = raw.map((box) => ({
        id: box.id,
        x: Math.round((box.gx - box.gy) * W - 20 + ox),
        y: Math.round((box.gx + box.gy) * H - box.h + oy),
        h: box.h,
        row: box.row,
    }))

    const floors: DockFloor[] = floorsRaw.map((floor) => ({
        points: floor.pts
            .map(([X, Y]) => {
                const [px, py] = pj(X, Y)
                return `${(px + ox).toFixed(1)},${(py + oy).toFixed(1)}`
            })
            .join(' '),
        group: floor.group,
    }))

    const labels: DockLabel[] = labelsRaw.map((label) => {
        const [px, py] = pj(label.X, label.Y)
        return {
            x: Math.round(px + ox),
            y: Math.round(py + oy),
            text: label.text,
            group: label.group,
        }
    })

    return {
        width: Math.ceil(maxx - minx + 48),
        height: Math.ceil(maxy - miny + 28),
        boxes,
        floors,
        labels,
    }
}
