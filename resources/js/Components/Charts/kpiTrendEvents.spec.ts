import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import KpiTrendCanvas from './KpiTrendCanvas.vue'

vi.mock('vue-echarts', () => ({ default: { name: 'VChart', props: ['option'], template: '<div />' } }))

describe('KPI chart events', () => {
    afterEach(() => vi.unstubAllGlobals())

    it('places Google periods and grouped milestones on ISO categories and preserves tooltip details', () => {
        vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener: vi.fn(), removeEventListener: vi.fn() }))
        const dates = ['2026-11-10', '2026-11-11', '2026-11-12']
        const wrapper = mount(KpiTrendCanvas, { props: {
            format: 'number',
            series: [{ key: 'clicks', name: 'Search', currency: null, points: dates.map(date => ({ date, value: 1234 })) }],
            searchUpdates: [{ name: '<Core>', kind: 'ranking', started_at: dates[0], ended_at: dates[2], source_url: null }],
            milestones: Array.from({ length: 6 }, (_, i) => ({ id: i, occurred_on: dates[1], title: `<Deploy ${i}>`, is_global: true })) as any,
        } })
        const chart = wrapper.findComponent({ name: 'VChart' }).props('option') as any
        expect(chart.series[0].markLine.data.map((mark: any) => mark.xAxis)).toEqual([0, 1])
        // Only Google has a duration; milestones must not become shaded periods.
        expect(chart.series[0].markArea.data).toHaveLength(1)
        expect(chart.series[0].markArea.data[0]).toMatchObject([{ xAxis: 0 }, { xAxis: 2 }])
        const html = chart.tooltip.formatter([{ dataIndex: 1 }])
        expect(html).toContain('Nov 11, 2026')
        expect(html).toContain('Google · &lt;Core&gt; (ranking) · completed')
        expect(html).toContain('All sites')
        expect(html).toContain('&lt;Deploy 4&gt;')
        expect(html).toContain('+1 more')
        expect(html).not.toContain('Deploy 5')
        expect(html).not.toContain('<Core>')
        wrapper.unmount()
    })
})
