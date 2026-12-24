import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

const page = vi.hoisted(() => ({
    props: {
        auth: { user: { name: 'Ada Lovelace', is_admin: false }, team: { name: 'Acme Team' } },
        triage: { counts: { total: 7, critical: 2 }, pages: {} },
    } as Record<string, any>,
}))

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    router: { post: vi.fn() },
    Link: { template: '<a><slot /></a>' },
}))

;(globalThis as any).route = (name: string) => `/${name}`

import AccountBlock from '@/Components/Nav/AccountBlock.vue'
import TriageItem from '@/Components/Triage/TriageItem.vue'
import { useInboxNotifications, useNavEntries } from '@/Components/Nav/navEntries'

describe('notification bell', () => {
    it('carries the Inbox counter, critical state and Inbox link', () => {
        const bell = useInboxNotifications()
        expect(bell.value).toEqual({ nombre: 7, critique: true, href: '/inbox.index' })
    })

    it('shows the same figure as the Inbox badge in the menu', () => {
        const { entries } = useNavEntries()
        const inbox = entries.value.find((e) => e.libelle === 'Inbox')
        expect(useInboxNotifications().value.nombre).toBe(inbox?.badge)
    })

    it('is not critical when nothing critical is open', () => {
        page.props.triage = { counts: { total: 3, critical: 0 }, pages: {} }
        expect(useInboxNotifications().value).toMatchObject({ nombre: 3, critique: false })
        page.props.triage = { counts: { total: 7, critical: 2 }, pages: {} }
    })
})

describe('account block', () => {
    it('does not show the team name', () => {
        const wrapper = mount(AccountBlock, {
            global: { stubs: { BasculeTheme: true, LienRadiank: true, PhotoProfil: true, Icone: true } },
        })
        expect(wrapper.text()).toContain('Ada Lovelace')
        expect(wrapper.text()).not.toContain('Acme Team')
    })
})

describe('triage row actions', () => {
    it('shows "Acknowledge" without hover: no zero-opacity class on its container', () => {
        const wrapper = mount(TriageItem, {
            props: {
                item: {
                    id: 1, severity: 'warning', type: 'x', domain: 'availability', title: 'Slow',
                    detected_at: new Date().toISOString(), acknowledge_url: '/ack/1',
                },
            },
        })
        const button = wrapper.findAll('button').find((b) => b.text() === 'Acknowledge')
        expect(button).toBeDefined()
        let node: Element | null = button!.element
        while (node && node !== wrapper.element.parentElement) {
            expect(node.getAttribute('class') ?? '').not.toMatch(/opacity-0|group-hover:opacity|focus-within:opacity/)
            node = node.parentElement
        }
    })
})
