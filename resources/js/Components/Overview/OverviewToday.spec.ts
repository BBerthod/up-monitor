import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn(), reload: vi.fn() },
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}))

import OverviewToday from '@/Components/Overview/OverviewToday.vue'
import type { TriageItemData } from '@/Components/Triage/TriageItem.vue'

const item = (id: number): TriageItemData => ({
    id,
    severity: 'warning',
    type: 'health_drop',
    domain: 'availability',
    title: `Health dropped ${id}`,
    display_title: `Health dropped on Example ${id}`,
    site: { id: 4, name: 'Example' },
    detected_at: new Date(Date.now() - 3 * 3_600_000).toISOString(),
    impact_score: 72,
    fix_url: `/insights/${id}/fix`,
    acknowledge_url: `/insights/${id}/acknowledge`,
})

const hours = Array.from({ length: 24 }, (_, i) => ({
    hour: new Date(Date.UTC(2026, 11, 9, 15 + i)).toISOString(),
    avg_ms: i % 5 === 0 ? null : 120 + i,
}))

const props = (over: Record<string, unknown> = {}) => ({
    statusSummary: {
        level: 'critical',
        headline: '1 monitor down: Example · 2 critical issues need attention',
        segments: [
            { text: '1 monitor down: Example', tone: 'critical' },
            { text: '2 critical issues need attention', tone: 'critical' },
        ],
        monitors_total: 5,
        monitors_up: 4,
        monitors_down: 1,
        monitors_pending: 0,
        critical: 2,
        warnings: 3,
    },
    updatedAgo: '12s ago',
    triageFeed: {
        items: [item(1), item(2), item(3), item(4)],
        counts: { total: 6, critical: 2, domains: { seo_business: 4 } },
        breakdown: { warnings: 3, info_opportunity: 7 },
    },
    domainHealth: {
        availability: { monitors_total: 5, monitors_up: 4, incidents_open: 2, uptime_30d: 99.9 },
        seo_business: {
            health_avg: 88,
            quick_wins: 3,
            seo_trend_counts: { strong_up: 1, up: 2, stable: 3, down: 4, strong_down: 5, insufficient_data: 6 },
        },
        infrastructure: {
            servers_total: 2,
            servers_silent: 1,
            worst_server: { id: 1, name: 'server-1', cpu: 9.8, ram: 29.1, disk: 51, load_1: 0.42, thresholds: { cpu_warning: 90, cpu_critical: 97, ram_warning: 88, ram_critical: 95, disk_warning: 85, disk_critical: 92 } },
        },
        alerting: { channels_active: 2, last_notification_at: new Date(Date.now() - 3 * 86_400_000).toISOString(), failures_24h: 1 },
    },
    healthPortfolio: {
        sites: [
            { monitor_id: 1, site: 'example.com', name: 'Example', status: 'down', down_since: new Date(Date.now() - 48 * 60_000).toISOString(), score: 91, uptime_30d: 99.98, timeline: [{ date: '2026-12-09', status: 'up', uptime: 100, incidents: 0 }] },
            { monitor_id: 2, site: 'example.org', name: 'Other', score: 55, uptime_30d: 97.1, timeline: [] },
        ],
    },
    slaTarget: 99.9,
    slaCurrent: 99.98,
    slaPrevious: 99.9,
    overviewSeries: {
        response_time_24h: hours,
        server_cpu_24h: hours.map((h) => ({ hour: h.hour, avg: h.avg_ms === null ? null : h.avg_ms / 10 })),
        incidents_7d: [1, 0, 2, 0, 1, 3, 3].map((count, i) => ({ date: `2026-12-${String(i + 4).padStart(2, '0')}`, count })),
        channel_types: ['email', 'slack'],
    },
    ...over,
})

const mountToday = (over: Record<string, unknown> = {}) => mount(OverviewToday, { props: props(over) as never })

