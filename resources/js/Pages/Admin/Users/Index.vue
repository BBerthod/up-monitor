<script setup lang="ts">
import { ref, computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { Bouton, type ColonneTableau, EtatVide, Etiquette, Icone, Tableau } from '../../../../theme/src/vue'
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
                empiler-mobile
                :vide="emptyTableLabel"
            >
                <template #cellule-name="{ ligne: user }">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 shrink-0 rounded-full bg-[var(--surface-2)] flex items-center justify-center border border-[var(--bord)]">
                            <span class="text-accent font-medium text-sm">{{ user.name.charAt(0).toUpperCase() }}</span>
                        </div>
                        <span>{{ user.name }}</span>
                    </div>
                </template>
                <template #cellule-team="{ ligne: user }">
                    <Etiquette v-if="user.team">{{ user.team.name }}</Etiquette>
                    <span v-else class="text-[var(--doux)] text-sm">No team</span>
                </template>
                <template #cellule-role="{ ligne: user }">
                    <Etiquette v-if="user.role === 'super_admin'">Super Admin</Etiquette>
                    <Etiquette v-else-if="user.role === 'admin'">Admin</Etiquette>
                    <Etiquette v-else ton="attenue">Member</Etiquette>
                </template>
                <template #cellule-actions="{ ligne: user }">
                    <div class="flex items-center justify-end gap-2">
                        <Bouton :href="route('admin.users.edit', user.id)" taille="petit">Edit</Bouton>
                        <Bouton variante="danger" taille="petit" @click="confirmDeleteUser(user)">Delete</Bouton>
                    </div>
                </template>

                <template v-if="users.last_page > 1" #pied>
                    <p class="text-sm text-[var(--doux)]">Page {{ users.current_page }} of {{ users.last_page }}</p>
                    <div class="flex flex-wrap items-center gap-1">
                        <template v-for="(link, index) in users.links" :key="index">
                            <Link v-if="link.url" :href="link.url" class="puce-tactile px-3 py-1.5 rounded-controle text-sm transition-colors" :class="link.active ? 'bg-accent-fond text-accent border border-accent-trait/40' : 'text-[var(--doux)] hover:text-[var(--texte)] hover:bg-[var(--surface-2)]'" v-html="link.label" />
                            <span v-else class="puce-tactile px-3 py-1.5 text-sm text-[var(--faible)]" v-html="link.label" />
                        </template>
                    </div>
                </template>
            </Tableau>
        </GlassCard>
        <div v-else class="carte">
            <EtatVide titre="No users yet" texte="Get started by creating your first user.">
                <template #icone><Icone nom="utilisateurs" taille="lg" /></template>
                <template #action>
                    <Bouton :href="route('admin.users.create')" variante="primaire">Add User</Bouton>
                </template>
            </EtatVide>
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
