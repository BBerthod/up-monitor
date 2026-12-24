import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'

const router = vi.hoisted(() => ({ post: vi.fn() }))

vi.mock('@inertiajs/vue3', () => ({ router }))

import TriageItem, { type TriageItemData } from '@/Components/Triage/TriageItem.vue'

const item = (over: Partial<TriageItemData> = {}): TriageItemData => ({
    id: 11,
    severity: 'warning',
    type: 'content_decay',
    domain: 'seo_business',
    title: 'Traffic is falling',
    detected_at: '2026-11-10T08:00:00Z',
    agent_url: null,
    ...over,
})

let wrapper: VueWrapper | null = null

const mountItem = (data: TriageItemData, props: Record<string, unknown> = {}) => {
    wrapper = mount(TriageItem, {
        props: { item: data, ...props },
        attachTo: document.body,
        global: { stubs: { Icone: true, StateDot: true } },
    })
    return wrapper
}

const button = (w: ReturnType<typeof mountItem>, label: string) =>
    w.findAll('button').find((b) => b.text() === label)

const dialogButton = (label: string) =>
    Array.from(document.body.querySelectorAll('dialog button')).find((b) => b.textContent?.trim() === label) as HTMLButtonElement

beforeEach(() => {
    router.post.mockReset()
})

afterEach(() => {
    wrapper?.unmount()
    wrapper = null
})

describe('TriageItem send to the board', () => {
    it('shows no send action while the board and the agents are off', () => {
        const w = mountItem(item())
        expect(w.findAll('button').some((b) => b.text().startsWith('Send to'))).toBe(false)
        expect(document.body.querySelector('dialog')).toBeNull()
    })

    it('replaces the old board and agent buttons with one button', () => {
        const w = mountItem(item({ vikunja_url: '/insights/11/vikunja', board_name: 'Tascinx', agent_url: '/insights/11/agent' }))
        expect(button(w, 'Send to Tascinx')).toBeDefined()
        expect(button(w, 'Envoyer à Claude')).toBeUndefined()
        expect(button(w, 'Envoyer à Codex')).toBeUndefined()
    })

    it('opens the dialog, which posts the chosen agent to the insight route', async () => {
        const w = mountItem(item({ agent_url: '/insights/11/agent' }))
        expect(button(w, 'Send to Tascinx')).toBeDefined()

        await button(w, 'Send to Tascinx')!.trigger('click')
        await vi.dynamicImportSettled()
        await nextTick()
        expect((document.body.querySelector('dialog') as HTMLDialogElement).open).toBe(true)

        dialogButton('Create card').click()

        expect(router.post).toHaveBeenCalledTimes(1)
        expect(router.post.mock.calls[0][0]).toBe('/insights/11/agent')
        expect(router.post.mock.calls[0][1]).toEqual({ agent: 'claude' })
        expect(router.post.mock.calls[0][2].preserveScroll).toBe(true)
    })
})

describe('TriageItem headline', () => {
    it('stays plain text unless the page can open the detail', () => {
        const w = mountItem(item())
        expect(button(w, 'Traffic is falling')).toBeUndefined()
    })

    it('becomes a button that emits open with the item', async () => {
        const data = item()
        const w = mountItem(data, { openable: true })

        await button(w, 'Traffic is falling')!.trigger('click')

        expect(w.emitted('open')?.[0]).toEqual([data])
    })
})
