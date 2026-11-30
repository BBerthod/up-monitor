<script setup lang="ts">
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { Bouton, type ColonneTableau, Icone, Tableau } from '../../../../theme/src/vue'
import PageHeader from '@/Components/PageHeader.vue'
import GlassCard from '@/Components/GlassCard.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import { emptyTableLabel } from '@/lib/radiank-labels'

interface User {
    id: number
    name: string
    email: string
    role: 'super_admin' | 'admin' | 'member'
    created_at: string
    team: { id: number; name: string } | null
}

interface PaginatedUsers {
    data: User[]
    links: { url: string | null; label: string; active: boolean }[]
    current_page: number
    last_page: number
}

defineProps<{
    users: PaginatedUsers
}>()

const colonnes: ColonneTableau[] = [
    { cle: 'name', libelle: 'Name', principale: true },
    { cle: 'email', libelle: 'Email' },
    { cle: 'team', libelle: 'Team' },
    { cle: 'role', libelle: 'Role' },
    { cle: 'actions', libelle: 'Actions', alignement: 'droite' },
]

const showDeleteDialog = ref(false)
const userToDelete = ref<User | null>(null)

const deleteMessage = computed(() =>
    userToDelete.value
        ? `Are you sure you want to delete "${userToDelete.value.name}"? This action cannot be undone.`
        : ''
)

const confirmDeleteUser = (user: User) => {
    userToDelete.value = user
    showDeleteDialog.value = true
}

const deleteUser = () => {
    if (userToDelete.value) {
        router.delete(route('admin.users.destroy', userToDelete.value.id), {
            preserveScroll: true,
        })
    }
}
</script>

<template>
    <Head title="Users" />

    <div class="space-y-6">
        <PageHeader title="Users" description="Manage platform users and permissions">
            <template #actions>
                <Bouton :href="route('admin.users.create')" variante="primaire">
                    Add User
                </Bouton>
            </template>
        </PageHeader>

        <GlassCard v-if="users.data.length > 0" :padding="0">
            <Tableau
                class="tableau-nu"
                :colonnes="colonnes"
                :lignes="users.data"
                cle-ligne="id"
                libelle="Users"
                :vide="emptyTableLabel"
            >
                <template #cellule-name="{ ligne: user }">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-full bg-zinc-900 flex items-center justify-center border border-white/10">
                            <span class="text-accent font-semibold text-sm">{{ user.name.charAt(0).toUpperCase() }}</span>
                        </div>
                        <span>{{ user.name }}</span>
                    </div>
                </template>
                <template #cellule-team="{ ligne: user }">
                    <span v-if="user.team" class="px-2 py-1 rounded-lg bg-slate-700/50 text-slate-300 text-sm border border-white/5 whitespace-nowrap">{{ user.team.name }}</span>
                    <span v-else class="text-slate-500 text-sm">No team</span>
                </template>
                <template #cellule-role="{ ligne: user }">
                    <span v-if="user.role === 'super_admin'" class="px-2 py-1 rounded bg-transparent text-zinc-400 text-xs font-semibold border border-zinc-800 whitespace-nowrap">Super Admin</span>
                    <span v-else-if="user.role === 'admin'" class="px-2 py-1 rounded bg-transparent text-zinc-400 text-xs font-semibold border border-zinc-800 whitespace-nowrap">Admin</span>
                    <span v-else class="px-2 py-1 rounded-lg bg-slate-700/30 text-slate-400 text-xs border border-white/5 whitespace-nowrap">Member</span>
                </template>
                <template #cellule-actions="{ ligne: user }">
                    <div class="flex items-center justify-end gap-2">
                        <Bouton :href="route('admin.users.edit', user.id)" taille="petit">Edit</Bouton>
                        <Bouton variante="danger" taille="petit" @click="confirmDeleteUser(user)">Delete</Bouton>
                    </div>
                </template>

                <template v-if="users.last_page > 1" #pied>
                    <p class="text-sm text-slate-400">Page {{ users.current_page }} of {{ users.last_page }}</p>
                    <div class="flex flex-wrap items-center gap-1">
                        <template v-for="(link, index) in users.links" :key="index">
                            <Link v-if="link.url" :href="link.url" class="px-3 py-1.5 rounded-lg text-sm transition-colors" :class="link.active ? 'bg-accent-fond text-accent border border-accent-trait/40' : 'text-slate-400 hover:text-white hover:bg-white/10'" v-html="link.label" />
                            <span v-else class="px-3 py-1.5 text-sm text-slate-600" v-html="link.label" />
                        </template>
                    </div>
                </template>
            </Tableau>
        </GlassCard>
        <div v-else class="glass px-6 py-12 text-center">
            <Icone nom="utilisateurs" taille="xl" class="mx-auto mb-4 text-slate-600" />
            <h3 class="text-lg font-medium text-white mb-2">No users yet</h3>
            <p class="text-slate-400 mb-6">Get started by creating your first user.</p>
        </div>
    </div>

    <ConfirmDialog
        v-model:show="showDeleteDialog"
        title="Delete User"
        :message="deleteMessage"
        confirm-label="Delete"
        variant="danger"
        @confirm="deleteUser"
    />
</template>
