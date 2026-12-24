// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import {
    ETIQUETTE_TON,
    HOLLOW_TONES,
    TONES,
    TONE_CARD,
    TONE_DOT,
    TONE_TEXT,
    activeState,
    cacheState,
    checkState,
    containerState,
    eventLevelState,
    healthScoreTone,
    heartbeatPingState,
    heartbeatState,
    hitRatioState,
    httpCodeState,
    incidentState,
    monitorState,
    passFailState,
    reportState,
    ruleState,
    severityState,
    summaryState,
    trackingState,
    uptimeTone,
    warmRunState,
    type StateView,
    type Tone,
} from './state.ts'

const view = (tone: Tone, label: string): StateView => ({ tone, label })

describe('presentation tables', () => {
    test('every tone has a dot, a text and a card class, all from theme tokens', () => {
        for (const tone of TONES) {
            for (const table of [TONE_DOT, TONE_TEXT, TONE_CARD]) {
                assert.ok(table[tone], `missing class for ${tone}`)
                // No raw palette colour: only var(--token) values.
                assert.ok(!/(red|emerald|amber|zinc|slate|yellow|orange|blue)-\d{2,3}/.test(table[tone]), `raw palette colour in ${tone}`)
            }
        }
    })

    test('neutral and muted are hollow rings, the others are filled', () => {
        for (const tone of TONES) {
            const hollow = TONE_DOT[tone].includes('bg-transparent')
            assert.equal(hollow, HOLLOW_TONES.includes(tone), tone)
        }
    })
})

describe('etiquetteTon', () => {
    test('every tone maps to a tone of the theme Etiquette', () => {
        assert.deepEqual(TONES.map((tone) => ETIQUETTE_TON[tone]), ['succes', 'alerte', 'danger', 'info', 'neutre', 'attenue'])
    })
})

describe('monitorState', () => {
    test('maps every monitor status', () => {
        assert.deepEqual(monitorState('up'), view('ok', 'Up'))
        assert.deepEqual(monitorState('down'), view('danger', 'Down'))
        assert.deepEqual(monitorState('paused'), view('muted', 'Paused'))
        assert.deepEqual(monitorState('pending'), view('neutral', 'Pending'))
    })

    test('an unknown or missing value is neutral and does not throw', () => {
        assert.deepEqual(monitorState('exploded'), view('neutral', 'exploded'))
        assert.deepEqual(monitorState(null), view('neutral', 'Unknown'))
        assert.deepEqual(monitorState(undefined), view('neutral', 'Unknown'))
        assert.deepEqual(monitorState('constructor'), view('neutral', 'constructor'))
    })

    test('returns a fresh object each time', () => {
        assert.notEqual(monitorState('up'), monitorState('up'))
    })
})

describe('severityState', () => {
    test('maps incident and insight severities', () => {
        assert.deepEqual(severityState('critical'), view('danger', 'Critical'))
        assert.deepEqual(severityState('major'), view('warning', 'Major'))
        assert.deepEqual(severityState('minor'), view('warning', 'Minor'))
        assert.deepEqual(severityState('warning'), view('warning', 'Warning'))
        assert.deepEqual(severityState('opportunity'), view('neutral', 'Opportunity'))
        assert.deepEqual(severityState('info'), view('neutral', 'Info'))
    })

    test('unknown falls back to neutral with the raw text', () => {
        assert.deepEqual(severityState('catastrophic'), view('neutral', 'catastrophic'))
        assert.deepEqual(severityState(''), view('neutral', 'Unknown'))
    })
})

describe('summaryState', () => {
    test('maps the dashboard headline level', () => {
        assert.deepEqual(summaryState('ok'), view('ok', 'OK'))
        assert.deepEqual(summaryState('warning'), view('warning', 'Warning'))
        assert.deepEqual(summaryState('critical'), view('danger', 'Critical'))
        assert.deepEqual(summaryState(undefined), view('neutral', 'Unknown'))
    })
})

describe('reportState', () => {
    test('maps the four report statuses, case-insensitively', () => {
        assert.deepEqual(reportState('crit'), view('danger', 'Critical'))
        assert.deepEqual(reportState('HIGH'), view('warning', 'High'))
        assert.deepEqual(reportState(' warn '), view('warning', 'Warning'))
        assert.deepEqual(reportState('ok'), view('ok', 'OK'))
    })

    test('unknown keeps its text in neutral', () => {
        assert.deepEqual(reportState('degraded'), view('neutral', 'degraded'))
        assert.deepEqual(reportState(null), view('neutral', 'Unknown'))
    })
})

