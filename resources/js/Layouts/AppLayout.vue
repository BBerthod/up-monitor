<script setup lang="ts">
import { computed, defineAsyncComponent, nextTick, onMounted, onUnmounted, ref } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'

import {
    BlocCompte,
    CoqueRadiank,
    fournirLienRadiank,
    Icone,
    Marque,
    PanneauLateral,
    PhotoProfil,
    ZoneToasts,
    type ApplicationCoque,
    type EtapeFil,
    type LibellesCoque,
} from '../../theme/src/vue'
import { closeLabel } from '@/lib/radiank-labels'
import { useFlashToast } from '@/Composables/useFlashToast'
import { useEcho } from '@/Composables/useEcho'
import { useAuth } from '@/Composables/useAuth'
import { usePageMeta } from '@/Composables/usePageMeta'
import { useUpTheme } from '@/Composables/useTheme'
import { breadcrumbFor, isCurrentNav, navContextFor } from '@/Components/Nav/navMap'
import { groupNavEntries, navIcon, NAV_RUBRIQUES, useInboxNotifications, useNavEntries } from '@/Components/Nav/navEntries'

import InstallPrompt from '@/Components/InstallPrompt.vue'
import AccountBlock from '@/Components/Nav/AccountBlock.vue'
import NavLinks from '@/Components/Nav/NavLinks.vue'

useFlashToast()
useEcho()

const page = usePage()

// Design system wiring, once for the whole shell: its links go through
// Inertia's <Link>, and a link is current when the URL starts with its href (Overview also on its tabs).
fournirLienRadiank({ composant: Link, prop: 'href', actif: (href) => isCurrentNav(href, page.url) })
// The theme is stored as `up-theme`; `dark:` follows the `dark` class.
const { choix: themeChoice, definir: setTheme } = useUpTheme()

const LIBELLES: LibellesCoque = {
    filAriane: 'Breadcrumb',
    applications: 'Applications',
    applicationIndisponible: 'soon',
    menu: { menu: 'Sidebar', navigation: 'Main', rechercher: 'Search', accueil: 'Up by Radiank, overview', critique: 'critical' },
    accueil: 'Up, overview',
    rechercher: 'Open search',
    navigation: 'Tabs',
    notifications: 'Notifications',
    nombreNotifications: (n) => (n === 1 ? '1 notification' : `${n} notifications`),
}

// App switcher at the top of the rail, as in the 1.0 mockup: Up, Tascinx, and Ecryn not opened yet.
const APPLICATIONS: ApplicationCoque[] = [
    { id: 'up', nom: 'Up', href: '/dashboard', courante: true, teinte: 'ciel' },
    { id: 'tascinx', nom: 'Tascinx', href: 'https://tascinx.com', teinte: 'or' },
    { id: 'ecryn', nom: 'Ecryn', indisponible: true, teinte: 'lilas' },
]

const sidebarOpen = ref(true)
const mobileMenuOpen = ref(false)
const searchLoaded = ref(false)

