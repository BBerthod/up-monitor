import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { router } from '@inertiajs/vue3'
import SiteSeoBrief from './SiteSeoBrief.vue'

const brief = {
    audience: 'Editorial teams',
    money_pages: [{ url: 'https://example.com/guide', note: 'Main guide' }],
    focus_topics: ['Rank tracking'],
    known_competitors: [{ domain: 'competitor.example', note: 'Reference' }],
    notes_markdown: '<script>plain text</script>',
    business_name: 'Café du Port',
    brand_terms: ['cafe du port', 'du port'],
    keyword_seeding: false,
}
const route = (name: string) => `/${name}`
vi.stubGlobal('route', route)
const render = (canUpdate = true) => mount(SiteSeoBrief, {
    props: { siteId: 1, brief, canUpdate }, global: { mocks: { route } },
})
const button = (wrapper: ReturnType<typeof render>, label: string) => wrapper.findAll('button').find(b => b.text() === label)!
afterEach(() => vi.restoreAllMocks())

describe('SEO brief editing', () => {
    it('starts with a readable summary and displays notes as plain text', () => {
        const wrapper = render()
        expect(wrapper.find('form').exists()).toBe(false)
        for (const text of ['Business name', 'Café du Port', 'Brand terms', 'cafe du port', 'Not added automatically.', 'Money pages', 'Main guide', 'Focus topics', 'Rank tracking', 'Known competitors', 'competitor.example', brief.notes_markdown]) {
            expect(wrapper.text()).toContain(text)
        }
        expect(wrapper.find('script').exists()).toBe(false)
    })

    it('discards edits and added rows when cancelled', async () => {
        const wrapper = render()
        await button(wrapper, 'Edit').trigger('click')
        await wrapper.find('textarea').setValue('Unsaved audience')
        await button(wrapper, 'Add focus topic').trigger('click')
        await button(wrapper, 'Cancel').trigger('click')
        expect(wrapper.text()).toContain('Editorial teams')
        expect(wrapper.text()).not.toContain('Unsaved audience')
        await button(wrapper, 'Edit').trigger('click')
        expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe('Editorial teams')
        expect(wrapper.findAll('input')).toHaveLength(9)
    })

    it('returns to the updated summary only after a successful save', async () => {
        let complete: () => void = () => {}
        vi.spyOn(router, 'put').mockImplementation((_url, data, options) => {
            expect(data?.audience).toBe('Updated audience')
            complete = () => { options?.onSuccess?.({} as any) }
        })
        const wrapper = render()
        await button(wrapper, 'Edit').trigger('click')
        await wrapper.find('textarea').setValue('Updated audience')
        await wrapper.find('form').trigger('submit')
        expect(wrapper.find('form').exists()).toBe(true)
        await wrapper.setProps({ brief: { ...brief, audience: 'Updated audience' } })
        complete()
        await wrapper.vm.$nextTick()
        expect(wrapper.find('form').exists()).toBe(false)
        expect(wrapper.text()).toContain('Updated audience')
        expect(wrapper.text()).toContain('SEO brief saved.')
    })

    it('renders the business name, brand terms and seeding switch in the editor', async () => {
        const wrapper = render()
        await button(wrapper, 'Edit').trigger('click')
        const values = wrapper.findAll('input[type="text"], input:not([type])').map(i => (i.element as HTMLInputElement).value)
        expect(values).toContain('Café du Port')
        expect(values).toContain('cafe du port')
        expect((wrapper.find('input[role="switch"]').element as HTMLInputElement).checked).toBe(false)
        expect(wrapper.text()).toContain('Add Search Console queries automatically')
    })

    it('sends the business name, brand terms and seeding switch', async () => {
        const put = vi.spyOn(router, 'put').mockImplementation(() => {})
        const wrapper = render()
        await button(wrapper, 'Edit').trigger('click')
        const name = wrapper.findAll('input').find(i => (i.element as HTMLInputElement).value === 'Café du Port')!
        await name.setValue('Café du Quai')
        await button(wrapper, 'Add brand term').trigger('click')
        const empty = wrapper.findAll('input').filter(i => (i.element as HTMLInputElement).value === '').at(-1)!
        await empty.setValue('quai')
        await wrapper.find('input[role="switch"]').setValue(true)
        await wrapper.find('form').trigger('submit')
        const data = put.mock.calls[0][1] as Record<string, unknown>
        expect(data.business_name).toBe('Café du Quai')
        expect(data.brand_terms).toEqual(['cafe du port', 'du port', 'quai'])
        expect(data.keyword_seeding).toBe(true)
    })

    it('treats a missing seeding flag as enabled', () => {
        const { keyword_seeding: _omit, ...legacy } = brief
        const wrapper = mount(SiteSeoBrief, { props: { siteId: 1, brief: legacy, canUpdate: true }, global: { mocks: { route } } })
        expect(wrapper.text()).toContain('Added automatically.')
    })

    it('keeps validation errors in the editor', async () => {
        vi.spyOn(router, 'put').mockImplementation((_url, _data, options) => {
            options?.onError?.({ 'money_pages.0.url': 'The money page URL must be a valid URL.' })
        })
        const wrapper = render()
        await button(wrapper, 'Edit').trigger('click')
        await wrapper.find('form').trigger('submit')
        expect(wrapper.find('form').exists()).toBe(true)
        expect(wrapper.text()).toContain('The money page URL must be a valid URL.')
        expect(wrapper.find('input[aria-invalid="true"]').exists()).toBe(true)
    })

    it('provides the summary without editing controls to read-only users', () => {
        const wrapper = render(false)
        expect(wrapper.find('button').exists()).toBe(false)
        expect(wrapper.text()).toContain('Main guide')
    })
})
