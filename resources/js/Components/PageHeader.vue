<script setup lang="ts">
import { computed, onBeforeUnmount, watchEffect } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { ActionsPage, type NomIcone } from '../../theme/src/vue'
import { navContextFor } from '@/Components/Nav/navMap'
import { usePageMeta } from '@/Composables/usePageMeta'

// Publishes the page's title, section and icon to the shell header (CoqueRadiank,
// which owns the page's <h1>), and places the page actions: from 1024px in the
// header's action area, below that beside the subtitle. The subtitle is shown
// in full at the top of the content, at every width (the header's centred search leaves
// it no room, and some pages put information there, like the Digest period), on a solid
// surface so the background pattern does not run under it. Pages keep writing it as their first element.
//
// `icon` and `section` default to the navigation entry matching the URL.
// `description` is the historical name of `subtitle`.
const props = defineProps<{
    title: string
    description?: string
    subtitle?: string
    icon?: NomIcone
    section?: string
}>()

const page = usePage()
const context = computed(() => navContextFor(page.url))

const iconName = computed(() => props.icon ?? context.value?.icon ?? 'grille')
const sectionName = computed(() => props.section ?? context.value?.section)
const subtitleText = computed(() => props.subtitle ?? props.description)

const meta = usePageMeta()
watchEffect(() => {
    meta.title.value = props.title
    meta.section.value = sectionName.value ?? null
    meta.icon.value = iconName.value
})
onBeforeUnmount(() => {
    meta.title.value = null
    meta.section.value = null
    meta.icon.value = null
})
</script>

<template>
    <div v-if="subtitleText || $slots.actions" class="flex flex-wrap items-center gap-2 empty:hidden">
        <p v-if="subtitleText" class="surface-pleine w-fit max-w-full px-3 py-1 text-[length:var(--taille-s)] text-[var(--doux)]">{{ subtitleText }}</p>
        <ActionsPage v-if="$slots.actions"><slot name="actions" /></ActionsPage>
    </div>
</template>
