<script setup lang="ts">
import { ref } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Alerte, Bouton, ChampMotDePasse, ChampTexte, Etiquette, Modale } from '../../../theme/src/vue'
import GlassCard from '@/Components/GlassCard.vue'
import { formatDate } from '@/lib/format'

export interface TwoFactorStatus { enabledAt: string; recoveryCodesLeft: number }

defineProps<{ status: TwoFactorStatus | null }>()

const LOW_RECOVERY_CODES = 2

const setupForm = useForm({ current_password: '' })
const codesForm = useForm({ current_password: '' })
const disableForm = useForm({ current_password: '', code: '' })

const showCodesDialog = ref(false)
const showDisableDialog = ref(false)

const open = (dialog: 'codes' | 'disable') => {
    const form = dialog === 'codes' ? codesForm : disableForm
    form.reset()
    form.clearErrors()
    ;(dialog === 'codes' ? showCodesDialog : showDisableDialog).value = true
}

const setUp = () => setupForm.post(route('profile.two-factor.store'), { onFinish: () => setupForm.reset() })

const renewCodes = () => codesForm.post(route('profile.two-factor.recovery-codes.store'))

const disable = () => {
    disableForm.delete(route('profile.two-factor.destroy'), {
        onSuccess: () => { showDisableDialog.value = false },
        onError: () => disableForm.reset('code'),
    })
}
</script>

<template>
    <GlassCard title="Two-Factor Authentication">
        <template #actions>
            <Etiquette :ton="status ? 'succes' : 'neutre'" point>{{ status ? 'On' : 'Off' }}</Etiquette>
        </template>

        <form v-if="!status" @submit.prevent="setUp" class="space-y-6">
            <p class="text-sm text-[var(--doux)]">Ask for a code from an authenticator app after your password. A stolen password is then not enough to sign in.</p>

            <ChampMotDePasse id="two_factor_current_password" v-model="setupForm.current_password" libelle="Current Password" required autocomplete="current-password" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="setupForm.errors.current_password" />

            <div class="flex justify-end">
                <Bouton type="submit" variante="primaire" :charge="setupForm.processing">Set up</Bouton>
            </div>
        </form>

        <div v-else class="space-y-6">
            <p class="text-sm text-[var(--doux)]">
                On since {{ formatDate(status.enabledAt) }}.
                {{ status.recoveryCodesLeft }} recovery {{ status.recoveryCodesLeft === 1 ? 'code' : 'codes' }} left.
            </p>

            <Alerte v-if="status.recoveryCodesLeft <= LOW_RECOVERY_CODES" ton="alerte">
                You are running out of recovery codes. Get new ones before you need them.
            </Alerte>

            <div class="flex flex-wrap justify-end gap-3">
                <Bouton variante="danger" @click="open('disable')">Turn off</Bouton>
                <Bouton @click="open('codes')">New recovery codes</Bouton>
            </div>
        </div>

        <Modale v-model:ouvert="showCodesDialog" titre="New recovery codes" libelle-fermer="Close" description="Your current recovery codes stop working as soon as the new ones are created.">
            <form id="two-factor-codes-form" @submit.prevent="renewCodes">
                <ChampMotDePasse id="two_factor_codes_password" v-model="codesForm.current_password" libelle="Current Password" required autocomplete="current-password" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="codesForm.errors.current_password" />
            </form>
            <template #pied>
                <Bouton @click="showCodesDialog = false">Cancel</Bouton>
                <Bouton type="submit" form="two-factor-codes-form" variante="primaire" :charge="codesForm.processing">Create new codes</Bouton>
            </template>
        </Modale>

        <Modale v-model:ouvert="showDisableDialog" titre="Turn off two-factor authentication" libelle-fermer="Close" description="Your password alone will be enough to sign in.">
            <form id="two-factor-disable-form" class="space-y-6" @submit.prevent="disable">
                <ChampMotDePasse id="two_factor_disable_password" v-model="disableForm.current_password" libelle="Current Password" required autocomplete="current-password" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="disableForm.errors.current_password" />
                <ChampTexte id="two_factor_disable_code" v-model="disableForm.code" libelle="Authentication or recovery code" required autocomplete="one-time-code" autocapitalize="none" spellcheck="false" :erreur="disableForm.errors.code" />
            </form>
            <template #pied>
                <Bouton @click="showDisableDialog = false">Cancel</Bouton>
                <Bouton type="submit" form="two-factor-disable-form" variante="danger" :charge="disableForm.processing">Turn off</Bouton>
            </template>
        </Modale>
    </GlassCard>
</template>
