// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { evenIndices, fitLabelCount } from './chartAxis.ts'

describe('fitLabelCount', () => {
    test('a wide axis is capped at max, a narrow one gets fewer labels', () => {
        assert.equal(fitLabelCount(700, 60, 7), 7)
        assert.equal(fitLabelCount(254, 60, 7), 4)
        assert.equal(fitLabelCount(180, 64, 6), 2)
    })

    test('never fewer than the two ends', () => {
        assert.equal(fitLabelCount(10, 60, 7), 2)
        assert.equal(fitLabelCount(0, 60, 7), 2)
    })
})

describe('evenIndices', () => {
    test('first and last are always kept, spacing is even', () => {
        assert.deepEqual(evenIndices(13, 5), [0, 3, 6, 9, 12])
        assert.deepEqual(evenIndices(100, 3), [0, 50, 99])
    })

    test('as many labels as items returns every index', () => {
        assert.deepEqual(evenIndices(4, 7), [0, 1, 2, 3])
        assert.deepEqual(evenIndices(1, 3), [0])
    })

    test('no duplicates and degenerate input', () => {
        assert.deepEqual(evenIndices(0, 3), [])
        assert.deepEqual(evenIndices(5, 1), [0])
        const out = evenIndices(6, 5)
        assert.equal(new Set(out).size, out.length)
        assert.equal(out[0], 0)
        assert.equal(out[out.length - 1], 5)
    })
})
