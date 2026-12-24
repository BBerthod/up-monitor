import test from 'node:test'
import assert from 'node:assert/strict'
import { acknowledgeNote, atTime, clockTime, nightSummary, type NightBoard } from './nightView.ts'

const NOW = new Date(2026, 11, 22, 3, 7).getTime()
const at = (minutesAgo: number) => new Date(NOW - minutesAgo * 60_000).toISOString()

const board = (over: Partial<NightBoard> = {}): NightBoard => ({
    monitors: { total: 130, up: 127, down: 3, pending: 0 },
    outages: [],
    alerts: { critical: 0, warnings: 0, items: [] },
    checks: { last_at: at(0), stalled: false },
    generated_at: at(1),
    ...over,
})
const calm = { total: 130, up: 130, down: 0, pending: 0 }
const PROMISE = /can wait until morning/

const text = (b: NightBoard, lost = false) => nightSummary(b, lost, NOW).lines.join(' ')

test('something is down and nothing else is critical: the promise is made', () => {
    const summary = nightSummary(board(), false, NOW)
    assert.equal(summary.headline, '3 down')
    assert.equal(summary.tone, 'danger')
    assert.deepEqual(summary.lines, ['127 of 130 monitors are up.', 'Everything else can wait until morning.'])
})

test('another critical alert is open: no promise, a count', () => {
    assert.match(text(board({ alerts: { critical: 2, warnings: 5, items: [] } })), /2 other critical alerts are open\./)
    assert.doesNotMatch(text(board({ alerts: { critical: 2, warnings: 5, items: [] } })), PROMISE)
    assert.match(text(board({ alerts: { critical: 1, warnings: 0, items: [] } })), /1 other critical alert is open\./)
})

test('no promise when the page or the checks can no longer be trusted', () => {
    assert.doesNotMatch(text(board(), true), PROMISE)
    const stalled = text(board({ checks: { last_at: at(40), stalled: true } }))
    assert.doesNotMatch(stalled, PROMISE)
    assert.match(stalled, /No check has run since 02:27/)
})

test('all clear needs every signal: nothing down, nothing critical, fresh checks, a live page', () => {
    assert.deepEqual(nightSummary(board({ monitors: calm }), false, NOW), {
        tone: 'ok', headline: 'All clear', lines: ['All 130 monitors are up and no critical alert is open.'],
    })
    assert.equal(nightSummary(board({ monitors: calm, alerts: { critical: 1, warnings: 0, items: [] } }), false, NOW).headline, 'Nothing down')
    assert.equal(nightSummary(board({ monitors: calm, checks: { last_at: at(40), stalled: true } }), false, NOW).headline, 'No news')
    const lost = nightSummary(board({ monitors: calm }), true, NOW)
    assert.equal(lost.headline, 'No news')
    assert.deepEqual(lost.lines, ['Nothing was down at 03:06. Up has not answered since.'])
})

test('warnings never break the promise and are told when all is clear', () => {
    assert.match(text(board({ alerts: { critical: 0, warnings: 4, items: [] } })), PROMISE)
    assert.match(text(board({ monitors: calm, alerts: { critical: 0, warnings: 4, items: [] } })), /4 warnings can wait until morning/)
})

test('monitors that were never checked are not called up', () => {
    assert.match(text(board({ monitors: { total: 10, up: 8, down: 1, pending: 1 } })), /8 of 10 monitors are up, 1 awaits a first check/)
    assert.equal(nightSummary(board({ monitors: { total: 4, up: 0, down: 0, pending: 4 } }), false, NOW).headline, 'Not checked yet')
    assert.equal(nightSummary(board({ monitors: { total: 0, up: 0, down: 0, pending: 0 } }), false, NOW).headline, 'Nothing to watch')
})

test('the note says what "I’m on it" does before the click, and what it did after', () => {
    assert.equal(acknowledgeNote(null, NOW), null)
    const open = { id: 1, acknowledged_at: null, snoozed_until: null }
    assert.match(acknowledgeNote(open, NOW)!, /closes this alert for the whole team.*outage stays here/)
    assert.match(acknowledgeNote({ ...open, acknowledged_at: at(2) }, NOW)!, /closed at 03:05 for the whole team and will not be sent again/)
    assert.match(acknowledgeNote({ ...open, snoozed_until: at(-60) }, NOW)!, /snoozed until 04:07/)
})

test('a time that is not today carries its date', () => {
    assert.equal(clockTime(NOW), '03:07')
    assert.equal(atTime(at(1), NOW), 'at 03:06')
    assert.equal(atTime(at(300), NOW), 'on Dec 21, 22:07')
})
