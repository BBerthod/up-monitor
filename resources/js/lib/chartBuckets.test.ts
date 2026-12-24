// Run with `npm run test:unit` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import {
    bucketPoints,
    downPeriods,
    ensureUniqueLabels,
    maxBucketsForWidth,
} from './chartBuckets.ts'

const minute = 60_000
const baseTs = Date.UTC(2026, 10, 10, 12, 0, 0)
const formatHm = (ts: number) => {
    const d = new Date(ts)
    return `${String(d.getUTCHours()).padStart(2, '0')}:${String(d.getUTCMinutes()).padStart(2, '0')}`
}

describe('maxBucketsForWidth', () => {
    test('gives each point 24 px of plot, the 70 px of axis margins left out, and keeps at least 2', () => {
        assert.equal(maxBucketsForWidth(800), 30)
        assert.equal(maxBucketsForWidth(340), 11)
        assert.equal(maxBucketsForWidth(1100), 42)
        assert.equal(maxBucketsForWidth(100), 2)
        assert.equal(maxBucketsForWidth(0), 2)
        assert.equal(maxBucketsForWidth(-50), 2)
        assert.equal(maxBucketsForWidth(Number.NaN), 2)
    })

    test('accepts another slot width', () => {
        assert.equal(maxBucketsForWidth(800, 73), 10)
    })
})

describe('ensureUniqueLabels', () => {
    test('leaves already unique labels unchanged', () => {
        assert.deepEqual(ensureUniqueLabels(['12:00', '12:05', '12:10']), ['12:00', '12:05', '12:10'])
    })

    test('disambiguates repeated labels with invisible padding, in order', () => {
        assert.deepEqual(ensureUniqueLabels(['Nov 10', 'Nov 10', 'Nov 10', 'Nov 11']), [
            'Nov 10',
            'Nov 10\u200B',
            'Nov 10\u200B\u200B',
            'Nov 11',
        ])
    })

    test('avoids colliding with an already padded label', () => {
        assert.deepEqual(ensureUniqueLabels(['Nov 10', 'Nov 10\u200B', 'Nov 10']), [
            'Nov 10',
            'Nov 10\u200B',
            'Nov 10\u200B\u200B',
        ])
    })
})