// Scroll cues for the sidebar nav region (the design system's scroller): a soft
// fade on the edge that still hides items, so a short viewport never looks like
// the menu is cut off.
const coque = ref<InstanceType<typeof CoqueRadiank> | null>(null)
let navScroller: HTMLElement | null = null
let navObserver: ResizeObserver | null = null
// Bottom edge (from the top of the region) of the last row drawn whole: the row the viewport cuts
// through would otherwise show as a half-erased line under the fade. The last 24px of the region are
// kept free for the "more below" chevron (as the top band is): without that reserve the last whole
// row could end flush with the edge, leaving under 16px for the cue, so it was dropped while the
// row above it was still being faded out.
const CUE_BAND = 24
function lastWholeRowBottom(el: HTMLElement): number {
    const box = el.getBoundingClientRect()
    let bottom = el.clientHeight - CUE_BAND
    for (const row of el.querySelectorAll<HTMLElement>('a, button, .menu-rubrique')) {
        const rect = row.getBoundingClientRect()
        if (rect.bottom > box.bottom - CUE_BAND) break
        if (rect.bottom > box.top) bottom = rect.bottom - box.top
    }
    return bottom
}
// Top edge (from the top of the region) of the first row drawn whole, mirror of the above: the row the
// top edge cuts through would otherwise show half-erased under the "more above" chevron. The first
// TOP_BAND px are the empty band of that chevron, so a row must start at or below it to be kept.
const TOP_BAND = 22
function firstWholeRowTop(el: HTMLElement): number {
    const box = el.getBoundingClientRect()
    for (const row of el.querySelectorAll<HTMLElement>('a, button, .menu-rubrique')) {
        const top = row.getBoundingClientRect().top - box.top
        if (top >= TOP_BAND) return top
    }
    return TOP_BAND
}
function updateNavFade() {
    const el = navScroller
    if (!el) return
    const hiddenBelow = el.scrollTop + el.clientHeight < el.scrollHeight - 2
    el.toggleAttribute('data-fade-top', el.scrollTop > 2)
    el.toggleAttribute('data-fade-bottom', hiddenBelow)
    if (el.scrollTop > 2) el.style.setProperty('--rk-menu-coupe-haut', `${firstWholeRowTop(el)}px`)
    else el.style.removeProperty('--rk-menu-coupe-haut')
    const coupe = hiddenBelow ? lastWholeRowBottom(el) : 0
    if (hiddenBelow) el.style.setProperty('--rk-menu-coupe', `${coupe}px`)
    else el.style.removeProperty('--rk-menu-coupe')
    // Chevrons drawn by the sidebar (CSS on `.menu-lateral`): the masked scroller cannot draw its own
    // cue, and the strip left under the last whole row is where "there is more" has to show.
    const rail = el.parentElement
    if (!rail) return
    rail.style.setProperty('--rk-indice-haut', `${el.offsetTop}px`)
    rail.style.setProperty('--rk-indice-bas', `${el.offsetTop + coupe}px`)
    rail.toggleAttribute('data-indice-haut', el.scrollTop > 2)
    rail.toggleAttribute('data-indice-bas', hiddenBelow && el.clientHeight - coupe >= 16)
}
// The current page's entry can sit below the visible part of the scrolling menu on a short
// viewport: bring it into view, without animation, on arrival and after each Inertia visit.
// The entry is centred (not just brought to the edge) so it sits clear of both fades; the scroller
// is moved directly, which leaves the page itself alone. The fade is recomputed right after.
function revealActiveEntry() {
    const el = navScroller
    const active = el?.querySelector<HTMLElement>('[aria-current="page"]')
    if (!el || !active) return
    const box = el.getBoundingClientRect()
    const rect = active.getBoundingClientRect()
    const top = rect.top - box.top
    // Bottom edge of the area clear of the fade: the last whole row (`--rk-menu-coupe`) when set.
    const clearBottom = (parseFloat(el.style.getPropertyValue('--rk-menu-coupe')) || el.clientHeight) - 24
    if (top >= 32 && top + rect.height <= clearBottom) return
    el.scrollTop += top - (el.clientHeight - rect.height) / 2
    updateNavFade()
}
const stopNavigateListener = router.on('navigate', () => { void nextTick(revealActiveEntry) })
onMounted(() => {
    navScroller = coque.value?.$el.querySelector('.rk-menu-defilement') ?? null
    if (!navScroller) return
    revealActiveEntry()
    updateNavFade()
    navScroller.addEventListener('scroll', updateNavFade, { passive: true })
    if (typeof ResizeObserver !== 'undefined') {
        navObserver = new ResizeObserver(updateNavFade)
        navObserver.observe(navScroller)
        if (navScroller.firstElementChild) navObserver.observe(navScroller.firstElementChild)
    }
})
onUnmounted(() => {
    stopNavigateListener()
    navScroller?.removeEventListener('scroll', updateNavFade)
    navObserver?.disconnect()
    navScroller?.parentElement?.removeAttribute('data-indice-haut')
    navScroller?.parentElement?.removeAttribute('data-indice-bas')
})

let searchModule: Promise<typeof import('@/Components/GlobalSearch.vue')> | null = null
const loadGlobalSearch = () => searchModule ??= import('@/Components/GlobalSearch.vue')
const GlobalSearch = defineAsyncComponent(loadGlobalSearch)

const openSearch = async () => {
    searchLoaded.value = true
    await loadGlobalSearch()
    await nextTick()
    window.setTimeout(() => document.dispatchEvent(new Event('open-global-search')), 0)
}

const handleSearchShortcut = (event: KeyboardEvent) => {
    if (!searchLoaded.value && (event.metaKey || event.ctrlKey) && event.key === 'k') {
        event.preventDefault()
        void openSearch()
    }
}

const meta = usePageMeta()
const context = computed(() => navContextFor(page.url))
const title = computed(() => meta.title.value ?? context.value?.label ?? 'Up')
const section = computed(() => meta.section.value ?? context.value?.section)
const icon = computed(() => navIcon(meta.icon.value ?? context.value?.icon ?? 'grille'))

const fil = computed<EtapeFil[]>(() => breadcrumbFor(context.value, section.value, title.value))

const { entries, footerEntries } = useNavEntries()
const notifications = useInboxNotifications()
const drawerGroups = computed(() => groupNavEntries(entries.value, NAV_RUBRIQUES))

// The tab bar shows the first four entries; "More" opens the drawer and is the
// current tab whenever none of them is (Settings, account...).
const moreCurrent = computed(() => !entries.value.slice(0, 4).some(e => isCurrentNav(e.href, page.url)))

