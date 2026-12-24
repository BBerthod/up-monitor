import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import RunsTrendCanvas from './RunsTrendCanvas.vue'
import { keptRunCount, latestRunsThatFit, MIN_RUNS, RUN_WIDTH } from './runsTrendWindow'
import type { TrendPoint } from '@/Types/monitorReports'

const runs = (n: number, count = 12): TrendPoint[] =>
    Array.from({ length: n }, (_, i) => ({
        id: i + 1,
        run_at: new Date(Date.UTC(2026, 9, 1 + i, 8)).toISOString(),
        counts: { crit: count, high: count, warn: count, info: 0 },
    }))

describe('keptRunCount', () => {
    it('gives each run four slots of 24 px: three bars and a gap', () => {
        expect(RUN_WIDTH).toBe(96)
    })
    it('keeps every run when they fit', () => {
        expect(keptRunCount(6, 1100)).toBe(6)
        expect(keptRunCount(10, 1100)).toBe(10)
    })
    it('keeps the runs that fit and never more than there are', () => {
        // (1100 - 94) / 96 = 10.5
        expect(keptRunCount(40, 1100)).toBe(10)
        expect(keptRunCount(4, 5000)).toBe(4)
    })
    it('never drops below the minimum on a narrow screen', () => {
        expect(keptRunCount(40, 340)).toBe(MIN_RUNS)
        expect(keptRunCount(2, 340)).toBe(2)
    })
})

describe('latestRunsThatFit', () => {
    it('keeps the latest runs, in order', () => {
        const trend = runs(40)
        const kept = latestRunsThatFit(trend, 1100)
        expect(kept).toHaveLength(10)
        expect(kept.at(-1)).toBe(trend.at(-1))
        expect(kept[0]).toBe(trend[30])
    })
    it('draws all of 6 runs on a desktop and cuts 40, then cuts on a phone', () => {
        expect(latestRunsThatFit(runs(6), 1100)).toHaveLength(6)
        expect(latestRunsThatFit(runs(40), 1100)).toHaveLength(10)
        expect(latestRunsThatFit(runs(6), 340)).toHaveLength(MIN_RUNS)
        expect(latestRunsThatFit([], 1100)).toEqual([])
    })
    it('no longer depends on the length of the value labels', () => {
        const trend = runs(40, 12)
        trend[39]!.counts.crit = 12000
        expect(latestRunsThatFit(trend, 1100)).toHaveLength(10)
    })
})

describe('RunsTrendCanvas', () => {
    it('draws the series with the chart state tints', () => {
        const wrapper = mount(RunsTrendCanvas, { props: { trend: runs(3), label: 'Problems per run.' } })
        expect(wrapper.findComponent({ name: 'GraphBarres' }).props('series')).toEqual([
            { cle: 'crit', nom: 'Critical', couleur: 'var(--etat-erreur)' },
            { cle: 'high', nom: 'High', couleur: 'var(--etat-avert)' },
            { cle: 'warn', nom: 'Warnings', couleur: 'var(--up-serie-avert)' },
        ])
        wrapper.unmount()
    })
    it('says it shows the latest runs and keeps the figures of the others in the accessible summary', () => {
        // jsdom has no ResizeObserver: the width stays at the 360 px fallback.
        const wrapper = mount(RunsTrendCanvas, { props: { trend: runs(40), label: 'Problems per run.' } })
        const graph = wrapper.findComponent({ name: 'GraphBarres' })
        const shown = (graph.props('donnees') as unknown[]).length
        expect(shown).toBe(keptRunCount(40, 360))
        expect(shown).toBeLessThan(40)
        expect(wrapper.text()).toContain(`Latest ${shown} of 40 runs`)
        const label = graph.props('libelle') as string
        expect(label).toContain(`latest ${shown} runs`)
        expect(label).toMatch(/Oct 1, 2026[^;]*?: 12 critical, 12 high, 12 warnings/)
        wrapper.unmount()
    })
    it('shows no mention when every run fits', () => {
        const wrapper = mount(RunsTrendCanvas, { props: { trend: runs(2), label: 'Problems per run.' } })
        expect(wrapper.text()).not.toContain('Latest')
        expect(wrapper.findComponent({ name: 'GraphBarres' }).props('libelle')).toBe('Problems per run.')
        wrapper.unmount()
    })
})
