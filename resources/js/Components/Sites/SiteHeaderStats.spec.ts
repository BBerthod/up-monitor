import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SiteHeaderStats, { type AvailabilityDay } from './SiteHeaderStats.vue'

const sampleDays: AvailabilityDay[] = [
    { date: '2026-11-13', uptime: 100, status: 'up', incidents: [] },
    { date: '2026-11-14', uptime: 99.9, status: 'up', incidents: [] },
]

const render = (overrides: Record<string, unknown> = {}) =>
    mount(SiteHeaderStats, {
        props: {
            uptime30d: 99.95,
            days: sampleDays,
            response: { current_ms: 142, series: [120, null, 142] },
            seoScore: 92,
            incidents30d: 3,
            incidentsOpen: 1,
            mttrMinutes: 12,
            ...overrides,
        },
    })

describe('SiteHeaderStats', () => {
    it('renders the four card titles and formatted figures', () => {
        const wrapper = render()
        const text = wrapper.text()
        expect(text).toContain('Availability')
        expect(text).toContain('Response time')
        expect(text).toContain('SEO score')
        expect(text).toContain('Incidents')
        expect(text).toContain('99.95%')
        expect(text).toContain('142ms')
        expect(text).toContain('92')
        expect(text).toContain('3')
    })

    it('shows "No data" when uptime, response time, or SEO score are null, and no monitor counts incidents', () => {
        const wrapper = render({
            uptime30d: null,
            days: [],
            response: { current_ms: null, series: [] },
            seoScore: null,
            incidents30d: null,
        })
        const matches = wrapper.text().match(/No data/g) ?? []
        expect(matches).toHaveLength(4)
        expect(wrapper.find('[data-uptime-strip]').exists()).toBe(false)
    })

    it('renders the SEO track with an accessible aria-label', () => {
        const wrapper = render({ seoScore: 84 })
        const track = wrapper.find('[role="img"][aria-label="SEO score 84 out of 100"]')
        expect(track.exists()).toBe(true)
    })

    it('says how many incidents are still open and how long the others took to fix', () => {
        expect(render().text()).toContain('1 still open, fixed in 12 min on average')
        expect(render({ incidentsOpen: 0 }).text()).not.toContain('still open')
        expect(render({ incidents30d: 0, incidentsOpen: 0, mttrMinutes: null }).text()).toContain('None in this period')
    })
})
