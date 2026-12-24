import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { bar, clock, markLeft, position, ticks, when, type TogetherRow } from './brokeTogether.ts'

// Local dates: the ribbon shows the hours of the reader.
const at = (hour: number, minute = 0) => new Date(2026, 0, 10, hour, minute).toISOString()
const axis = { from: at(4, 7), to: at(10, 7) }
const row = (over: Partial<TogetherRow>): TogetherRow => ({ key: 'k', label: 'x', detail: null, href: '#', linked: true, spans: [], marks: [], ...over })

describe('what broke together', () => {
    test('places a date on the axis and never outside', () => {
        assert.equal(position(at(7, 7), axis), 50)
        assert.equal(position(at(1), axis), 0)
        assert.equal(position(at(12), axis), 100)
    })

    test('a bar without a start or an end reaches the edge', () => {
        assert.deepEqual(bar({ from: at(7, 7), to: null }, axis), { left: 'min(50%, 100% - 0.5rem)', width: '50%' })
        assert.deepEqual(bar({ from: null, to: at(7, 7) }, axis), { left: 'min(0%, 100% - 0.5rem)', width: '50%' })
    })

    test('a mark stays whole at both ends of the axis', () => {
        assert.equal(markLeft(axis.to, axis), 'clamp(0.375rem, 100%, 100% - 0.375rem)')
        assert.equal(markLeft(axis.from, axis), 'clamp(0.375rem, 0%, 100% - 0.375rem)')
    })

    test('ticks sit on round hours and leave room for now', () => {
        assert.deepEqual(ticks(axis, 1).map((t) => t.label), ['05:00', '06:00', '07:00', '08:00', '09:00'])
        assert.deepEqual(ticks(axis, 2).map((t) => t.label), ['06:00', '08:00'])
    })

    test('says when in words', () => {
        assert.equal(when(row({ spans: [{ from: at(9, 19), to: null }] }), axis), 'since 09:19')
        assert.equal(when(row({ spans: [{ from: null, to: null }] }), axis), `since before ${clock(axis.from)}`)
        assert.equal(when(row({ spans: [{ from: at(5), to: at(6) }] }), axis), '05:00 to 06:00')
        assert.equal(when(row({ marks: [{ at: at(5), label: 'a' }, { at: at(6), label: 'a' }] }), axis), '05:00 and 06:00')
        assert.equal(when(row({ marks: [5, 6, 7].map((h) => ({ at: at(h), label: 'a' })) }), axis), '3 times, last at 07:00')
        assert.equal(when(row({ detail: 'crashed 40 times', marks: [5, 6, 7].map((h) => ({ at: at(h), label: 'a' })) }), axis), 'last at 07:00')
    })
})
