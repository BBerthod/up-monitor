import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readChecks } from './checkColumns.ts'

test('gives back every check with its own time, value and status', () => {
    assert.deepEqual(readChecks({ start: 1797335880, gaps: [0, 60, 95], ms: [100, 250, 90], down: [1] }), [
        { status: 'up', response_time_ms: 100, checked_at: '2026-12-15T11:58:00.000Z' },
        { status: 'down', response_time_ms: 250, checked_at: '2026-12-15T11:59:00.000Z' },
        { status: 'up', response_time_ms: 90, checked_at: '2026-12-15T12:00:35.000Z' },
    ])
})

test('reads a period without checks', () => {
    assert.deepEqual(readChecks({ start: 0, gaps: [], ms: [], down: [] }), [])
})

test('leaves a list of points as it is', () => {
    const points = [{ date: '2026-12-15', avg_ms: 100 }]
    assert.equal(readChecks(points), points)
})
