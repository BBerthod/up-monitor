import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { useAfterFirstPaint } from './useAfterFirstPaint'

const page = { setup: () => ({ painted: useAfterFirstPaint() }), template: '<p>{{ painted }}</p>' }
const disconnect = vi.fn()
let report: (entry: string) => void

const setPainted = (painted: boolean) =>
    vi.spyOn(performance, 'getEntriesByName').mockReturnValue(painted ? [{} as PerformanceEntry] : [])

beforeEach(() => {
    disconnect.mockClear()
    vi.useFakeTimers()
    vi.stubGlobal('PerformanceObserver', class {
        constructor(callback: (list: unknown) => void) {
            report = (entry) => callback({ getEntriesByName: (name: string) => (name === entry ? [{}] : []) })
        }

        observe() {}

        disconnect = disconnect
    })
})

afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
})

describe('useAfterFirstPaint', () => {
    it('waits for the paint that shows content', async () => {
        setPainted(false)
        const wrapper = mount(page)

        report('first-paint')
        await nextTick()
        expect(wrapper.text()).toBe('false')

        report('first-contentful-paint')
        await nextTick()
        expect(wrapper.text()).toBe('true')
        expect(disconnect).toHaveBeenCalled()
    })

    it('does not wait on a page opened from another one', () => {
        setPainted(true)
        expect(mount(page).text()).toBe('true')
        expect(vi.getTimerCount()).toBe(0)
    })

    it('stops waiting after a second when no paint is reported', async () => {
        setPainted(false)
        const wrapper = mount(page)
        vi.advanceTimersByTime(999)
        await nextTick()
        expect(wrapper.text()).toBe('false')

        vi.advanceTimersByTime(1)
        await nextTick()
        expect(wrapper.text()).toBe('true')
    })

    it('forgets the wait when the page is left', () => {
        setPainted(false)
        mount(page).unmount()
        expect(disconnect).toHaveBeenCalled()
        expect(vi.getTimerCount()).toBe(0)
    })
})
