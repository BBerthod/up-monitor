<script setup lang="ts">
import { ref } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../../../theme/src/vue'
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

const showPassword = ref(false)
const showPasswordConfirmation = ref(false)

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
            <div>
                <label for="name" class="block text-sm font-medium text-slate-300 mb-1">Full Name</label>
                <input id="name" v-model="form.name" type="text" class="form-input" placeholder="John Doe" required autofocus />
                <p v-if="form.errors.name" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.name }}</p>
            </div>

            <div>
                <label for="email" class="block text-sm font-medium text-slate-300 mb-1">Email Address</label>
                <input id="email" v-model="form.email" type="email" class="form-input" placeholder="john@example.com" required />
                <p v-if="form.errors.email" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.email }}</p>
            </div>

            <div>
                <label for="password" class="block text-sm font-medium text-slate-300 mb-1">Password</label>
                <div class="relative">
                    <input id="password" v-model="form.password" :type="showPassword ? 'text' : 'password'" class="form-input pr-10" placeholder="••••••••" required />
                    <button type="button" @click="showPassword = !showPassword" :aria-label="showPassword ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 hover:text-slate-300 transition-colors">
                        <Icone v-if="!showPassword" nom="oeil" taille="md" />
                        <Icone v-else nom="oeil-barre" taille="md" />
                    </button>
                </div>
                <p v-if="form.errors.password" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.password }}</p>
            </div>

            <div>
                <label for="password_confirmation" class="block text-sm font-medium text-slate-300 mb-1">Confirm Password</label>
                <div class="relative">
                    <input id="password_confirmation" v-model="form.password_confirmation" :type="showPasswordConfirmation ? 'text' : 'password'" class="form-input pr-10" placeholder="••••••••" required />
                    <button type="button" @click="showPasswordConfirmation = !showPasswordConfirmation" :aria-label="showPasswordConfirmation ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-slate-400 hover:text-slate-300 transition-colors">
                        <Icone v-if="!showPasswordConfirmation" nom="oeil" taille="md" />
                        <Icone v-else nom="oeil-barre" taille="md" />
                    </button>
                </div>
            </div>

            <div v-if="assignableRoles.length > 1">
                <label for="role" class="block text-sm font-medium text-slate-300 mb-1">Role</label>
                <select id="role" v-model="form.role" class="form-input">
                    <option v-for="r in assignableRoles" :key="r.value" :value="r.value">{{ r.label }}</option>
                </select>
                <p v-if="form.errors.role" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.role }}</p>
            </div>

            <div class="flex items-center justify-end gap-4 pt-4 border-t border-white/10">
                <Bouton :href="route('admin.users.index')" variante="discret" taille="large">Cancel</Bouton>
                <Bouton type="submit" variante="primaire" taille="large" :desactive="form.processing">
                    {{ form.processing ? 'Creating...' : 'Create User' }}
                </Bouton>
            </div>
        </form>
    </div>
</template>
