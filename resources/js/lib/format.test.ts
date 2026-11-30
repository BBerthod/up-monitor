// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import {
    formatCpuPercent,
    formatDate,
    formatDateTime,
    formatDateTimeYear,
    formatDuration,
    formatElapsed,
    formatLocalDateTime,
    formatMemMb,
    formatMonthDay,
    formatMs,
    formatNumber,
    formatPercent,
    mbToGb,
    timeAgo,
    timeAgoSeconds,
} from './format.ts'

// An ISO string `seconds` + 1s in the past, so boundaries are not flaky.
const ago = (seconds: number): string => new Date(Date.now() - (seconds + 1) * 1000).toISOString()

describe('timeAgo', () => {
    test('empty input returns the empty label', () => {
        assert.equal(timeAgo(null), '')
        assert.equal(timeAgo(undefined), '')
        assert.equal(timeAgo(''), '')
        assert.equal(timeAgo(null, { empty: 'Never' }), 'Never')
    })

    test('under a minute, and future dates, read just now', () => {
        assert.equal(timeAgo(ago(10)), 'just now')
        assert.equal(timeAgo(new Date(Date.now() + 3_600_000).toISOString()), 'just now')
        assert.equal(timeAgo(ago(10), { justNow: 'Just now' }), 'Just now')
    })

    test('minute, hour and day thresholds', () => {
        assert.equal(timeAgo(ago(60)), '1m ago')
        assert.equal(timeAgo(ago(59 * 60)), '59m ago')
        assert.equal(timeAgo(ago(60 * 60)), '1h ago')
        assert.equal(timeAgo(ago(23 * 3600)), '23h ago')
        assert.equal(timeAgo(ago(24 * 3600)), '1d ago')
        assert.equal(timeAgo(ago(3 * 86400)), '3d ago')
    })
})

describe('timeAgoSeconds', () => {
    test('empty input is an empty string', () => {
        assert.equal(timeAgoSeconds(null), '')
    })

    test('seconds, minutes, then hours only', () => {
        assert.equal(timeAgoSeconds(ago(0)), '1s ago')
        assert.equal(timeAgoSeconds(ago(58)), '59s ago')
        assert.equal(timeAgoSeconds(ago(59)), '1m ago')
        assert.equal(timeAgoSeconds(ago(120)), '2m ago')
        assert.equal(timeAgoSeconds(ago(3 * 3600)), '3h ago')
        assert.equal(timeAgoSeconds(ago(3 * 86400)), '72h ago')
    })
})

describe('formatDuration', () => {
    test('sub-minute values round and never read 0s', () => {
        assert.equal(formatDuration(0), '1s')
        assert.equal(formatDuration(-5), '1s')
        assert.equal(formatDuration(42.4), '42s')
    })

    test('minutes, hours and days', () => {
        assert.equal(formatDuration(60), '1 min')
        assert.equal(formatDuration(3540), '59 min')
        assert.equal(formatDuration(3600), '1h')
        assert.equal(formatDuration(3600 + 5 * 60), '1h 5m')
        assert.equal(formatDuration(86400), '1d')
        assert.equal(formatDuration(86400 + 4 * 3600), '1d 4h')
    })
})

describe('formatElapsed', () => {
    test('null is an empty string, zero is 0s', () => {
        assert.equal(formatElapsed(null), '')
        assert.equal(formatElapsed(0), '0s')
    })

    test('seconds, minutes and hours (no day roll-over)', () => {
        assert.equal(formatElapsed(59), '59s')
        assert.equal(formatElapsed(60), '1m 0s')
        assert.equal(formatElapsed(3599), '59m 59s')
        assert.equal(formatElapsed(3600), '1h 0m')
        assert.equal(formatElapsed(90_000), '25h 0m')
    })
})

describe('numbers and units', () => {
    test('null and undefined read as a dash', () => {
        assert.equal(formatNumber(null), '—')
        assert.equal(formatNumber(undefined), '—')
        assert.equal(formatPercent(null), '—')
        assert.equal(formatMs(undefined), '—')
    })

    test('zero is a value, not an absence', () => {
        assert.equal(formatNumber(0), '0')
        assert.equal(formatNumber(0, ' x'), '0 x')
        assert.equal(formatPercent(0), '0.0%')
        assert.equal(formatMs(0), '0 ms')
    })

    test('percent keeps one decimal, ms rounds, negatives pass through', () => {
        assert.equal(formatPercent(12.345), '12.3%')
        assert.equal(formatPercent(-1.5), '-1.5%')
        assert.equal(formatMs(123.6), '124 ms')
        assert.equal(formatMs(-3.2), '-3 ms')
    })

    test('mbToGb has one decimal and no unit', () => {
        assert.equal(mbToGb(0), '0.0')
        assert.equal(mbToGb(1536), '1.5')
        assert.equal(mbToGb(1023), '1.0')
    })

    test('formatMemMb guards bad input and switches unit at 1024', () => {
        assert.equal(formatMemMb(Number.NaN), '0 MiB')
        assert.equal(formatMemMb(Number.POSITIVE_INFINITY), '0 MiB')
        assert.equal(formatMemMb(-1), '0 MiB')
        assert.equal(formatMemMb(0), '0 MiB')
        assert.equal(formatMemMb(511.6), '512 MiB')
        assert.equal(formatMemMb(1023), '1023 MiB')
        assert.equal(formatMemMb(1024), '1 GiB')
        assert.equal(formatMemMb(1536), '1.5 GiB')
    })

    test('formatCpuPercent drops the decimal from 10 up and trims .0', () => {
        assert.equal(formatCpuPercent(Number.NaN), '0%')
        assert.equal(formatCpuPercent(0), '0%')
        assert.equal(formatCpuPercent(3.5), '3.5%')
        assert.equal(formatCpuPercent(9.96), '10%')
        assert.equal(formatCpuPercent(10), '10%')
        assert.equal(formatCpuPercent(42.4), '42%')
        assert.equal(formatCpuPercent(-12.6), '-13%')
    })
})

describe('dates', () => {
    // Built from local components so the assertions do not depend on the machine time zone.
    const iso = new Date(2026, 0, 5, 14, 30).toISOString()

    test('date only, with and without year', () => {
        assert.equal(formatDate(iso), 'Jan 5, 2026')
        assert.equal(formatMonthDay(iso), 'Jan 5')
    })

    test('date and time, with and without year', () => {
        assert.match(formatDateTime(iso), /^Jan 5, 02:30\sPM$/)
        assert.match(formatDateTimeYear(iso), /^Jan 5, 2026, 02:30\sPM$/)
    })

    test('empty input returns the empty label', () => {
        assert.equal(formatDateTime(null), '')
        assert.equal(formatDateTime(undefined, '—'), '—')
        assert.equal(formatDateTimeYear(null, '—'), '—')
    })

    test('formatLocalDateTime matches the runtime default', () => {
        assert.equal(formatLocalDateTime(iso), new Date(iso).toLocaleString())
    })
})
