// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { layoutDock } from './isoDock.ts'
import type { ContainerGroup, ContainerRow } from '../Types/containers.ts'

let nextId = 1
function row(group: ContainerGroup, project: string | null = null): ContainerRow {
    const id = nextId++
    return {
        id,
        key: `container:svc-${id}`,
        kind: 'container',
        group,
        project,
        name: `svc-${id}`,
        image: null,
        state: 'running',
        health: 'none',
        replicas_running: 1,
        replicas_desired: 1,
        cpu_percent: 1,
        mem_used_mb: 100,
        mem_limit_mb: 1024,
        mem_ratio: 0.1,
        started_at: null,
        status: 'ok',
        alert_title: null,
        recently_deployed: false,
        site: null,
        site_link_manual: false,
    }
}

const ANGLE = Math.atan2(1, 2) // labels are written along the isometric X axis (26.57 degrees)
const LINE_HEIGHT = 15
const charWidth = 6.2

// Two labels do not touch when they are far enough apart across the strip they are written along, or
// when the first one ends before the second begins along it.
function apart(a: { x: number; y: number; text: string }, b: { x: number; y: number; text: string }): boolean {
    const dx = b.x - a.x
    const dy = b.y - a.y
    const across = Math.abs(dx * -Math.sin(ANGLE) + dy * Math.cos(ANGLE))
    const along = dx * Math.cos(ANGLE) + dy * Math.sin(ANGLE)
    const [first, second] = along >= 0 ? [a, b] : [b, a]
    return across >= LINE_HEIGHT || Math.abs(along) >= first.text.length * charWidth || second === first
}

describe('layoutDock zone labels', () => {
    test('the Compose label does not print over the zone above it', () => {
        for (const above of [['apps'], ['dokploy', 'databases'], ['dokploy', 'apps']] as ContainerGroup[][]) {
            const rows = [
                ...above.flatMap((group) => [row(group), row(group), row(group)]),
                row('compose', 'shop-example'),
                row('compose', 'shop-example'),
            ]
            const labels = layoutDock(rows).labels.filter((label) => label.text.includes('·'))
            for (let i = 0; i < labels.length; i += 1) {
                for (let j = i + 1; j < labels.length; j += 1) {
                    assert.ok(
                        apart(labels[i], labels[j]),
                        `${labels[i].text} and ${labels[j].text} are too close (${above.join('+')})`,
                    )
                }
            }
        }
    })
})
