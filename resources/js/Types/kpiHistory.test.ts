// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import {
    axisFormatter,
    axisTicks,
    axisTicksCompact,
    changeReference,
    datePosition,
    formatChange,
    formatKpiAxisDate,
    formatKpiDate,
    formatKpiDelta,
    formatKpiValue,
    groupMilestones,
    hasTrend,
    isHttpsUrl,
    isLowEngagement,
    kpiFamilies,
    latestEngagementRate,
    LOW_ENGAGEMENT_RATE,
    markerTooltip,
    nearestDateIndex,
    rollingNote,
    runSearchClicks,
    searchClicksDailyPoints,
    searchClicksDetail,
    seriesStats,
    sumPoints,
    valueAxisFormatter,
    type SearchClicksDay,
    type KpiHistory,
    type KpiPoint,
    type KpiSeries,
} from './kpiHistory.ts'

const pts = (...values: number[]): KpiPoint[] =>
    values.map((value, i) => ({ date: `2026-03-${String(i + 1).padStart(2, '0')}`, value }))

describe('seriesStats', () => {
    test('nothing with no point', () => {
        assert.deepEqual(seriesStats([]), { latest: null, change: null, delta: null })
    })

    test('latest only with a single point', () => {
        assert.deepEqual(seriesStats(pts(42)), { latest: 42, change: null, delta: null })
    })

    test('0 to 0 reports no variation', () => {
        assert.deepEqual(seriesStats(pts(0, 0)), { latest: 0, change: null, delta: null })
    })

    test('0 to 50 reports a value delta, no percentage', () => {
        assert.deepEqual(seriesStats(pts(0, 50)), { latest: 50, change: null, delta: 50 })
    })

    test('41 to 178355 falls back to a value delta', () => {
        assert.deepEqual(seriesStats(pts(41, 178355)), { latest: 178355, change: null, delta: 178314 })
    })

    test('100 to 1099 is still a percentage (999)', () => {
        const { change, delta } = seriesStats(pts(100, 1099))
        assert.equal(change, 999)
        assert.equal(delta, null)
    })

    test('100 to 1100 switches to a delta (1000)', () => {
        assert.deepEqual(seriesStats(pts(100, 1100)), { latest: 1100, change: null, delta: 1000 })
    })

    test('100 to 100 is 0 %', () => {
        assert.deepEqual(seriesStats(pts(100, 100)), { latest: 100, change: 0, delta: null })
    })

    test('100 to 50 is -50 %', () => {
        assert.deepEqual(seriesStats(pts(100, 50)), { latest: 50, change: -50, delta: null })
    })

    test('a large drop stays a percentage (never below -100)', () => {
        assert.deepEqual(seriesStats(pts(100, 0)), { latest: 0, change: -100, delta: null })
    })

    test('unsorted points are ordered by date first', () => {
        const shuffled: KpiPoint[] = [
            { date: '2026-03-03', value: 150 },
            { date: '2026-03-01', value: 100 },
            { date: '2026-03-02', value: 120 },
        ]
        assert.deepEqual(seriesStats(shuffled), { latest: 150, change: 50, delta: null })
    })

    test('does not mutate its input', () => {
        const input: KpiPoint[] = [
            { date: '2026-03-02', value: 2 },
            { date: '2026-03-01', value: 1 },
        ]
        seriesStats(input)
        assert.equal(input[0]!.date, '2026-03-02')
    })
})

describe('axisTicks', () => {
    test('empty list gives null', () => {
        assert.equal(axisTicks([]), null)
    })

    test('only non-finite values give null', () => {
        assert.equal(axisTicks([Number.NaN, Number.POSITIVE_INFINITY]), null)
    })

    test('all zero starts at 0 and has no negative tick', () => {
        assert.deepEqual(axisTicks([0, 0, 0]), { min: 0, max: 4, step: 1 })
    })

    test('equal non-zero values are padded around the value', () => {
        const ticks = axisTicks([100, 100])!
        assert.ok(ticks.min < 100 && ticks.max > 100)
        assert.ok(ticks.step > 0)
    })

    test('non-negative values never produce a negative minimum', () => {
        for (const values of [[0, 3], [3, 10], [1, 1.2], [5, 1_000_000], [0.001, 0.004], [178_355, 178_400]]) {
            const ticks = axisTicks(values)!
            assert.ok(ticks.min >= 0, `min ${ticks.min} for ${values.join(',')}`)
            assert.ok(ticks.max >= Math.max(...values))
            assert.ok(ticks.min <= Math.min(...values))
        }
    })

    test('negative values are covered', () => {
        const ticks = axisTicks([-10, -2])!
        assert.ok(ticks.min <= -10)
        assert.ok(ticks.max >= -2)
    })

    test('steps are round (1 / 2 / 2.5 / 5 x 10^n)', () => {
        assert.deepEqual(axisTicks([0, 100]), { min: 0, max: 100, step: 25 })
        assert.equal(axisTicks([0, 80])!.step, 20)
    })
})

