import { onBeforeUnmount, ref, watchEffect } from 'vue'
import type { NomIcone } from '../../theme/src/vue'

// Title, section and icon of the current page, published by PageHeader
// (or usePageTitle) so the shell's headers, which live in the layout, can show them.
const title = ref<string | null>(null)
const section = ref<string | null>(null)
const icon = ref<NomIcone | null>(null)

export function usePageMeta() {
    return { title, section, icon }
}

/** For pages that write their own heading (resource names): feeds the shell's headers. */
export function usePageTitle(getTitle: () => string) {
    watchEffect(() => {
        title.value = getTitle()
    })
    onBeforeUnmount(() => {
        title.value = null
    })
}
