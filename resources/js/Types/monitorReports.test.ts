// Run with `npm test` (node:test, no dependency). The `@/Types/kpiHistory` import of
// monitorReports.ts is resolved by resources/js/test-support/alias-loader.mjs.
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import {
    cellKind,
    changesSummary,
    CHANGES_PREVIEW,
    severityMarker,
    visibleEntries,
    formatRunDate,
    formatRunDay,
    groupTodo,
    isFullRun,
    isHttpsUrl,
    runDayOfMonth,
    runMonth,
    runMonthYear,
    runStatus,
    scopeLabel,
    sortSitesWorstFirst,
    statusLabel,
    verdictNote,
    type TodoItem,
} from './monitorReports.ts'

// Mid-month, midday UTC: the same calendar day in every time zone.
const RUN = '2026-08-15T12:00:00Z'

describe('run dates', () => {
    test('month, month + year, day of month', () => {
        assert.equal(runMonth(RUN), 'Aug')
        assert.equal(runMonthYear(RUN), 'Aug ’26')
        assert.equal(runDayOfMonth(RUN), '15')
        assert.equal(runDayOfMonth('2026-11-03T12:00:00Z'), '3')
    })

    test('short and full dates', () => {
        assert.equal(formatRunDay(RUN), 'Aug 15')
        assert.match(formatRunDate(RUN), /^Aug 15, 2026, \d{2}:\d{2}/)
    })

    test('the year tells two same-named months apart', () => {
        assert.notEqual(runMonthYear('2025-08-15T12:00:00Z'), runMonthYear(RUN))
        assert.equal(runMonth('2025-08-15T12:00:00Z'), runMonth(RUN))
    })
})

describe('run scope', () => {
    test('isFullRun', () => {
        assert.equal(isFullRun({ scope: 'organization' }), true)
        assert.equal(isFullRun({ scope: 'a,b' }), false)
    })

    test('scopeLabel', () => {
        assert.equal(scopeLabel({ scope: 'organization' }, 12), 'Full run')
        assert.equal(scopeLabel({ scope: 'a' }, 1), 'Partial · 1 site')
        assert.equal(scopeLabel({ scope: 'a,b,c' }, 3), 'Partial · 3 sites')
    })
})

describe('runStatus', () => {
    const counts = (crit: number, high: number, warn: number, info = 0) => ({ crit, high, warn, info })

    test('worst counter wins', () => {
        assert.equal(runStatus(counts(1, 5, 5)), 'crit')
        assert.equal(runStatus(counts(0, 2, 5)), 'high')
        assert.equal(runStatus(counts(0, 0, 1)), 'warn')
        assert.equal(runStatus(counts(0, 0, 0, 9)), 'ok')
    })
})

describe('verdictNote', () => {
    test('empty or blank verdict: nothing', () => {
        assert.equal(verdictNote(null, 'ok'), null)
        assert.equal(verdictNote('   ', 'ok'), null)
    })

    test('a verdict that repeats the badge is dropped', () => {
        assert.equal(verdictNote('OK', 'ok'), null)
        assert.equal(verdictNote('Critical', 'crit'), null)
        assert.equal(verdictNote(' warn ', 'warn'), null)
    })

    test('a verdict that says more is kept, trimmed', () => {
        assert.equal(verdictNote('  2 sites down  ', 'crit'), '2 sites down')
    })
})

describe('cellKind / statusLabel', () => {
    test('cellKind', () => {
        assert.equal(cellKind(null), 'none')
        assert.equal(cellKind('crit'), 'crit')
        assert.equal(cellKind(' HIGH '), 'high')
        assert.equal(cellKind('Warn'), 'warn')
        assert.equal(cellKind('ok'), 'ok')
        assert.equal(cellKind('degraded'), 'other')
        assert.equal(cellKind(''), 'other')
    })

    test('statusLabel', () => {
        assert.equal(statusLabel(null), 'Not in this run')
        assert.equal(statusLabel('crit'), 'Critical')
        assert.equal(statusLabel('WARN'), 'Warning')
        assert.equal(statusLabel('ok'), 'OK')
        assert.equal(statusLabel(' degraded '), 'degraded')
        assert.equal(statusLabel('  '), 'Unknown')
    })
})

