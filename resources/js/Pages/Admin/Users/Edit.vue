<script setup lang="ts">
import { computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, ChampMotDePasse, ChampTexte, Etiquette, ListeDeroulante } from '../../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import PageHeader from '@/Components/PageHeader.vue'
import { useAuth } from '@/Composables/useAuth'

interface User {
    id: number
    name: string
    email: string
    role: 'super_admin' | 'admin' | 'member'
    team: { id: number; name: string } | null
}

interface AssignableRole {
    value: string
    label: string
}

const props = defineProps<{
    user: User
    assignableRoles: AssignableRole[]
    canChangeRole: boolean
}>()

const form = useForm({
    name: props.user.name,
    email: props.user.email,
    role: props.user.role,
    password: '',
    password_confirmation: '',
    current_password: '',
})

const { user: actor } = useAuth()
const changesOwnCredentials = computed(() => actor.value?.id === props.user.id && (form.email !== props.user.email || form.password !== ''))

const roleOptions = computed(() => props.assignableRoles.map((r) => ({ valeur: r.value, libelle: r.label })))

const submit = () => {
    form.put(route('admin.users.update', props.user.id), {
        onSuccess: () => form.reset('password', 'password_confirmation', 'current_password'),
    })
}
</script>

<template>
    <Head :title="'Edit ' + user.name" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('admin.users.index')" label="Back to Users" />
        <PageHeader title="Edit User" description="Update user information" />

        <div class="glass p-4 mb-6 flex items-center gap-4">
            <div class="w-12 h-12 shrink-0 rounded-full bg-[var(--surface-2)] flex items-center justify-center border border-[var(--bord)]">
                <span class="text-accent font-medium text-lg">{{ user.name.charAt(0).toUpperCase() }}</span>
            </div>
            <div class="min-w-0">
                <h2 class="text-[var(--texte)] font-medium break-words">{{ user.name }}</h2>
                <p class="text-[var(--doux)] text-sm break-all">{{ user.email }}</p>
            </div>
            <div class="ml-auto shrink-0">
                <Etiquette v-if="user.role === 'super_admin'">Super Admin</Etiquette>
                <Etiquette v-else-if="user.role === 'admin'">Admin</Etiquette>
                <Etiquette v-else ton="attenue">Member</Etiquette>
            </div>
        </div>

        <form @submit.prevent="submit" class="glass-intense p-8 space-y-6">
            <ChampTexte id="name" v-model="form.name" libelle="Full Name" required autofocus :erreur="form.errors.name" />

            <ChampTexte id="email" v-model="form.email" type="email" libelle="Email Address" required :erreur="form.errors.email" />

            <ListeDeroulante v-if="canChangeRole && assignableRoles.length > 1" id="role" v-model="form.role" libelle="Role" :options="roleOptions" :erreur="form.errors.role" />

            <ChampMotDePasse id="password" v-model="form.password" libelle="New Password" placeholder="Leave blank to keep current" aide="Leave blank to keep the current password" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="form.errors.password" />

            <ChampMotDePasse id="password_confirmation" v-model="form.password_confirmation" libelle="Confirm New Password" placeholder="Confirm new password" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" />

            <ChampMotDePasse v-if="changesOwnCredentials" id="current_password" v-model="form.current_password" libelle="Current Password" aide="Required to change your own email address or password." required autocomplete="current-password" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="form.errors.current_password" />

            <div class="flex items-center justify-end gap-4 pt-4 border-t border-[var(--bord)]">
                <Bouton :href="route('admin.users.index')" variante="discret" taille="large">Cancel</Bouton>
                <Bouton type="submit" variante="primaire" taille="large" :desactive="form.processing">
                    {{ form.processing ? 'Saving...' : 'Save Changes' }}
                </Bouton>
            </div>
        </form>
    </div>
</template>
