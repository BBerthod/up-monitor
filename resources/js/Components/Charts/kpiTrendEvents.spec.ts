import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import KpiTrendCanvas from './KpiTrendCanvas.vue'
import { axisTicksCompact } from '@/Types/kpiHistory'
import type { Donnee, Periode, Repere } from '../../../theme/src/vue/graphiques'

const day = (n: number): string => `2026-11-${String(n).padStart(2, '0')}`
const dates = Array.from({ length: 30 }, (_, i) => day(i + 1))
// Oct 1 to Nov 30: more days than the chart plots, so they are sampled.
const longDates = [...Array.from({ length: 31 }, (_, i) => `2026-10-${String(i + 1).padStart(2, '0')}`), ...dates]

const milestone = (id: number, occurred_on: string, title: string, is_global = true) => ({ id, occurred_on, title, is_global }) as never

describe('KPI trend chart events', () => {
    it('places a Google period and grouped milestones on the chart, the period as a band and the milestones as markers', () => {
        const days = dates.slice(9, 12)
        const wrapper = mount(KpiTrendCanvas, { props: {
            format: 'number',
            label: 'Clicks',
            series: [{ key: 'clicks', name: 'Search', currency: null, points: days.map((date) => ({ date, value: 1234 })) }],
            searchUpdates: [{ name: 'Core', kind: 'ranking', started_at: days[0]!, ended_at: days[2]!, source_url: null }],
            milestones: Array.from({ length: 6 }, (_, i) => milestone(i, days[1]!, `Deploy ${i}`)),
        } })
        const graph = wrapper.findComponent({ name: 'GraphAire' })
        // Only Google has a duration: the milestones never become bands.
        expect(graph.props('periodes')).toEqual([{ debut: 0, fin: 2, libelle: 'Google update' }])
        const reperes = graph.props('reperes') as Repere[]
        expect(reperes).toHaveLength(1)
        expect(reperes[0]!.position).toBe(1)
        // The date only: TrendEventsLegend names the milestones under the charts.
        expect(reperes[0]!.libelle).toBe('Nov 11')
        wrapper.unmount()
    })

    it('places an event between two sampled days at its place in time', () => {
        const wrapper = mount(KpiTrendCanvas, { props: {
            format: 'number',
            label: 'Clicks',
            series: [{ key: 'clicks', name: 'Search', currency: null, points: longDates.map((date, i) => ({ date, value: i })) }],
            milestones: [milestone(1, day(15), 'Launch')],
        } })
        const graph = wrapper.findComponent({ name: 'GraphAire' })
        // The sampled days, read back from the axis labels as days since Oct 1 ("Nov 16" is day 46).
        const sampled = (graph.props('donnees') as Donnee[]).map((d) => Math.round((Date.parse(`${d.nom} 2026 UTC`) - Date.UTC(2026, 9, 1)) / 86_400_000) + 1)
        // Default useMeasuredWidth fallback is 800 px -> (800 - 70) / 24 = 30 sampled days out of 61.
        expect(sampled).toHaveLength(30)
        const launch = 31 + 15
        const after = sampled.findIndex((d) => d > launch)
        const before = after - 1
        expect(sampled[before]).toBeLessThan(launch)
        const expected = before + (launch - sampled[before]!) / (sampled[after]! - sampled[before]!)
        const [marker] = graph.props('reperes') as Repere[]
        expect(marker!.position).toBeCloseTo(expected, 10)
        expect(Number.isInteger(marker!.position)).toBe(false)
        wrapper.unmount()
    })

    it('ignores a milestone outside the plotted days and extends an ongoing update to the last day', () => {
        const wrapper = mount(KpiTrendCanvas, { props: {
            format: 'number',
            label: 'Clicks',
            series: [{ key: 'clicks', name: 'Search', currency: null, points: dates.slice(5, 10).map((date) => ({ date, value: 3 })) }],
            milestones: [milestone(1, day(2), 'Before'), milestone(2, day(20), 'After')],
            searchUpdates: [{ name: 'Core', kind: 'ranking', started_at: day(8), ended_at: null, source_url: null }],
        } })
        const graph = wrapper.findComponent({ name: 'GraphAire' })
        expect(graph.props('reperes')).toEqual([])
        expect(graph.props('periodes')).toEqual([{ debut: 2, fin: 4, libelle: 'Google update' }])
        wrapper.unmount()
    })

    it('gives the plot room under the annotation lines and draws at most 4 graduations', () => {
        for (const values of [[0, 100], [1010, 1290], [41, 4096], [178_355, 178_400]]) {
            const wrapper = mount(KpiTrendCanvas, { props: {
                format: 'number',
                label: 'Clicks',
                series: [{ key: 'clicks', name: 'Search', currency: null, points: values.map((value, i) => ({ date: dates[i]!, value })) }],
            } })
            expect(wrapper.findComponent({ name: 'GraphAire' }).props('hauteur')).toBe(198)
            const grid = wrapper.findAll('line[stroke-dasharray="2 4"]')
            expect(grid.length).toBeGreaterThanOrEqual(3)
            expect(grid.length).toBeLessThanOrEqual(4)
            wrapper.unmount()
        }
    })

    it('scales the value axis on the data and says so when a value is outside it', () => {
        const values = [1010, 1180, 1290, 1230]
        const wrapper = mount(KpiTrendCanvas, { props: {
            format: 'number',
            label: 'Clicks',
            series: [{ key: 'clicks', name: 'Search', currency: null, points: values.map((value, i) => ({ date: dates[i]!, value })) }],
        } })
        const graph = wrapper.findComponent({ name: 'GraphAire' })
        const ticks = axisTicksCompact(values)!
        expect(graph.props('minY')).toBe(ticks.min)
        expect(graph.props('maxY')).toBe(ticks.max)
        expect(graph.props('legende')).toBe(false)
        expect(ticks.min).toBeGreaterThan(0)
        const format = graph.props('formatValeur') as (v: number) => string
        expect(format(1200)).toBe('1.2K')
        expect(format(ticks.min)).not.toContain('off the axis')
        expect(format(ticks.max)).not.toContain('off the axis')
        expect(format(5000)).toBe('5K (off the axis)')
        expect(format(10)).toBe('10 (off the axis)')
        wrapper.unmount()
    })

    it('leaves a day missing from one series as null instead of carrying a value over', () => {
        const wrapper = mount(KpiTrendCanvas, { props: {
            format: 'number',
            label: 'Clicks',
            series: [
                { key: 'web', name: 'Web', currency: null, points: [{ date: dates[0]!, value: 10 }, { date: dates[1]!, value: 12 }, { date: dates[2]!, value: 14 }] },
                { key: 'news', name: 'News', currency: null, points: [{ date: dates[0]!, value: 3 }, { date: dates[2]!, value: 5 }] },
            ],
        } })
        const donnees = wrapper.findComponent({ name: 'GraphAire' }).props('donnees') as Donnee[]
        expect(donnees.map((d) => d.valeurs.web)).toEqual([10, 12, 14])
        expect(donnees.map((d) => d.valeurs.news)).toEqual([3, null, 5])
        wrapper.unmount()
    })
})
