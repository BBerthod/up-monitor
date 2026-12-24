<script setup lang="ts">
import { Head, useForm, Link } from '@inertiajs/vue3'
import { Bouton, CaseACocher, ChampMotDePasse, ChampTexte } from '../../../theme/src/vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'

defineOptions({ layout: GuestLayout })

const props = defineProps<{ token: string; email: string }>()

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
    revoke_tokens: false,
})

const submit = () => {
    form.post(route('password.update'))
}
</script>

<template>
    <Head title="Reset Password" />

    <div class="mb-6">
        <h1 class="text-base font-semibold text-[var(--texte)] mb-1">Reset Password</h1>
        <p class="text-[var(--doux)] text-sm">Enter your new password below.</p>
    </div>

    <form @submit.prevent="submit" class="space-y-6">
        <input type="hidden" v-model="form.token" />

        <ChampTexte id="email" name="email" type="email" v-model="form.email" libelle="Email" readonly autocomplete="username" :erreur="form.errors.email" />

        <ChampMotDePasse id="password" name="password" v-model="form.password" libelle="New Password" required autocomplete="new-password" placeholder="••••••••" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="form.errors.password" />

        <ChampMotDePasse id="password_confirmation" name="password_confirmation" v-model="form.password_confirmation" libelle="Confirm Password" required autocomplete="new-password" placeholder="••••••••" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" />

        <CaseACocher id="revoke_tokens" name="revoke_tokens" v-model="form.revoke_tokens" libelle="Also revoke all my API tokens" aide="Every agent, bot or script using one of these tokens will stop working until you give it a new one." />

        <Bouton type="submit" variante="primaire" bloc :desactive="form.processing">
            {{ form.processing ? 'Resetting...' : 'Reset Password' }}
        </Bouton>
    </form>

    <div class="mt-6 text-center">
        <Link :href="route('login')" class="puce-tactile text-sm text-[var(--doux)] underline underline-offset-2 decoration-[color:var(--faible)] hover:text-[var(--texte)] transition-colors">Back to login</Link>
    </div>
</template>
