import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@inertiajs/vue3', () => ({ Link: { props: ['href'], template: '<a :href="href"><slot /></a>' }, router: {}, usePage: () => ({ props: {} }) }))

import BrokeTogether from './BrokeTogether.vue'
import type { Together, TogetherRow } from '@/lib/brokeTogether'

const row = (over: Partial<TogetherRow>): TogetherRow => ({
    key: over.label ?? 'k', label: 'x', detail: null, href: '/x', linked: true, spans: [], marks: [], ...over,
})
const lane = (key: Together['lanes'][number]['key'], rows: TogetherRow[], loose: TogetherRow[] = []) => ({ key, rows, more: 0, loose, loose_more: 0 })

const together = (over: Partial<Together> = {}): Together => ({
    from: '2026-01-10T00:00:00Z', to: '2026-01-10T06:00:00Z', hours: 6,
    facts: ['shop went down 23 minutes after its container shop-db crashed.'], linked: true, note: null,
    lanes: [
        lane('sites', [row({ label: 'shop', detail: 'HTTP error', spans: [{ from: '2026-01-10T05:00:00Z', to: null }] })]),
        lane('containers', [], [row({ label: 'mail', detail: 'crashed', linked: false, marks: [{ at: '2026-01-10T04:59:00Z', label: 'crashed' }] })]),
        lane('deploys', []),
        lane('servers', []),
    ],
    ...over,
})

const button = (wrapper: ReturnType<typeof mount>, text: string) => wrapper.findAll('button').find((b) => b.text().includes(text))

describe('BrokeTogether', () => {
    it('says the fact and only draws what is linked', () => {
        const wrapper = mount(BrokeTogether, { props: { together: together() } })

        expect(wrapper.text()).toContain('shop went down 23 minutes after')
        expect(wrapper.findAll('h3').map((h) => h.text())).toEqual(['Outages'])
        expect(wrapper.text()).toContain('HTTP error, since')
        expect(wrapper.text()).not.toContain('mail')
    })

    it('opens the rest of the period on demand, and says it is not linked', async () => {
        const wrapper = mount(BrokeTogether, { props: { together: together() } })
        const other = button(wrapper, 'of the same period')!
        expect(other.text()).toBe('Show 1 other event of the same period')

        await other.trigger('click')

        expect(wrapper.text()).toContain('mail')
        expect(wrapper.text()).toContain('no known link to an outage')
        expect(wrapper.text()).toContain('Hollow: same period')
        expect(button(wrapper, 'Show only what is linked')!.attributes('aria-expanded')).toBe('true')
    })

    it('has nothing to open when nothing else happened', () => {
        const lanes = together().lanes.map((l) => ({ ...l, loose: [] }))
        expect(button(mount(BrokeTogether, { props: { together: together({ lanes }) } }), 'of the same period')).toBeUndefined()
    })

    it('keeps the sentence and folds the timeline on a phone only, with its state announced', async () => {
        const wrapper = mount(BrokeTogether, { props: { together: together({ note: 'No related event on record before mail went down.' }) } })
        const toggle = button(wrapper, 'Show the timeline')!
        const timeline = wrapper.get(`#${toggle.attributes('aria-controls')}`)
        expect(toggle.classes()).toContain('md:hidden')
        expect(toggle.attributes('aria-expanded')).toBe('false')
        expect(timeline.classes()).toContain('max-md:hidden')
        expect(timeline.text()).not.toContain('went down')

        await toggle.trigger('click')

        expect(toggle.text()).toBe('Hide the timeline')
        expect(toggle.attributes('aria-expanded')).toBe('true')
        expect(timeline.classes()).not.toContain('max-md:hidden')
    })
})