describe('containerState', () => {
    test('maps every container status', () => {
        assert.deepEqual(containerState('critical'), view('danger', 'Critical'))
        assert.deepEqual(containerState('warning'), view('warning', 'Warning'))
        assert.deepEqual(containerState('ok'), view('ok', 'Healthy'))
        assert.deepEqual(containerState('stopped'), view('muted', 'Stopped'))
        assert.deepEqual(containerState('stale'), view('neutral', 'Stale'))
    })

    test('a healthy container that is not running reads as stopped', () => {
        assert.deepEqual(containerState('ok', 'exited'), view('muted', 'Stopped'))
        assert.deepEqual(containerState('ok', 'running'), view('ok', 'Healthy'))
    })

    test('an alert outranks the lifecycle state', () => {
        assert.deepEqual(containerState('critical', 'exited'), view('danger', 'Critical'))
        assert.deepEqual(containerState('warning', 'restarting'), view('warning', 'Warning'))
    })

    test('unknown is neutral', () => {
        assert.deepEqual(containerState('melting'), view('neutral', 'melting'))
        assert.deepEqual(containerState(null, 'running'), view('neutral', 'Unknown'))
    })
})

describe('ruleState', () => {
    test('maps a container alert rule', () => {
        assert.deepEqual(ruleState('ok'), view('ok', 'OK'))
        assert.deepEqual(ruleState('triggered', 'critical'), view('danger', 'Triggered'))
        assert.deepEqual(ruleState('triggered', 'warning'), view('warning', 'Triggered'))
        assert.deepEqual(ruleState('triggered'), view('warning', 'Triggered'))
        assert.deepEqual(ruleState(null), view('ok', 'OK'))
    })
})

describe('heartbeatState', () => {
    test('maps every heartbeat state with the labels shown today', () => {
        assert.deepEqual(heartbeatState('healthy'), view('ok', 'Healthy'))
        assert.deepEqual(heartbeatState('late'), view('warning', 'Late'))
        assert.deepEqual(heartbeatState('failed'), view('danger', 'Failed'))
        assert.deepEqual(heartbeatState('never'), view('neutral', 'Never pinged'))
        assert.deepEqual(heartbeatState('paused'), view('muted', 'Paused'))
    })

    test('unknown is neutral', () => {
        assert.deepEqual(heartbeatState('sleeping'), view('neutral', 'sleeping'))
    })
})

describe('heartbeatPingState', () => {
    test('maps ping outcomes', () => {
        assert.deepEqual(heartbeatPingState('success'), view('ok', 'Success'))
        assert.deepEqual(heartbeatPingState('fail'), view('danger', 'Failed'))
        assert.deepEqual(heartbeatPingState('start'), view('neutral', 'Started'))
        assert.deepEqual(heartbeatPingState('???'), view('neutral', '???'))
    })
})

describe('checkState and passFailState', () => {
    test('maps check statuses', () => {
        assert.deepEqual(checkState('passed'), view('ok', 'Passed'))
        assert.deepEqual(checkState('failed'), view('danger', 'Failed'))
        assert.deepEqual(checkState('pending'), view('neutral', 'Pending'))
        assert.deepEqual(checkState('skipped'), view('neutral', 'skipped'))
        assert.deepEqual(checkState(null), view('neutral', 'Unknown'))
    })

    test('maps a smoke-test assertion', () => {
        assert.deepEqual(passFailState(true), view('ok', 'PASS'))
        assert.deepEqual(passFailState(false), view('danger', 'FAIL'))
    })
})

describe('trackingState', () => {
    test('tracked, paused and dropped', () => {
        assert.deepEqual(trackingState('tracked'), view('ok', 'Tracked'))
        assert.deepEqual(trackingState('paused'), view('neutral', 'Paused'))
        assert.deepEqual(trackingState('dropped'), view('muted', 'Dropped'))
    })

    test('an unknown value falls back to neutral', () => {
        assert.deepEqual(trackingState('archived'), view('neutral', 'archived'))
        assert.deepEqual(trackingState(null), view('neutral', 'Unknown'))
    })
})

describe('activeState and incidentState', () => {
    test('active and inactive', () => {
        assert.deepEqual(activeState(true), view('ok', 'Active'))
        assert.deepEqual(activeState(false), view('muted', 'Inactive'))
        assert.deepEqual(activeState(null), view('muted', 'Inactive'))
    })

    test('ongoing and resolved incidents', () => {
        assert.deepEqual(incidentState(null), view('danger', 'Ongoing'))
        assert.deepEqual(incidentState(false), view('danger', 'Ongoing'))
        assert.deepEqual(incidentState('2026-01-01T00:00:00Z'), view('muted', 'Resolved'))
        assert.deepEqual(incidentState(true), view('muted', 'Resolved'))
    })
})

