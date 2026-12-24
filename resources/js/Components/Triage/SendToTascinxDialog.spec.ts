import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'

const router = vi.hoisted(() => ({ post: vi.fn() }))

vi.mock('@inertiajs/vue3', () => ({ router }))

import SendToTascinxDialog from '@/Components/Triage/SendToTascinxDialog.vue'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

const item = (over: Partial<TriageItemData> = {}): TriageItemData => ({
    id: 11,
    severity: 'warning',
    type: 'content_decay',
    domain: 'seo_business',
    title: 'Traffic is falling',
    site: { id: 4, name: 'Example' },
    detected_at: '2026-11-10T08:00:00Z',
    vikunja_url: '/insights/11/vikunja',
    board_name: 'Tascinx',
    agent_url: '/insights/11/agent',
    ...over,
})

let wrapper: VueWrapper | null = null
let trigger: HTMLButtonElement

// Controlled `ouvert`, as a parent with v-model would drive it.
const mountDialog = (data: TriageItemData, ouvert = false) => {
    const w: VueWrapper = mount(SendToTascinxDialog, {
        props: {
            item: data,
            ouvert,
            'onUpdate:ouvert': (value: boolean) => w.setProps({ ouvert: value }),
        },
        attachTo: document.body,
        global: { stubs: { Icone: true } },
    })
    wrapper = w
    return w
}

const dialogEl = () => document.body.querySelector('dialog') as HTMLDialogElement
const button = (label: string) =>
    Array.from(dialogEl().querySelectorAll('button')).find((b) => b.textContent?.trim() === label) as HTMLButtonElement

beforeEach(() => {
    router.post.mockReset()
    trigger = document.createElement('button')
    trigger.textContent = 'Send'
    document.body.appendChild(trigger)
})

afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    trigger.remove()
})

describe('SendToTascinxDialog', () => {
    it('opens as a native modal dialog with the board in its title', async () => {
        const w = mountDialog(item())
        expect(dialogEl().open).toBe(false)

        await w.setProps({ ouvert: true })

        expect(dialogEl().open).toBe(true)
        expect(dialogEl().querySelector('h2')?.textContent).toBe('Send to Tascinx')
    })

    it('names another board in the title', async () => {
        mountDialog(item({ board_name: 'Vikunja' }), true)
        await nextTick()
        expect(dialogEl().querySelector('h2')?.textContent).toBe('Send to Vikunja')
    })

    it('previews what the server will write: subject, title, priority', async () => {
        mountDialog(item({ severity: 'critical' }), true)
        await nextTick()
        const values = Array.from(dialogEl().querySelectorAll('input')).map((i) => i.value)
        expect(values).toEqual(['[Example] Traffic is falling', 'Example'])

        const priority = dialogEl().querySelectorAll('select')[0] as HTMLSelectElement
        expect(priority.getAttribute('aria-readonly')).toBe('true')
        expect(Array.from(priority.querySelectorAll('option')).map((o) => o.textContent)).toEqual(['High'])
        expect(priority.value).toBe('High')
    })

    it('offers only the bots that exist', async () => {
        mountDialog(item({ agent_url: null }), true)
        await nextTick()
        const bot = dialogEl().querySelectorAll('select')[1] as HTMLSelectElement
        const labels = Array.from(bot.querySelectorAll('option')).map((o) => o.textContent)
        expect(labels).toEqual(['No bot, card only'])
    })

    it('closes on Escape', async () => {
        const w = mountDialog(item(), true)
        await nextTick()
        expect(dialogEl().open).toBe(true)

        await w.find('dialog').trigger('keydown', { key: 'Escape' })
        await nextTick()

        expect(w.emitted('update:ouvert')?.at(-1)).toEqual([false])
        expect(dialogEl().open).toBe(false)
    })

    it('gives the focus back to the element that had it when it opened', async () => {
        const w = mountDialog(item())
        trigger.focus()
        expect(document.activeElement).toBe(trigger)

        await w.setProps({ ouvert: true })
        // Something inside the dialog takes the focus, as the user would.
        button('Cancel').focus()
        expect(document.activeElement).not.toBe(trigger)

        button('Cancel').click()
        await nextTick()
        await nextTick()

        expect(dialogEl().open).toBe(false)
        expect(document.activeElement).toBe(trigger)
    })

    it('posts an empty body to the board route when no bot is chosen, then closes', async () => {
        const w = mountDialog(item(), true)
        await nextTick()

        button('Create card').click()

        expect(router.post).toHaveBeenCalledTimes(1)
        const [url, data, options] = router.post.mock.calls[0]
        expect(url).toBe('/insights/11/vikunja')
        expect(data).toEqual({})
        expect(options.preserveScroll).toBe(true)

        options.onSuccess()
        await nextTick()
        expect(w.emitted('update:ouvert')?.at(-1)).toEqual([false])
    })

    it('posts the chosen agent to the agent route', async () => {
        const w = mountDialog(item(), true)
        await nextTick()

        await w.findAll('select')[1].setValue('codex')
        button('Create card').click()

        expect(router.post).toHaveBeenCalledTimes(1)
        expect(router.post.mock.calls[0][0]).toBe('/insights/11/agent')
        expect(router.post.mock.calls[0][1]).toEqual({ agent: 'codex' })
    })

    it('defaults to the agent when the board route is absent', async () => {
        mountDialog(item({ vikunja_url: null, board_name: null }), true)
        await nextTick()

        button('Create card').click()

        expect(router.post.mock.calls[0][0]).toBe('/insights/11/agent')
        expect(router.post.mock.calls[0][1]).toEqual({ agent: 'claude' })
    })

    it('blocks a second send while the first is in flight', async () => {
        mountDialog(item(), true)
        await nextTick()

        button('Create card').click()
        await nextTick()
        button('Create card').click()

        expect(router.post).toHaveBeenCalledTimes(1)
        router.post.mock.calls[0][2].onFinish()
        await nextTick()
        button('Create card').click()
        expect(router.post).toHaveBeenCalledTimes(2)
    })
})
