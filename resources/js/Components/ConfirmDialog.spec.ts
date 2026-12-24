import { afterEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'

let mounted: VueWrapper[] = []

function mountDialog(props: Record<string, unknown> = {}) {
    const wrapper = mount(ConfirmDialog, {
        props: {
            show: false,
            title: 'Delete Monitor',
            message: 'This action cannot be undone.',
            ...props,
        },
        attachTo: document.body,
    })
    mounted.push(wrapper)
    return wrapper
}

afterEach(() => {
    for (const w of mounted) w.unmount()
    mounted = []
    document.body.innerHTML = ''
})

describe('ConfirmDialog', () => {
    it('opens the native dialog with title and message when show becomes true', async () => {
        const wrapper = mountDialog({ show: false })
        const dialog = wrapper.find('dialog').element as HTMLDialogElement

        expect(dialog.open).toBe(false)

        await wrapper.setProps({ show: true })
        await nextTick()

        expect(dialog.open).toBe(true)
        expect(wrapper.find('h2.rk-modale-titre').text()).toBe('Delete Monitor')
        expect(wrapper.text()).toContain('This action cannot be undone.')
        expect(wrapper.find('button[aria-label="Close"]').exists()).toBe(true)
    })

    it('focuses the Cancel button on open when variant is danger', async () => {
        const wrapper = mountDialog({ show: false, variant: 'danger' })

        await wrapper.setProps({ show: true })
        await nextTick()
        await nextTick()

        const cancelBtn = wrapper.findAll('button').find((b) => b.text() === 'Cancel')!
        expect(document.activeElement).toBe(cancelBtn.element)
    })

    it('emits cancel and update:show(false) on Escape without double emission', async () => {
        const wrapper = mountDialog({ show: true })
        await nextTick()

        const dialog = wrapper.find('dialog')
        await dialog.trigger('keydown', { key: 'Escape' })
        // The parent applies v-model:show: closing the native dialog must not emit a second cancel.
        await wrapper.setProps({ show: false })
        await nextTick()
        expect((dialog.element as HTMLDialogElement).open).toBe(false)

        expect(wrapper.emitted('cancel')).toHaveLength(1)
        expect(wrapper.emitted('update:show')).toEqual([[false]])
        expect(wrapper.emitted('confirm')).toBeUndefined()
    })

    it('emits confirm once then update:show(false) without emitting cancel', async () => {
        const wrapper = mountDialog({ show: true, confirmLabel: 'Remove' })
        await nextTick()

        const confirmBtn = wrapper.findAll('button').find((b) => b.text() === 'Remove')!
        await confirmBtn.trigger('click')

        expect(wrapper.emitted('confirm')).toHaveLength(1)
        expect(wrapper.emitted('update:show')).toEqual([[false]])
        expect(wrapper.emitted('cancel')).toBeUndefined()

        // Closing the dialog after confirm must not emit cancel.
        await wrapper.setProps({ show: false })
        await nextTick()
        expect(wrapper.emitted('cancel')).toBeUndefined()
    })

    it('emits cancel once then update:show(false) on the Cancel button', async () => {
        const wrapper = mountDialog({ show: true })
        await nextTick()

        const cancelBtn = wrapper.findAll('button').find((b) => b.text() === 'Cancel')!
        await cancelBtn.trigger('click')

        expect(wrapper.emitted('cancel')).toHaveLength(1)
        expect(wrapper.emitted('update:show')).toEqual([[false]])
        expect(wrapper.emitted('confirm')).toBeUndefined()
    })

    it('uses the primary variant for the confirm button when variant is warning', async () => {
        const wrapper = mountDialog({ show: true, variant: 'warning', confirmLabel: 'Proceed' })
        await nextTick()

        const confirmBtn = wrapper.findAll('button').find((b) => b.text() === 'Proceed')!
        expect(confirmBtn.classes()).toContain('rk-bouton-primaire')
        expect(confirmBtn.classes()).not.toContain('rk-bouton-danger')
    })

    it('emits cancel once on Close button and on native cancel+close events', async () => {
        const wrapper = mountDialog({ show: true })
        await nextTick()

        await wrapper.find('button[aria-label="Close"]').trigger('click')
        expect(wrapper.emitted('cancel')).toHaveLength(1)
        expect(wrapper.emitted('update:show')).toEqual([[false]])

        // Reset and reopen to verify native cancel/close (e.g. Android back gesture).
        await wrapper.setProps({ show: false })
        await nextTick()
        await wrapper.setProps({ show: true })
        await nextTick()

        const dialog = wrapper.find('dialog')
        await dialog.trigger('cancel')
        ;(dialog.element as HTMLDialogElement).close()
        await nextTick()

        expect(wrapper.emitted('cancel')).toHaveLength(2)
        expect(wrapper.emitted('update:show')).toEqual([[false], [false]])
    })

    it('returns focus to the trigger button after closing', async () => {
        const trigger = document.createElement('button')
        trigger.textContent = 'Open dialog'
        document.body.appendChild(trigger)
        trigger.focus()
        expect(document.activeElement).toBe(trigger)

        const wrapper = mountDialog({ show: false })
        await wrapper.setProps({ show: true })
        await nextTick()
        await nextTick()

        expect(document.activeElement).not.toBe(trigger)

        await wrapper.setProps({ show: false })
        await nextTick()

        expect(document.activeElement).toBe(trigger)
    })
})