describe('axisTicksCompact', () => {
    test('nothing to scale gives null', () => {
        assert.equal(axisTicksCompact([]), null)
        assert.equal(axisTicksCompact([Number.NaN]), null)
    })

    test('covers the data in two or three round steps, so at most 4 graduations', () => {
        assert.deepEqual(axisTicksCompact([0, 100]), { min: 0, max: 100, step: 50 })
        assert.deepEqual(axisTicksCompact([0, 30]), { min: 0, max: 30, step: 10 })
        assert.deepEqual(axisTicksCompact([1010, 1290]), { min: 1000, max: 1300, step: 100 })
        assert.deepEqual(axisTicksCompact([0, 0]), { min: 0, max: 3, step: 1 })
        for (const values of [[0, 3], [3, 10], [1, 1.2], [5, 1_000_000], [0.001, 0.004], [178_355, 178_400], [-10, -2], [41, 4096]]) {
            const ticks = axisTicksCompact(values)!
            const intervals = Math.round((ticks.max - ticks.min) / ticks.step)
            assert.ok(intervals === 2 || intervals === 3, `${intervals} intervals for ${values.join(',')}`)
            assert.ok(ticks.min <= Math.min(...values) + ticks.step * 1e-9, `min ${ticks.min} for ${values.join(',')}`)
            assert.ok(ticks.max >= Math.max(...values) - ticks.step * 1e-9, `max ${ticks.max} for ${values.join(',')}`)
        }
    })

    test('equal non-zero values are padded around the value', () => {
        const ticks = axisTicksCompact([100, 100])!
        assert.ok(ticks.min < 100 && ticks.max > 100)
    })
})

describe('axisFormatter', () => {
    test('uses the short form while every tick keeps its own label', () => {
        const format = axisFormatter({ min: 0, max: 4000, step: 1000 })
        assert.equal(format(1500), '1.5K')
        assert.equal(format(3_000_000), '3M')
    })

    test('falls back to grouped numbers when abbreviation would repeat labels', () => {
        const format = axisFormatter({ min: 2000, max: 2003, step: 1 })
        assert.equal(format(2001), '2,001')
        assert.equal(format(2060), '2,060')
    })
})

describe('formatKpiValue', () => {
    test('grouped integer', () => {
        assert.equal(formatKpiValue(178314.6, 'number'), '178,315')
    })

    test('amount in its currency', () => {
        assert.equal(formatKpiValue(12.5, 'currency', 'USD'), '$12.50')
    })

    test('unknown currency code keeps the raw code', () => {
        assert.equal(formatKpiValue(12.5, 'currency', 'NOPE-X'), '12.5 NOPE-X')
    })

    test('currency format without a currency is a plain 2-digit number', () => {
        assert.equal(formatKpiValue(1234.5, 'currency'), '1,234.5')
    })
})

describe('formatKpiDelta', () => {
    test('positive', () => {
        assert.equal(formatKpiDelta(178314, 'number'), '+178,314')
    })

    test('negative uses a real minus sign', () => {
        assert.equal(formatKpiDelta(-5, 'number'), '−5')
    })

    test('monetary', () => {
        assert.equal(formatKpiDelta(12.5, 'currency', 'USD'), '+$12.50')
        assert.equal(formatKpiDelta(-12.5, 'currency', 'EUR'), '−€12.50')
    })
})

describe('formatChange', () => {
    test('absolute value, one decimal at most, percent sign', () => {
        assert.equal(formatChange(12.34), '12.3%')
        assert.equal(formatChange(-12.36), '12.4%')
        assert.equal(formatChange(5), '5%')
        assert.equal(formatChange(0), '0%')
    })
})

