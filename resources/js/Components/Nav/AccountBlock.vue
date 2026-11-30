<script setup lang="ts">
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { BasculeTheme, Icone, LienRadiank, PhotoProfil } from '../../../theme/src/vue'
import { useAuth } from '@/Composables/useAuth'

// The sidebar's account block. The design system's BlocCompte shows the three
// lines all the time; on a short desktop viewport they start folded under the
// profile row here, so the navigation above keeps enough height to be usable.
// (The mobile "More" drawer scrolls as a whole and uses BlocCompte.)
defineProps<{
    collapsed?: boolean   // narrow sidebar: only the photo, which expands it
}>()

const emit = defineEmits<{ expand: [] }>()

const { user } = useAuth()

const open = ref(typeof window === 'undefined' || !window.matchMedia('(min-width: 1024px) and (max-height: 759px)').matches)

const accountHref = route('profile.edit')

const logout = () => router.post('/logout')
</script>

<template>
    <button
        v-if="collapsed"
        type="button"
        class="mx-auto flex h-11 w-11 items-center justify-center rounded-controle hover:bg-survol"
        aria-label="Expand sidebar to open the account menu"
        @click="emit('expand')"
    >
        <PhotoProfil en-ligne />
    </button>

    <div v-else class="bloc-compte">
        <button
            type="button"
            class="compte-declencheur"
            :aria-expanded="open"
            aria-controls="account-lines"
            @click="open = !open"
        >
            <PhotoProfil en-ligne :taille="28" />
            <span class="compte-identite">
                <span class="compte-nom truncate">{{ user?.name }}</span>
            </span>
            <Icone nom="chevron-bas" taille="sm" class="compte-chevron transition-transform" :class="open ? 'rotate-180' : ''" />
        </button>

        <div v-show="open" id="account-lines" class="flex flex-col gap-0.5">
            <BasculeTheme libelle="Dark mode" />
            <LienRadiank :href="accountHref" class="compte-ligne">
                <Icone nom="utilisateur" taille="sm" />
                <span>My account</span>
            </LienRadiank>
            <button type="button" class="compte-ligne compte-ligne-erreur cursor-pointer" @click="logout">
                <Icone nom="sortie" taille="sm" />
                <span>Log Out</span>
            </button>
        </div>
    </div>
</template>
