import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'

const deleteMock = vi.hoisted(() => vi.fn())
const transformPayload = vi.hoisted(() => ({ current: null as (() => Record<string, unknown>) | null }))

vi.mock('@inertiajs/vue3', () => ({
    useForm: () => ({
        processing: false,
        transform(fn: () => Record<string, unknown>) {
            transformPayload.current = fn
            return {
                delete: (url: string, options?: Record<string, unknown>) => {
                    deleteMock(url, fn(), options)
                },
            }
        },
    }),
}))

;(globalThis as any).route = (name: string, id?: number) => (id !== undefined ? `/${name}/${id}` : `/${name}`)

import PurgeDialog from '@/Components/PurgeDialog.vue'

let mounted: VueWrapper[] = []

function mountPurge(props: Record<string, unknown> = {}) {
    const wrapper = mount(PurgeDialog, {
        props: {
            show: false,
            monitorId: 42,
            monitorName: 'Main API',
            target: 'checks',
            ...props,
        },
        attachTo: document.body,
    })
    mounted.push(wrapper)
    return wrapper
}

beforeEach(() => {
    deleteMock.mockReset()
    transformPayload.current = null
})

afterEach(() => {
    for (const w of mounted) w.unmount()
    mounted = []
    document.body.innerHTML = ''
})

describe('PurgeDialog', () => {
    it('opens the native dialog with the title and target context when show becomes true', async () => {
        const wrapper = mountPurge({ show: false })
        const dialog = wrapper.find('dialog').element as HTMLDialogElement

        expect(dialog.open).toBe(false)

        await wrapper.setProps({ show: true })
        await nextTick()

        expect(dialog.open).toBe(true)
        expect(wrapper.find('h2.rk-modale-titre').text()).toBe('Purge Check history')
        expect(wrapper.find('.rk-modale-surtitre').text()).toBe('Main API')
        expect(wrapper.find('.rk-alerte').text()).toContain('permanent and cannot be undone')
    })

    it('emits update:show(false) on Escape', async () => {
        const wrapper = mountPurge({ show: true })
        await nextTick()

        await wrapper.find('dialog').trigger('keydown', { key: 'Escape' })

        expect(wrapper.emitted('update:show')).toEqual([[false]])
    })

    it('returns focus to the trigger button after closing', async () => {
        const trigger = document.createElement('button')
        trigger.textContent = 'Purge checks'
        document.body.appendChild(trigger)
        trigger.focus()
        expect(document.activeElement).toBe(trigger)

        const wrapper = mountPurge({ show: false })
        await wrapper.setProps({ show: true })
        await nextTick()

        // Move focus inside the dialog as a user would before closing.
        const firstRadio = wrapper.find('input[type="radio"]').element as HTMLInputElement
        firstRadio.focus()
        expect(document.activeElement).toBe(firstRadio)

        await wrapper.setProps({ show: false })
        await nextTick()

        expect(document.activeElement).toBe(trigger)
    })

    it('submits DELETE to monitors.purge with target and selected period', async () => {
        const wrapper = mountPurge({ show: true, monitorId: 42, target: 'incidents' })
        await nextTick()

        const radio30d = wrapper.find('input[type="radio"][value="30d"]')
        await radio30d.setValue(true)

        const purgeBtn = wrapper.findAll('button').find((b) => b.text() === 'Purge data')!
        await purgeBtn.trigger('click')

        expect(deleteMock).toHaveBeenCalledTimes(1)
        const [url, payload, options] = deleteMock.mock.calls[0]
        expect(url).toBe('/monitors.purge/42')
        expect(payload).toEqual({ target: 'incidents', period: '30d' })
        expect(options.preserveScroll).toBe(true)
    })

    it('submits DELETE to settings.purge when monitorId is null', async () => {
        const wrapper = mountPurge({ show: true, monitorId: null, monitorName: undefined, target: 'lighthouse' })
        await nextTick()

        expect(wrapper.find('.rk-modale-surtitre').text()).toBe('All monitors')

        const purgeBtn = wrapper.findAll('button').find((b) => b.text() === 'Purge data')!
        await purgeBtn.trigger('click')

        expect(deleteMock).toHaveBeenCalledTimes(1)
        const [url, payload] = deleteMock.mock.calls[0]
        expect(url).toBe('/settings.purge')
        expect(payload).toEqual({ target: 'lighthouse', period: '90d' })
    })
})
