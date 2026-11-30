// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import {
    EFFORT_TONE,
    groupByKind,
    impactTone,
    isStale,
    lastRunLabel,
    seenSince,
    splitByStatus,
    type Recommendation,
} from './recommendations.ts'

const rec = (over: Partial<Recommendation> = {}): Recommendation => ({
    id: 1,
    site_id: 3,
    site_alias: 'alpha',
    kind: 'problem',
    facet: null,
    title: 'Thin category pages',
    detail: null,
    evidence: null,
    impact: 'high',
    effort: 'low',
    status: 'open',
    status_changed_at: null,
    first_seen_on: '2026-11-02',
    last_seen_on: '2026-11-09',
    source_run_id: '2026-w46',
    vikunja_task_id: null,
    tascinx_item_id: null,
    card: null,
    kanban_url: null,
    ...over,
})

describe('groupByKind', () => {
    test('orders problem, action, opportunity and keeps input order inside a group', () => {
        const groups = groupByKind([
            rec({ id: 1, kind: 'opportunity' }),
            rec({ id: 2, kind: 'action' }),
            rec({ id: 3, kind: 'problem' }),
            rec({ id: 4, kind: 'action' }),
        ])
        assert.deepEqual(
            groups.map((g) => [g.kind, g.items.map((r) => r.id)]),
            [
                ['problem', [3]],
                ['action', [2, 4]],
                ['opportunity', [1]],
            ],
        )
    })

    test('leaves empty groups out', () => {
        assert.deepEqual(groupByKind([rec({ kind: 'action' })]).map((g) => g.kind), ['action'])
        assert.deepEqual(groupByKind([]), [])
    })
})

describe('splitByStatus', () => {
    test('separates open from done and dismissed', () => {
        const { open, closed } = splitByStatus([
            rec({ id: 1, status: 'open' }),
            rec({ id: 2, status: 'done' }),
            rec({ id: 3, status: 'dismissed' }),
        ])
        assert.deepEqual(open.map((r) => r.id), [1])
        assert.deepEqual(closed.map((r) => r.id), [2, 3])
    })
})

describe('seenSince', () => {
    test('first and last sighting', () => {
        assert.equal(seenSince(rec(), '2026-11-11'), 'First seen Nov 2 · last seen Nov 9')
    })

    test('stale after more than 8 days', () => {
        assert.equal(seenSince(rec(), '2026-11-18'), 'Not seen since Nov 9')
        assert.equal(seenSince(rec({ last_seen_on: '2026-11-02' }), '2026-11-11'), 'Not seen since Nov 2')
    })

    test('exactly 8 days is not stale yet', () => {
        assert.equal(isStale(rec({ last_seen_on: '2026-11-03' }), '2026-11-11'), false)
        assert.equal(isStale(rec({ last_seen_on: '2026-11-02' }), '2026-11-11'), true)
    })

    test('adds the year when it differs from the reference year', () => {
        assert.equal(
            seenSince(rec({ first_seen_on: '2025-12-30', last_seen_on: '2026-01-02' }), '2026-01-05'),
            'First seen Dec 30, 2025 · last seen Jan 2',
        )
    })
})

describe('lastRunLabel', () => {
    test('run date and id', () => {
        assert.equal(lastRunLabel({ run_id: '2026-w46', seen_on: '2026-11-09' }), 'Last analysis: Nov 9, 2026 · run 2026-w46')
    })

    test('no run', () => {
        assert.equal(lastRunLabel(null), 'No analysis yet')
    })
})

describe('tones', () => {
    test('a high impact is calm, never warning or danger', () => {
        assert.equal(impactTone('high'), 'info')
        assert.equal(impactTone('medium'), 'neutre')
        assert.equal(impactTone('low'), 'attenue')
        assert.equal(EFFORT_TONE, 'attenue')
    })
})
