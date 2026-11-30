<script setup lang="ts">
import { Head, useForm, Link } from '@inertiajs/vue3'
import { Bouton, Icone } from '../../../theme/src/vue'
import { ref } from 'vue'
import GuestLayout from '@/Layouts/GuestLayout.vue'

defineOptions({ layout: GuestLayout })

const props = defineProps<{ token: string; email: string }>()

const showPassword = ref(false)
const showPasswordConfirmation = ref(false)

const form = useForm({
    token: props.token,
    email: props.email,
    password: '',
    password_confirmation: '',
})

const submit = () => {
    form.post(route('password.update'))
}
</script>

<template>
    <Head title="Reset Password" />

    <div class="mb-6">
        <h1 class="text-base font-semibold text-zinc-100 mb-1">Reset Password</h1>
        <p class="text-zinc-400 text-sm">Enter your new password below.</p>
    </div>

    <form @submit.prevent="submit" class="space-y-6">
        <input type="hidden" v-model="form.token" />

        <div>
            <label for="email" class="block text-sm font-medium text-zinc-300 mb-1">Email</label>
            <input id="email" name="email" type="email" v-model="form.email" readonly autocomplete="username" class="form-input text-zinc-400 cursor-not-allowed" />
            <p v-if="form.errors.email" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.email }}</p>
        </div>

        <div>
            <label for="password" class="block text-sm font-medium text-zinc-300 mb-1">New Password</label>
            <div class="relative">
                <input id="password" name="password" :type="showPassword ? 'text' : 'password'" v-model="form.password" required autocomplete="new-password" class="form-input w-full pr-10" placeholder="••••••••" />
                <button type="button" @click="showPassword = !showPassword" :aria-label="showPassword ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-zinc-400 hover:text-zinc-300 transition-colors">
                    <Icone v-if="!showPassword" nom="oeil" taille="md" />
                    <Icone v-else nom="oeil-barre" taille="md" />
                </button>
            </div>
            <p v-if="form.errors.password" class="mt-2 text-sm text-[var(--danger)]">{{ form.errors.password }}</p>
        </div>

        <div>
            <label for="password_confirmation" class="block text-sm font-medium text-zinc-300 mb-1">Confirm Password</label>
            <div class="relative">
                <input id="password_confirmation" name="password_confirmation" :type="showPasswordConfirmation ? 'text' : 'password'" v-model="form.password_confirmation" required autocomplete="new-password" class="form-input w-full pr-10" placeholder="••••••••" />
                <button type="button" @click="showPasswordConfirmation = !showPasswordConfirmation" :aria-label="showPasswordConfirmation ? 'Hide password' : 'Show password'" class="bouton-oeil absolute inset-y-0 right-0 flex items-center pr-3 text-zinc-400 hover:text-zinc-300 transition-colors">
                    <Icone v-if="!showPasswordConfirmation" nom="oeil" taille="md" />
                    <Icone v-else nom="oeil-barre" taille="md" />
                </button>
            </div>
        </div>

        <Bouton type="submit" variante="primaire" bloc :desactive="form.processing">
            {{ form.processing ? 'Resetting...' : 'Reset Password' }}
        </Bouton>
    </form>

    <div class="mt-6 text-center">
        <Link :href="route('login')" class="text-sm text-zinc-400 underline underline-offset-2 decoration-zinc-700 hover:text-zinc-100 transition-colors">Back to login</Link>
    </div>
</template>
