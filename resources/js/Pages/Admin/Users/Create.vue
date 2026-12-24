<script setup lang="ts">
import { computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, ChampMotDePasse, ChampTexte, ListeDeroulante } from '../../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import PageHeader from '@/Components/PageHeader.vue'

interface AssignableRole {
    value: string
    label: string
}

const props = defineProps<{
    assignableRoles: AssignableRole[]
}>()

const form = useForm({
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
    role: 'member',
})

const roleOptions = computed(() => props.assignableRoles.map((r) => ({ valeur: r.value, libelle: r.label })))

const submit = () => {
    form.post(route('admin.users.store'), {
        onSuccess: () => form.reset(),
    })
}
</script>

<template>
    <Head title="Create User" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('admin.users.index')" label="Back to Users" />
        <PageHeader title="Create User" description="Add a new user to the platform" />

        <form @submit.prevent="submit" class="glass-intense p-8 space-y-6">
            <ChampTexte id="name" v-model="form.name" libelle="Full Name" placeholder="John Doe" required autofocus :erreur="form.errors.name" />

            <ChampTexte id="email" v-model="form.email" type="email" libelle="Email Address" placeholder="john@example.com" required :erreur="form.errors.email" />

            <ChampMotDePasse id="password" v-model="form.password" libelle="Password" placeholder="••••••••" required texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="form.errors.password" />

            <ChampMotDePasse id="password_confirmation" v-model="form.password_confirmation" libelle="Confirm Password" placeholder="••••••••" required texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" />

            <ListeDeroulante v-if="assignableRoles.length > 1" id="role" v-model="form.role" libelle="Role" :options="roleOptions" :erreur="form.errors.role" />

            <div class="flex items-center justify-end gap-4 pt-4 border-t border-[var(--bord)]">
                <Bouton :href="route('admin.users.index')" variante="discret" taille="large">Cancel</Bouton>
                <Bouton type="submit" variante="primaire" taille="large" :desactive="form.processing">
                    {{ form.processing ? 'Creating...' : 'Create User' }}
                </Bouton>
            </div>
        </form>
    </div>
</template>
