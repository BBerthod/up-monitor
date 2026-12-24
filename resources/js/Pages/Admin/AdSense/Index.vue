<script setup lang="ts">
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import { Alerte, Bouton } from '../../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import { formatDateTimeYear } from '@/lib/format'

interface Connection {
    status: 'active' | 'error'
    google_email: string | null
    connected_at: string | null
    connected_by: string | null
    last_refreshed_at: string | null
    last_error: string | null
    last_error_at: string | null
}

interface Account {
    id: string
    display_name: string | null
    state: string | null
}

defineProps<{
    configured: boolean
    redirectUri: string
    connection: Connection | null
    accountId: string | null
    accounts: Account[] | null
    accountsError: string | null
    accountCheck: 'found' | 'missing' | null
}>()

const connecting = ref(false)
const showDisconnectDialog = ref(false)

const connect = () => {
    connecting.value = true
    router.post(route('admin.adsense.connect'), {}, {
        onFinish: () => { connecting.value = false },
    })
}

const disconnect = () => {
    router.delete(route('admin.adsense.destroy'), { preserveScroll: true })
}
</script>

<template>
    <Head title="AdSense" />

    <div class="space-y-6">
        <PageHeader title="AdSense" description="Connect the AdSense account that Up reads earnings from" />

        <Alerte v-if="!configured" ton="alerte" titre="OAuth client missing">
            Set <code>ADSENSE_OAUTH_CLIENT_ID</code> and <code>ADSENSE_OAUTH_CLIENT_SECRET</code> in the server environment,
            and declare this redirect URI on the Google OAuth client: <code class="break-all">{{ redirectUri }}</code>
        </Alerte>

        <GlassCard title="Connection">
            <div v-if="connection" class="space-y-4">
                <dl class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <dt class="text-xs text-[var(--doux)]">Status</dt>
                        <dd :class="connection.status === 'active' ? 'text-[var(--succes)]' : 'text-[var(--danger)]'">
                            {{ connection.status === 'active' ? 'Connected' : 'Error: reconnect required' }}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-[var(--doux)]">Google account</dt>
                        <dd class="break-all">{{ connection.google_email ?? 'Unknown' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-[var(--doux)]">Connected</dt>
                        <dd>
                            {{ formatDateTimeYear(connection.connected_at, '—') }}
                            <span v-if="connection.connected_by" class="text-[var(--doux)]">by {{ connection.connected_by }}</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-[var(--doux)]">Last token refresh</dt>
                        <dd>{{ formatDateTimeYear(connection.last_refreshed_at, 'Never') }}</dd>
                    </div>
                </dl>

                <Alerte v-if="connection.last_error" :ton="connection.status === 'error' ? 'danger' : 'alerte'" titre="Last error">
                    {{ connection.last_error }}
                    <span class="text-[var(--doux)]">({{ formatDateTimeYear(connection.last_error_at) }})</span>
                </Alerte>

                <div class="flex flex-wrap gap-2">
                    <Bouton v-if="configured" variante="primaire" :charge="connecting" @click="connect">
                        Reconnect AdSense
                    </Bouton>
                    <Bouton variante="danger" @click="showDisconnectDialog = true">Disconnect</Bouton>
                </div>
            </div>

            <div v-else class="space-y-4">
                <p class="text-[var(--doux)]">
                    No AdSense account is connected. Until one is, Up uses the Google service account,
                    which the AdSense API does not accept.
                </p>
                <Bouton variante="primaire" :desactive="!configured" :charge="connecting" @click="connect">
                    Connect AdSense
                </Bouton>
            </div>
        </GlassCard>

        <GlassCard v-if="connection?.status === 'active'" title="Publisher account">
            <Alerte v-if="accountsError" ton="danger">{{ accountsError }}</Alerte>

            <template v-else-if="accounts">
                <p v-if="accountId && accountCheck === 'found'" class="text-[var(--succes)]">
                    ADSENSE_ACCOUNT_ID <code>{{ accountId }}</code> is reachable with this connection.
                </p>
                <Alerte v-else-if="accountId && accountCheck === 'missing'" ton="danger" titre="Account not reachable">
                    ADSENSE_ACCOUNT_ID <code>{{ accountId }}</code> is not among the accounts this Google account can read.
                </Alerte>
                <p v-else class="text-[var(--doux)]">
                    ADSENSE_ACCOUNT_ID is empty. Set it in the server environment to one of these accounts.
                </p>

                <ul v-if="accounts.length > 0" class="mt-4">
                    <li v-for="account in accounts" :key="account.id" class="border-t border-[var(--bord)] py-2 text-sm">
                        <code>{{ account.id }}</code>
                        <span v-if="account.display_name" class="text-[var(--doux)]"> · {{ account.display_name }}</span>
                        <span v-if="account.state" class="text-[var(--doux)]"> · {{ account.state }}</span>
                    </li>
                </ul>
                <p v-else class="mt-4 text-[var(--doux)]">This Google account cannot read any AdSense account.</p>
            </template>
        </GlassCard>
    </div>

    <ConfirmDialog
        v-model:show="showDisconnectDialog"
        title="Disconnect AdSense"
        message="Up will revoke its access at Google and stop reading AdSense with this account."
        confirm-label="Disconnect"
        variant="danger"
        @confirm="disconnect"
    />
</template>
