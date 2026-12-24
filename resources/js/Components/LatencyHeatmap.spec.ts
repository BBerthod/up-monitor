import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import LatencyHeatmap from '@/Components/LatencyHeatmap.vue'

const today = new Date()
const key = (offset: number): string => {
    const d = new Date(today)
    d.setDate(d.getDate() - offset)
    return d.toISOString().slice(0, 10)
}

describe('LatencyHeatmap', () => {
    it('draws the cells and the legend with the same fills, one step per latency level', () => {
        const data = { [key(0)]: 120, [key(1)]: 350, [key(2)]: 700, [key(3)]: 1500, [key(4)]: 3000 }
        const wrapper = mount(LatencyHeatmap, { props: { data, days: 30 } })

        const cellFills = wrapper.findAll('rect').map((rect) => rect.attributes('fill'))
        const legend = wrapper.findAll('.legend-swatch').map((swatch) => swatch.attributes('data-fill'))
        const levels = [...new Set(cellFills)]

        // The five latency levels and the "no data" fill are all in the legend, in the cells' own words.
        expect(legend).toHaveLength(6)
        for (const fill of levels) {
            expect(legend.includes(fill!), fill).toBe(true)
        }
        // Five distinct steps, in the sage, coral and error tints, with a light and a dark lightness each.
        expect(levels.filter((fill) => fill !== 'var(--piste)')).toHaveLength(5)
        expect(cellFills.filter((fill) => fill!.includes('--teinte-sauge'))).toHaveLength(2)
        expect(cellFills.filter((fill) => fill!.includes('--teinte-corail'))).toHaveLength(2)
        expect(cellFills.filter((fill) => fill!.includes('--etat-erreur'))).toHaveLength(1)
        expect(cellFills.every((fill) => fill === 'var(--piste)' || fill!.startsWith('light-dark('))).toBe(true)
        wrapper.unmount()
    })

    it('draws the SVG in screen pixels, so the labels keep their 12 px size', () => {
        const wrapper = mount(LatencyHeatmap, { props: { data: {}, days: 365 } })
        const svg = wrapper.find('svg')
        expect(svg.attributes('viewBox')).toBe(`0 0 ${svg.attributes('width')} ${svg.attributes('height')}`)
        expect(Number(svg.attributes('width'))).toBeLessThanOrEqual(800)
        wrapper.unmount()
    })

    it('anchors the last month name to the right edge when it overflows, and never draws two names over each other', () => {
        for (const days of [90, 180, 365]) {
            const wrapper = mount(LatencyHeatmap, { props: { data: {}, days } })
            const svgWidth = Number(wrapper.find('svg').attributes('width'))
            const names = wrapper.findAll('text').filter((text) => /^[A-Z][a-z]{2}$/.test(text.text()) && text.attributes('y') === '12')
            const spans = names.map((text) => {
                const x = Number(text.attributes('x'))
                const width = text.text().length * 7
                return text.attributes('text-anchor') === 'end' ? [x - width, x] : [x, x + width]
            })
            spans.forEach(([left, right], index) => {
                expect(right, `${days} d`).toBeLessThanOrEqual(svgWidth)
                if (index > 0) expect(left, `${days} d`).toBeGreaterThanOrEqual(spans[index - 1]![1]!)
            })
            wrapper.unmount()
        }
    })
})
