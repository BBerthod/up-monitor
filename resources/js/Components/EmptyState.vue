<script setup lang="ts">
import { computed } from 'vue'
import { Icone, type NomIcone } from '../../theme/src/vue'

// Prop value -> catalogue icon.
const ICONES_VIDE: Record<'check' | 'server' | 'bell' | 'globe' | 'chart', NomIcone> = {
    check: 'coche',
    server: 'serveur',
    bell: 'cloche',
    globe: 'globe',
    chart: 'graphique',
}

const props = withDefaults(defineProps<{
    title: string
    description?: string
    icon?: 'check' | 'server' | 'bell' | 'globe' | 'chart'
    iconColor?: 'emerald' | 'red' | 'amber' | 'slate'
    // No frame: for an empty state that already sits inside a card. Otherwise it is a glass card.
    flat?: boolean
}>(), {
    iconColor: 'emerald',
})

const colorConfig = computed(() => {
    // "emerald" historically meant "all clear": an empty, healthy state stays
    // calm grey — colour is reserved for problems (amber, red).
    const colors: Record<string, { bg: string; text: string }> = {
        emerald: { bg: 'border-zinc-800', text: 'text-zinc-400' },
        red: { bg: 'border-red-500/30 bg-red-500/10', text: 'text-[var(--danger)]' },
        amber: { bg: 'border-amber-500/30 bg-amber-500/10', text: 'text-amber-400' },
        slate: { bg: 'border-zinc-800', text: 'text-zinc-400' },
    }
    return colors[props.iconColor] ?? colors.emerald
})
</script>

<template>
    <div class="flex flex-col items-center justify-center py-12 px-6 text-center" :class="flat ? '' : 'carte'">
        <div v-if="icon" class="p-2.5 mb-4 rounded-md border" :class="colorConfig.bg">
            <Icone :nom="ICONES_VIDE[icon]" taille="md" :class="colorConfig.text" />
        </div>

        <h4 class="text-zinc-100 font-medium">{{ title }}</h4>
        <p v-if="description" class="text-sm text-zinc-400 mt-1 max-w-sm">{{ description }}</p>

        <div v-if="$slots.action" class="mt-6">
            <slot name="action" />
        </div>
    </div>
</template>
