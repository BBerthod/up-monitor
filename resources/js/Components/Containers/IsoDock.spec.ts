import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import IsoDock from './IsoDock.vue'
import { GROUP_TINT } from './groupTints'
import type { ContainerGroup, ContainerRow } from '@/Types/containers'

let nextId = 1
function row(group: ContainerGroup, mem: number): ContainerRow {
    const id = nextId++
    return {
        id,
        key: `c${id}`,
        kind: 'service',
        group,
        project: group === 'compose' ? 'proj' : null,
        name: `svc-${id}`,
        image: null,
        state: 'running',
        health: 'none',
        replicas_running: 1,
        replicas_desired: 1,
        cpu_percent: 1,
        mem_used_mb: mem,
        mem_limit_mb: 512,
        mem_ratio: mem / 512,
        started_at: null,
        status: 'healthy',
        alert_title: null,
        recently_deployed: false,
        site: null,
        site_link_manual: false,
    }
}

describe('IsoDock', () => {
    const containers = [row('apps', 300), row('apps', 250), row('compose', 100)]

    it('prints the zone labels in a flat legend, not inside the isometric scene', () => {
        const wrapper = mount(IsoDock, { props: { containers, colorBy: 'state' } })

        expect(wrapper.find('svg text').exists() ? wrapper.findAll('svg text').some((t) => t.text().includes('·') && t.text().includes('MiB') && /applications|projects/i.test(t.text())) : false).toBe(false)

        const items = wrapper.findAll('[data-testid="dock-zones"] li')
        const texts = items.map((li) => li.text())
        expect(texts.some((t) => t.includes('Swarm applications'))).toBe(true)
        expect(texts.some((t) => t.includes('Compose projects'))).toBe(true)
    })

    it('gives each legend entry the tint of its zone', () => {
        const wrapper = mount(IsoDock, { props: { containers, colorBy: 'state' } })
        const items = wrapper.findAll('[data-testid="dock-zones"] li')
        const apps = items.find((li) => li.text().includes('Swarm applications'))!
        const compose = items.find((li) => li.text().includes('Compose projects'))!
        expect(apps.find('span').attributes('style')).toContain(GROUP_TINT.apps)
        expect(compose.find('span').attributes('style')).toContain(GROUP_TINT.compose)
        expect(GROUP_TINT.apps).not.toBe(GROUP_TINT.compose)
    })

    it('lets the scene use the available width', () => {
        const wrapper = mount(IsoDock, { props: { containers, colorBy: 'state' } })
        expect(wrapper.find('svg').attributes('style')).toContain('width: 100%')
    })
})
