<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3'
import { nextTick, ref } from 'vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'
import { Alerte, Bouton, ChampCode, ChampTexte } from '../../../theme/src/vue'

defineOptions({ layout: GuestLayout })

defineProps<{ status?: string | null }>()

const useRecoveryCode = ref(false)
const form = useForm({ code: '' })

const startOver = async () => {
    form.reset()
    await nextTick()
    document.querySelector<HTMLInputElement>('#recovery_code, .rk-code-case')?.focus()
}

const submit = () => {
    if (form.processing) return

    form.post(route('two-factor.challenge.store'), { onError: startOver })
}

const switchMethod = () => {
    useRecoveryCode.value = !useRecoveryCode.value
    form.clearErrors()
    return startOver()
}
</script>

<template>
    <Head title="Two-factor authentication" />

    <div class="mb-6">
        <h1 class="text-base font-semibold text-[var(--texte)]">Two-factor authentication</h1>
        <p class="mt-1 text-sm text-[var(--doux)]">
            {{ useRecoveryCode ? 'Enter one of the recovery codes you saved. Each code works once.' : 'Enter the 6-digit code shown by your authenticator app.' }}
        </p>
    </div>

    <Alerte v-if="status" ton="succes" class="mb-6">{{ status }}</Alerte>

    <form @submit.prevent="submit" class="space-y-5">
        <ChampTexte v-if="useRecoveryCode" id="recovery_code" v-model="form.code" libelle="Recovery code" required autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="xxxx-xxxx-xxxx-xxxx" class="font-mono" :erreur="form.errors.code" />
        <ChampCode v-else v-model="form.code" libelle="Authentication code" libelle-case="Digit {n} of {total}" autofocus :erreur="form.errors.code" @complet="submit" />

        <Bouton type="submit" variante="primaire" bloc :charge="form.processing">Verify</Bouton>
    </form>

    <div class="mt-6 flex flex-col items-start gap-2">
        <button type="button" class="puce-tactile text-sm text-[var(--doux)] underline underline-offset-2 decoration-[color:var(--faible)] hover:text-[var(--texte)] transition-colors" @click="switchMethod">
            {{ useRecoveryCode ? 'Use the authenticator app' : 'Use a recovery code' }}
        </button>
        <Link :href="route('login')" class="puce-tactile text-sm text-[var(--doux)] underline underline-offset-2 decoration-[color:var(--faible)] hover:text-[var(--texte)] transition-colors">Back to sign in</Link>
    </div>
</template>
