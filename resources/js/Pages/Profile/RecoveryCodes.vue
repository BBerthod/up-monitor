<script setup lang="ts">
import { computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { Alerte, Bouton } from '../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import CopyButton from '@/Components/CopyButton.vue'

const props = defineProps<{ codes: string[] }>()

const allCodes = computed(() => props.codes.join('\n'))

// Replaces this page in the history: the back button does not show the codes again.
const done = () => router.visit(route('profile.edit'), { replace: true })
</script>

<template>
    <Head title="Recovery codes" />

    <div class="max-w-2xl mx-auto space-y-6">
        <PageHeader title="Recovery codes" description="Your way in if you lose your phone" />

        <GlassCard title="Your recovery codes">
            <template #actions>
                <CopyButton :text="allCodes" />
            </template>

            <div class="space-y-6">
                <Alerte ton="alerte" titre="Save these codes now. They won't be shown again.">
                    Keep them away from your phone, for example in a password manager. Each code signs you in once.
                </Alerte>

                <ul class="grid grid-cols-1 gap-x-6 gap-y-3 sm:grid-cols-2" aria-label="Recovery codes">
                    <li v-for="code in codes" :key="code" class="font-mono text-sm text-[var(--texte)]">{{ code }}</li>
                </ul>

                <div class="flex justify-end">
                    <Bouton variante="primaire" @click="done">I have saved them</Bouton>
                </div>
            </div>
        </GlassCard>
    </div>
</template>