describe('changeReference', () => {
    test('fewer than 2 points: nothing', () => {
        assert.equal(changeReference([], 90), '')
        assert.equal(changeReference(pts(1), 90), '')
    })

    test('a full period quotes the period', () => {
        const points: KpiPoint[] = [
            { date: '2026-01-01', value: 1 },
            { date: '2026-03-31', value: 2 },
        ]
        // 89 days of span for a 90-day period: within the 3-day tolerance.
        assert.equal(changeReference(points, 90), 'vs 90 days ago')
    })

    test('a history shorter than the period quotes its real span', () => {
        const points: KpiPoint[] = [
            { date: '2026-03-01', value: 1 },
            { date: '2026-03-11', value: 2 },
        ]
        assert.equal(changeReference(points, 90), 'vs 10 days ago')
    })

    test('one day uses the singular', () => {
        assert.equal(changeReference(pts(1, 2), 30), 'vs 1 day ago')
    })

    test('points out of order are sorted first', () => {
        const points: KpiPoint[] = [
            { date: '2026-03-11', value: 2 },
            { date: '2026-03-01', value: 1 },
        ]
        assert.equal(changeReference(points, 90), 'vs 10 days ago')
    })
})

describe('dates', () => {
    test('formatKpiDate reads a calendar day as UTC', () => {
        assert.equal(formatKpiDate('2026-08-15'), 'Aug 15, 2026')
        assert.equal(formatKpiDate('2026-01-01'), 'Jan 1, 2026')
    })

    test('formatKpiAxisDate: day on a short range, month and apostrophe year on a long one', () => {
        assert.equal(formatKpiAxisDate('2025-10-05', false), 'Oct 5')
        assert.equal(formatKpiAxisDate('2025-10-05', true), 'Oct ’25')
    })
})

describe('rollingNote / hasTrend / isHttpsUrl', () => {
    const series = (period_days: number | null): KpiSeries => ({ key: 'k', source: 's', metric: 'm', period_days, currency: null, points: [] })

    test('rollingNote', () => {
        assert.equal(rollingNote([]), 'Rolling totals')
        assert.equal(rollingNote([series(null)]), 'Rolling totals')
        assert.equal(rollingNote([series(28), series(28)]), 'Rolling 28-day totals')
        assert.equal(rollingNote([series(30), series(28)]), 'Rolling 28 / 30-day totals')
    })

    test('hasTrend needs one series with 2 points', () => {
        assert.equal(hasTrend([]), false)
        assert.equal(hasTrend([{ key: 'a', name: 'a', currency: null, points: pts(1) }]), false)
        assert.equal(hasTrend([{ key: 'a', name: 'a', currency: null, points: pts(1, 2) }]), true)
    })

    test('isHttpsUrl only accepts https links', () => {
        assert.equal(isHttpsUrl('https://example.com/a'), true)
        assert.equal(isHttpsUrl('http://example.com'), false)
        assert.equal(isHttpsUrl('javascript:alert(1)'), false)
        assert.equal(isHttpsUrl(null), false)
        assert.equal(isHttpsUrl(undefined), false)
    })
})