const { user } = useAuth()
const accountHref = route('profile.edit')
const logout = () => {
    mobileMenuOpen.value = false
    router.post('/logout')
}
// BlocCompte's account link is the design system's; close the drawer when it is used.
const closeOnLink = (event: MouseEvent) => {
    if ((event.target as HTMLElement).closest('a')) mobileMenuOpen.value = false
}

onMounted(() => {
    document.addEventListener('keydown', handleSearchShortcut)

    if (window.innerWidth < 1024) {
        sidebarOpen.value = false
    }
})

onUnmounted(() => {
    document.removeEventListener('keydown', handleSearchShortcut)
})
</script>

<template>
    <GlobalSearch v-if="searchLoaded" />
    <ZoneToasts position="haut-droite" :libelle-fermer="closeLabel" />

    <CoqueRadiank
        ref="coque"
        produit="up"
        href-accueil="/dashboard"
        :applications="APPLICATIONS"
        :fil="fil"
        :entrees="entries"
        :rubriques="NAV_RUBRIQUES"
        rubriques-ouvertes="courante"
        :titre="title"
        :rubrique="section"
        :icone="icon"
        :replie="!sidebarOpen"
        libelle-plus="More"
        libelle-evitement="Skip to content"
        :plus-ouvert="mobileMenuOpen"
        :plus-actif="moreCurrent"
        :libelles="LIBELLES"
        :notifications="notifications"
        class="font-sans text-zinc-100 selection:bg-accent-trait/30 selection:text-white"
        @rechercher="openSearch"
        @plus="mobileMenuOpen = true"
    >
        <!-- Sidebar footer: settings links, then the account block. Collapse /
             expand lives here, away from the logo row. -->
        <template #pied-menu="{ replie }">
            <div class="menu-groupe">
                <NavLinks :entries="footerEntries" :replie="replie" />
            </div>
            <AccountBlock :collapsed="replie" @expand="sidebarOpen = true" />
            <button
                type="button"
                @click="sidebarOpen = !sidebarOpen"
                :aria-label="sidebarOpen ? 'Collapse sidebar' : 'Expand sidebar'"
                :aria-expanded="sidebarOpen"
                :title="sidebarOpen ? undefined : 'Expand sidebar'"
                class="menu-lien cursor-pointer"
            >
                <Icone nom="chevron-gauche" taille="sm" :class="['transition-transform', !sidebarOpen && 'rotate-180']" />
                <span class="rk-libelle">Collapse</span>
            </button>
        </template>

        <!-- Compact header (below lg): the photo opens the account -->
        <template #photo>
            <a :href="accountHref" class="flex h-11 w-11 items-center justify-center" aria-label="My account">
                <PhotoProfil compacte />
            </a>
        </template>

        <div class="mx-auto max-w-7xl">
            <slot />

            <!-- Thin, closable, in-flow banner — never `fixed`, so it can
                 never float over page content or sidebar nav items. -->
            <InstallPrompt />
        </div>
    </CoqueRadiank>

    <!-- ─── "More" drawer (below lg): the whole menu, which the tab bar cannot hold ─── -->
    <PanneauLateral v-model:ouvert="mobileMenuOpen" titre="Menu" cote="gauche" largeur="etroite" :libelle-fermer="closeLabel" class="lg:hidden">
        <template #entete>
            <div class="flex items-center gap-2">
                <Marque produit="up" :taille="28" />
                <span class="menu-nom">Up</span>
            </div>
        </template>

        <nav aria-label="Main" class="flex flex-col gap-5">
            <div v-for="group in drawerGroups" :key="group.titre ?? 'top'" class="menu-groupe">
                <p v-if="group.titre" class="menu-rubrique rk-menu-groupe-titre">{{ group.titre }}</p>
                <NavLinks :entries="group.liens" @navigate="mobileMenuOpen = false" />
            </div>
            <div class="menu-groupe">
                <NavLinks :entries="footerEntries" @navigate="mobileMenuOpen = false" />
            </div>
        </nav>

        <template #pied>
            <div class="w-full">
                <div @click="closeOnLink">
                    <BlocCompte
                        :nom="user?.name ?? ''"
                        en-ligne
                        :href-compte="accountHref"
                        :theme="themeChoice"
                        :libelles="{
                            compte: 'Account',
                            ouvrir: 'Open the account menu',
                            apparence: 'Appearance',
                            clair: 'Light',
                            sombre: 'Dark',
                            systeme: 'System',
                            monCompte: 'My account',
                            deconnexion: 'Log Out',
                        }"
                        initiales=""
                        @update:theme="setTheme"
                        @deconnexion="logout"
                    />
                </div>
            </div>
        </template>
    </PanneauLateral>
</template>
