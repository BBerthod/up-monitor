import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'

const router = vi.hoisted(() => ({ patch: vi.fn(), post: vi.fn() }))

vi.mock('@inertiajs/vue3', () => ({
    router,
    Link: { template: '<a><slot /></a>' },
}))

;(globalThis as any).route = (name: string, id?: number) => `/${name}/${id ?? ''}`

import RecommendationActions from '@/Components/Recommendations/RecommendationActions.vue'
import RecommendationRow from '@/Components/Recommendations/RecommendationRow.vue'
import SiteRecommendations from '@/Components/Sites/SiteRecommendations.vue'
import { KIND_LABELS, kindTone, statusTone, type Recommendation } from '@/Types/recommendations'

const rec = (over: Partial<Recommendation> = {}): Recommendation => ({
    id: 1,
    site_id: 3,
    site_alias: 'alpha',
    kind: 'problem',
    facet: null,
    title: 'Thin category pages',
    detail: null,
    evidence: null,
    impact: 'high',
    effort: 'low',
    status: 'open',
    status_changed_at: null,
    first_seen_on: '2026-11-02',
    last_seen_on: '2026-11-09',
    source_run_id: '2026-w46',
    vikunja_task_id: null,
    tascinx_item_id: null,
    card: null,
    kanban_url: null,
    ...over,
})

const stubs = { ConfirmDialog: true }

const mountActions = (r: Recommendation, kanbanEnabled = false, kanbanProvider: 'tascinx' | 'vikunja' | null = null, agentEnabled = false) =>
    mount(RecommendationActions, {
        props: { recommendation: r, kanbanEnabled, kanbanProvider, agentEnabled, reload: ['recommendations'] },
        global: { stubs },
    })

const button = (w: ReturnType<typeof mountActions>, label: string) =>
    w.findAll('button').find((b) => b.text() === label)

beforeEach(() => {
    router.patch.mockReset()
    router.post.mockReset()
})

