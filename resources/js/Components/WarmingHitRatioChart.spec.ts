import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import WarmingHitRatioChart from '@/Components/WarmingHitRatioChart.vue'
import type { Donnee, Serie } from '../../theme/src/vue/graphiques'

function makeRuns(count: number) {
    const start = Date.UTC(2026, 10, 1, 8, 0, 0)
    return Array.from({ length: count }, (_, i) => ({
        date: new Date(start + i * 12 * 3_600_000).toISOString(),
        hit_ratio: Math.min(100, 60 + i),
        avg_ms: 120 + i * 2,
    }))
}

describe('WarmingHitRatioChart', () => {
    it('passes 0-100 Y bounds, sage color, percentage formatter, and buckets large datasets', () => {
        const wrapper = mount(WarmingHitRatioChart, {
            props: {
                chartData: makeRuns(60),
            },
        })

        const graph = wrapper.findComponent({ name: 'GraphAire' })
        expect(graph.exists()).toBe(true)

        const donnees = graph.props('donnees') as Donnee[]
        const series = graph.props('series') as Serie[]
        const formatValeur = graph.props('formatValeur') as (n: number) => string

        // Default useMeasuredWidth fallback is 800 px -> (800 - 70) / 24 = 30 points.
        expect(donnees).toHaveLength(30)
        expect(new Set(donnees.map((d) => d.nom)).size).toBe(30)
        expect(donnees.every((d) => !d.nom.includes('('))).toBe(true)
        expect(series).toEqual([
            { cle: 'hit_ratio', nom: 'Hit ratio (avg)', couleur: 'var(--teinte-sauge)' },
        ])
        expect(graph.props('minY')).toBe(0)
        expect(graph.props('maxY')).toBe(100)
        expect(graph.props('legende')).toBe(false)
        expect(formatValeur(75)).toBe('75%')
        expect(formatValeur(84.25)).toBe('84.3%')
        expect(graph.props('libelle')).toContain('60 runs')

        wrapper.unmount()
    })

    it('keeps every point without bucketing when below the width threshold', () => {
        const wrapper = mount(WarmingHitRatioChart, {
            props: {
                chartData: makeRuns(4),
            },
        })

        const graph = wrapper.findComponent({ name: 'GraphAire' })
        const donnees = graph.props('donnees') as Donnee[]
        const series = graph.props('series') as Serie[]

        expect(donnees).toHaveLength(4)
        expect(series).toEqual([
            { cle: 'hit_ratio', nom: 'Hit ratio', couleur: 'var(--teinte-sauge)' },
        ])

        wrapper.unmount()
    })

    it('renders the empty state without mounting GraphAire when chartData is empty', () => {
        const wrapper = mount(WarmingHitRatioChart, {
            props: {
                chartData: [],
            },
        })

        expect(wrapper.findComponent({ name: 'GraphAire' }).exists()).toBe(false)
        expect(wrapper.text()).toContain('No warming data yet')

        wrapper.unmount()
    })
})
