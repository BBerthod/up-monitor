import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { alertsLabel, matchesSite, monitorsLabel, needsAttention, siteState, siteTypeLabel, worstFirst } from './sites.ts'

const site = (alias: string, down = 0, critical = 0, warning = 0) => ({
    alias, primary_domain: `${alias.toLowerCase()}.example.com`, organization: null,
    monitors_down: down, alerts_critical: critical, alerts_warning: warning,
})

describe('sites list', () => {
    test('puts what is broken first and keeps the alphabetical order of the rest', () => {
        const sorted = worstFirst([site('Alpha'), site('Beta', 0, 0, 4), site('Gamma', 0, 1), site('Delta', 1), site('Epsilon')])
        assert.deepEqual(sorted.map((s) => s.alias), ['Delta', 'Gamma', 'Beta', 'Alpha', 'Epsilon'])
    })

    test('a warning alone does not call for attention', () => {
        assert.equal(needsAttention(site('A', 0, 0, 9)), false)
        assert.equal(needsAttention(site('A', 0, 1)), true)
        assert.equal(needsAttention(site('A', 1)), true)
    })

    test('searches the name, the domain and the organization, accents ignored', () => {
        const cafe = { alias: 'Café Horizon', primary_domain: 'cafe.example.com', organization: 'Studio' }
        assert.equal(matchesSite(cafe, 'cafe studio'), true)
        assert.equal(matchesSite(cafe, 'example.com'), true)
        assert.equal(matchesSite(cafe, ''), true)
        assert.equal(matchesSite(cafe, 'atelier'), false)
    })

    test('one state per site, the worst thing first', () => {
        const row = (over: object) => ({ ...site('A'), is_active: true, tracking_status: 'tracked' as const, monitors_count: 2, ...over })
        assert.equal(siteState(row({})).tone, 'ok')
        assert.equal(siteState(row({ alerts_warning: 1 })).tone, 'warning')
        assert.equal(siteState(row({ alerts_critical: 1, alerts_warning: 1 })).label, 'Critical alerts open')
        assert.equal(siteState(row({ monitors_down: 1, alerts_critical: 1, tracking_status: 'paused' as const })).label, 'Down')
        assert.equal(siteState(row({ tracking_status: 'paused' as const, alerts_critical: 1 })).label, 'Paused')
        assert.equal(siteState(row({ monitors_count: 0 })).label, 'No monitor')
    })

    test('says monitors and alerts in words', () => {
        assert.equal(monitorsLabel({ monitors_count: 3, monitors_down: 1 }), '1 of 3 monitors down')
        assert.equal(monitorsLabel({ monitors_count: 1, monitors_down: 1 }), 'Monitor down')
        assert.equal(alertsLabel({ alerts_critical: 2, alerts_warning: 1 }), '2 critical, 1 warning')
        assert.equal(alertsLabel({ alerts_critical: 0, alerts_warning: 0 }), '')
    })

    test('names every technology', () => {
        assert.equal(siteTypeLabel('shopify'), 'Shopify')
        assert.equal(siteTypeLabel('astro'), 'Astro')
    })
})
