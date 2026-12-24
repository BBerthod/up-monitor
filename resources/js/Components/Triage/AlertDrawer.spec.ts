import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h, nextTick } from 'vue'

const router = vi.hoisted(() => ({ post: vi.fn() }))

vi.mock('@inertiajs/vue3', () => ({
    router,
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}))

import AlertDrawer from '@/Components/Triage/AlertDrawer.vue'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

const item = (over: Partial<TriageItemData> = {}): TriageItemData => ({
    id: 11,
    severity: 'critical',
    type: 'health_drop',
    label: 'Health drop',
    domain: 'availability',
    title: 'Health is dropping',
    display_title: 'Health dropped on Example',
    site: { id: 4, name: 'Example' },
    detected_at: new Date(Date.now() - 3 * 3_600_000).toISOString(),
    impact_score: 72,
    fix_url: '/insights/11/fix',
    acknowledge_url: '/insights/11/acknowledge',
    vikunja_url: '/insights/11/vikunja',
    board_name: 'Tascinx',
    agent_url: '/insights/11/agent',
    ...over,
})

let wrapper: VueWrapper | null = null
let trigger: HTMLButtonElement

const mountDrawer = (data: TriageItemData | null, ouvert = false) => {
    const w: VueWrapper = mount(AlertDrawer, {
        props: {
            item: data,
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

const dialogs = () => Array.from(document.body.querySelectorAll('dialog')) as HTMLDialogElement[]
const drawer = () => dialogs()[0]
const buttonIn = (root: ParentNode, label: string) =>
    Array.from(root.querySelectorAll('button, a')).find((b) => b.textContent?.trim() === label) as HTMLElement

beforeEach(() => {
    router.post.mockReset()
    trigger = document.createElement('button')
    trigger.textContent = 'Open'
    document.body.appendChild(trigger)
})

afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    trigger.remove()
})

describe('AlertDrawer', () => {
    it('opens as a native dialog with the alert title and its details', async () => {
        const w = mountDrawer(item())
        expect(drawer().open).toBe(false)

        await w.setProps({ ouvert: true })

        expect(drawer().open).toBe(true)
        expect(drawer().querySelector('h2')?.textContent).toBe('Health dropped on Example')
        const text = drawer().textContent ?? ''
        expect(text).toContain('Critical')
        expect(text).toContain('3h ago')
        expect(text).toContain('Health drop')
        expect(text).toContain('Availability')
        expect(text).toContain('72')
        expect(drawer().querySelector('a[href="/sites.show/4"]')?.textContent).toBe('Example')
    })

    it('shows the server instead of a site link when the alert is about a server', async () => {
        mountDrawer(item({ site: null, server: { id: 9, name: 'web-1' } }), true)
        await nextTick()
        const labels = Array.from(drawer().querySelectorAll('dt')).map((d) => d.textContent)
        expect(labels).toContain('Server')
        expect(labels).not.toContain('Site')
        expect(drawer().textContent).toContain('web-1')
    })

    it('closes on Escape', async () => {
        const w = mountDrawer(item(), true)
        await nextTick()

        await w.find('dialog').trigger('keydown', { key: 'Escape' })
        await nextTick()

        expect(w.emitted('update:ouvert')?.at(-1)).toEqual([false])
        expect(drawer().open).toBe(false)
    })

    it('gives the focus back to the element that opened it', async () => {
        const w = mountDrawer(item())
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

    it('links Fix to the insight fix page', async () => {
        mountDrawer(item(), true)
        await nextTick()
        expect(buttonIn(drawer(), 'Fix').getAttribute('href')).toBe('/insights/11/fix')
    })

    it('acknowledges then closes', async () => {
        const w = mountDrawer(item(), true)
        await nextTick()

        buttonIn(drawer(), 'Acknowledge').click()

        expect(router.post.mock.calls[0][0]).toBe('/insights/11/acknowledge')
        router.post.mock.calls[0][2].onSuccess()
        await nextTick()
        expect(w.emitted('update:ouvert')?.at(-1)).toEqual([false])
    })

    it('stacks the Tascinx dialog on the drawer, and the focus returns to the Send button', async () => {
        mountDrawer(item(), true)
        await nextTick()
        expect(dialogs()).toHaveLength(1)

        const send = buttonIn(drawer(), 'Send to Tascinx') as HTMLButtonElement
        send.focus()
        send.click()
        await nextTick()
        await nextTick()

        expect(dialogs()).toHaveLength(2)
        const [, sendDialog] = dialogs()
        expect(sendDialog.open).toBe(true)
        expect(drawer().open).toBe(true)

        // Escape closes the top dialog only.
        sendDialog.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
        await nextTick()
        await nextTick()

        expect(sendDialog.open).toBe(false)
        expect(drawer().open).toBe(true)
        expect(send.isConnected).toBe(true)
        expect(document.activeElement).toBe(send)
    })

    it('hides the send action when neither the board nor the agents are available', async () => {
        mountDrawer(item({ vikunja_url: null, agent_url: null }), true)
        await nextTick()
        expect(buttonIn(drawer(), 'Send to Tascinx')).toBeUndefined()
    })

    it('renders an empty drawer without an item', async () => {
        mountDrawer(null, false)
        expect(drawer().querySelector('dl')).toBeNull()
    })
})