describe('kpiFamilies', () => {
    const make = (key: string, metric: string, currency: string | null, period: number | null, n = 2): KpiSeries => ({
        key,
        source: key.split('.')[0]!,
        metric,
        period_days: period,
        currency,
        points: pts(...Array.from({ length: n }, (_, i) => i + 1)),
    })

    test('no history still gives the three families, empty', () => {
        for (const history of [null, undefined, { days: 30, series: [] } satisfies KpiHistory]) {
            const families = kpiFamilies(history)
            assert.deepEqual(families.map((f) => f.id), ['clicks', 'users', 'revenue'])
            assert.ok(families.every((f) => f.series.length === 0))
        }
        assert.equal(kpiFamilies(null)[0]!.sources, 'Search Console')
        assert.equal(kpiFamilies(null)[1]!.sources, 'Google Analytics')
    })

    test('single-unit families pick their own series', () => {
        const families = kpiFamilies({
            days: 90,
            series: [make('gsc.clicks_28d', 'clicks_28d', null, 28), make('ga4.users_28d', 'users_28d', null, 28)],
        })
        assert.equal(families[0]!.series.length, 1)
        assert.equal(families[0]!.note, 'Rolling 28-day totals')
        assert.equal(families[1]!.series[0]!.name, 'Google Analytics')
    })

    test('series with fewer than 2 points are dropped', () => {
        const families = kpiFamilies({ days: 30, series: [make('gsc.clicks_28d', 'clicks_28d', null, 28, 1)] })
        assert.equal(families[0]!.series.length, 0)
    })

    test('revenue is split by currency, sorted, and titled', () => {
        const families = kpiFamilies({
            days: 30,
            series: [
                make('adsense.earnings_28d', 'earnings_28d', 'USD', 28),
                make('amazon.earnings_7d', 'earnings_7d', 'EUR', 7),
            ],
        })
        const revenue = families.slice(2)
        assert.deepEqual(revenue.map((f) => f.id), ['revenue-EUR', 'revenue-USD'])
        assert.deepEqual(revenue.map((f) => f.title), ['Revenue (EUR)', 'Revenue (USD)'])
        assert.ok(revenue.every((f) => f.format === 'currency'))
    })

    test('a single currency keeps the plain "Revenue" title', () => {
        const families = kpiFamilies({
            days: 30,
            series: [make('adsense.earnings_28d', 'earnings_28d', 'USD', 28), make('amazon.earnings_30d', 'earnings_30d', 'USD', 30)],
        })
        const revenue = families.slice(2)
        assert.equal(revenue.length, 1)
        assert.equal(revenue[0]!.title, 'Revenue')
        assert.equal(revenue[0]!.note, 'Rolling 28 / 30-day totals')
        assert.equal(revenue[0]!.series.length, 2)
        assert.equal(revenue[0]!.series[0]!.name, 'AdSense · 28-day · USD')
    })
})

describe('engagement rate', () => {
    const engagement = (points: KpiPoint[]): KpiSeries => ({
        key: 'ga4.engagement_rate_28d',
        source: 'ga4',
        metric: 'engagement_rate_28d',
        period_days: 28,
        currency: null,
        points,
    })
    const users: KpiSeries = {
        key: 'ga4.users_28d',
        source: 'ga4',
        metric: 'users_28d',
        period_days: 28,
        currency: null,
        points: pts(100, 200),
    }

    test('absent series or history: null', () => {
        assert.equal(latestEngagementRate(null), null)
        assert.equal(latestEngagementRate(undefined), null)
        assert.equal(latestEngagementRate({ days: 30, series: [users] }), null)
    })

    test('empty series: null', () => {
        assert.equal(latestEngagementRate({ days: 30, series: [engagement([])] }), null)
    })

    test('a single point is enough', () => {
        assert.equal(latestEngagementRate({ days: 30, series: [engagement([{ date: '2026-03-01', value: 0.69 }])] }), 0.69)
    })

    test('the most recent point wins, whatever the order', () => {
        const points: KpiPoint[] = [
            { date: '2026-03-03', value: 54.2 },
            { date: '2026-03-01', value: 70 },
            { date: '2026-03-02', value: 60 },
        ]
        assert.equal(latestEngagementRate({ days: 30, series: [engagement(points)] }), 54.2)
    })

    test('a zero rate is a value, not "unknown"', () => {
        assert.equal(latestEngagementRate({ days: 30, series: [engagement([{ date: '2026-03-01', value: 0 }])] }), 0)
    })

    test('threshold is decided on the displayed value (one decimal)', () => {
        assert.equal(LOW_ENGAGEMENT_RATE, 10)
        assert.equal(isLowEngagement(9.94), true) // shown 9.9%
        assert.equal(isLowEngagement(9.95), false) // shown 10%
        assert.equal(isLowEngagement(9.99), false) // shown 10%
        assert.equal(isLowEngagement(10), false)
        assert.equal(isLowEngagement(9.9), true)
        assert.equal(formatChange(9.94), '9.9%')
        assert.equal(formatChange(9.95), '10%')
        assert.equal(formatChange(9.99), '10%')
        assert.equal(isLowEngagement(0.69), true)
        assert.equal(isLowEngagement(54.2), false)
    })

    test('the Users family carries it, even with a single engagement point', () => {
        const history: KpiHistory = { days: 30, series: [users, engagement([{ date: '2026-03-01', value: 0.69 }])] }
        const families = kpiFamilies(history)
        assert.equal(families[1]!.id, 'users')
        assert.equal(families[1]!.engagement, 0.69)
        // Never drawn: it is not among the series of any family.
        assert.ok(families.every((f) => f.series.every((s) => s.key !== 'ga4.engagement_rate_28d')))
        assert.equal(families[1]!.series.length, 1)
    })

    test('other families do not carry it; Users has null when unknown', () => {
        const families = kpiFamilies({ days: 30, series: [users] })
        assert.equal(families[1]!.engagement, null)
        assert.equal(families[0]!.engagement, undefined)
        assert.ok(families.slice(2).every((f) => f.engagement === undefined))
    })
})

