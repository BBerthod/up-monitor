import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { reactive } from 'vue'
import TwoFactorChallenge from '@/Pages/Auth/TwoFactorChallenge.vue'

const post = vi.fn()
let refuse = () => {}

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: { template: '<a><slot /></a>' },
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            post: (url: string, options: { onError: () => void }) => {
                post(url, form.code)
                refuse = options.onError
            },
            reset: () => Object.assign(form, data),
            clearErrors: () => {},
        }) as Record<string, unknown>
        return form
    },
}))

describe('TwoFactorChallenge', () => {
    beforeEach(() => {
        post.mockReset()
        vi.stubGlobal('route', (name: string) => name)
    })

    const mountPage = () => mount(TwoFactorChallenge, { global: { mocks: { route: (name: string) => name } } })

    it('sends the code as soon as the sixth digit is in', async () => {
        const boxes = mountPage().findAll<HTMLInputElement>('.rk-code-case')
        expect(boxes).toHaveLength(6)

        await boxes[0]!.setValue('123456')

        expect(post).toHaveBeenCalledExactlyOnceWith('two-factor.challenge.store', '123456')
    })

    it('empties the boxes and goes back to the first one after a refused code', async () => {
        const page = mount(TwoFactorChallenge, { attachTo: document.body, global: { mocks: { route: (name: string) => name } } })
        const boxes = page.findAll<HTMLInputElement>('.rk-code-case')
        await boxes[0]!.setValue('123456')

        await refuse()

        expect(boxes.map((box) => box.element.value).join('')).toBe('')
        expect(document.activeElement).toBe(boxes[0]!.element)
        page.unmount()
    })

    it('drops the digits already typed when switching to a recovery code', async () => {
        const page = mountPage()
        await page.findAll('.rk-code-case')[0]!.setValue('123')

        await page.findAll('button').find((button) => button.text() === 'Use a recovery code')!.trigger('click')
        const field = page.get<HTMLInputElement>('#recovery_code')
        expect(field.element.value).toBe('')
        await field.setValue('abcd-efgh-jkmn-pqrs')
        await page.get('form').trigger('submit')

        expect(post).toHaveBeenCalledExactlyOnceWith('two-factor.challenge.store', 'abcd-efgh-jkmn-pqrs')
    })
})
