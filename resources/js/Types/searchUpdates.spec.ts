import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import KpiTrendCanvas from '../Components/Charts/KpiTrendCanvas.vue'
import { searchUpdateEvents, searchUpdatePeriods, searchUpdateStatus, type SearchUpdate } from './searchUpdates'

const dates = ['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13']
const update = (start: string, end: string | null): SearchUpdate => ({ name: 'Core update', kind: 'ranking', started_at: start, ended_at: end, source_url: null })

// Up's calendar-day adapter, then its placement on the chart: a band of GraphAire, cut to the plotted days.
describe('Google update events', () => {
    it('labels completed and ongoing updates in English', () => {
        expect(searchUpdateStatus(update('2026-11-10', null))).toBe('ongoing')
        expect(searchUpdateStatus(update('2026-11-10', '2026-11-12'))).toBe('completed')
    })
    it('extends an ongoing update to the last plotted day, normalizing timestamps to calendar days', () => {
        expect(searchUpdateEvents([update('2026-11-11T12:00:00Z', null)], dates)).toEqual([
            { debut: '2026-11-11', fin: '2026-11-13', libelle: 'Google · Core update (ranking) · ongoing' },
        ])
    })
    it('keeps the end day of a finished update', () => {
        expect(searchUpdateEvents([update('2026-11-10', '2026-11-12T08:00:00Z')], dates)).toEqual([
            { debut: '2026-11-10', fin: '2026-11-12', libelle: 'Google · Core update (ranking) · completed' },
        ])
    })
    it('preserves optional props and empty series', () => {
        expect(searchUpdateEvents(undefined, dates)).toEqual([])
        expect(searchUpdateEvents([update('2026-11-10', null)], [])).toEqual([])
    })
    it('cuts a period to the plotted days and drops one that is entirely outside', () => {
        const events = searchUpdateEvents([
            update('2026-11-01', '2026-11-11'), // starts before the first day
            update('2026-11-12', '2026-11-30'), // ends after the last day
            update('2026-10-01', '2026-10-20'), // before the plotted days
            update('2026-12-01', null), // after the plotted days
        ], dates)
        const periods = searchUpdatePeriods(events, dates)
        expect(periods).toHaveLength(2)
        expect(periods[0]).toMatchObject({ debut: 0, fin: 1 })
        expect(periods[1]).toMatchObject({ debut: 2, fin: 3 })
        expect(searchUpdatePeriods(events, [])).toEqual([])
    })
    it('interpolates a start or an end that falls between two plotted days', () => {
        const events = searchUpdateEvents([update('2026-11-11', '2026-11-12')], dates)
        expect(searchUpdatePeriods(events, ['2026-11-10', '2026-11-14'])).toEqual([
            { debut: 0.25, fin: 0.5, libelle: 'Google · Core update (ranking) · completed' },
        ])
    })
    it('passes the clipped period to GraphAire at the right position', () => {
        const points = ['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13'].map((date) => ({ date, value: 4 }))
        const wrapper = mount(KpiTrendCanvas, { props: {
            format: 'number',
            label: 'Clicks',
            series: [{ key: 'clicks', name: 'Search', currency: null, points }],
            searchUpdates: [update('2026-10-20', '2026-11-11'), update('2026-11-13', null)],
        } })
        expect(wrapper.findComponent({ name: 'GraphAire' }).props('periodes')).toEqual([
            { debut: 0, fin: 1, libelle: 'Google update' },
            { debut: 3, fin: 3, libelle: 'Google update' },
        ])
        wrapper.unmount()
    })
})
