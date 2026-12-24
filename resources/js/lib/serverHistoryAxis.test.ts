// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { buildXLabels, formatLoadTick, loadScale, metricScaleMax, xLabelCount } from './serverHistoryAxis.ts'

const stamps = Array.from({ length: 48 }, (_, i) => Date.UTC(2026, 11, 1) + i * 30 * 60_000)

describe('serverHistoryAxis', () => {
    test('shows fewer X labels on a narrow chart than on a wide one', () => {
        assert.equal(xLabelCount(240, '24h', 288), 3)
        assert.equal(xLabelCount(1300, '24h', 288), 8)
    })

    test('keeps at least two labels and never more than the points', () => {
        assert.equal(xLabelCount(50, '24h', 288), 2)
        assert.equal(xLabelCount(1300, '24h', 3), 3)
        assert.equal(xLabelCount(1300, '24h', 1), 1)
    })

    test('leaves a longer slot to date labels', () => {
        assert.ok(xLabelCount(420, '30d', 100) < xLabelCount(420, '24h', 100))
    })

    test('never lets two labels sit closer than 70 px', () => {
        for (const chartW of [240, 360, 700, 1300]) {
            const labels = buildXLabels(stamps, '24h', chartW, 40)
            for (let i = 1; i < labels.length; i++) {
                assert.ok(labels[i].x - labels[i - 1].x >= 70, `chartW ${chartW}`)
            }
        }
    })

    test('anchors the first label at the start and the last at the end', () => {
        const labels = buildXLabels(stamps, '24h', 700, 40)
        assert.equal(labels[0].x, 40)
        assert.equal(labels[0].anchor, 'start')
        assert.equal(labels[labels.length - 1].x, 740)
        assert.equal(labels[labels.length - 1].anchor, 'end')
        assert.ok(labels.slice(1, -1).every((l) => l.anchor === 'middle'))
    })

    test('formats date labels for 7 d', () => {
        const labels = buildXLabels([Date.UTC(2026, 11, 1, 12), Date.UTC(2026, 11, 8, 12)], '7d', 700, 40)
        assert.match(labels[0].label, /^Dec \d+$/)
    })

    test('returns nothing without points', () => {
        assert.deepEqual(buildXLabels([], '24h', 700, 40), [])
    })

    test('scales percentages on 0-100 whatever the values', () => {
        assert.equal(metricScaleMax('cpu', [2, 10]), 100)
        assert.equal(metricScaleMax('disk', [95, 99]), 100)
        assert.equal(metricScaleMax('ram', [40]), 100)
    })

    test('scales load on a round maximum of at least 1', () => {
        assert.equal(metricScaleMax('load1', [0.5, 2.5]), 4)
        assert.equal(metricScaleMax('load1', []), 1)
        assert.equal(metricScaleMax('load1', [0]), 1)
        assert.equal(metricScaleMax('load1', [1.2]), 2)
    })

    test('gives the load scale 2 to 3 readable ticks', () => {
        assert.deepEqual(loadScale([0.3]), { max: 1, ticks: [0, 0.5, 1] })
        assert.deepEqual(loadScale([1.5]), { max: 2, ticks: [0, 1, 2] })
        assert.deepEqual(loadScale([3.2]), { max: 4, ticks: [0, 2, 4] })
        assert.deepEqual(loadScale([4.5]), { max: 5, ticks: [0, 5] })
        assert.deepEqual(loadScale([7]), { max: 8, ticks: [0, 4, 8] })
        assert.deepEqual(loadScale([9]), { max: 10, ticks: [0, 5, 10] })
        assert.deepEqual(loadScale([35]), { max: 40, ticks: [0, 20, 40] })
    })

    test('never cuts the data off and keeps ticks inside the scale', () => {
        for (const peak of [0.01, 1, 1.01, 2, 3, 5, 6, 8.5, 10, 11, 99, 120]) {
            const { max, ticks } = loadScale([peak])
            assert.ok(max >= peak, `peak ${peak}`)
            assert.ok(ticks.length >= 2 && ticks.length <= 4, `peak ${peak}`)
            assert.equal(ticks[0], 0)
            assert.equal(ticks[ticks.length - 1], max)
        }
    })

    test('formats load ticks with one decimal at most', () => {
        assert.equal(formatLoadTick(0), '0')
        assert.equal(formatLoadTick(0.5), '0.5')
        assert.equal(formatLoadTick(4), '4')
    })
})
