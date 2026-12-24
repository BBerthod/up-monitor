import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import Containers from './Containers.vue'
import MemoryTreemap from '@/Components/Containers/MemoryTreemap.vue'
import { GROUP_TINT } from '@/Components/Containers/groupTints'
import { CONTAINER_GROUP_LABELS, type ContainerRow } from '@/Types/containers'

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
    Link: { template: '<a><slot /></a>' },
    router: { reload: vi.fn(), get: vi.fn() },
    usePage: () => ({ props: {} }),
}))
vi.mock('@/Composables/useRealtimeUpdates', () => ({ useRealtimeUpdates: vi.fn() }))

function row(id: number, group: ContainerRow['group'], mem: number): ContainerRow {
    return {
        id, key: `c${id}`, kind: 'service', group, project: null, name: `svc-${id}`, image: null,
        state: 'running', health: 'none', replicas_running: 1, replicas_desired: 1, cpu_percent: 1,
        mem_used_mb: mem, mem_limit_mb: 512, mem_ratio: 0.4, started_at: null, status: 'healthy',
        alert_title: null, recently_deployed: false, site: null, site_link_manual: false,
    }
}

describe('Servers/Containers memory weight bar', () => {
    it('paints each zone with the same tint as the treemap legend', () => {
        ;(globalThis as any).route = () => '/x'
        const containers = [row(1, 'apps', 550), row(2, 'compose', 300), row(3, 'databases', 200)]
        const wrapper = mount(Containers, {
            props: {
                server: { id: 1, name: 'srv' },
                view: 'dock',
                summary: {
                    total: 3, running: 3, critical: 0, warning: 0, healthy: 3, with_healthcheck: 0,
                    no_limit: 0, stopped: 0, hidden_tasks: 0, captured_at: null, stale: false,
                },
                host: { mem_total_mb: 4096, containers_mem_mb: 1050, nproc: 2, load_avg_1: 0.1, disk_used_gb: 1, disk_total_gb: 10 },
                containers,
            },
            global: { stubs: { ServerTabs: true, PageHeader: true, IsoDock: true, ContainerMosaic: true, ContainerList: true } },
        })

        const treemapLegend = wrapper.findComponent(MemoryTreemap).findAll('span.rounded-sm').map((s) => s.attributes('style') ?? '')
        for (const [group, mem] of [['apps', 550], ['compose', 300], ['databases', 200]] as const) {
            const bar = wrapper.find(`[title^="${CONTAINER_GROUP_LABELS[group]} · "]`)
            expect(bar.exists(), `${group} bar segment (${mem} MiB)`).toBe(true)
            expect(bar.attributes('style')).toContain(GROUP_TINT[group])
            expect(treemapLegend.some((style) => style.includes(GROUP_TINT[group]))).toBe(true)
        }
    })
})