describe('RecommendationActions', () => {
    it('keeps measuring recommendations active with Done and Dismiss', async () => {
        const w = mountActions(rec({ status: 'measuring' }))
        expect(button(w, 'Dismiss')).toBeDefined()
        expect(button(w, 'Reopen')).toBeUndefined()
        await button(w, 'Done')!.trigger('click')
        expect(router.patch.mock.calls[0][1]).toEqual({ status: 'done' })
        const row = mount(RecommendationRow, { props: { recommendation: rec({ status: 'measuring' }) } })
        const title = row.findAll('p').find((p) => p.text() === 'Thin category pages')!
        expect(title.classes()).toContain('text-text-primary')
        expect(row.text()).toContain('Measuring')
    })

    it('Done patches the recommendation with status done and reloads only its prop', () => {
        const w = mountActions(rec({ id: 7 }))
        button(w, 'Done')!.trigger('click')

        expect(router.patch).toHaveBeenCalledTimes(1)
        const [url, body, options] = router.patch.mock.calls[0]
        expect(url).toBe('/recommendations.update/7')
        expect(body).toEqual({ status: 'done' })
        expect(options.preserveScroll).toBe(true)
        expect(options.only).toEqual(['recommendations', 'flash'])
    })

    it('Dismiss opens the confirmation and does not patch by itself', async () => {
        const w = mountActions(rec())
        await button(w, 'Dismiss')!.trigger('click')

        expect(router.patch).not.toHaveBeenCalled()
        expect(w.findComponent({ name: 'ConfirmDialog' }).props('show')).toBe(true)

        w.findComponent({ name: 'ConfirmDialog' }).vm.$emit('confirm')
        expect(router.patch.mock.calls[0][1]).toEqual({ status: 'dismissed' })
    })

    it('a closed recommendation offers Reopen only', () => {
        const w = mountActions(rec({ status: 'dismissed' }))
        expect(button(w, 'Done')).toBeUndefined()
        expect(button(w, 'Dismiss')).toBeUndefined()

        button(w, 'Reopen')!.trigger('click')
        expect(router.patch.mock.calls[0][1]).toEqual({ status: 'open' })
    })

    it('has no Kanban button when the feature is off', () => {
        const w = mountActions(rec(), false)
        expect(button(w, 'Kanban card')).toBeUndefined()
        expect(w.text()).not.toContain('Card #')
    })

    it('posts to the Kanban route when it is on and no card exists', () => {
        const w = mountActions(rec({ id: 4 }), true)
        button(w, 'Kanban card')!.trigger('click')

        expect(router.post.mock.calls[0][0]).toBe('/recommendations.kanban/4')
    })

    it('names the button after the board: Tascinx card, else Kanban card', () => {
        const tascinx = mountActions(rec({ id: 5 }), true, 'tascinx')
        expect(button(tascinx, 'Tascinx card')).toBeDefined()
        expect(button(tascinx, 'Kanban card')).toBeUndefined()
        button(tascinx, 'Tascinx card')!.trigger('click')
        expect(router.post.mock.calls[0][0]).toBe('/recommendations.kanban/5')

        expect(button(mountActions(rec(), true, 'vikunja'), 'Kanban card')).toBeDefined()
    })

    it('shows the card number instead of the button once a card exists', () => {
        const w = mountActions(rec({ vikunja_task_id: 123, card: { provider: 'vikunja', id: 123, url: null } }), true, 'vikunja')
        expect(button(w, 'Kanban card')).toBeUndefined()
        expect(w.text()).toContain('Card #123')
        expect(w.find('a').exists()).toBe(false)
    })

    it('shows a Tascinx card, and links it when the url is known', () => {
        const id = '01990000-0000-7000-8000-0000000000a1'
        const plain = mountActions(rec({ tascinx_item_id: id, card: { provider: 'tascinx', id, url: null } }), true, 'tascinx')
        expect(button(plain, 'Tascinx card')).toBeUndefined()
        expect(plain.text()).toContain('Tascinx 01990000')
        expect(plain.text()).not.toContain(id)
        expect(plain.find('a').exists()).toBe(false)

        const linked = mountActions(
            rec({ tascinx_item_id: id, card: { provider: 'tascinx', id, url: 'https://tascinx.example.com/i/1' } }),
            true,
            'tascinx',
        )
        expect(linked.find('a').attributes('href')).toBe('https://tascinx.example.com/i/1')
        expect(linked.find('a').text()).toBe('Tascinx 01990000')
    })

    it('has no agent action while the feature is off', () => {
        const w = mountActions(rec(), true, 'tascinx', false)
        expect(button(w, 'Envoyer à Claude')).toBeUndefined()
        expect(button(w, 'Envoyer à Codex')).toBeUndefined()
    })

    it('posts the chosen agent to the agent route, reloading only its prop', () => {
        const w = mountActions(rec({ id: 8 }), false, null, true)

        button(w, 'Envoyer à Claude')!.trigger('click')
        button(w, 'Envoyer à Codex')!.trigger('click')

        expect(router.post).toHaveBeenCalledTimes(2)
        expect(router.post.mock.calls[0][0]).toBe('/recommendations.agent/8')
        expect(router.post.mock.calls[0][1]).toEqual({ agent: 'claude' })
        expect(router.post.mock.calls[0][2].only).toEqual(['recommendations', 'flash'])
        expect(router.post.mock.calls[1][1]).toEqual({ agent: 'codex' })
    })

    it('keeps an existing card visible when the board is off', () => {
        const w = mountActions(rec({ card: { provider: 'vikunja', id: 9, url: null } }), false)
        expect(w.text()).toContain('Card #9')
    })

    it('names the recommendation in the accessible labels', () => {
        const w = mountActions(rec())
        expect(button(w, 'Done')!.attributes('aria-label')).toBe('Mark as done: Thin category pages')
        expect(button(w, 'Dismiss')!.attributes('aria-label')).toBe('Dismiss: Thin category pages')
    })
})