describe('bucketPoints', () => {
    test('returns an empty list for empty input', () => {
        assert.deepEqual(bucketPoints([], 10, formatHm), [])
    })

    test('does not group when point count is at or below the threshold', () => {
        const points = [
            { timestamp: baseTs, value: 100, down: false },
            { timestamp: baseTs + minute, value: 250, down: true },
            { timestamp: baseTs + 2 * minute, value: 150, down: false },
        ]
        const out = bucketPoints(points, 5, formatHm)

        assert.equal(out.length, 3)
        assert.deepEqual(
            out.map((b) => ({ nom: b.nom, value: b.value, max: b.max, down: b.down, count: b.count })),
            [
                { nom: '12:00', value: 100, max: 100, down: false, count: 1 },
                { nom: '12:01', value: 250, max: 250, down: true, count: 1 },
                { nom: '12:02', value: 150, max: 150, down: false, count: 1 },
            ],
        )
    })

    test('groups consecutive points when above the threshold, keeping max and start timestamp', () => {
        const points = Array.from({ length: 10 }, (_, i) => ({
            timestamp: baseTs + i * minute,
            value: (i + 1) * 10,
        }))
        const out = bucketPoints(points, 5, formatHm)

        assert.equal(out.length, 5)
        assert.deepEqual(
            out.map((b) => b.nom),
            ['12:00', '12:02', '12:04', '12:06', '12:08'],
        )
        assert.deepEqual(
            out.map((b) => b.value),
            [15, 35, 55, 75, 95],
        )
        assert.deepEqual(
            out.map((b) => b.max),
            [20, 40, 60, 80, 100],
        )
        assert.deepEqual(
            out.map((b) => b.count),
            [2, 2, 2, 2, 2],
        )
    })

    test('computes weighted average and preserves pre-aggregated max', () => {
        const points = [
            { timestamp: baseTs, value: 100, weight: 3, max: 180 },
            { timestamp: baseTs + minute, value: 300, weight: 1, max: 420 },
            { timestamp: baseTs + 2 * minute, value: 50, weight: 2, max: 90 },
            { timestamp: baseTs + 3 * minute, value: 150, weight: 2, max: 200 },
        ]
        const out = bucketPoints(points, 2, formatHm)

        assert.equal(out.length, 2)
        // (100 * 3 + 300 * 1) / 4 = 150
        assert.equal(out[0]!.value, 150)
        assert.equal(out[0]!.max, 420)
        // (50 * 2 + 150 * 2) / 4 = 100
        assert.equal(out[1]!.value, 100)
        assert.equal(out[1]!.max, 200)
    })

    test('propagates down state if any point in a bucket is down', () => {
        const points = [
            { timestamp: baseTs, value: 100, down: false },
            { timestamp: baseTs + minute, value: 120, down: false },
            { timestamp: baseTs + 2 * minute, value: 90, down: false },
            { timestamp: baseTs + 3 * minute, value: 500, down: true },
            { timestamp: baseTs + 4 * minute, value: 110, down: false },
            { timestamp: baseTs + 5 * minute, value: 105, down: false },
        ]
        const out = bucketPoints(points, 3, formatHm)

        assert.deepEqual(
            out.map((b) => b.down),
            [false, true, false],
        )
    })

    test('guarantees unique bucket names even when start dates format identically', () => {
        const points = Array.from({ length: 6 }, (_, i) => ({
            timestamp: baseTs + i * 10_000, // all within 12:00
            value: 100 + i,
        }))
        const out = bucketPoints(points, 3, formatHm)

        assert.equal(out.length, 3)
        assert.equal(new Set(out.map((b) => b.nom)).size, 3)
        assert.deepEqual(
            out.map((b) => b.nom),
            ['12:00', '12:00\u200B', '12:00\u200B\u200B'],
        )
        assert.ok(out.every((b) => !b.nom.includes('(')))
    })

    test('resolves collisions with the fine formatter, only for the colliding buckets', () => {
        const day = 86_400_000
        const start = Date.UTC(2026, 5, 1)
        const points = Array.from({ length: 12 }, (_, i) => ({ timestamp: start + i * day, value: i }))
        const coarse = (ts: number) => `Jun '${String(new Date(ts).getUTCFullYear()).slice(-2)}`
        const fine = (ts: number) => `Jun ${new Date(ts).getUTCDate()}`
        const out = bucketPoints(points, 4, coarse, fine)

        assert.deepEqual(
            out.map((b) => b.nom),
            ['Jun 1', 'Jun 4', 'Jun 7', 'Jun 10'],
        )
    })

    test('keeps the coarse label for buckets that do not collide', () => {
        const hour = 3_600_000
        const points = [
            { timestamp: baseTs, value: 1 },
            { timestamp: baseTs + hour, value: 2 },
            { timestamp: baseTs + 24 * hour, value: 3 },
            { timestamp: baseTs + 25 * hour, value: 4 },
        ]
        const day = (ts: number) => `D${new Date(ts).getUTCDate()}`
        const fine = (ts: number) => `D${new Date(ts).getUTCDate()} ${formatHm(ts)}`
        const out = bucketPoints(points, 3, day, fine)
        assert.equal(out.length, 3)
        assert.ok(new Set(out.map((b) => b.nom)).size === 3)
        assert.ok(out.every((b) => !b.nom.includes('(')))
    })

    test('falls back to invisible padding when the fine formatter still collides', () => {
        const points = Array.from({ length: 6 }, (_, i) => ({ timestamp: baseTs + i * 10_000, value: i }))
        const out = bucketPoints(points, 3, formatHm, formatHm)
        assert.deepEqual(
            out.map((b) => b.nom),
            ['12:00', '12:00\u200B', '12:00\u200B\u200B'],
        )
    })

    test('180 daily points in 12 buckets never show a generated suffix', () => {
        const day = 86_400_000
        const start = Date.UTC(2026, 0, 1)
        const points = Array.from({ length: 180 }, (_, i) => ({ timestamp: start + i * day, value: i }))
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
        const coarse = (ts: number) => {
            const d = new Date(ts)
            return `${months[d.getUTCMonth()]} '${String(d.getUTCFullYear()).slice(-2)}`
        }
        const fine = (ts: number) => {
            const d = new Date(ts)
            return `${months[d.getUTCMonth()]} ${d.getUTCDate()}`
        }
        const out = bucketPoints(points, 12, coarse, fine)

        assert.equal(out.length, 12)
        assert.ok(out.every((b) => !b.nom.includes('(')))
        assert.equal(new Set(out.map((b) => b.nom)).size, 12)
    })
})

describe('downPeriods', () => {
    test('groups consecutive down buckets into unlabeled periods', () => {
        const points = [
            { timestamp: baseTs, value: 100, down: false },
            { timestamp: baseTs + minute, value: 500, down: true },
            { timestamp: baseTs + 2 * minute, value: 600, down: true },
            { timestamp: baseTs + 3 * minute, value: 120, down: false },
            { timestamp: baseTs + 4 * minute, value: 700, down: true },
        ]
        const buckets = bucketPoints(points, 10, formatHm)
        assert.deepEqual(downPeriods(buckets), [
            { debut: '12:01', fin: '12:02' },
            { debut: '12:04', fin: '12:04' },
        ])
    })

    test('returns an empty list when no bucket is down', () => {
        const points = [
            { timestamp: baseTs, value: 100, down: false },
            { timestamp: baseTs + minute, value: 120, down: false },
        ]
        assert.deepEqual(downPeriods(bucketPoints(points, 10, formatHm)), [])
    })
})
