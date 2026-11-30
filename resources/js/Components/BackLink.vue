<script setup lang="ts">
import { Icone } from '../../theme/src/vue'
import { Link } from '@inertiajs/vue3'

withDefaults(defineProps<{
    href: string
    label?: string
}>(), {
    label: 'Back',
})
</script>

<template>
    <Link :href="href" class="surface-pleine inline-flex w-fit items-center gap-2 px-3 py-1.5 text-sm text-[var(--doux)] hover:text-[var(--texte)] transition-colors max-sm:min-h-11">
        <Icone nom="chevron-gauche" taille="sm" />
        {{ label }}
    </Link>
</template>