describe('cache warming', () => {
    test('run statuses', () => {
        assert.deepEqual(warmRunState('completed'), view('ok', 'Completed'))
        assert.deepEqual(warmRunState('running'), view('warning', 'Running'))
        assert.deepEqual(warmRunState('failed'), view('danger', 'Failed'))
        assert.deepEqual(warmRunState('queued'), view('neutral', 'queued'))
    })

    test('cache header keeps capitals, known or not', () => {
        assert.deepEqual(cacheState('hit'), view('ok', 'HIT'))
        assert.deepEqual(cacheState('miss'), view('warning', 'MISS'))
        assert.deepEqual(cacheState('bypass'), view('danger', 'BYPASS'))
        assert.deepEqual(cacheState('dynamic'), view('neutral', 'DYNAMIC'))
        assert.deepEqual(cacheState(null), view('neutral', 'UNKNOWN'))
    })

    test('HTTP codes', () => {
        assert.deepEqual(httpCodeState(0), view('danger', 'ERR'))
        assert.deepEqual(httpCodeState(200), view('ok', '200'))
        assert.deepEqual(httpCodeState(204), view('ok', '204'))
        assert.deepEqual(httpCodeState(301), view('info', '301'))
        assert.deepEqual(httpCodeState(404), view('danger', '404'))
        assert.deepEqual(httpCodeState(503), view('danger', '503'))
        assert.deepEqual(httpCodeState(null), view('neutral', 'Unknown'))
        assert.deepEqual(httpCodeState(Number.NaN), view('neutral', 'Unknown'))
    })

    test('hit ratio thresholds sit at 80 % and 50 %', () => {
        assert.deepEqual(hitRatioState(1), view('ok', '100% hit'))
        assert.deepEqual(hitRatioState(0.8), view('ok', '80% hit'))
        assert.deepEqual(hitRatioState(0.79), view('warning', '79% hit'))
        assert.deepEqual(hitRatioState(0.5), view('warning', '50% hit'))
        assert.deepEqual(hitRatioState(0.49), view('danger', '49% hit'))
        assert.deepEqual(hitRatioState(0), view('danger', '0% hit'))
        assert.deepEqual(hitRatioState(null), view('neutral', 'No data'))
    })
})

describe('eventLevelState', () => {
    test('maps event levels', () => {
        assert.deepEqual(eventLevelState('debug'), view('muted', 'Debug'))
        assert.deepEqual(eventLevelState('info'), view('info', 'Info'))
        assert.deepEqual(eventLevelState('warning'), view('warning', 'Warning'))
        assert.deepEqual(eventLevelState('error'), view('danger', 'Error'))
        assert.deepEqual(eventLevelState('critical'), view('danger', 'Critical'))
        assert.deepEqual(eventLevelState('emergency'), view('danger', 'Emergency'))
        assert.deepEqual(eventLevelState('trace'), view('neutral', 'trace'))
    })
})

describe('healthScoreTone', () => {
    test('80 and above is ok, 60 to 79 warning, below 60 danger', () => {
        assert.equal(healthScoreTone(100), 'ok')
        assert.equal(healthScoreTone(80), 'ok')
        assert.equal(healthScoreTone(79), 'warning')
        assert.equal(healthScoreTone(60), 'warning')
        assert.equal(healthScoreTone(59), 'danger')
        assert.equal(healthScoreTone(50), 'danger')
        assert.equal(healthScoreTone(0), 'danger')
    })

    test('no score is neutral, never danger', () => {
        assert.equal(healthScoreTone(null), 'neutral')
        assert.equal(healthScoreTone(undefined), 'neutral')
        assert.equal(healthScoreTone(Number.NaN), 'neutral')
    })
})

describe('uptimeTone', () => {
    test('99.9 and above is ok, 99 to 99.89 warning, below 99 danger', () => {
        assert.equal(uptimeTone(100), 'ok')
        assert.equal(uptimeTone(99.9), 'ok')
        assert.equal(uptimeTone(99.89), 'warning')
        assert.equal(uptimeTone(99), 'warning')
        assert.equal(uptimeTone(98.99), 'danger')
        assert.equal(uptimeTone(50), 'danger')
        assert.equal(uptimeTone(0), 'danger')
    })

    test('no figure is neutral, never danger', () => {
        assert.equal(uptimeTone(null), 'neutral')
        assert.equal(uptimeTone(undefined), 'neutral')
        assert.equal(uptimeTone(Number.NaN), 'neutral')
    })
})