describe('groupMilestones', () => {
    const m = (occurred_on: string, title: string, is_global = false) => ({ occurred_on, title, is_global })
    // 100-day range: 2 % = 2 days.
    const from = '2026-01-01'
    const to = '2026-04-11'

    test('no milestone, none given: no marker', () => {
        assert.deepEqual(groupMilestones([], from, to), [])
        assert.deepEqual(groupMilestones(null, from, to), [])
        assert.deepEqual(groupMilestones(undefined, from, to), [])
    })

    test('a milestone outside the range is left out, the bounds are included', () => {
        const out = groupMilestones([m('2025-12-31', 'before'), m('2026-04-12', 'after'), m('2026-01-01', 'first'), m('2026-04-11', 'last')], from, to)
        assert.deepEqual(out.map((x) => x.titles), [['first'], ['last']])
    })

    test('two close milestones form one marker dated on the earliest', () => {
        const out = groupMilestones([m('2026-02-11', 'b'), m('2026-02-10', 'a')], from, to)
        assert.deepEqual(out, [{ date: '2026-02-10', isGlobal: false, titles: ['a', 'b'] }])
    })

    test('two distant milestones stay separate, whatever the input order', () => {
        const out = groupMilestones([m('2026-03-20', 'late'), m('2026-01-10', 'early')], from, to)
        assert.deepEqual(out.map((x) => [x.date, x.titles]), [['2026-01-10', ['early']], ['2026-03-20', ['late']]])
    })

    test('grouping is anchored on the first date: a run does not chain into one marker', () => {
        const out = groupMilestones([m('2026-02-01', 'a'), m('2026-02-03', 'b'), m('2026-02-05', 'c')], from, to)
        assert.deepEqual(out.map((x) => x.titles), [['a', 'b'], ['c']])
    })

    test('a marker is global only when all its milestones are', () => {
        const out = groupMilestones([m('2026-02-01', 'g', true), m('2026-02-02', 's'), m('2026-03-01', 'g2', true)], from, to)
        assert.deepEqual(out.map((x) => x.isGlobal), [false, true])
    })

    test('a one-day range does not divide by zero', () => {
        assert.equal(groupMilestones([m('2026-02-01', 'a')], '2026-02-01', '2026-02-01').length, 1)
    })
})

describe('markerTooltip and nearestDateIndex', () => {
    test('lists at most 5 titles then counts the rest', () => {
        const marker = { date: '2026-02-01', isGlobal: false, titles: ['1', '2', '3', '4', '5', '6', '7'] }
        assert.deepEqual(markerTooltip(marker), { titles: ['1', '2', '3', '4', '5'], more: 2 })
        assert.deepEqual(markerTooltip({ ...marker, titles: ['1'] }), { titles: ['1'], more: 0 })
    })

    test('finds the closest date of the axis', () => {
        const dates = ['2026-02-01', '2026-02-02', '2026-02-05']
        assert.equal(nearestDateIndex(dates, '2026-02-02'), 1)
        assert.equal(nearestDateIndex(dates, '2026-02-04'), 2)
        assert.equal(nearestDateIndex([], '2026-02-04'), -1)
    })
})

