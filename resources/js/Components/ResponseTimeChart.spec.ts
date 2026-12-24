import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ResponseTimeChart from '@/Components/ResponseTimeChart.vue'
import type { Donnee, Periode, Serie } from '../../theme/src/vue/graphiques'

function makeChecks(count: number, downIndices: number[] = []) {
    const downSet = new Set(downIndices)
    const start = Date.UTC(2026, 10, 10, 10, 0, 0)
    return Array.from({ length: count }, (_, i) => ({
        id: i + 1,
        status: (downSet.has(i) ? 'down' : 'up') as 'up' | 'down',
        response_time_ms: 100 + i * 5,
        status_code: downSet.has(i) ? 500 : 200,
        checked_at: new Date(start + i * 60_000).toISOString(),
    }))
}

describe('ResponseTimeChart', () => {
    it('bounds plotted points to the measured width, uses var(--teinte-or), starts Y at 0, and formats ms', () => {
        const wrapper = mount(ResponseTimeChart, {
            props: {
                chartData: makeChecks(80),
                currentPeriod: '24h',
                monitorId: 1,
            },
        })

        const graph = wrapper.findComponent({ name: 'GraphAire' })
        expect(graph.exists()).toBe(true)

        const donnees = graph.props('donnees') as Donnee[]
        const series = graph.props('series') as Serie[]
        const formatValeur = graph.props('formatValeur') as (n: number) => string

        // Default useMeasuredWidth fallback is 800 px -> (800 - 70) / 24 = 30 points.
        expect(donnees.length).toBe(30)
        expect(new Set(donnees.map((d) => d.nom)).size).toBe(30)

        expect(series).toEqual([
            { cle: 'response_time', nom: 'Response time (avg)', couleur: 'var(--teinte-or)' },
            { cle: 'response_time_max', nom: 'Response time (max)', couleur: 'var(--teinte-corail)', aire: false, epaisseur: 1.5 },
        ])
        expect(graph.props('minY')).toBe(0)
        expect(formatValeur(142.4)).toBe('142 ms')
        expect(wrapper.text()).toContain('Avg: 298ms · Max: 495ms')

        wrapper.unmount()
    })

    it('adds a max series carrying the slowest check of each bucket, and labels the last bucket at its end', () => {
        const checks = makeChecks(120)
        checks[7]!.response_time_ms = 2700
        const wrapper = mount(ResponseTimeChart, {
            props: { chartData: checks, currentPeriod: '24h', monitorId: 1 },
        })
        const graph = wrapper.findComponent({ name: 'GraphAire' })
        const donnees = graph.props('donnees') as Donnee[]
        const series = graph.props('series') as Serie[]

        expect(series.map((serie) => serie.cle)).toEqual(['response_time', 'response_time_max'])
        expect(series[1]).toMatchObject({ aire: false, epaisseur: 1.5 })
        const peak = Math.max(...donnees.map((d) => d.valeurs.response_time_max!))
        expect(peak).toBe(2700)
        const spikeBucket = donnees.find((d) => d.valeurs.response_time_max === 2700)!
        expect(spikeBucket.valeurs.response_time!).toBeLessThan(1000)
        const lastCheck = new Date(checks.at(-1)!.checked_at)
        const hhmm = `${String(lastCheck.getHours()).padStart(2, '0')}:${String(lastCheck.getMinutes()).padStart(2, '0')}`
        expect(donnees.at(-1)!.nom).toBe(hhmm)
        expect(new Set(donnees.map((d) => d.nom)).size).toBe(donnees.length)
        expect(wrapper.findComponent({ name: 'GraphAire' }).props('legende')).toBe(true)

        wrapper.unmount()
    })

    it('formats milliseconds under one second and seconds with at most one decimal above', () => {
        const wrapper = mount(ResponseTimeChart, {
            props: { chartData: makeChecks(3), currentPeriod: '24h', monitorId: 1 },
        })
        const formatValeur = wrapper.findComponent({ name: 'GraphAire' }).props('formatValeur') as (n: number) => string

        expect(formatValeur(0)).toBe('0 ms')
        expect(formatValeur(2.46)).toBe('2.5 ms')
        expect(formatValeur(999)).toBe('999 ms')
        expect(formatValeur(1000)).toBe('1 s')
        expect(formatValeur(1500)).toBe('1.5 s')
        expect(formatValeur(1549)).toBe('1.5 s')
        expect(formatValeur(2000)).toBe('2 s')
        expect(formatValeur(12000)).toBe('12 s')
        expect(formatValeur(12340)).toBe('12.3 s')

        wrapper.unmount()
    })

    it('keeps raw points without bucketing under the threshold and groups consecutive down checks into periods', () => {
        const wrapper = mount(ResponseTimeChart, {
            props: {
                chartData: makeChecks(5, [1, 2, 4]),
                currentPeriod: '1h',
                monitorId: 1,
            },
        })

        const graph = wrapper.findComponent({ name: 'GraphAire' })
        const donnees = graph.props('donnees') as Donnee[]
        const series = graph.props('series') as Serie[]
        const periodes = graph.props('periodes') as Periode[]

        expect(donnees).toHaveLength(5)
        expect(series).toEqual([
            { cle: 'response_time', nom: 'Response time', couleur: 'var(--teinte-or)' },
        ])
        expect(graph.props('legende')).toBe(false)
        expect(periodes).toEqual([
            { debut: donnees[1]!.nom, fin: donnees[2]!.nom, libelle: 'Down' },
            { debut: donnees[4]!.nom, fin: donnees[4]!.nom, libelle: 'Down' },
        ])

        wrapper.unmount()
    })

    it('reads the peak, the minimum and the failures of points that each cover a slot of checks', () => {
        const slots = makeChecks(5, [1, 3]).map((check) => ({
            checked_at: check.checked_at,
            status: check.status,
            response_time_ms: 200,
            min_ms: 200,
            max_ms: 200,
        }))
        slots[2]!.min_ms = 40
        slots[2]!.max_ms = 2700
        const wrapper = mount(ResponseTimeChart, {
            props: { chartData: slots, currentPeriod: '7d', monitorId: 1 },
        })

        expect(wrapper.text()).toContain('Avg: 200ms · Max: 2700ms')
        const graph = wrapper.findComponent({ name: 'GraphAire' })
        const label = graph.props('libelle') as string
        expect(label).toContain('minimum 40 ms, maximum 2700 ms')
        expect(label).toContain('2 intervals with failed checks')
        expect((graph.props('series') as Serie[])[0]!.nom).toBe('Response time (avg)')

        wrapper.unmount()
    })

    it('counts failed checks when every point is a single check', () => {
        const wrapper = mount(ResponseTimeChart, {
            props: { chartData: makeChecks(5, [1, 3]), currentPeriod: '1h', monitorId: 1 },
        })

        expect(wrapper.findComponent({ name: 'GraphAire' }).props('libelle')).toContain('2 failed checks')

        wrapper.unmount()
    })

    it('emits periodChange from SegmentedControl and shows empty state without data', async () => {
        const wrapper = mount(ResponseTimeChart, {
            props: {
                chartData: [],
                currentPeriod: '24h',
                monitorId: 1,
            },
        })

        expect(wrapper.findComponent({ name: 'GraphAire' }).exists()).toBe(false)
        expect(wrapper.text()).toContain('No data available for this period')

        const seg = wrapper.findComponent({ name: 'SegmentedControl' })
        seg.vm.$emit('update:modelValue', '7d')
        expect(wrapper.emitted('periodChange')).toEqual([['7d']])

        wrapper.unmount()
    })
})
