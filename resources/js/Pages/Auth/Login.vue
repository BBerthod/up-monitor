<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import { Alerte, Bouton, CaseACocher, ChampMotDePasse, ChampTexte } from '../../../theme/src/vue'

defineOptions({ layout: GuestLayout })

const flash = computed(() => (usePage().props as any).flash)

const rateLimited = ref(false)
const cooldown = ref(0) // ... (rest of logic remains)
const form = useForm({
    email: '',
    password: '',
    remember: false,
})

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
        onError: () => {
            // Rate limiting logic
            rateLimited.value = true
            cooldown.value = 5
            const interval = setInterval(() => {
                cooldown.value--
                if (cooldown.value <= 0) {
                    rateLimited.value = false
                    clearInterval(interval)
                }
            }, 1000)
        },
    })
}
</script>

<template>
    <Head title="Sign in" />

    <div class="mb-6">
        <h1 class="text-base font-semibold text-[var(--texte)]">Sign in</h1>
        <p class="mt-1 text-sm text-[var(--doux)]">Uptime, SEO and server health for your sites.</p>
    </div>

    <Alerte v-if="flash?.error" ton="danger" class="mb-6">{{ flash.error }}</Alerte>

    <form @submit.prevent="submit" class="space-y-5">
        <ChampTexte id="email" name="email" type="email" v-model="form.email" libelle="Email" required autofocus autocomplete="username" placeholder="you@example.com" :erreur="form.errors.email" />

        <div class="flex flex-col gap-2">
            <ChampMotDePasse id="password" name="password" v-model="form.password" libelle="Password" required autocomplete="current-password" placeholder="••••••••" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="form.errors.password" />
            <Link :href="route('password.request')" class="puce-tactile self-start mt-1 text-sm text-[var(--doux)] underline underline-offset-2 decoration-[color:var(--faible)] hover:text-[var(--texte)] transition-colors">Forgot password?</Link>
        </div>

        <CaseACocher id="remember" name="remember" v-model="form.remember" libelle="Remember me" />

        <Bouton type="submit" variante="primaire" bloc :charge="form.processing || rateLimited">Sign in</Bouton>
    </form>
</template>
