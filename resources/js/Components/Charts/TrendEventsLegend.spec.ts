import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import TrendEventsLegend from './TrendEventsLegend.vue'

const milestone = (id: number, occurred_on: string, title: string, is_global = true) => ({ id, occurred_on, title, is_global }) as never
const update = (name: string, started_at: string, ended_at: string | null) => ({ name, kind: 'ranking', started_at, ended_at, source_url: null }) as never
const render = (props: Record<string, unknown>) => mount(TrendEventsLegend, { props: { from: '2026-11-01', to: '2026-11-30', ...props } })
const lines = (wrapper: ReturnType<typeof render>) => wrapper.findAll('li').map((li) => li.text())

describe('TrendEventsLegend', () => {
    it('names the Google updates and the milestones of the period in full', () => {
        const wrapper = render({
            searchUpdates: [update('Core', '2026-11-10', '2026-11-12'), update('Spam', '2026-11-20', null)],
            milestones: [milestone(1, '2026-11-11', 'Redesign', false)],
        })
        expect(lines(wrapper)).toEqual([
            'Google Core (ranking), completed Nov 10, 2026 to Nov 12, 2026',
            'Google Spam (ranking), ongoing Since Nov 20, 2026',
            'Redesign Nov 11, 2026',
        ])
    })

    it('groups the milestones of one day, and calls them global only when all of them are', () => {
        const wrapper = render({ milestones: [
            ...Array.from({ length: 6 }, (_, i) => milestone(i, '2026-11-11', `Deploy ${i}`)),
            milestone(7, '2026-11-15', 'Redesign', true),
            milestone(8, '2026-11-15', 'Migration', false),
        ] })
        expect(lines(wrapper)).toEqual([
            'Deploy 0; Deploy 1; Deploy 2; Deploy 3; Deploy 4; 1 more Nov 11, 2026, all sites',
            'Redesign; Migration Nov 15, 2026',
        ])
    })

    it('keeps the angle brackets of a title as text', () => {
        const wrapper = render({ milestones: [milestone(1, '2026-11-02', '<Deploy 1>')] })
        expect(wrapper.element.querySelector('deploy')).toBeNull()
        expect(wrapper.text()).toContain('<Deploy 1>')
    })

    it('renders nothing when no event falls in the period', () => {
        const wrapper = render({ searchUpdates: [update('Core', '2026-10-01', '2026-10-05')], milestones: [milestone(1, '2026-12-02', 'Later')] })
        expect(wrapper.find('[data-testid="trend-events"]').exists()).toBe(false)
    })
})
