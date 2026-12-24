import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import MetricGauge from '@/Components/MetricGauge.vue'

const gauge = (props: { label: string; percent: number; warning: number; critical: number; detail?: string }) => {
    const wrapper = mount(MetricGauge, { props })
    return {
        wrapper,
        value: wrapper.get('[data-testid="gauge-value"]'),
        fill: wrapper.get('[data-testid="gauge-fill"]').attributes('style'),
    }
}

describe('MetricGauge', () => {
    it('stays neutral below the warning threshold and names its value', () => {
        const { wrapper, value, fill } = gauge({ label: 'CPU', percent: 42, warning: 75, critical: 90 })

        expect(value.text()).toBe('42.0%')
        expect(value.classes()).toContain('text-[var(--texte)]')
        expect(fill).toContain('width: 42%')
        expect(fill).toContain('var(--doux)')
        expect(wrapper.attributes('role')).toBe('progressbar')
        expect(wrapper.attributes('aria-valuenow')).toBe('42')
        expect(wrapper.attributes('aria-valuemin')).toBe('0')
        expect(wrapper.attributes('aria-valuemax')).toBe('100')
        expect(wrapper.attributes('aria-label')).toBe('CPU: 42.0%')
        expect(wrapper.text().match(/42\.0%/g)).toHaveLength(1)
    })

    it('turns amber at the warning threshold and shows the detail', () => {
        const { wrapper, value, fill } = gauge({ label: 'RAM', percent: 82.5, warning: 80, critical: 95, detail: '13.2 of 16 GB' })

        expect(fill).toContain('var(--etat-avert)')
        expect(value.classes()).toContain('text-[var(--alerte)]')
        expect(wrapper.text()).toContain('13.2 of 16 GB')
    })

    it('turns red at the critical threshold', () => {
        const { value, fill } = gauge({ label: 'Disk', percent: 94.3, warning: 80, critical: 90 })

        expect(fill).toContain('var(--etat-erreur)')
        expect(value.classes()).toContain('text-[var(--danger)]')
    })

    it('keeps the real value above 100 in the text while the bar stops at its end', () => {
        const { wrapper, value, fill } = gauge({ label: 'CPU', percent: 125.4, warning: 75, critical: 90 })

        expect(value.text()).toBe('125.4%')
        expect(wrapper.attributes('aria-valuenow')).toBe('125')
        expect(fill).toContain('width: 100%')
    })
})
