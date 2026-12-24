import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { useEcho } from './useEcho'
import { useRealtimeUpdates } from './useRealtimeUpdates'

const reload = vi.hoisted(() => vi.fn())
vi.mock('@inertiajs/vue3', () => ({
    router: { reload },
    usePage: () => ({ props: { auth: { team: { id: 7 } } } }),
}))

const channel = vi.hoisted(() => {
    const listeners = new Map<string, Set<(e: any) => void>>()
    return {
        listeners,
        listen(event: string, handler: (e: any) => void) {
            listeners.set(event, (listeners.get(event) ?? new Set()).add(handler))
        },
        stopListening(event: string, handler: (e: any) => void) {
            listeners.get(event)?.delete(handler)
        },
        emit(event: string, payload: unknown = {}) {
            listeners.get(event)?.forEach((handler) => handler(payload))
        },
        count: () => [...listeners.values()].reduce((n, set) => n + set.size, 0),
    }
})
const connections = vi.hoisted(() => vi.fn())
vi.mock('laravel-echo', () => ({
    default: class {
        constructor() { connections() }
        private() { return channel }
        disconnect() {}
    },
}))
vi.mock('pusher-js', () => ({ default: class {} }))

const mounted: Array<{ unmount: () => void }> = []
const render = (setup: () => void) => {
    const wrapper = mount(defineComponent({ setup() { setup(); return () => h('div') } }))
    mounted.push(wrapper)
    return wrapper
}
const page = (options: Parameters<typeof useRealtimeUpdates>[0]) => render(() => useRealtimeUpdates(options))

// Echo already there, as after an Inertia navigation.
const connected = () => { (window as any).Echo = { private: () => channel } }

let hidden = false
const setHidden = (value: boolean) => {
    hidden = value
    document.dispatchEvent(new Event('visibilitychange'))
}

const check = (id: number) => channel.emit('.monitor.checked', { monitor: { id } })

beforeEach(() => {
    vi.useFakeTimers()
    vi.stubEnv('VITE_REVERB_APP_KEY', 'test-key')
    vi.spyOn(document, 'hidden', 'get').mockImplementation(() => hidden)
})

afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    hidden = false
    ;(window as any).Echo = undefined
    channel.listeners.clear()
    reload.mockReset()
    connections.mockReset()
    vi.useRealTimers()
    vi.unstubAllEnvs()
    vi.restoreAllMocks()
})

describe('waiting for Echo', () => {
    it('subscribes when Echo is created after the page mounted', async () => {
        page({ onMonitorChecked: ['monitors'] })
        render(() => useEcho())
        expect(channel.count()).toBe(0)

        await vi.dynamicImportSettled()
        await vi.advanceTimersByTimeAsync(5000)
        await vi.dynamicImportSettled()

        check(1)
        await vi.advanceTimersByTimeAsync(500)
        expect(reload).toHaveBeenCalledWith({ only: ['monitors'] })
    })

    it('attaches nothing when the page is gone before Echo is ready', async () => {
        page({ onMonitorChecked: ['monitors'] }).unmount()
        render(() => useEcho())

        await vi.advanceTimersByTimeAsync(5000)
        await vi.dynamicImportSettled()

        expect((window as any).Echo).toBeDefined()
        expect(channel.count()).toBe(0)
    })

    it('opens no connection when the layout is gone before the load ends', async () => {
        render(() => useEcho()).unmount()

        await vi.advanceTimersByTimeAsync(5000)
        await vi.dynamicImportSettled()

        expect(connections).not.toHaveBeenCalled()
    })
})

describe('throttled reloads', () => {
    beforeEach(connected)

    it('bounds a continuous stream without starving the page', async () => {
        page({ onMonitorChecked: ['monitors'] })

        for (let i = 0; i < 100; i++) {
            check(1)
            await vi.advanceTimersByTimeAsync(300)
        }
        expect(reload).toHaveBeenCalledTimes(3)

        // The trailing pass shows the last events.
        await vi.advanceTimersByTimeAsync(10_000)
        expect(reload).toHaveBeenCalledTimes(4)
        await vi.advanceTimersByTimeAsync(60_000)
        expect(reload).toHaveBeenCalledTimes(4)
    })

    it('does not make an incident wait for the throttle', async () => {
        page({ onMonitorChecked: ['monitors'], onIncidentCreated: ['incidents'] })
        check(1)
        await vi.advanceTimersByTimeAsync(500)
        check(1)
        channel.emit('.incident.created')

        await vi.advanceTimersByTimeAsync(500)
        expect(reload).toHaveBeenCalledTimes(2)
        expect(reload).toHaveBeenLastCalledWith({ only: ['monitors', 'incidents'] })
    })

    it('asks for the union of the props in one reload', async () => {
        const onRefresh = vi.fn()
        page({ onMonitorChecked: ['site', 'cockpit'], onInsightChanged: ['cockpit', 'insights'], onRefresh })
        check(1)
        channel.emit('.insight.changed')

        await vi.advanceTimersByTimeAsync(500)
        expect(reload).toHaveBeenCalledExactlyOnceWith({ only: ['site', 'cockpit', 'insights'] })
        expect(onRefresh).toHaveBeenCalledOnce()
    })

    it('reloads nothing while hidden, then once on return', async () => {
        page({ onMonitorChecked: ['monitors'], onInsightChanged: ['insights'] })
        check(1)
        setHidden(true)
        channel.emit('.insight.changed')
        await vi.advanceTimersByTimeAsync(60_000)
        expect(reload).not.toHaveBeenCalled()

        setHidden(false)
        expect(reload).toHaveBeenCalledExactlyOnceWith({ only: ['monitors', 'insights'] })
        await vi.advanceTimersByTimeAsync(60_000)
        expect(reload).toHaveBeenCalledOnce()
    })

    it('filters monitor.checked on the current monitorIds', async () => {
        let ids: number[] = []
        page({ onMonitorChecked: ['cockpit'], monitorIds: () => ids })
        check(1)
        await vi.advanceTimersByTimeAsync(500)
        expect(reload).not.toHaveBeenCalled()

        ids = [1]
        check(2)
        await vi.advanceTimersByTimeAsync(500)
        expect(reload).not.toHaveBeenCalled()

        check(1)
        await vi.advanceTimersByTimeAsync(500)
        expect(reload).toHaveBeenCalledOnce()
    })

    it('detaches listeners, timer and visibility handler on unmount', async () => {
        const wrapper = page({ onMonitorChecked: ['monitors'] })
        const removed = vi.spyOn(document, 'removeEventListener')
        check(1)
        wrapper.unmount()

        await vi.advanceTimersByTimeAsync(60_000)
        expect(channel.count()).toBe(0)
        expect(vi.getTimerCount()).toBe(0)
        expect(removed).toHaveBeenCalledWith('visibilitychange', expect.any(Function))
        expect(reload).not.toHaveBeenCalled()
    })
})