describe('sortSitesWorstFirst', () => {
    test('critical, high, warning, other, ok, absent; then by alias', () => {
        const sites = [
            { alias: 'z-ok', status: 'ok' },
            { alias: 'b-none', status: null },
            { alias: 'a-ok', status: 'ok' },
            { alias: 'c-other', status: 'weird' },
            { alias: 'd-warn', status: 'warn' },
            { alias: 'e-high', status: 'high' },
            { alias: 'f-crit', status: 'crit' },
            { alias: 'a-crit', status: 'crit' },
        ]
        assert.deepEqual(
            sortSitesWorstFirst(sites).map((s) => s.alias),
            ['a-crit', 'f-crit', 'e-high', 'd-warn', 'c-other', 'a-ok', 'z-ok', 'b-none'],
        )
    })

    test('does not mutate its input', () => {
        const sites = [{ alias: 'b', status: 'ok' }, { alias: 'a', status: 'crit' }]
        sortSitesWorstFirst(sites)
        assert.equal(sites[0]!.alias, 'b')
    })
})

describe('groupTodo', () => {
    const item = (severity: string | null, title: string): TodoItem => ({ site: 'a', severity, code: null, title, status: null })

    test('CRIT, HIGH, WARN, INFO in that order, severity case ignored', () => {
        const groups = groupTodo([item('info', 'i'), item('WARN', 'w'), item('crit', 'c1'), item('HIGH', 'h'), item('CRIT', 'c2')])
        assert.deepEqual(groups.map((g) => g.key), ['CRIT', 'HIGH', 'WARN', 'INFO'])
        assert.deepEqual(groups.map((g) => g.label), ['Critical', 'High', 'Warnings', 'Info'])
        assert.deepEqual(groups[0]!.items.map((i) => i.title), ['c1', 'c2'])
    })

    test('unknown severities come after INFO, with a label and a neutral colour', () => {
        const groups = groupTodo([item(null, 'n'), item('custom', 'x')])
        assert.deepEqual(groups.map((g) => g.key).sort(), ['CUSTOM', 'OTHER'])
        assert.equal(groups.find((g) => g.key === 'OTHER')!.label, 'Other')
        assert.equal(groups.find((g) => g.key === 'CUSTOM')!.label, 'CUSTOM')
        assert.ok(groups.every((g) => g.color === 'var(--faible)'))
    })

    test('empty list: no group', () => {
        assert.deepEqual(groupTodo([]), [])
    })
})

describe('changes since the previous run', () => {
    test('severity marker: singular label and the to do colour tokens', () => {
        assert.deepEqual(severityMarker('crit'), { label: 'Critical', color: 'var(--danger)' })
        assert.deepEqual(severityMarker('WARN'), { label: 'Warning', color: 'var(--etat-avert)' })
        assert.deepEqual(severityMarker('custom'), { label: 'custom', color: 'var(--faible)' })
        assert.equal(severityMarker('').label, 'Unknown')
    })

    test('visibleEntries cuts at 10 unless expanded', () => {
        const list = Array.from({ length: 12 }, (_, i) => i)
        assert.equal(CHANGES_PREVIEW, 10)
        assert.equal(visibleEntries(list, false).length, 10)
        assert.equal(visibleEntries(list, true).length, 12)
        assert.equal(visibleEntries([1, 2], false).length, 2)
    })

    test('compact summary', () => {
        assert.equal(changesSummary({ new: [], resolved: [] }), '0 new · 0 resolved since the previous run')
    })
})

describe('isHttpsUrl (re-exported)', () => {
    test('only https', () => {
        assert.equal(isHttpsUrl('https://example.com'), true)
        assert.equal(isHttpsUrl('http://example.com'), false)
    })
})
