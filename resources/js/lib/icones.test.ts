// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { ICONES } from '../../theme/src/charte/icones.ts'
import { causeIcone, channelIcone } from './icones.ts'

describe('channelIcone', () => {
    test('every known channel type draws a catalogue icon', () => {
        for (const type of ['email', 'slack', 'discord', 'webhook', 'telegram', 'push']) {
            assert.ok(channelIcone(type) in ICONES, type)
        }
    })
    test('an unknown, empty or inherited key falls back to the webhook link', () => {
        assert.equal(channelIcone('carrier-pigeon'), 'lien')
        assert.equal(channelIcone(null), 'lien')
        assert.equal(channelIcone('constructor'), 'lien')
    })
})

describe('causeIcone', () => {
    test('every known cause draws a catalogue icon', () => {
        for (const cause of ['timeout', 'status_code', 'ssl', 'keyword', 'error']) {
            assert.ok(causeIcone(cause) in ICONES, cause)
        }
    })
    test('an unknown cause falls back to the exclamation', () => {
        assert.equal(causeIcone('dns_failure'), 'exclamation')
        assert.equal(causeIcone(undefined), 'exclamation')
    })
})
