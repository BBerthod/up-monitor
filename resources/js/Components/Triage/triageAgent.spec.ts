import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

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

const mountItem = (data: TriageItemData) =>
    mount(TriageItem, { props: { item: data }, global: { stubs: { Icone: true, StateDot: true } } })

const button = (w: ReturnType<typeof mountItem>, label: string) =>
    w.findAll('button').find((b) => b.text() === label)

beforeEach(() => {
    router.post.mockReset()
})

describe('TriageItem agent actions', () => {
    it('shows no agent action while the feature is off', () => {
        const w = mountItem(item())
        expect(button(w, 'Envoyer à Claude')).toBeUndefined()
        expect(button(w, 'Envoyer à Codex')).toBeUndefined()
    })

    it('posts the chosen agent to the insight route', () => {
        const w = mountItem(item({ agent_url: '/insights/11/agent' }))

        button(w, 'Envoyer à Claude')!.trigger('click')
        button(w, 'Envoyer à Codex')!.trigger('click')

        expect(router.post).toHaveBeenCalledTimes(2)
        expect(router.post.mock.calls[0][0]).toBe('/insights/11/agent')
        expect(router.post.mock.calls[0][1]).toEqual({ agent: 'claude' })
        expect(router.post.mock.calls[0][2].preserveScroll).toBe(true)
        expect(router.post.mock.calls[1][1]).toEqual({ agent: 'codex' })
    })
})
