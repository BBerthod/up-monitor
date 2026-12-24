import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SeoTrendBadge from '@/Components/SeoTrendBadge.vue'

const LEVELS = [
    ['strong_up', 'Strong rise', '↑↑'],
    ['up', 'Rise', '↑'],
    ['stable', 'Stable', '→'],
    ['down', 'Drop', '↓'],
    ['strong_down', 'Strong drop', '↓↓'],
    ['insufficient_data', 'Insufficient data', '–'],
] as const

describe('SeoTrendBadge', () => {
    it.each(LEVELS)('shows the label and arrow for %s', (level, label, arrow) => {
        const wrapper = mount(SeoTrendBadge, { props: { trend: { level } } })

        const spans = wrapper.findAll('span span')
        expect(spans[0].text()).toBe(arrow)
        expect(spans[0].attributes('aria-hidden')).toBe('true')
        expect(spans[1].text()).toBe(label)
    })

    it('uses the success token for a rise and the danger token for a drop', () => {
        const rise = mount(SeoTrendBadge, { props: { trend: { level: 'up' } } })
        const drop = mount(SeoTrendBadge, { props: { trend: { level: 'strong_down' } } })
        const stable = mount(SeoTrendBadge, { props: { trend: { level: 'stable' } } })

        expect(rise.classes()).toContain('text-[var(--succes)]')
        expect(drop.classes()).toContain('text-[var(--danger)]')
        expect(stable.classes()).toContain('text-[var(--doux)]')
    })

    it('renders nothing without a trend', () => {
        expect(mount(SeoTrendBadge).html()).toBe('<!--v-if-->')
        expect(mount(SeoTrendBadge, { props: { trend: null } }).html()).toBe('<!--v-if-->')
    })

    it('renders nothing for an unknown level', () => {
        const wrapper = mount(SeoTrendBadge, { props: { trend: { level: 'sideways' } } })
        expect(wrapper.find('span').exists()).toBe(false)
    })

    describe('title', () => {
        it('has only the level when there is no percentage', () => {
            const wrapper = mount(SeoTrendBadge, { props: { trend: { level: 'up' } } })
            expect(wrapper.attributes('title')).toBe('Visibility trend: rise')
        })

        it('adds a signed percentage and the metric', () => {
            const wrapper = mount(SeoTrendBadge, {
                props: { trend: { level: 'strong_up', metric: 'clicks', adjusted_pct: 42 } },
            })
            expect(wrapper.attributes('title')).toBe('Visibility trend: strong rise, +42% in clicks')
        })

        it('keeps the minus sign of a negative percentage without adding a plus', () => {
            const wrapper = mount(SeoTrendBadge, {
                props: { trend: { level: 'down', metric: 'impressions', adjusted_pct: -12.5 } },
            })
            expect(wrapper.attributes('title')).toBe('Visibility trend: drop, -12.5% in impressions')
        })

        it('shows a zero percentage without a sign', () => {
            const wrapper = mount(SeoTrendBadge, {
                props: { trend: { level: 'stable', metric: 'clicks', adjusted_pct: 0 } },
            })
            expect(wrapper.attributes('title')).toBe('Visibility trend: stable, 0% in clicks')
        })

        it('formats large percentages with thousands separators', () => {
            const wrapper = mount(SeoTrendBadge, {
                props: { trend: { level: 'strong_up', metric: 'clicks', adjusted_pct: 1234 } },
            })
            expect(wrapper.attributes('title')).toBe('Visibility trend: strong rise, +1,234% in clicks')
        })

        it('omits the metric when none is given', () => {
            const wrapper = mount(SeoTrendBadge, { props: { trend: { level: 'up', adjusted_pct: 8 } } })
            expect(wrapper.attributes('title')).toBe('Visibility trend: rise, +8%')
        })

        it('passes an unknown metric through as is', () => {
            const wrapper = mount(SeoTrendBadge, {
                props: { trend: { level: 'up', metric: 'sessions', adjusted_pct: 8 } },
            })
            expect(wrapper.attributes('title')).toBe('Visibility trend: rise, +8% in sessions')
        })

        it('ignores a null percentage (site that went from zero to something)', () => {
            const wrapper = mount(SeoTrendBadge, {
                props: { trend: { level: 'strong_up', metric: 'clicks', adjusted_pct: null } },
            })
            expect(wrapper.attributes('title')).toBe('Visibility trend: strong rise')
        })

        it('ignores the percentage when data is insufficient', () => {
            const wrapper = mount(SeoTrendBadge, {
                props: { trend: { level: 'insufficient_data', metric: 'clicks', adjusted_pct: 30 } },
            })
            expect(wrapper.attributes('title')).toBe('Visibility trend: insufficient data')
        })

        it('mentions the seasonal adjustment', () => {
            const wrapper = mount(SeoTrendBadge, {
                props: {
                    trend: { level: 'down', metric: 'impressions', adjusted_pct: -5, seasonally_adjusted: true },
                },
            })
            expect(wrapper.attributes('title')).toBe(
                'Visibility trend: drop, -5% in impressions, seasonally adjusted',
            )
        })
    })
})