describe('RecommendationRow pills', () => {
    const mountRow = (r: Recommendation) => mount(RecommendationRow, { props: { recommendation: r } })
    // The pill is the span that carries the word; its classes carry the tone.
    const pill = (w: ReturnType<typeof mountRow>, label: string) =>
        w.findAll('span').find((s) => s.classes().includes('rk-etiquette') && s.text() === label)!

    it('gives each kind its own tone, with a dot', () => {
        const classes = (['problem', 'action', 'opportunity'] as const).map((kind) => {
            const w = mountRow(rec({ kind, impact: null, effort: null }))
            const p = pill(w, KIND_LABELS[kind])
            expect(p.find('.rk-etiquette-point').attributes('aria-hidden')).toBe('true')
            expect(p.classes()).toContain(`rk-etiquette-${kindTone(kind)}`)
            return p.classes().join(' ')
        })
        expect(new Set(classes).size).toBe(3)
        expect(kindTone('problem')).toBe('alerte')
        expect(kindTone('action')).toBe('info')
        expect(kindTone('opportunity')).toBe('succes')
    })

    it('tells Done from Dismissed', () => {
        const done = pill(mountRow(rec({ status: 'done' })), 'Done')
        const dismissed = pill(mountRow(rec({ status: 'dismissed' })), 'Dismissed')
        expect(done.classes().join(' ')).not.toBe(dismissed.classes().join(' '))
        expect(statusTone('done')).not.toBe(statusTone('dismissed'))
    })
})

describe('SiteRecommendations', () => {
    const mountSection = (recommendations: Recommendation[]) =>
        mount(SiteRecommendations, { props: { recommendations }, global: { stubs } })

    it('shows the empty state and no list', () => {
        const w = mountSection([])
        expect(w.text()).toContain('No analysis yet. The weekly run fills this section.')
        expect(w.find('ul').exists()).toBe(false)
        expect(w.find('details').exists()).toBe(false)
    })

    it('groups open items by kind with their count, in fixed order', () => {
        const w = mountSection([
            rec({ id: 1, kind: 'opportunity', title: 'Add FAQ markup' }),
            rec({ id: 2, kind: 'problem', title: 'Slow pages' }),
            rec({ id: 3, kind: 'problem', title: 'Thin category pages' }),
        ])
        const headings = w.findAll('h3').map((h) => h.text())
        expect(headings).toEqual(['Problems (2)', 'Opportunities (1)'])
        expect(w.text()).toContain('3 open')
    })

    it('puts done and dismissed items in a collapsed block with Reopen', () => {
        const w = mountSection([
            rec({ id: 1, title: 'Open one' }),
            rec({ id: 2, status: 'done', title: 'Finished one' }),
            rec({ id: 3, status: 'dismissed', title: 'Dropped one' }),
        ])
        const closed = w.find('details')
        expect(closed.exists()).toBe(true)
        expect(closed.attributes('open')).toBeUndefined()
        expect(closed.find('summary').text()).toBe('2 closed')
        expect(closed.text()).toContain('Finished one')
        expect(closed.findAll('button').filter((b) => b.text() === 'Reopen')).toHaveLength(2)
        expect(w.text()).toContain('1 open')
    })

    it('omits the closed block when nothing is closed', () => {
        const w = mountSection([rec()])
        expect(w.find('details').exists()).toBe(false)
    })

    it('keeps the evidence behind Details only when there is some', () => {
        const w = mountSection([rec({ detail: 'Fix it', evidence: 'line 1\nline 2' })])
        expect(w.find('details summary').text()).toBe('Details')
        expect(w.text()).toContain('Evidence')

        const bare = mountSection([rec()])
        expect(bare.find('details').exists()).toBe(false)
    })
})
