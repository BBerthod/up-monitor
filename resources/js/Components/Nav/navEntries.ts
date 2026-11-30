import { computed, h, type Component, type FunctionalComponent } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { Icone, type EntreeNav, type NomIcone } from '../../../theme/src/vue'
import { useAuth } from '@/Composables/useAuth'

// The navigation as data for the design system shell (menu, tab bar): the
// sidebar groups, in this order, are the `rubrique` values of the entries.
export const NAV_RUBRIQUES = ['Availability', 'SEO & Business', 'Infrastructure', 'Alerting']

const icons = new Map<string, Component>()

/** A catalogue Icone as a component, which is what `EntreeNav.icone` expects. */
export function navIcon(name: NomIcone): Component {
    let icon = icons.get(name)
    if (!icon) {
        // Without declared props the attrs (class, aria-hidden...) arrive as props: pass them on once.
        const render: FunctionalComponent = (attrs) => h(Icone, { ...attrs, nom: name })
        render.inheritAttrs = false
        icon = render
        icons.set(name, icon)
    }
    return icon
}

/** Screen-reader text for a count, singular or plural: `1 ongoing incident`, `2 ongoing incidents`. */
const plural = (n: number, singular: string, pluriel: string) => `${n} ${n === 1 ? singular : pluriel}`

export function useNavEntries() {
    const page = usePage()
    const { isAdmin } = useAuth()

    // Triage data from shared Inertia props — defensive: may be null (guest)
    const counts = computed(() => (page.props as any).triage?.counts ?? null)
    const totalCount = computed<number>(() => counts.value?.total ?? 0)
    const criticalCount = computed<number>(() => counts.value?.critical ?? 0)
    // Entry badges count what the page of the entry lists as needing action, with the
    // page's own criterion (TriageService::pageCounts). Entries whose page has no such
    // notion (Servers, Channels...) carry no badge.
    const pages = computed(() => (page.props as any).triage?.pages ?? null)
    const incidentCount = computed<number>(() => pages.value?.incidents ?? 0)       // ongoing incidents, as the /incidents "active" filter
    const actionPlanCount = computed<number>(() => pages.value?.action_plan ?? 0)   // actions the plan lists (total_actionable)

    const containerCount = computed<number>(() => pages.value?.containers?.total ?? 0)
    const containerCritical = computed<number>(() => pages.value?.containers?.critical ?? 0)

    // The tab bar keeps the first four entries and sends the rest to "More", so
    // the first four are the ones a phone should reach in one tap. An entry
    // without `rubrique` goes to the untitled group on top of the menu.
    const entries = computed<EntreeNav[]>(() => [
        { libelle: 'Overview', href: '/dashboard', icone: navIcon('grille') },
        { libelle: 'Monitors', href: '/monitors', icone: navIcon('activite'), rubrique: 'Availability' },
        { libelle: 'Incidents', href: '/incidents', icone: navIcon('alerte'), badge: incidentCount.value, libelleBadge: plural(incidentCount.value, 'ongoing incident', 'ongoing incidents'), rubrique: 'Availability' },
        { libelle: 'Status Pages', href: '/status-pages', icone: navIcon('globe'), rubrique: 'Availability' },
        { libelle: 'Inbox', href: '/inbox', icone: navIcon('cloche'), badge: totalCount.value, libelleBadge: plural(totalCount.value, 'open issue', 'open issues') + (criticalCount.value > 0 ? `, ${criticalCount.value} critical` : ''), critique: criticalCount.value > 0 },
        { libelle: 'Events', href: '/events', icone: navIcon('cloche'), rubrique: 'Availability' },

        { libelle: 'Sites', href: '/sites', icone: navIcon('page-web'), rubrique: 'SEO & Business' },
        { libelle: 'Action Plan', href: '/action-plan', icone: navIcon('liste-cochee'), badge: actionPlanCount.value, libelleBadge: plural(actionPlanCount.value, 'action to take', 'actions to take'), rubrique: 'SEO & Business' },
        { libelle: 'Week', href: '/week', icone: navIcon('liste-cochee'), rubrique: 'SEO & Business' },
        { libelle: 'KPI & Trends', href: '/kpi-trends', icone: navIcon('graphique'), rubrique: 'SEO & Business' },
        { libelle: 'Monitor reports', href: '/monitor-reports', icone: navIcon('liste-cochee'), rubrique: 'SEO & Business' },
        { libelle: 'Striking Distance', href: '/striking-distance', icone: navIcon('cible'), rubrique: 'SEO & Business' },

        { libelle: 'Servers', href: '/servers', icone: navIcon('serveur'), rubrique: 'Infrastructure' },
        { libelle: 'Containers', href: route('containers.index'), icone: navIcon('serveur'), badge: containerCount.value, libelleBadge: plural(containerCount.value, 'open container issue', 'open container issues'), critique: containerCritical.value > 0, rubrique: 'Infrastructure' },
        { libelle: 'Heartbeats', href: '/heartbeats', icone: navIcon('activite'), rubrique: 'Infrastructure' },
        { libelle: 'Cache Warming', href: '/warming', icone: navIcon('flamme'), rubrique: 'Infrastructure' },
        { libelle: 'Deployments', href: '/deployments', icone: navIcon('fusee'), rubrique: 'Infrastructure' },

        { libelle: 'Channels', href: '/channels', icone: navIcon('cloche-point'), rubrique: 'Alerting' },
        { libelle: 'Notification History', href: '/notification-logs', icone: navIcon('cloche-sonne'), rubrique: 'Alerting' },
        { libelle: 'Sources', href: '/sources', icone: navIcon('serveur'), rubrique: 'Alerting' },
        { libelle: 'Alert Settings', href: '/settings/alerts', icone: navIcon('reglages'), rubrique: 'Alerting' },
    ])

    // Always reachable at the foot of the sidebar, under the menu.
    const footerEntries = computed<EntreeNav[]>(() => [
        { libelle: 'Settings', href: '/settings', icone: navIcon('reglages') },
        ...(isAdmin.value ? [{ libelle: 'Users', href: '/admin/users', icone: navIcon('utilisateurs') }] : []),
        { libelle: 'Digest', href: '/digest', icone: navIcon('document') },
    ])

    return { entries, footerEntries }
}

/** The shell's notification bell: the Inbox counter (same figure as the Inbox badge), red when something is critical. */
export function useInboxNotifications() {
    const page = usePage()
    return computed(() => {
        const counts = (page.props as any).triage?.counts ?? null
        return {
            nombre: (counts?.total ?? 0) as number,
            critique: (counts?.critical ?? 0) > 0,
            href: route('inbox.index'),
        }
    })
}

/** Entries by `rubrique`, the untitled group first (same rule as the design system menu). */
export function groupNavEntries(entries: EntreeNav[], rubriques: string[]) {
    const untitled = entries.filter((e) => !e.rubrique || !rubriques.includes(e.rubrique))
    return [
        { titre: null as string | null, liens: untitled },
        ...rubriques.map((titre) => ({ titre, liens: entries.filter((e) => e.rubrique === titre) })),
    ].filter((g) => g.liens.length > 0)
}
