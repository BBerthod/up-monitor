import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import KpiTrends from './KpiTrends.vue'

vi.mock('@/Composables/useRealtimeUpdates', () => ({ useRealtimeUpdates: vi.fn() }))
vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<i />' },
    Link: { template: '<a><slot /></a>' },
}))

describe('search-click variation in the KPI overview', () => {
    const render = (change: number | null) => mount(KpiTrends, {
        props: {
            sites: [{ id: 1, name: 'Example', domain: 'example.com', search_clicks: {
                total: 1234, previous: 1000, change_pct: change, google: null, bing: null,
            } }],
        },
        global: { mocks: { route: () => '/sites/1' }, stubs: { PageHeader: true } },
    })

    it.each([
        [12.34, '+12.3%', '▲', 'succes'],
        [-4, '-4%', '▼', 'danger'],
        [0, '+0%', '', 'neutre'],
    ] as const)('renders %s with an English signed percentage, direction, tone and reference', (change, text, direction, tone) => {
        const variation = render(change).find('.rk-variation')
        expect(variation.classes()).toContain(`rk-variation-${tone}`)
        expect(variation.text()).toContain(text)
        expect(variation.find('.rk-sr').text()).toBe('vs the previous 28 days')
        const arrow = variation.find('.rk-variation-direction')
        expect(arrow.exists()).toBe(Boolean(direction))
        if (direction) {
            expect(arrow.text()).toBe(direction)
            expect(arrow.attributes('aria-hidden')).toBe('true')
        }
    })

    it('does not imply a change without previous-period history', () => {
        expect(render(null).find('.rk-variation').exists()).toBe(false)
    })
})
