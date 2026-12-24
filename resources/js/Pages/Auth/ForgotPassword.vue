<script setup lang="ts">
import { Head, useForm, Link, usePage } from '@inertiajs/vue3'
import { Alerte, Bouton, ChampTexte } from '../../../theme/src/vue'
import { computed } from 'vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'

defineOptions({ layout: GuestLayout })

const status = computed(() => (usePage().props as any).status)

const form = useForm({
    email: '',
})

const submit = () => {
    form.post(route('password.email'))
}
</script>

<template>
    <Head title="Forgot Password" />

    <div class="mb-6">
        <h1 class="text-base font-semibold text-[var(--texte)] mb-1">Forgot Password</h1>
        <p class="text-[var(--doux)] text-sm">Enter your email and we'll send you a reset link.</p>
    </div>

    <Alerte v-if="status" ton="succes" class="mb-6">{{ status }}</Alerte>

    <form @submit.prevent="submit" class="space-y-6">
        <ChampTexte id="email" type="email" v-model="form.email" libelle="Email" required autofocus autocomplete="email" placeholder="you@example.com" :erreur="form.errors.email" />

        <Bouton type="submit" variante="primaire" bloc :desactive="form.processing">
            {{ form.processing ? 'Sending...' : 'Send Reset Link' }}
        </Bouton>
    </form>

    <div class="mt-6 text-center">
        <Link :href="route('login')" class="puce-tactile text-sm text-[var(--doux)] underline underline-offset-2 decoration-[color:var(--faible)] hover:text-[var(--texte)] transition-colors">Back to login</Link>
    </div>
</template>
