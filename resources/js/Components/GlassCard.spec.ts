import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import GlassCard from '@/Components/GlassCard.vue'

describe('GlassCard', () => {
    it('renders a neutral div with the 1.0 card class and default padding', () => {
        const wrapper = mount(GlassCard, {
            slots: { default: '<p>Body content</p>' },
        })

        expect(wrapper.element.tagName).toBe('DIV')
        expect(wrapper.classes()).toContain('carte')
        expect(wrapper.classes()).toContain('p-6')
        expect(wrapper.text()).toContain('Body content')
        expect(wrapper.find('.rk-carte-entete').exists()).toBe(false)
    })

    it('renders the title with the 1.0 heading style and h2 level', () => {
        const wrapper = mount(GlassCard, {
            props: { title: 'Team Settings' },
            slots: { default: '<p>Settings</p>' },
        })

        const heading = wrapper.find('h2.rk-carte-titre')
        expect(heading.exists()).toBe(true)
        expect(heading.text()).toBe('Team Settings')
    })

    it('renders the actions slot inside the card header right container', () => {
        const wrapper = mount(GlassCard, {
            props: { title: 'Monitors' },
            slots: {
                actions: '<button type="button">Add</button>',
                default: '<p>List</p>',
            },
        })

        const right = wrapper.find('.rk-carte-droite')
        expect(right.exists()).toBe(true)
        expect(right.find('button').text()).toBe('Add')
    })

    it('maps a keyword notch to the corresponding encoche-* class', () => {
        const wrapper = mount(GlassCard, {
            props: { notch: 'ok' },
        })

        expect(wrapper.classes()).toContain('encoche')
        expect(wrapper.classes()).toContain('encoche-ok')
        expect((wrapper.element as HTMLElement).style.getPropertyValue('--encoche')).toBe('')
    })

    it('applies a custom colour notch via the --encoche CSS variable', () => {
        const wrapper = mount(GlassCard, {
            props: { notch: '#336699' },
        })

        expect(wrapper.classes()).toContain('encoche')
        expect(wrapper.classes().some((c) => c.startsWith('encoche-'))).toBe(false)
        expect((wrapper.element as HTMLElement).style.getPropertyValue('--encoche')).toBe('#336699')
    })

    it('maps the padding prop to the matching Tailwind padding class', () => {
        expect(mount(GlassCard, { props: { padding: 0 } }).classes()).toContain('p-0')
        expect(mount(GlassCard, { props: { padding: 4 } }).classes()).toContain('p-4')
        expect(mount(GlassCard, { props: { padding: 8 } }).classes()).toContain('p-8')
    })

    it('forwards fallthrough attributes such as class, role and aria-live', () => {
        const wrapper = mount(GlassCard, {
            attrs: { class: 'mb-4', role: 'status', 'aria-live': 'polite' },
        })

        expect(wrapper.classes()).toContain('carte')
        expect(wrapper.classes()).toContain('mb-4')
        expect(wrapper.attributes('role')).toBe('status')
        expect(wrapper.attributes('aria-live')).toBe('polite')
    })
})
