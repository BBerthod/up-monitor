import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import type { ContainerRow, ContainerSummary } from '@/Types/containers'

vi.mock('@inertiajs/vue3', () => ({ Link: { props: ['href'], template: '<a :href="href"><slot /></a>' } }))
const route = (_name: string, p: { server: number; container: number }) => `/servers/${p.server}/containers/${p.container}`
;(globalThis as any).route = route

import ContainerList from './ContainerList.vue'
import ContainersBand from './ContainersBand.vue'

const row = (id: number, over: Partial<ContainerRow> = {}): ContainerRow => ({
    id, key: `c${id}`, kind: 'service', group: 'apps', project: null, name: `svc-${id}`, image: null, state: 'running', health: 'none',
    replicas_running: 1, replicas_desired: 1, cpu_percent: 1, mem_used_mb: 100 + id, mem_limit_mb: 512, mem_ratio: 0.4, started_at: null,
    status: 'healthy', alert_title: null, recently_deployed: false, site: null, site_link_manual: false, ...over,
})
const summary = (over: Partial<ContainerSummary> = {}): ContainerSummary => ({
    total: 3, running: 3, critical: 0, warning: 0, healthy: 3, with_healthcheck: 0, no_limit: 0, stopped: 0, hidden_tasks: 0,
    captured_at: new Date().toISOString(), stale: false, ...over,
})
const band = (s: ContainerSummary, containers: ContainerRow[]) =>
    mount(ContainersBand, { props: { summary: s, containers, serverId: 7 }, global: { mocks: { route } } })

describe('ContainersBand', () => {
    it('is one calm sentence when every service runs', () => {
        const w = band(summary(), [row(1), row(2), row(3)])
        expect(w.get('h2').text()).toBe('All 3 services running')
        expect(w.text()).toContain('Nothing needs attention')
        expect(w.find('[data-testid="containers-troubled"]').exists()).toBe(false)
    })

    it('lists the services in trouble, critical first, without repeating a name the alert already gives', () => {
        const w = band(summary({ critical: 1, warning: 1, running: 2 }), [
            row(1, { status: 'warning', alert_title: '88% of its memory limit' }),
            row(2),
            row(3, { status: 'critical', alert_title: 'svc-3 is down' }),
        ])
        expect(w.get('h2').text()).toBe('1 critical, 1 to watch')
        const rows = w.findAll('[data-testid="containers-troubled"] a')
        expect(rows.map((r) => r.attributes('href'))).toEqual(['/servers/7/containers/3', '/servers/7/containers/1'])
        expect(rows[0]!.text()).toBe('Criticalsvc-3 is down')
        expect(rows[1]!.text()).toContain('svc-1: 88% of its memory limit')
    })

    it('says the figures are old when the agent went silent', () => {
        const w = band(summary({ stale: true, captured_at: new Date(Date.now() - 2 * 3_600_000).toISOString() }), [row(1)])
        expect(w.get('h2').text()).toContain('No news for 2h')
        expect(w.text()).toContain('the last ones it sent')
    })
})

describe('ContainerList', () => {
    const names = (w: ReturnType<typeof mount>) => w.findAll('button span.font-mono').map((s) => s.text()).filter((t) => t.startsWith('svc-'))

    it('puts trouble first, shows ten rows, then all of them on demand', async () => {
        const w = mount(ContainerList, { props: { containers: [...Array.from({ length: 14 }, (_, i) => row(i + 1)), row(15, { status: 'critical', mem_used_mb: 0 })] } })
        expect(names(w)).toHaveLength(10)
        expect(names(w)[0]).toBe('svc-15')
        expect(names(w)[1]).toBe('svc-14')
        await w.findAll('button').at(-1)!.trigger('click')
        expect(names(w)).toHaveLength(15)
        expect(w.text()).not.toContain('Show all')
    })
})
