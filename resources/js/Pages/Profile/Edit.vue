<script setup lang="ts">
import { ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import { useAuth } from '@/Composables/useAuth'

const { user } = useAuth()

const profileForm = useForm({
    name: user.value?.name ?? '',
    email: user.value?.email ?? '',
})

const passwordForm = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
})

const showCurrentPassword = ref(false)
const showNewPassword = ref(false)
const showConfirmPassword = ref(false)

const updateProfile = () => {
    profileForm.put(route('profile.update'))
}

const updatePassword = () => {
    passwordForm.put(route('profile.password'), {
        onSuccess: () => passwordForm.reset(),
    })
}
</script>

<template>
    <Head title="My Profile" />

    <div class="max-w-2xl mx-auto space-y-8">
        <PageHeader title="My Profile" description="Manage your account settings" />

        <!-- Profile Information -->
        <form @submit.prevent="updateProfile" class="glass-intense p-8 space-y-6">
            <h2 class="text-lg font-semibold text-white">Profile Information</h2>

            <div>
                <label for="name" class="block text-sm font-medium text-slate-300 mb-1">Name</label>
                <input id="name" v-model="profileForm.name" type="text" class="form-input" required />
                <p v-if="profileForm.errors.name" class="mt-2 text-sm text-[var(--danger)]">{{ profileForm.errors.name }}</p>
            </div>

            <div>
                <label for="email" class="block text-sm font-medium text-slate-300 mb-1">Email</label>
                <input id="email" v-model="profileForm.email" type="email" class="form-input" required />
                <p v-if="profileForm.errors.email" class="mt-2 text-sm text-[var(--danger)]">{{ profileForm.errors.email }}</p>
            </div>

            <div class="flex justify-end">
                <Bouton type="submit" variante="primaire" taille="large" :desactive="profileForm.processing">
                    {{ profileForm.processing ? 'Saving...' : 'Save Changes' }}
                </Bouton>
            </div>
        </form>

        <!-- Change Password -->
        <form @submit.prevent="updatePassword" class="glass-intense p-8 space-y-6">
            <h2 class="text-lg font-semibold text-white">Change Password</h2>

            <div>
                <label for="current_password" class="block text-sm font-medium text-slate-300 mb-1">Current Password</label>
                <div class="relative">
                    <input id="current_password" v-model="passwordForm.current_password" :type="showCurrentPassword ? 'text' : 'password'" class="form-input pr-10" required />
                    <button type="button" @click="showCurrentPassword = !showCurrentPassword" :aria-label="showCurrentPassword ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 hover:text-slate-300 transition-colors">
                        <Icone v-if="!showCurrentPassword" nom="oeil" taille="md" />
                        <Icone v-else nom="oeil-barre" taille="md" />
                    </button>
                </div>
                <p v-if="passwordForm.errors.current_password" class="mt-2 text-sm text-[var(--danger)]">{{ passwordForm.errors.current_password }}</p>
            </div>

            <div>
                <label for="new_password" class="block text-sm font-medium text-slate-300 mb-1">New Password</label>
                <div class="relative">
                    <input id="new_password" v-model="passwordForm.password" :type="showNewPassword ? 'text' : 'password'" class="form-input pr-10" required />
                    <button type="button" @click="showNewPassword = !showNewPassword" :aria-label="showNewPassword ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 hover:text-slate-300 transition-colors">
                        <Icone v-if="!showNewPassword" nom="oeil" taille="md" />
                        <Icone v-else nom="oeil-barre" taille="md" />
                    </button>
                </div>
                <p v-if="passwordForm.errors.password" class="mt-2 text-sm text-[var(--danger)]">{{ passwordForm.errors.password }}</p>
            </div>

            <div>
                <label for="password_confirmation" class="block text-sm font-medium text-slate-300 mb-1">Confirm New Password</label>
                <div class="relative">
                    <input id="password_confirmation" v-model="passwordForm.password_confirmation" :type="showConfirmPassword ? 'text' : 'password'" class="form-input pr-10" required />
                    <button type="button" @click="showConfirmPassword = !showConfirmPassword" :aria-label="showConfirmPassword ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 hover:text-slate-300 transition-colors">
                        <Icone v-if="!showConfirmPassword" nom="oeil" taille="md" />
                        <Icone v-else nom="oeil-barre" taille="md" />
                    </button>
                </div>
            </div>

            <div class="flex justify-end">
                <Bouton type="submit" variante="primaire" taille="large" :desactive="passwordForm.processing">
                    {{ passwordForm.processing ? 'Updating...' : 'Update Password' }}
                </Bouton>
            </div>
        </form>
    </div>
</template>
