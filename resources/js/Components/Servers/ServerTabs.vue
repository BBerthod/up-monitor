<script setup lang="ts">
import { Link } from '@inertiajs/vue3'

const props = defineProps<{
    serverId: number
    current: 'overview' | 'containers' | 'mosaic'
}>()

const tabs = [
    {
        key: 'overview' as const,
        label: 'Overview',
        href: () => route('servers.show', props.serverId),
    },
    {
        key: 'containers' as const,
        label: 'Containers',
        href: () => route('servers.containers', props.serverId),
    },
    {
        key: 'mosaic' as const,
        label: 'Mosaic',
        href: () => route('servers.containers', { server: props.serverId, view: 'mosaic' }),
    },
]
</script>

<template>
    <div
        role="tablist"
        aria-label="Server sections"
        class="flex min-w-0 gap-1 overflow-x-auto surface-pleine px-1.5"
    >
        <Link
            v-for="tab in tabs"
            :key="tab.key"
            :href="tab.href()"
            role="tab"
            :aria-selected="current === tab.key"
            :aria-current="current === tab.key ? 'page' : undefined"
            class="shrink-0 px-3.5 py-2.5 text-sm transition-colors focus-visible:-outline-offset-2"
            :class="current === tab.key
                ? 'border-b-2 border-accent font-medium text-texte'
                : 'border-b-2 border-transparent text-doux hover:text-texte'"
        >
            {{ tab.label }}
        </Link>
    </div>
</template>
