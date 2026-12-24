import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { isSilent, serverNeedsAttention, serverState, worstServerFirst, type ServerStatus } from './servers.ts'

const NOW = new Date('2026-01-10T12:00:00Z').getTime()
const thresholds = { cpu_warning: 90, cpu_critical: 97, ram_warning: 88, ram_critical: 95, disk_warning: 85, disk_critical: 92 }
const server = (values: Partial<NonNullable<ServerStatus['latest']>> = {}, rest: Partial<ServerStatus> = {}): ServerStatus => ({
    is_active: true,
    has_monitoring: true,
    thresholds,
    latest: { cpu: 10, ram: 20, disk: 30, captured_at: '2026-01-10T11:58:00Z', ...values },
    ...rest,
})

describe('serverState', () => {
    test('names the resource over its critical level before the ones over the warning level', () => {
        assert.deepEqual(serverState(server({ disk: 93.4, ram: 89 }), NOW), { tone: 'danger', label: 'Disk at 93%, critical' })
        assert.deepEqual(serverState(server({ cpu: 91, ram: 89 }), NOW), { tone: 'warning', label: 'CPU at 91%, RAM at 89%, high' })
    })
    test('follows the overrides of the server', () => {
        assert.equal(serverState(server({ disk: 80 }, { thresholds: { ...thresholds, disk_warning: 75 } }), NOW).tone, 'warning')
    })
    test('stays calm under the levels', () => {
        assert.deepEqual(serverState(server(), NOW), { tone: 'ok', label: 'All resources normal' })
    })
    test('an old measure is a silent server, whatever it said', () => {
        const old = server({ captured_at: '2026-01-10T09:00:00Z' })
        assert.equal(isSilent(old, NOW), true)
        assert.equal(serverState(old, NOW).tone, 'warning')
        assert.match(serverState(old, NOW).label, /^Silent, last reading /)
    })
    test('no agent or no measure yet is not a problem', () => {
        assert.equal(serverState(server({}, { has_monitoring: false, latest: null }), NOW).label, 'No agent installed')
        assert.equal(serverState(server({}, { latest: null }), NOW).tone, 'neutral')
        assert.equal(serverNeedsAttention(server({}, { latest: null }), NOW), false)
    })
})

test('worstServerFirst puts the critical, then the silent, then the healthy, then the mute ones', () => {
    const critical = server({ disk: 95 })
    const silent = server({ captured_at: '2026-01-10T09:00:00Z' })
    const fine = server()
    const fresh = server({}, { latest: null })
    assert.deepEqual(worstServerFirst([fresh, fine, silent, critical], NOW), [critical, silent, fine, fresh])
})
