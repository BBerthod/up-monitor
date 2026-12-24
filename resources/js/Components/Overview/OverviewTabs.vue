<script setup lang="ts">
// The three views of the Overview, one route each: Today, Week and Trends. The tab bar is the
// theme's `Onglets` without a panel: the router shows the content, and the URL keeps the tab.
//
// `Onglets` activates a tab as the arrow keys move the focus. The next page mounts a new bar, so the
// focus would fall back to the document: a module flag, set when the change comes from the keyboard,
// lets the bar of the next page put the focus back on its active tab.
import { nextTick, onMounted, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { Onglets } from '../../../theme/src/vue'

const props = defineProps<{ current: OverviewTab }>()

const TABS: Array<{ id: OverviewTab; libelle: string; href: string }> = [
    { id: 'today', libelle: 'Today', href: '/dashboard' },
    { id: 'week', libelle: 'Week', href: '/week' },
    { id: 'trends', libelle: 'Trends', href: '/kpi-trends' },
]

const NAVIGATION_KEYS = ['ArrowLeft', 'ArrowRight', 'Home', 'End']

const root = ref<HTMLElement | null>(null)
let viaKeyboard = false

function onKeydown(event: KeyboardEvent): void {
    if (NAVIGATION_KEYS.includes(event.key)) viaKeyboard = true
}

function onSelect(id: string): void {
    const tab = TABS.find((t) => t.id === id)
    if (!tab || tab.id === props.current) return
    focusPending = viaKeyboard
    viaKeyboard = false
    router.visit(tab.href)
}

onMounted(() => {
    if (!focusPending) return
    focusPending = false
    void nextTick(() => root.value?.querySelector<HTMLElement>('[role="tab"][aria-selected="true"]')?.focus())
})
</script>

<script lang="ts">
export type OverviewTab = 'today' | 'week' | 'trends'

// Shared by every bar of the page: the one that sets it is gone when the next one mounts.
let focusPending = false
</script>

<template>
    <div ref="root" @keydown.capture="onKeydown" @click.capture="viaKeyboard = false">
        <Onglets
            :model-value="current"
            :onglets="TABS.map(({ id, libelle }) => ({ id, libelle }))"
            :panneau="false"
            libelle="Overview views"
            @update:model-value="onSelect"
        />
    </div>
</template>
