import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ props: { title: String }, setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}))

import Night from '@/Pages/Night.vue'
import type { NightBoard, NightOutage } from '@/lib/nightView'

const NOW = new Date('2026-12-22T02:07:00Z')
const ago = (minutes: number) => new Date(NOW.getTime() - minutes * 60_000).toISOString()

const outage = (id: number, over: Partial<NightOutage> = {}): NightOutage => ({
    monitor_id: id, name: `monitor ${id}`, incident_id: id * 10, cause: 'Response timeout', severity: 'critical',
    since: ago(13), is_priority: false, alert: { id: id * 100, acknowledged_at: null, snoozed_until: null }, ...over,
})
const board = (outages: NightOutage[], over: Partial<NightBoard> = {}): NightBoard => ({
    monitors: { total: 10, up: 10 - outages.length, down: outages.length, pending: 0 },
    outages,
    alerts: { critical: 0, warnings: 0, items: [] },
    checks: { last_at: ago(0), stalled: false },
    generated_at: ago(0),
    ...over,
})

const answer = (body: NightBoard) => Promise.resolve(new Response(JSON.stringify(body), { status: 200 }))
let fetchMock: ReturnType<typeof vi.fn>
let wrapper: VueWrapper

const show = (b: NightBoard) => (wrapper = mount(Night, { props: { board: b } }))
const onIt = () => wrapper.findAll('button').find((b) => b.text().includes('on it'))
const pass = async (ms: number) => { await vi.advanceTimersByTimeAsync(ms); await flushPromises() }

beforeEach(() => {
    vi.useFakeTimers({ now: NOW })
    fetchMock = vi.fn()
    vi.stubGlobal('fetch', fetchMock)
})
afterEach(() => {
    wrapper.unmount()
    vi.useRealTimers()
    vi.unstubAllGlobals()
})

describe('Night', () => {
    it('names the first outage, links to its incident and lists the others with their age', () => {
        show(board([outage(1), outage(2, { since: ago(48) })]))
        expect(wrapper.get('h1').text()).toBe('2 down')
        expect(wrapper.get('h2').text()).toBe('monitor 1')
        expect(wrapper.text()).toContain('Response timeout, down for 13 min')
        expect(wrapper.find('a[href="/incidents?site=all&incident=10"]').text()).toBe('Open the incident')
        expect(wrapper.get('[data-testid=night-others]').text()).toContain('48 min')
        expect(wrapper.find('a[href="/dashboard"]').text()).toBe('Leave the night view')
    })

    it('has no "I’m on it" without an alert, and links to the monitor without an incident', () => {
        show(board([outage(1, { incident_id: null, since: null, cause: null, alert: null })]))
        expect(onIt()).toBeUndefined()
        expect(wrapper.find('a[href="/monitors/1"]').text()).toBe('Open the monitor')
        expect(wrapper.find('[data-testid=night-ack-note]').exists()).toBe(false)
    })

    it('says what the button does before the click, then that the outage goes on', async () => {
        show(board([outage(1)]))
        expect(wrapper.get('[data-testid=night-ack-note]').text()).toContain('closes this alert for the whole team')

        fetchMock.mockReturnValueOnce(answer(board([outage(1, { alert: { id: 100, acknowledged_at: ago(0), snoozed_until: null } })])))
        await onIt()!.trigger('click')
        await flushPromises()

        expect(fetchMock.mock.calls[0][0]).toBe('/insights/100/acknowledge')
        expect(fetchMock.mock.calls[0][1].method).toBe('POST')
        expect(wrapper.get('h1').text()).toBe('1 down')
        expect(onIt()).toBeUndefined()
        expect(wrapper.get('[data-testid=night-ack-note]').text()).toContain('The outage stays here until it ends')
    })

    it('says so when "I’m on it" fails, and keeps the button', async () => {
        show(board([outage(1)]))
        fetchMock.mockResolvedValueOnce(new Response('', { status: 500 }))
        await onIt()!.trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('That did not go through')
        expect(onIt()).toBeDefined()
    })

    it('follows the state while it stays open', async () => {
        show(board([outage(1)]))
        fetchMock.mockImplementation(() => answer(board([])))
        await pass(16_000)
        expect(wrapper.get('h1').text()).toBe('All clear')
        expect(wrapper.find('[data-testid=night-lost]').exists()).toBe(false)
    })

    it('never says all clear once the connection is lost, and recovers by itself', async () => {
        show(board([]))
        expect(wrapper.get('h1').text()).toBe('All clear')

        fetchMock.mockRejectedValue(new TypeError('network'))
        await pass(16_000)
        expect(wrapper.find('[data-testid=night-lost]').exists()).toBe(false)
        await pass(6_000)
        expect(wrapper.get('[data-testid=night-lost]').text()).toContain('Connection lost')
        expect(wrapper.get('h1').text()).toBe('No news')

        fetchMock.mockReset()
        fetchMock.mockImplementation(() => answer(board([])))
        await pass(6_000)
        expect(wrapper.find('[data-testid=night-lost]').exists()).toBe(false)
        expect(wrapper.get('h1').text()).toBe('All clear')
    })

    it('says at once that the browser is offline', async () => {
        show(board([]))
        window.dispatchEvent(new Event('offline'))
        await flushPromises()
        expect(wrapper.find('[data-testid=night-lost]').exists()).toBe(true)
    })

    it('asks to sign in again when the session has ended', async () => {
        show(board([]))
        fetchMock.mockResolvedValue(new Response('{}', { status: 401 }))
        await pass(16_000)
        expect(wrapper.get('[data-testid=night-lost]').text()).toContain('You are signed out')
    })

    it('names the other critical alerts instead of promising a quiet night', () => {
        show(board([outage(1)], { alerts: { critical: 4, warnings: 0, items: [{ id: 5, title: 'Disk full', detected_at: null }] } }))
        expect(wrapper.text()).toContain('4 other critical alerts are open')
        expect(wrapper.text()).not.toContain('until morning')
        expect(wrapper.text()).toContain('Disk full')
        expect(wrapper.find('a[href="/inbox?severity=critical"]').text()).toBe('Open the 4 alerts')
    })
})
