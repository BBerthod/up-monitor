<script setup lang="ts">
import { LienRadiank, type EntreeNav } from '../../../theme/src/vue'

// A list of menu links drawn like the design system's side menu (same classes),
// for the places the shell does not cover: the sidebar footer and the "More" drawer.
// `replie`: the sidebar is collapsed, the label stays the accessible name.
defineProps<{
    entries: EntreeNav[]
    replie?: boolean
}>()

defineEmits<{ navigate: [] }>()
</script>

<template>
    <ul class="rk-menu-liste">
        <li v-for="e in entries" :key="e.href">
            <LienRadiank
                :href="e.href"
                class="menu-lien rk-menu-lien max-lg:min-h-11"
                :title="replie ? e.libelle : undefined"
                @click="$emit('navigate')"
            >
                <component :is="e.icone" v-if="e.icone" class="rk-icone" aria-hidden="true" focusable="false" />
                <span class="rk-libelle">{{ e.libelle }}</span>
                <span v-if="(e.badge ?? 0) > 0" class="menu-compteur" :class="{ 'rk-critique': e.critique }">
                    <template v-if="e.libelleBadge">
                        <span aria-hidden="true">{{ e.badge }}</span><span class="rk-sr">{{ e.libelleBadge }}</span>
                    </template>
                    <template v-else>
                        {{ e.badge }}<span v-if="e.critique" class="rk-sr">, critical</span>
                    </template>
                </span>
            </LienRadiank>
        </li>
    </ul>
</template>
