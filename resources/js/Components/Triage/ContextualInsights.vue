<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { Etiquette, Icone } from '../../../theme/src/vue'
import { computed, ref, onMounted } from 'vue'
import TriageItem from './TriageItem.vue'
import type { TriageItemData } from './TriageItem.vue'

// Re-export so consumers can import the type from here directly.
export type { TriageItemData }

const props = withDefaults(defineProps<{
    items: TriageItemData[]
    /** Header label */
    title?: string
    /** Key used to persist collapsed state in localStorage, unique per usage site. */
    storageKey?: string
}>(), {
    title: 'Open alerts',
    storageKey: 'ctx-insights.default',
})

const emit = defineEmits<{
    /** Emitted after an item is acknowledged/snoozed so the parent page can reload props. */
    changed: []
}>()

// ─── Visibility ──────────────────────────────────────────────────────────────
// Disappears entirely (v-if) when empty — no empty-state chrome.
const hasItems = computed(() => props.items.length > 0)

// ─── Collapsed state ─────────────────────────────────────────────────────────
const collapsed = ref(false)

onMounted(() => {
    try {
        const stored = localStorage.getItem(props.storageKey)
        if (stored !== null) collapsed.value = stored === '1'
    } catch { /* localStorage may be unavailable */ }
})

function toggle() {
    collapsed.value = !collapsed.value
    try {
        localStorage.setItem(props.storageKey, collapsed.value ? '1' : '0')
    } catch { /* noop */ }
}

// ─── Item cap (max 5 per spec) ───────────────────────────────────────────────
const visibleItems = computed(() => props.items.slice(0, 5))

// ─── Header pill severity ────────────────────────────────────────────────────
const criticalCount = computed(() => props.items.filter(i => i.severity === 'critical').length)
function onAcknowledged() {
    emit('changed')
}
</script>

<template>
    <div v-if="hasItems" class="carte overflow-hidden p-0">
        <!-- Collapsible header -->
        <button
            type="button"
            class="w-full flex items-center justify-between px-4 py-3 text-left hover:bg-white/[0.02] transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-trait/50"
            :class="collapsed ? '' : 'border-b border-[var(--bord)]'"
            :aria-expanded="!collapsed"
            @click="toggle"
        >
            <div class="flex items-center gap-2">
                <span class="text-base font-medium text-[var(--texte)]">{{ title }}</span>
                <Etiquette :ton="criticalCount > 0 ? 'danger' : 'neutre'">{{ items.length }}</Etiquette>
            </div>
            <!-- Chevron rotates when open -->
            <Icone nom="chevron-bas" taille="sm" class="text-[var(--doux)] transition-transform duration-200 shrink-0" :class="{ 'rotate-180': !collapsed }" />
        </button>

        <!-- Item list -->
        <div v-if="!collapsed" class="divide-y divide-[var(--bord)]">
            <TriageItem
                v-for="item in visibleItems"
                :key="item.id"
                :item="item"
                @acknowledged="onAcknowledged"
            />
            <!-- Overflow notice when list capped at 5 -->
            <Link v-if="items.length > 5" href="/inbox" class="flex min-h-11 items-center px-4 text-sm text-[var(--doux)] hover:text-[var(--texte)] hover:underline">{{ items.length - 5 }} more in the inbox</Link>
        </div>
    </div>
</template>
