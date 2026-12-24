<script setup lang="ts">
import { computed, nextTick } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { Bouton, ChampCode } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import CopyButton from '@/Components/CopyButton.vue'

const props = defineProps<{ secret: string; qrCode: string }>()

const qrCodeUrl = computed(() => `data:image/svg+xml;charset=utf-8,${encodeURIComponent(props.qrCode)}`)
const readableSecret = computed(() => props.secret.match(/.{1,4}/g)?.join(' ') ?? props.secret)

const form = useForm({ code: '' })

const submit = () => {
    if (form.processing) return

    form.put(route('profile.two-factor.confirm'), {
        onError: async () => {
            form.reset()
            await nextTick()
            document.querySelector<HTMLInputElement>('.rk-code-case')?.focus()
        },
    })
}
</script>

<template>
    <Head title="Set up two-factor authentication" />

    <div class="max-w-2xl mx-auto space-y-6">
        <PageHeader title="Set up two-factor authentication" description="Nothing changes until you enter a first code" />

        <GlassCard title="1. Add Up to your authenticator app">
            <div class="flex flex-col items-center gap-6 sm:flex-row sm:items-start">
                <img :src="qrCodeUrl" alt="QR code to scan with your authenticator app" width="200" height="200" class="size-50 shrink-0 rounded-lg" />

                <div class="min-w-0 w-full space-y-4 text-sm text-[var(--doux)]">
                    <p>Scan this QR code with an app such as Google Authenticator, Microsoft Authenticator, 1Password or Bitwarden.</p>
                    <div>
                        <p>Cannot scan it? Enter this key by hand, as a time-based code:</p>
                        <div class="mt-2 flex items-center gap-2">
                            <code class="min-w-0 font-mono text-sm text-[var(--texte)] break-words">{{ readableSecret }}</code>
                            <CopyButton :text="secret" />
                        </div>
                    </div>
                </div>
            </div>
        </GlassCard>

        <GlassCard title="2. Enter the code it shows">
            <form @submit.prevent="submit" class="space-y-6">
                <ChampCode v-model="form.code" libelle="Authentication code" libelle-case="Digit {n} of {total}" :erreur="form.errors.code" @complet="submit" />

                <p class="text-sm text-[var(--doux)]">Turning it on signs you out everywhere else. Your API tokens keep working.</p>

                <div class="flex justify-end gap-3">
                    <Bouton :href="route('profile.edit')">Cancel</Bouton>
                    <Bouton type="submit" variante="primaire" :charge="form.processing">Turn on</Bouton>
                </div>
            </form>
        </GlassCard>
    </div>
</template>
