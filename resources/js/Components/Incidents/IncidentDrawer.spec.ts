import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h, nextTick } from 'vue'

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}))

import IncidentDrawer, { type IncidentRow } from '@/Components/Incidents/IncidentDrawer.vue'

const incident = (over: Partial<IncidentRow> = {}): IncidentRow => ({
    id: 5,
    monitor_id: 3,
    monitor_name: 'Example homepage',
    monitor_type: 'http',
    monitor_url: 'https://example.com/',
    functional_check_name: null,
    cause: 'http_error',
    cause_label: 'HTTP error',
    severity: 'critical',
    started_at: '2026-11-10T08:00:00Z',
    resolved_at: null,
    notes: null,
    response_body_excerpt: null,
    network_error_detail: null,
    ...over,
})

let wrapper: VueWrapper | null = null
let trigger: HTMLButtonElement

const mountDrawer = (data: IncidentRow | null, ouvert = false, duration = '5 min') => {
    const w: VueWrapper = mount(IncidentDrawer, {
        props: {
            incident: data,
            duration,
            ouvert,
            'onUpdate:ouvert': (value: boolean) => w.setProps({ ouvert: value }),
        },
        attachTo: document.body,
        // `route` is a Ziggy global property in the app; templates read it from the component context.
        global: { stubs: { Icone: true }, mocks: { route: (name: string, id: number) => `/${name}/${id}` } },
    })
    wrapper = w
    return w
}

const drawer = () => document.body.querySelector('dialog') as HTMLDialogElement
const link = (label: string) =>
    Array.from(drawer().querySelectorAll('a')).find((a) => a.textContent?.trim() === label) as HTMLAnchorElement

beforeEach(() => {
    trigger = document.createElement('button')
    trigger.textContent = 'Row'
    document.body.appendChild(trigger)
})

afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    trigger.remove()
})

describe('IncidentDrawer', () => {
    it('opens as a native dialog titled with the monitor', async () => {
        const w = mountDrawer(incident())
        expect(drawer().open).toBe(false)

        await w.setProps({ ouvert: true })

        expect(drawer().open).toBe(true)
        expect(drawer().querySelector('h2')?.textContent).toBe('Example homepage')
    })

    it('shows an active incident with its details', async () => {
        mountDrawer(incident(), true)
        await nextTick()
        const text = drawer().textContent ?? ''
        expect(text).toContain('Active')
        expect(text).toContain('HTTP error')
        expect(text).toContain('Critical')
        expect(text).toContain('HTTP')
        expect(text).toContain('https://example.com/')
        expect(text).toContain('Still down')
        expect(text).toContain('5 min')
        expect(drawer().querySelector('pre')).toBeNull()
    })

    it('shows a resolved incident with its end and the error detail', async () => {
        mountDrawer(
            incident({
                resolved_at: '2026-11-10T08:30:00Z',
                cause: 'functional',
                cause_label: 'Functional check',
                functional_check_name: 'Checkout',
                network_error_detail: { type: 'timeout', errno: 28, message: 'Operation timed out' },
                response_body_excerpt: '<html>Bad gateway</html>',
            }),
            true,
            '30 min',
        )
        await nextTick()
        const text = drawer().textContent ?? ''
        expect(text).toContain('Resolved')
        expect(text).not.toContain('Still down')
        expect(text).toContain('Checkout')
        expect(text).toContain('Operation timed out')
        expect(text).toContain('timeout')
        expect(drawer().querySelector('pre')?.textContent).toBe('<html>Bad gateway</html>')
    })

    it('links to the fix page and to the monitor', async () => {
        mountDrawer(incident(), true)
        await nextTick()
        expect(link('Fix with Claude').getAttribute('href')).toBe('/incidents.fix/5')
        expect(link('Open monitor').getAttribute('href')).toBe('/monitors.show/3')
    })

    it('closes on Escape', async () => {
        const w = mountDrawer(incident(), true)
        await nextTick()

        await w.find('dialog').trigger('keydown', { key: 'Escape' })
        await nextTick()

        expect(w.emitted('update:ouvert')?.at(-1)).toEqual([false])
        expect(drawer().open).toBe(false)
    })

    it('gives the focus back to the element that opened it', async () => {
        const w = mountDrawer(incident())
        trigger.focus()

        await w.setProps({ ouvert: true })
        const close = drawer().querySelector('button[aria-label="Close"]') as HTMLButtonElement
        close.focus()
        close.click()
        await nextTick()
        await nextTick()

        expect(drawer().open).toBe(false)
        expect(document.activeElement).toBe(trigger)
    })
})
