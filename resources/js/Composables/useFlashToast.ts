import { computed, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import { useToasts, type EtatToast } from '../../theme/src/vue'

interface FlashData {
    success?: string
    error?: string
    warning?: string
    message?: string
    link?: string
    linkText?: string
}

export function useFlashToast() {
    const { ajouter } = useToasts()
    const page = usePage()

    const flash = computed(() => page.props.flash as FlashData)

    const showToast = (
        etat: EtatToast,
        titre: string,
        message: string,
        link?: string,
        linkText?: string
    ) => {
        const action = link && linkText
            ? { libelle: linkText, surClic: () => router.visit(link) }
            : undefined

        ajouter({
            etat,
            titre,
            message,
            duree: action ? 6000 : 4000,
            action,
        })
    }

    watch(
        flash,
        (newFlash) => {
            if (!newFlash) return

            if (newFlash.success) {
                showToast('succes', 'Success', newFlash.success, newFlash.link, newFlash.linkText)
            }

            if (newFlash.error) {
                showToast('erreur', 'Error', newFlash.error, newFlash.link, newFlash.linkText)
            }

            if (newFlash.warning) {
                showToast('alerte', 'Warning', newFlash.warning, newFlash.link, newFlash.linkText)
            }

            if (newFlash.message) {
                showToast('info', 'Info', newFlash.message, newFlash.link, newFlash.linkText)
            }
        },
        { deep: true, immediate: true }
    )
}
