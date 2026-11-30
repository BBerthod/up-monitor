<script setup lang="ts">
import { Icone } from '../../../theme/src/vue'
import { computed, ref, onMounted } from 'vue'
import TriageItem from './TriageItem.vue'
import type { TriageItemData } from './TriageItem.vue'

// Re-export so consumers can import the type from here directly.
export type { TriageItemData }

const props = withDefaults(defineProps<{
    items: TriageItemData[]
    /** Header label, e.g. "Copilot — wexample.fr" */
    title?: string
    /** Key used to persist collapsed state in localStorage, unique per usage site. */
    storageKey?: string
}>(), {
    title: 'Copilot',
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
const headerPillClass = computed(() =>
    criticalCount.value > 0
        ? 'bg-red-500/15 text-[var(--danger)] border-red-500/20'
        : 'bg-amber-500/15 text-amber-400 border-amber-500/20',
)

function onAcknowledged() {
    emit('changed')
}
</script>

<template>
    <div v-if="hasItems" class="carte overflow-hidden p-0">
        <!-- Collapsible header -->
        <button
            type="button"
            class="w-full flex items-center justify-between px-4 py-3 border-b border-white/5 text-left hover:bg-white/[0.02] transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-accent-trait/50"
            :aria-expanded="!collapsed"
            @click="toggle"
        >
            <div class="flex items-center gap-2">
                <!-- Minimal robot icon -->
                <Icone nom="robot" taille="sm" class="text-zinc-400 shrink-0" />
                <span class="text-sm font-semibold text-white">{{ title }}</span>
                <!-- Severity count pill -->
                <span
                    class="inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 rounded text-xs font-bold border"
                    :class="headerPillClass"
                >{{ items.length }}</span>
                <span class="text-xs text-[var(--doux)] font-light hidden sm:inline">
                    insight{{ items.length === 1 ? '' : 's' }}
                </span>
            </div>
            <!-- Chevron rotates when open -->
            <Icone nom="chevron-bas" taille="sm" class="text-[var(--doux)] transition-transform duration-200 shrink-0" :class="{ 'rotate-180': !collapsed }" />
        </button>

        <!-- Item list -->
        <div v-if="!collapsed" class="divide-y divide-white/[0.03]">
            <TriageItem
                v-for="item in visibleItems"
                :key="item.id"
                :item="item"
                @acknowledged="onAcknowledged"
            />
            <!-- Overflow notice when list capped at 5 -->
            <div v-if="items.length > 5" class="px-4 py-2 flex items-center gap-1.5 text-xs text-zinc-600">
                <span aria-hidden="true">&#8230;</span>
                <span>{{ items.length - 5 }} more in inbox</span>
            </div>
        </div>
    </div>
</template>
