<script setup lang="ts">
import { ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../../../theme/src/vue'
import BackLink from '@/Components/BackLink.vue'
import PageHeader from '@/Components/PageHeader.vue'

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
})

const showPassword = ref(false)
const showPasswordConfirmation = ref(false)

const submit = () => {
    form.put(route('admin.users.update', props.user.id), {
        onSuccess: () => form.reset('password', 'password_confirmation'),
    })
}
</script>

<template>
    <Head :title="'Edit ' + user.name" />

    <div class="max-w-2xl mx-auto space-y-6">
        <BackLink :href="route('admin.users.index')" label="Back to Users" />
        <PageHeader title="Edit User" description="Update user information" />

        <div class="glass p-4 mb-6 flex items-center gap-4">
            <div class="w-12 h-12 rounded-full bg-zinc-900 flex items-center justify-center border border-white/10">
                <span class="text-accent font-bold text-lg">{{ user.name.charAt(0).toUpperCase() }}</span>
            </div>
            <div>
                <h3 class="text-white font-semibold">{{ user.name }}</h3>
                <p class="text-slate-400 text-sm">{{ user.email }}</p>
            </div>
            <div class="ml-auto">
                <span v-if="user.role === 'super_admin'" class="px-2 py-1 rounded bg-transparent text-zinc-400 text-xs font-semibold border border-zinc-800">Super Admin</span>
                <span v-else-if="user.role === 'admin'" class="px-2 py-1 rounded bg-transparent text-zinc-400 text-xs font-semibold border border-zinc-800">Admin</span>
                <span v-else class="px-2 py-1 rounded-lg bg-slate-700/30 text-slate-400 text-xs border border-white/5">Member</span>
            </div>
        </div>

        <form @submit.prevent="submit" class="glass-intense p-8 space-y-6">
            <div>
                <label for="name" class="block text-sm font-medium text-slate-300 mb-1">Full Name</label>
                <input id="name" v-model="form.name" type="text" class="form-input" required autofocus />
                <p v-if="form.errors.name" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.name }}</p>
            </div>

            <div>
                <label for="email" class="block text-sm font-medium text-slate-300 mb-1">Email Address</label>
                <input id="email" v-model="form.email" type="email" class="form-input" required />
                <p v-if="form.errors.email" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.email }}</p>
            </div>

            <div v-if="canChangeRole && assignableRoles.length > 1">
                <label for="role" class="block text-sm font-medium text-slate-300 mb-1">Role</label>
                <select id="role" v-model="form.role" class="form-input">
                    <option v-for="r in assignableRoles" :key="r.value" :value="r.value">{{ r.label }}</option>
                </select>
                <p v-if="form.errors.role" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.role }}</p>
            </div>

            <div>
                <label for="password" class="block text-sm font-medium text-slate-300 mb-1">New Password</label>
                <div class="relative">
                    <input id="password" v-model="form.password" :type="showPassword ? 'text' : 'password'" class="form-input pr-10" placeholder="Leave blank to keep current" />
                    <button type="button" @click="showPassword = !showPassword" :aria-label="showPassword ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 hover:text-slate-300 transition-colors">
                        <Icone v-if="!showPassword" nom="oeil" taille="md" />
                        <Icone v-else nom="oeil-barre" taille="md" />
                    </button>
                </div>
                <p class="mt-1 text-xs text-slate-500">Leave blank to keep the current password</p>
                <p v-if="form.errors.password" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.password }}</p>
            </div>

            <div>
                <label for="password_confirmation" class="block text-sm font-medium text-slate-300 mb-1">Confirm New Password</label>
                <div class="relative">
                    <input id="password_confirmation" v-model="form.password_confirmation" :type="showPasswordConfirmation ? 'text' : 'password'" class="form-input pr-10" placeholder="Confirm new password" />
                    <button type="button" @click="showPasswordConfirmation = !showPasswordConfirmation" :aria-label="showPasswordConfirmation ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 hover:text-slate-300 transition-colors">
                        <Icone v-if="!showPasswordConfirmation" nom="oeil" taille="md" />
                        <Icone v-else nom="oeil-barre" taille="md" />
                    </button>
                </div>
            </div>

            <div class="flex items-center justify-end gap-4 pt-4 border-t border-white/10">
                <Bouton :href="route('admin.users.index')" variante="discret" taille="large">Cancel</Bouton>
                <Bouton type="submit" variante="primaire" taille="large" :desactive="form.processing">
                    {{ form.processing ? 'Saving...' : 'Save Changes' }}
                </Bouton>
            </div>
        </form>
    </div>
</template>
