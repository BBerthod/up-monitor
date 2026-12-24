import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import Sparkline from '@/Components/Sparkline.vue'
import { Sparkline as DsSparkline } from '../../theme/src/vue/graphiques'

describe('Sparkline', () => {
    it('passes the points and default gold series to the design system Sparkline, left readable', () => {
        const wrapper = mount(Sparkline, {
            props: { points: [10, 45, 80], label: 'CPU' },
        })

        const label = wrapper.find('span')
        expect(label.text()).toBe('CPU')
        expect(label.classes()).toContain('text-text-muted')

        expect(wrapper.find('[inert]').exists()).toBe(false)
        expect(wrapper.find('[aria-hidden="true"] svg[role="img"]').exists()).toBe(false)

        const ds = wrapper.findComponent(DsSparkline)
        expect(ds.exists()).toBe(true)
        expect(ds.props('series')).toEqual([
            { cle: 'v', nom: 'CPU', couleur: 'var(--teinte-or)' },
        ])
        expect(ds.props('donnees')).toEqual([
            { nom: '1', valeurs: { v: 10 } },
            { nom: '2', valeurs: { v: 45 } },
            { nom: '3', valeurs: { v: 80 } },
        ])
    })

    it('forwards the bounds of the value axis', () => {
        const wrapper = mount(Sparkline, {
            props: { points: [20, 60], minY: 0, maxY: 100 },
        })

        const ds = wrapper.findComponent(DsSparkline)
        expect(ds.props('minY')).toBe(0)
        expect(ds.props('maxY')).toBe(100)
    })

    it('names the series, formats the summary and forwards the accessible name', () => {
        const formatValue = (n: number) => `${n} %`
        const wrapper = mount(Sparkline, {
            props: { points: [20, 60], name: 'CPU', formatValue, ariaLabel: 'CPU over 24 hours' },
        })

        const ds = wrapper.findComponent(DsSparkline)
        expect(ds.props('series')).toEqual([{ cle: 'v', nom: 'CPU', couleur: 'var(--teinte-or)' }])
        expect(ds.props('formatValeur')).toBe(formatValue)
        expect(ds.props('libelle')).toBe('CPU over 24 hours')
    })

    it('forwards a custom color token to the series', () => {
        const wrapper = mount(Sparkline, {
            props: { points: [20, 60], color: 'var(--teinte-ciel)' },
        })

        const ds = wrapper.findComponent(DsSparkline)
        expect(ds.props('series')).toEqual([
            { cle: 'v', nom: 'Value', couleur: 'var(--teinte-ciel)' },
        ])
    })

    it('renders a dashed flat line instead of the design system empty state when points are empty', () => {
        const wrapper = mount(Sparkline, {
            props: { points: [] },
        })

        expect(wrapper.findComponent(DsSparkline).exists()).toBe(false)
        const line = wrapper.find('svg line')
        expect(line.exists()).toBe(true)
        expect(line.attributes('stroke')).toBe('var(--bord)')
        expect(line.attributes('stroke-dasharray')).toBe('3 3')
        expect(wrapper.text()).not.toContain('Aucune donnée')
    })

    it('keeps a missing value as null so the line breaks there', () => {
        const wrapper = mount(Sparkline, {
            props: { points: [20, null, 60] },
        })

        const ds = wrapper.findComponent(DsSparkline)
        expect(ds.props('donnees').map((d: { valeurs: { v: number | null } }) => d.valeurs.v)).toEqual([20, null, 60])
    })

    it('renders the dashed flat line when every value is missing', () => {
        const wrapper = mount(Sparkline, {
            props: { points: [null, null] },
        })

        expect(wrapper.findComponent(DsSparkline).exists()).toBe(false)
        expect(wrapper.find('svg line').exists()).toBe(true)
    })
})
