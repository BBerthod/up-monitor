// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { impactSummary, type MilestoneImpact } from './milestones.ts'

const impact = (overrides: Partial<MilestoneImpact> = {}): MilestoneImpact => ({
    metric: 'clicks',
    before: 120,
    after: 180,
    delta_pct: 50,
    verdict: 'clear',
    computed_at: '2026-11-11T04:30:00+00:00',
    ...overrides,
})

describe('impactSummary', () => {
    test('a clear effect shows the values, the signed change and the verdict', () => {
        assert.deepEqual(impactSummary(impact()), { text: 'Clicks: 120 → 180 (+50%) · clear effect', tone: 'secondary' })
    })

    test('weak and no visible effect', () => {
        assert.equal(impactSummary(impact({ delta_pct: 11.79, verdict: 'weak' })).text, 'Clicks: 120 → 180 (+11.8%) · weak effect')
        assert.equal(impactSummary(impact({ after: 121, delta_pct: 0.83, verdict: 'none' })).text, 'Clicks: 120 → 121 (+0.8%) · no visible effect')
        assert.equal(impactSummary(impact({ after: 120, delta_pct: 0, verdict: 'none' })).text, 'Clicks: 120 → 120 (0%) · no visible effect')
    })

    test('a drop keeps its minus sign and the same neutral tone', () => {
        const summary = impactSummary(impact({ before: 200, after: 100, delta_pct: -50 }))

        assert.equal(summary.text, 'Clicks: 200 → 100 (-50%) · clear effect')
        assert.equal(summary.tone, 'secondary')
    })

    test('an unreadable measure shows no percentage', () => {
        assert.deepEqual(
            impactSummary(impact({ before: 4, after: 9, delta_pct: null, verdict: 'unreadable' })),
            { text: 'Clicks: 4 → 9 · too little data to read', tone: 'muted' },
        )
    })

    test('integers get a thousands separator', () => {
        assert.equal(
            impactSummary(impact({ metric: 'impressions', before: 12345, after: 1234567, delta_pct: 9900, verdict: 'clear' })).text,
            'Impressions: 12,345 → 1,234,567 (+9,900%) · clear effect',
        )
    })

    test('ctr is a percentage with one decimal, position a number with one decimal', () => {
        assert.equal(
            impactSummary(impact({ metric: 'ctr', before: 0.01, after: 0.015, delta_pct: 50 })).text,
            'CTR: 1.0% → 1.5% (+50%) · clear effect',
        )
        assert.equal(
            impactSummary(impact({ metric: 'position', before: 12.5, after: 10, delta_pct: -20 })).text,
            'Position: 12.5 → 10.0 (-20%) · clear effect',
        )
    })

    test('missing values read n/a', () => {
        assert.equal(
            impactSummary(impact({ before: null, after: null, delta_pct: null, verdict: 'unreadable' })).text,
            'Clicks: n/a → n/a · too little data to read',
        )
    })
})