describe('OverviewToday', () => {
    it('opens on the state: what is down, since when, and where to go', () => {
        const wrapper = mountToday()

        expect(wrapper.get('[data-testid="global-state"]').text()).toBe('1 monitor down')
        expect(wrapper.get('[data-testid="overview-band"]').text().replace(/\s+/g, ' ')).toContain('4 of 5 monitors up · 2 critical alerts open · updated 12s ago')
        const row = wrapper.get('[data-testid="monitors-down"] a')
        expect(row.attributes('href')).toBe('/monitors/1')
        expect(row.text()).toContain('Example')
        expect(row.text()).toContain('Down for 48 min')
        expect(wrapper.get('a[href="/inbox?severity=critical"]').text()).toBe('Critical alerts')
    })

    it('lists at most three items, the total badge, the overflow line and the inbox link', () => {
        const wrapper = mountToday()
        const panel = wrapper.get('section[aria-label="To address"]')

        expect(panel.text()).toContain('To address')
        expect(panel.text()).toContain('6')
        expect(panel.text()).toContain('Health dropped on Example 1')
        expect(panel.text()).toContain('Health dropped on Example 3')
        expect(panel.text()).not.toContain('Health dropped on Example 4')
        expect(panel.get('a[href="/inbox"]').text()).toBe('Open inbox')
    })

    it('counts what the list leaves out, by severity, without the alerts it already shows', () => {
        const wrapper = mountToday({
            triageFeed: {
                items: [{ ...item(1), severity: 'critical' }, { ...item(2), severity: 'critical' }, item(3)],
                counts: { total: 12, critical: 7, domains: {} },
                breakdown: { warnings: 5, info_opportunity: 7 },
            },
        })

        expect(wrapper.get('section[aria-label="To address"]').text()).toContain('5 more critical · 4 more warnings · 7 info')
    })

    it('leaves the list out when nothing needs addressing: the state above already says so', () => {
        const wrapper = mountToday({
            triageFeed: { items: [], counts: { total: 0, critical: 0, domains: {} }, breakdown: { warnings: 0, info_opportunity: 0 } },
        })

        expect(wrapper.find('section[aria-label="To address"]').exists()).toBe(false)
        expect(wrapper.find('a[href="/inbox"]').exists()).toBe(false)
    })

    it('renders the availability tile with the gap to the previous month', () => {
        const tile = mountToday().get('[data-testid="tile-availability"]')

        expect(tile.get('[data-testid="sla-current"]').text()).toBe('99.98')
        expect(tile.get('[data-testid="sla-delta"]').text()).toBe('+0.08 pt')
        expect(tile.get('[data-testid="monitor-counts"]').text().replace(/\s+/g, '')).toBe('Up4Down1')
    })

    it('says so in the warning tone when under the target', () => {
        const tile = mountToday({ slaCurrent: 99.5, slaPrevious: 99.9 }).get('[data-testid="tile-availability"]')

        expect(tile.get('[data-testid="sla-line"]').classes()).toContain('text-[var(--alerte)]')
        expect(tile.get('[data-testid="sla-line"]').text()).toBe('Below the 99.90% target')
        expect(tile.get('[data-testid="sla-delta"]').text()).toBe('−0.40 pt')
    })

    it('keeps the figure calm and the target line plain when the target is met', () => {
        const tile = mountToday().get('[data-testid="tile-availability"]')

        expect(tile.get('[data-testid="sla-line"]').classes()).not.toContain('text-[var(--alerte)]')
        expect(tile.get('[data-testid="sla-line"]').text()).toBe('Above the 99.90% target')
    })

    it('draws seven bare bars with the weekday under each and the values in the name', () => {
        const bars = mountToday().get('[data-testid="tile-alerts"] [role="img"]')

        expect(bars.attributes('aria-label')).toBe(
            'Incidents over the last 7 days: Fri 1, Sat 0, Sun 2, Mon 0, Tue 1, Wed 3, Thu 3',
        )
        expect(bars.findAll('i')).toHaveLength(7)
    })

    it('keeps the hours without a measure as null in the response time and CPU charts', () => {
        const wrapper = mountToday()
        const response = wrapper.getComponent({ name: 'GraphAire' }).props('donnees') as Array<{ valeurs: { ms: number | null } }>
        const cpu = wrapper.getComponent({ name: 'Sparkline' }).props('donnees') as Array<{ valeurs: { cpu: number | null } }>

        expect(response).toHaveLength(24)
        expect(response[0]!.valeurs.ms).toBeNull()
        expect(response[1]!.valeurs.ms).toBe(121)
        expect(cpu).toHaveLength(24)
        expect(cpu[5]!.valeurs.cpu).toBeNull()
    })

    it('leaves the hour labels of the response time axis to the chart', () => {
        const card = mountToday().get('[data-testid="chart-response"]')

        expect(card.find('.overview-x-ticks').exists()).toBe(false)
        expect(card.findAll('.rk-graph-etiquette-ancre').length).toBeGreaterThan(0)
    })

    it('drops the homepage suffix only for a site with a single row', () => {
        const sites = [
            { monitor_id: 1, site: 'solo.example.com', name: 'Solo — homepage', score: 90, uptime_30d: 100, timeline: [] },
            { monitor_id: 2, site: 'charlie.example.com', name: 'Charlie — homepage', score: 80, uptime_30d: 100, timeline: [] },
            { monitor_id: 3, site: 'charlie.example.com', name: 'Charlie — api', score: 70, uptime_30d: 100, timeline: [] },
        ]
        const wrapper = mountToday({ healthPortfolio: { sites } })
        const names = wrapper.findAll('[data-testid="monitors-to-watch"] .monitor-name').map((s) => s.text())

        expect(names).toEqual(['Solo', 'Charlie — homepage', 'Charlie — api'])
    })

    it('leaves the gap badge out when there is no previous month', () => {
        const tile = mountToday({ slaPrevious: null }).get('[data-testid="tile-availability"]')

        expect(tile.find('[data-testid="sla-delta"]').exists()).toBe(false)
        expect(tile.get('[data-testid="sla-current"]').text()).toBe('99.98')
    })

    it('renders the SEO tile with the six levels and the quick wins link', () => {
        const tile = mountToday().get('[data-testid="tile-seo"]')

        expect(tile.text()).toContain('88')
        expect(tile.text()).toContain('/ 100 average health')
        for (const label of ['Strong rise', 'Rise', 'Stable', 'Drop', 'Strong drop', 'Insufficient data']) {
            expect(tile.text()).toContain(label)
        }
        expect(tile.get('a[href="/striking-distance"]').text()).toBe('3 quick wins')
    })

    it('renders the infrastructure tile with three meters, load and servers without recent data', () => {
        const tile = mountToday().get('[data-testid="tile-infrastructure"]')
        const meters = tile.findAll('[role="meter"]')

        expect(meters.map((m) => m.attributes('aria-label'))).toEqual(['CPU: 9.8%', 'RAM: 29.1%', 'Disk: 51.0%'])
        expect(tile.text()).toContain('server-1')
        expect(tile.text()).toContain('Load average 0.42')
        expect(tile.text()).toContain('1 server without recent data')
    })

    it('points to the servers page when there is no server', () => {
        const tile = mountToday({
            domainHealth: { ...props().domainHealth, infrastructure: { servers_total: 0, servers_silent: 0, worst_server: null } },
            overviewSeries: { ...props().overviewSeries, server_cpu_24h: [] },
        }).get('[data-testid="tile-infrastructure"]')

        expect(tile.find('[role="meter"]').exists()).toBe(false)
        expect(tile.get('a[href="/servers"]').exists()).toBe(true)
    })

    it('renders the incidents tile: notifying, open incidents, channel types, last notification and failures', () => {
        const tile = mountToday().get('[data-testid="tile-alerts"]')

        expect(tile.text()).toContain('Notifying')
        expect(tile.text()).toContain('2')
        expect(tile.text()).toContain('open now')
        expect(tile.text()).toContain('Sent by Email, Slack')
        expect(tile.text()).toContain('Last notification 3d ago')
        expect(tile.text()).toContain('1 failed notification in 24 h')
    })

    it('says there is no channel without an active channel and no notification yet', () => {
        const tile = mountToday({
            domainHealth: {
                ...props().domainHealth,
                alerting: { channels_active: 0, last_notification_at: null, failures_24h: 0 },
            },
        }).get('[data-testid="tile-alerts"]')

        expect(tile.text()).toContain('No channel')
        expect(tile.text()).toContain('No notification yet')
        expect(tile.text()).not.toContain('failed notification')
    })

    it('renders the charts, then the monitors to watch with their uptime and score', () => {
        const wrapper = mountToday()

        expect(wrapper.get('[data-testid="chart-response"]').text()).toContain('ms, 24 h average')
        expect(wrapper.get('[data-testid="chart-severity"]').text()).toContain('Alerts by severity')
        const watch = wrapper.get('[data-testid="monitors-to-watch"]')
        expect(watch.text()).toContain('99.98%')
        expect(watch.text()).toContain('97.10%')
        expect(watch.find('[aria-label="Health score 55 out of 100"]').exists()).toBe(true)
        expect(watch.get('a[href="/monitors"]').text()).toBe('All monitors')
    })

    it('stays calm when everything is up: no list, only the way to the night view', () => {
        const wrapper = mountToday({
            statusSummary: { ...props().statusSummary, level: 'ok', monitors_up: 5, monitors_down: 0, critical: 0, warnings: 0 },
            healthPortfolio: { sites: [] },
        })
        const band = wrapper.get('[data-testid="overview-band"]')

        expect(band.get('[data-testid="global-state"]').text()).toBe('All 5 monitors up')
        expect(band.text()).toContain('Nothing needs attention')
        expect(band.findAll('a').map((a) => a.attributes('href'))).toEqual(['/night'])
    })

    it('colours each slice of the severity donut from its own category', () => {
        const wrapper = mountToday()
        const html = wrapper.get('[data-testid="chart-severity"]').html()

        expect(wrapper.getComponent({ name: 'GraphBeignet' }).props('series')).toHaveLength(1)

        expect(html).toContain('var(--etat-erreur)')
        expect(html).toContain('var(--etat-avert)')
        expect(html).toContain('var(--teinte-ardoise)')
    })
})
