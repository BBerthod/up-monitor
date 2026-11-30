import { describe, expect, it } from 'vitest'
import { optionLigne } from '../../theme/src/graphiques/ligne'
import { searchUpdateEvents, searchUpdateStatus, type SearchUpdate } from './searchUpdates'

const dates = ['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13']
const update = (start: string, end: string | null): SearchUpdate => ({ name: 'Core update', kind: 'ranking', started_at: start, ended_at: end, source_url: null })
const option = (updates: SearchUpdate[] | undefined, categories = dates) => optionLigne({
    categories,
    series: [{ nom: 'Clicks', valeurs: categories.map(() => 1) }],
    evenements: searchUpdateEvents(updates, categories),
    libelleEvenements: 'Google updates',
}, { animer: false, formater: String }) as any

// Exercise Up's calendar-day adapter together with the DS geometry and tooltip.
describe('Google update events', () => {
    it('labels completed and ongoing updates in English', () => {
        expect(searchUpdateStatus(update('2026-11-10', null))).toBe('ongoing')
        expect(searchUpdateStatus(update('2026-11-10', '2026-11-12'))).toBe('completed')
    })
    it('extends an ongoing update to the right edge, normalizing timestamps to calendar days', () => {
        const chart = option([update('2026-11-11T12:00:00Z', null)])
        expect(chart.series[0].markLine.data).toMatchObject([{ xAxis: 1 }])
        expect(chart.series[0].markArea.data).toMatchObject([[{ xAxis: 1 }, { xAxis: 3 }]])
        expect(chart.legend.data).toContainEqual({ name: 'Google updates', icon: 'roundRect' })
        expect(chart.tooltip.formatter([{ dataIndex: 2 }])).toContain('Google · Core update (ranking) · ongoing')
    })
    it('excludes finished updates outside the plotted days and future updates', () => {
        const chart = option([update('2026-10-01', '2026-11-09'), update('2026-11-14', null)])
        expect(chart.series[0].markLine).toBeUndefined()
        expect(chart.series[0].markArea).toBeUndefined()
        expect(chart.legend).toBeUndefined()
    })
    it('clips an overlapping update without fabricating its start line', () => {
        const chart = option([update('2026-11-01', '2026-11-11')])
        expect(chart.series[0].markLine).toBeUndefined()
        expect(chart.series[0].markArea.data).toMatchObject([[{ xAxis: 0 }, { xAxis: 1 }]])
    })
    it('includes boundary days and draws an in-range finished update', () => {
        const chart = option([update('2026-11-10', '2026-11-12')])
        expect(chart.series[0].markLine.data).toMatchObject([{ xAxis: 0 }])
        expect(chart.series[0].markArea.data).toMatchObject([[{ xAxis: 0 }, { xAxis: 2 }]])
        expect(chart.tooltip.formatter([{ dataIndex: 2 }])).toContain('completed')
        expect(chart.tooltip.formatter([{ dataIndex: 3 }])).not.toContain('Core update')
    })
    it('preserves optional props and empty series', () => {
        expect(searchUpdateEvents(undefined, dates)).toEqual([])
        expect(searchUpdateEvents([update('2026-11-10', null)], [])).toEqual([])
        expect(option(undefined).series[0].markLine).toBeUndefined()
    })
})
