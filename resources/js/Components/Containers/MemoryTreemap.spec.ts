import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import MemoryTreemap from './MemoryTreemap.vue'
import { GROUP_TINT } from './groupTints'
import { type ContainerRow } from '@/Types/containers'

function row(id: number, group: ContainerRow['group'], over: Partial<ContainerRow> = {}): ContainerRow {
    return {
        id,
        key: `c${id}`,
        kind: 'service',
        group,
        project: null,
        name: `svc-${id}`,
        image: null,
        state: 'running',
        health: 'none',
        replicas_running: 1,
        replicas_desired: 1,
        cpu_percent: 1,
        mem_used_mb: 200,
        mem_limit_mb: 512,
        mem_ratio: 0.4,
        started_at: null,
        status: 'healthy',
        alert_title: null,
        recently_deployed: false,
        site: null,
        site_link_manual: false,
        ...over,
    }
}

describe('MemoryTreemap', () => {
    it('names only the zones on screen in its legend, with their shared tint', () => {
        const wrapper = mount(MemoryTreemap, { props: { containers: [row(1, 'apps'), row(2, 'compose')] } })
        const swatches = wrapper.findAll('span.rounded-sm').map((s) => s.attributes('style') ?? '')
        expect(swatches).toHaveLength(2)
        expect(swatches[0]).toContain(GROUP_TINT.apps)
        expect(swatches[1]).toContain(GROUP_TINT.compose)
    })

    it('carries the state on the outline, never on the background', () => {
        const containers = [
            row(1, 'apps'),
            row(2, 'apps', { status: 'warning', mem_ratio: 0.9 }),
            row(3, 'compose', { status: 'critical', mem_ratio: 0.97 }),
        ]
        const wrapper = mount(MemoryTreemap, { props: { containers } })
        const tiles = wrapper.findAll('[title]')
        const byName = (name: string) => tiles.find((t) => t.attributes('title')!.startsWith(name))!

        const warn = byName('svc-2').attributes('style')!
        const crit = byName('svc-3').attributes('style')!
        expect(warn).toContain('var(--etat-avert)')
        expect(warn).toContain('2px')
        expect(warn).not.toMatch(/background:[^;]*etat-avert/)
        expect(crit).toContain('var(--etat-erreur)')
        expect(crit).toContain('2px')
        expect(crit).not.toMatch(/background:[^;]*etat-erreur/)
    })
})
