import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

vi.mock('@inertiajs/vue3', () => ({ Link: { props: ['href'], template: '<a :href="href"><slot /></a>' } }))
const route = (name: string, id?: number) => `/${name}${id ? `/${id}` : ''}`
;(globalThis as any).route = route

import SiteBand from './SiteBand.vue'

const site = { id: 1, domain: 'shop.example.com', locales: ['fr'], server: null, health: { score: 87 }, tracking_status: 'tracked' }
const monitor = (id: number, status: string) => ({ id, name: `monitor-${id}`, type: 'http', status, uptime_30d: 100, response_ms: 120 })
const render = (over: Record<string, unknown> = {}) =>
    mount(SiteBand, {
        props: { site, monitors: [monitor(1, 'up'), monitor(2, 'up')], criticalAlerts: 0, warnings: 0, timeline: [], ...over } as never,
        global: { mocks: { route } },
    })
const title = (w: ReturnType<typeof render>) => w.get('h2').text()

describe('SiteBand', () => {
    beforeEach(() => { vi.useRealTimers() })

    it('says everything is fine in one sentence', () => {
        const w = render()
        expect(title(w)).toBe('Both monitors up')
        expect(w.text()).toContain('Nothing needs attention')
        expect(w.find('[data-testid="site-monitors-down"]').exists()).toBe(false)
    })

    it('names what is down, why and since when, one click away', () => {
        const w = render({
            monitors: [monitor(1, 'down'), monitor(2, 'up')],
            criticalAlerts: 1,
            timeline: [{ kind: 'incident', monitor_id: 1, title: 'x', cause: 'HTTP error', at: new Date(Date.now() - 48 * 60_000).toISOString(), resolved_at: null, severity: null, url: null }],
        })
        expect(title(w)).toBe('1 of 2 monitors down')
        const row = w.get('[data-testid="site-monitors-down"] a')
        expect(row.attributes('href')).toBe('/monitors.show/1')
        expect(row.text()).toContain('HTTP error')
        expect(row.text()).toContain('Down for 48 min')
        expect(w.text()).toContain('1 critical alert open')
    })

    it('leads with the critical alerts when every monitor is up', () => {
        expect(title(render({ criticalAlerts: 2 }))).toBe('2 critical alerts open')
    })

    it('ignores a paused monitor, and invites to add the first one', () => {
        expect(title(render({ monitors: [monitor(1, 'up'), monitor(2, 'paused')] }))).toBe('The monitor is up')
        expect(title(render({ monitors: [monitor(1, 'paused')] }))).toBe('Monitoring paused')
        const empty = render({ monitors: [] })
        expect(title(empty)).toBe('No monitor on this site yet')
        expect(empty.text()).toContain('Add a monitor')
    })
})
