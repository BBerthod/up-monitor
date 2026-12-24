import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

vi.mock('@inertiajs/vue3', () => ({
    Head: { render: () => null },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    router: { post: vi.fn() },
    useForm: () => ({ delete: vi.fn() }),
    usePage: () => ({ url: '/warming/1', props: {} }),
}))
vi.mock('@/Composables/useRealtimeUpdates', () => ({ useRealtimeUpdates: () => undefined }))
vi.mock('@/Composables/usePageMeta', () => ({ usePageTitle: () => undefined }))

import Show from '@/Pages/CacheWarming/Show.vue'

const route = (name: string) => `/${name}`

const run = (over: Record<string, unknown> = {}) => ({
    id: 1,
    urls_total: 19,
    urls_hit: 11,
    urls_miss: 8,
    urls_error: 0,
    hit_ratio: 0.5789,
    avg_response_ms: 120,
    status: 'completed',
    error_message: null,
    duration_seconds: 12,
    started_at: '2026-12-10T08:00:00Z',
    completed_at: '2026-12-10T08:00:12Z',
    ...over,
})

const mountPage = (recentRuns: unknown[]) =>
    mount(Show, {
        props: {
            warmSite: {
                id: 1,
                name: 'Example',
                domain: 'example.com',
                mode: 'sitemap',
                mode_label: 'Sitemap',
                frequency_minutes: 120,
                is_active: true,
                last_warmed_at: null,
                sitemap_url: null,
                urls: null,
                max_urls: 50,
                timeout_seconds: 10,
                monitor: null,
            },
            stats24h: { runs_completed: 0, runs_total: 0, total_urls: 0, hit_ratio: null, avg_response_ms: 0, total_errors: 0 },
            lastSuccessfulRun: null,
            recentRuns,
            chartData: [],
        } as any,
        global: { mocks: { route }, stubs: { WarmingHitRatioChart: true, ConfirmDialog: true, BackLink: true } },
    })

const hitCell = (wrapper: ReturnType<typeof mountPage>, index = 0) =>
    wrapper.findAll('tbody tr')[index].findAll('td')[3].find('span')

describe('Warming show: recent runs hit ratio', () => {
    it('shows the 0-1 ratio as a rounded percentage, not as 0.5789%', () => {
        const cell = hitCell(mountPage([run()]))
        expect(cell.text()).toBe('58%')
    })

    it('colours the tone on the percentage: 0.9 is not danger', () => {
        const high = hitCell(mountPage([run({ hit_ratio: 0.9 })]))
        expect(high.text()).toBe('90%')
        expect(high.classes().join(' ')).not.toContain('danger')
        const low = hitCell(mountPage([run({ hit_ratio: 0.2 })]))
        expect(low.classes().join(' ')).toContain('danger')
    })

    it('shows a dash when the run has no ratio', () => {
        const cell = hitCell(mountPage([run({ hit_ratio: null })]))
        expect(cell.text()).toBe('—')
        expect(cell.classes().join(' ')).toContain('faible')
    })
})
