<script setup lang="ts">
import { computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, CaseACocher, ChampMotDePasse, ChampTexte } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import TwoFactorCard, { type TwoFactorStatus } from '@/Components/Profile/TwoFactorCard.vue'
import { useAuth } from '@/Composables/useAuth'

defineProps<{ twoFactor: TwoFactorStatus | null }>()

const { user } = useAuth()

const profileForm = useForm({
    name: user.value?.name ?? '',
    email: user.value?.email ?? '',
    current_password: '',
})

const emailChanged = computed(() => profileForm.email !== (user.value?.email ?? ''))

const passwordForm = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
    revoke_tokens: false,
})

const updateProfile = () => {
    profileForm.put(route('profile.update'), {
        onSuccess: () => profileForm.reset('current_password'),
    })
}

const updatePassword = () => {
    passwordForm.put(route('profile.password'), {
        onSuccess: () => passwordForm.reset(),
    })
}
</script>

<template>
    <Head title="My Profile" />

    <div class="max-w-2xl mx-auto space-y-6">
        <PageHeader title="My Profile" description="Manage your account settings" />

        <!-- Profile Information -->
        <GlassCard title="Profile Information">
            <form @submit.prevent="updateProfile" class="space-y-6">
                <ChampTexte id="name" v-model="profileForm.name" libelle="Name" required :erreur="profileForm.errors.name" />

                <ChampTexte id="email" v-model="profileForm.email" type="email" libelle="Email" required :erreur="profileForm.errors.email" />

                <ChampMotDePasse v-if="emailChanged" id="email_current_password" v-model="profileForm.current_password" libelle="Current Password" aide="Required to change your email address." required autocomplete="current-password" texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="profileForm.errors.current_password" />

                <div class="flex justify-end">
                    <Bouton type="submit" variante="primaire" :desactive="profileForm.processing">
                        {{ profileForm.processing ? 'Saving...' : 'Save Changes' }}
                    </Bouton>
                </div>
            </form>
        </GlassCard>

        <!-- Change Password -->
        <GlassCard title="Change Password">
            <form @submit.prevent="updatePassword" class="space-y-6">
                <ChampMotDePasse id="current_password" v-model="passwordForm.current_password" libelle="Current Password" required texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="passwordForm.errors.current_password" />

                <ChampMotDePasse id="new_password" v-model="passwordForm.password" libelle="New Password" required texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" :erreur="passwordForm.errors.password" />

                <ChampMotDePasse id="password_confirmation" v-model="passwordForm.password_confirmation" libelle="Confirm New Password" required texte-afficher="Show" texte-masquer="Hide" libelle-afficher="Show password" />

                <CaseACocher id="revoke_tokens" v-model="passwordForm.revoke_tokens" libelle="Also revoke all my API tokens" aide="Every agent, bot or script using one of these tokens will stop working until you give it a new one." />

                <div class="flex justify-end">
                    <Bouton type="submit" variante="primaire" :desactive="passwordForm.processing">
                        {{ passwordForm.processing ? 'Updating...' : 'Update Password' }}
                    </Bouton>
                </div>
            </form>
        </GlassCard>

        <TwoFactorCard :status="twoFactor" />
    </div>
</template>
