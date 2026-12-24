<script setup lang="ts">
// Shell of the night view: no menu, always dark. It never touches the console theme preference.
import { onBeforeUnmount, onMounted } from 'vue'
import { Link } from '@inertiajs/vue3'
import { fournirLienRadiank } from '../../theme/src/vue'
import { applyTheme } from '@/Composables/useTheme'

fournirLienRadiank({ composant: Link, prop: 'href' })

// app.blade.php already set the theme on a full page load; this covers a visit from the console.
// The console's shared theme state re-applies its preference when the system scheme changes, so
// the page re-asserts its own on that same event (see StatusPageLayout).
const dark = () => applyTheme('dark')
let previous: 'dark' | 'light' = 'dark'
let media: MediaQueryList | null = null

onMounted(() => {
    previous = document.documentElement.dataset.theme === 'light' ? 'light' : 'dark'
    media = window.matchMedia('(prefers-color-scheme: light)')
    dark()
    media.addEventListener('change', dark)
})
onBeforeUnmount(() => {
    media?.removeEventListener('change', dark)
    applyTheme(previous)
})
</script>

<template>
    <div class="flex min-h-dvh flex-col overflow-x-clip bg-[var(--fond)] font-sans text-[var(--texte)] antialiased">
        <slot />
    </div>
</template>
