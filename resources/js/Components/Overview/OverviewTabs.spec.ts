import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'

const router = vi.hoisted(() => ({ visit: vi.fn() }))
vi.mock('@inertiajs/vue3', () => ({ router }))

import OverviewTabs from '@/Components/Overview/OverviewTabs.vue'

const wrappers: VueWrapper[] = []
const mountTabs = (current: 'today' | 'week' | 'trends') => {
    const wrapper = mount(OverviewTabs, { props: { current }, attachTo: document.body })
    wrappers.push(wrapper)
    return wrapper
}

afterEach(() => {
    wrappers.splice(0).forEach((w) => w.unmount())
    router.visit.mockReset()
})

describe('OverviewTabs', () => {
    it('renders a named tablist with the three tabs and marks the current one', () => {
        const wrapper = mountTabs('week')

        expect(wrapper.get('[role="tablist"]').attributes('aria-label')).toBe('Overview views')
        const tabs = wrapper.findAll('[role="tab"]')
        expect(tabs.map((t) => t.text())).toEqual(['Today', 'Week', 'Trends'])
        expect(tabs.map((t) => t.attributes('aria-selected'))).toEqual(['false', 'true', 'false'])
        expect(wrapper.find('[role="tabpanel"]').exists()).toBe(false)
    })

    it('visits the route of the next tab on ArrowRight', async () => {
        const wrapper = mountTabs('today')

        await wrapper.findAll('[role="tab"]')[0]!.trigger('keydown', { key: 'ArrowRight' })

        expect(router.visit).toHaveBeenCalledTimes(1)
        expect(router.visit).toHaveBeenCalledWith('/week')
    })

    it('visits the route of a tab on click, and nothing for the current tab', async () => {
        const wrapper = mountTabs('today')
        const tabs = wrapper.findAll('[role="tab"]')

        await tabs[0]!.trigger('click')
        expect(router.visit).not.toHaveBeenCalled()

        await tabs[2]!.trigger('click')
        expect(router.visit).toHaveBeenCalledWith('/kpi-trends')
    })

    it('puts the focus back on the active tab of the next page after a keyboard change', async () => {
        const first = mountTabs('today')
        await first.findAll('[role="tab"]')[0]!.trigger('keydown', { key: 'ArrowRight' })
        first.unmount()
        wrappers.splice(0)

        const second = mountTabs('week')
        await nextTick()
        await nextTick()

        expect(document.activeElement).toBe(second.get('[role="tab"][aria-selected="true"]').element)
    })

    it('does not take the focus after a click change', async () => {
        const first = mountTabs('today')
        await first.findAll('[role="tab"]')[2]!.trigger('click')
        first.unmount()
        wrappers.splice(0)

        const second = mountTabs('trends')
        await nextTick()
        await nextTick()

        expect(document.activeElement).not.toBe(second.get('[role="tab"][aria-selected="true"]').element)
    })
})