describe('search clicks (Google + Bing)', () => {
    const day = (d: string, google: number, bing: number): SearchClicksDay => ({ day: d, clicks: google + bing, google, bing })
    const days = [day('2026-03-02', 5, 1), day('2026-03-01', 10, 2), day('2026-03-03', 0, 0)]

    test('daily points are sorted by date', () => {
        assert.deepEqual(searchClicksDailyPoints(days), [
            { date: '2026-03-01', value: 12 },
            { date: '2026-03-02', value: 6 },
            { date: '2026-03-03', value: 0 },
        ])
        assert.deepEqual(searchClicksDailyPoints(null), [])
    })

    test('the clicks family draws the daily series, with a daily note and no rolling variation', () => {
        const family = kpiFamilies({ days: 30, series: [] }, days)[0]!
        assert.equal(family.id, 'clicks')
        assert.equal(family.daily, true)
        assert.equal(family.series[0]!.name, 'Google + Bing')
        assert.equal(family.series[0]!.points.length, 3)
        assert.equal(family.note, 'Daily totals')
        assert.equal(sumPoints(family.series[0]!.points), 18)
    })

    test('without enough daily points the GSC curve is kept', () => {
        for (const empty of [[], null, undefined, [day('2026-03-01', 1, 1)]]) {
            const family = kpiFamilies(null, empty)[0]!
            assert.equal(family.daily, undefined)
            assert.equal(family.sources, 'Search Console')
        }
    })

    test('runSearchClicks: total, variation against the previous value, split', () => {
        assert.deepEqual(
            runSearchClicks({ search_clicks_28d: 1200, search_clicks_prev_28d: 1000, gsc_clicks_28d: 1000, bing_clicks_28d: 200 }),
            { total: 1200, change: 20, google: 1000, bing: 200 },
        )
        assert.equal(runSearchClicks({ search_clicks_28d: 90, search_clicks_prev_28d: 100 })!.change, -10)
    })

    test('runSearchClicks: nothing without search_clicks_28d, no variation without a previous value above 0', () => {
        assert.equal(runSearchClicks(null), null)
        assert.equal(runSearchClicks(undefined), null)
        assert.equal(runSearchClicks({ gsc_clicks_28d: 5 }), null)
        assert.equal(runSearchClicks({ search_clicks_28d: null }), null)
        assert.equal(runSearchClicks({ search_clicks_28d: 'x' }), null)
        assert.equal(runSearchClicks({ search_clicks_28d: 10, search_clicks_prev_28d: 0 })!.change, null)
        assert.equal(runSearchClicks({ search_clicks_28d: 10 })!.change, null)
        assert.equal(runSearchClicks({ search_clicks_28d: 10 })!.google, null)
    })

    test('searchClicksDetail', () => {
        // Same grouping as the totals of the pages (formatNumber), whatever the locale of the runtime.
        assert.equal(searchClicksDetail(1200, 340), `Google ${(1200).toLocaleString()} · Bing 340`)
        assert.equal(searchClicksDetail(1200, null), `Google ${(1200).toLocaleString()}`)
        assert.equal(searchClicksDetail(null, undefined), '')
    })
})

describe('datePosition', () => {
    const days = ['2026-11-01', '2026-11-04', '2026-11-10']

    test('a plotted day is its own index', () => {
        assert.equal(datePosition(days, '2026-11-01'), 0)
        assert.equal(datePosition(days, '2026-11-04'), 1)
        assert.equal(datePosition(days, '2026-11-10'), 2)
    })

    test('a day between two points is interpolated in calendar days', () => {
        assert.equal(datePosition(days, '2026-11-02'), 1 / 3)
        assert.equal(datePosition(days, '2026-11-07'), 1.5)
    })

    test('a day outside the range, an invalid day or no point gives undefined', () => {
        assert.equal(datePosition(days, '2026-10-31'), undefined)
        assert.equal(datePosition(days, '2026-11-11'), undefined)
        assert.equal(datePosition(days, 'nope'), undefined)
        assert.equal(datePosition([], '2026-11-01'), undefined)
    })

    test('a single plotted day', () => {
        assert.equal(datePosition(['2026-11-01'], '2026-11-01'), 0)
        assert.equal(datePosition(['2026-11-01'], '2026-11-02'), undefined)
    })

    test('the interpolation holds across a month boundary', () => {
        assert.equal(datePosition(['2026-10-30', '2026-11-03'], '2026-11-01'), 0.5)
    })
})

describe('valueAxisFormatter', () => {
    test('numbers: the short form while every tick reads differently', () => {
        const ticks = axisTicks([1000, 1300])!
        assert.equal(valueAxisFormatter(ticks, 'number', null)(1200), '1.2K')
    })

    test('currency: compact with its symbol, the grouped amount when two ticks would read the same', () => {
        assert.equal(valueAxisFormatter(axisTicks([1000, 5000])!, 'currency', 'EUR')(1200), '€1.2K')
        const close = axisTicks([2001, 2009])!
        assert.equal(valueAxisFormatter(close, 'currency', 'EUR')(2004), '€2,004')
    })

    test('an invalid currency code keeps the full amount with the raw code', () => {
        assert.equal(valueAxisFormatter(axisTicks([1, 2])!, 'currency', 'xx')(5), formatKpiValue(5, 'currency', 'xx'))
    })
})
