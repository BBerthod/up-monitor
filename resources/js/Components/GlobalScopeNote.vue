<script setup lang="ts">
import { Icone } from '../../theme/src/vue'
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import type { SiteScope } from '@/Types/page'

const page = usePage()
const siteScope = computed((): SiteScope | null => (page.props as any).siteScope ?? null)
// Only show when a specific site is scoped — not on 'all' or 'unassigned'
const showNote = computed(() => siteScope.value?.mode === 'site')
</script>

<template>
    <div
        v-if="showNote"
        class="flex items-center gap-2 px-4 py-2 mb-6 rounded-lg border border-white/5 bg-zinc-800/30 text-xs text-[var(--doux)]"
        role="note"
        aria-label="This section is not filtered by the site scope"
    >
        <Icone nom="exclamation" taille="xs" class="shrink-0 text-zinc-600" />
        <span>This section is global — not affected by the site filter.</span>
    </div>
</template>
