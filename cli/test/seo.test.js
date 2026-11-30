import { test } from 'node:test'
import assert from 'node:assert/strict'
import { commands, resolveSite, formatText, executeSeo } from '../src/commands/seo.js'

async function run(name, argument, options, get) {
    const output = [], errors = []
    let code = 0
    await executeSeo(commands.find(command => command.name === name), argument, options, {
        getClient: () => ({ get }), stdout: value => output.push(value),
        stderr: value => errors.push(value), fail: () => { code = 1 },
    })
    return { output, errors, code }
}

test('numeric IDs bypass listing; aliases are case insensitive across pages', async () => {
    assert.equal(await resolveSite({ get() { throw Error('unexpected listing') } }, '42'), '42')
    const pages = []
    const client = { async get(path, { params }) {
        assert.equal(path, '/sites')
        pages.push(params.page)
        return { data: { data: params.page === 2 ? [{ id: 42, alias: 'MySite' }] : [], meta: { last_page: 2 } } }
    } }
    assert.equal(await resolveSite(client, 'MYSITE'), '42')
    assert.deepEqual(pages, [1, 2])
    await assert.rejects(resolveSite(client, 'missing'), /Unknown site alias/)
    await assert.rejects(resolveSite({ get: async () => ({ data: { data: [{ id: 1, alias: 'a' }, { id: 2, alias: 'A' }] } }) }, 'a'), /Ambiguous/)
})

test('JSON keeps the full envelope; query options map to API names', async () => {
    const body = { data: [{ id: 7, keyword: 'hello' }], meta: { current_page: 2 }, links: { next: 'next' } }
    const result = await run('keywords', '12', { json: true, tier: 'daily', isTarget: '1', active: '0', perPage: '20', page: '2', q: 'a & b', invented: 'no' }, async (path, { params }) => {
        assert.equal(path, '/sites/12/tracked-keywords')
        assert.deepEqual(params, { tier: 'daily', active: '0', is_target: '1', q: 'a & b', page: '2', per_page: '20' })
        return { data: body }
    })
    assert.deepEqual(result, { output: [JSON.stringify(body)], errors: [], code: 0 })
})

test('all endpoints issue one GET for numeric IDs', async () => {
    const routes = {
        sites: '/sites', keywords: '/sites/8/tracked-keywords', history: '/tracked-keywords/8/history',
        serp: '/tracked-keywords/8/serp/latest', competitors: '/sites/8/serp/competitors',
        'ai-overviews': '/sites/8/serp/ai-overviews', insights: '/sites/8/seo-insights', brief: '/sites/8/seo-brief',
        updates: '/search-engine-updates', index: '/sites/8/index-states', crux: '/sites/8/url-crux',
        links: '/sites/8/backlinks', 'ai-traffic': '/sites/8/ai-referrals', revenue: '/sites/8/page-revenue', daily: '/sites/8/seo-daily',
    }
    for (const [name, expected] of Object.entries(routes)) {
        let calls = 0
        const result = await run(name, '8', {}, async (path, { params }) => {
            calls++
            assert.equal(path, expected)
            assert.deepEqual(params, {})
            return { data: { data: [] } }
        })
        assert.equal(calls, 1)
        assert.deepEqual(result, { output: ['(empty)'], errors: [], code: 0 })
    }
})

test('tables show identity and pagination; nested reports remain readable', () => {
    const text = formatText({ data: [{ id: 4, alias: 'example', primary_domain: 'example.com', secret: 'omit' }], meta: { current_page: 1, last_page: 2, total: 30 } }, ['id', 'alias', 'primary_domain'])
    assert.match(text, /id\s+alias\s+primary_domain/)
    assert.match(text, /4\s+example\s+example.com/)
    assert.doesNotMatch(text, /secret|omit/)
    assert.match(text, /Page 1\/2 \(30 total\)/)
    const history = formatText({ keyword: { keyword: 'test' }, gsc_daily: [{ day: '2026-11-14', clicks: 0 }], serp: [] })
    assert.match(history, /keyword: test/)
    assert.match(history, /2026-11-14\s+0/)
    assert.match(history, /serp:\n\(empty\)/)
    assert.match(formatText({ data: { results: [{ title: '\u001b[31munsafe\nrow' }] } }), /unsafe row/)
    assert.equal(formatText({ data: null }), '-')
})

for (const [status, expected] of [[401, /401.*Not authenticated/], [403, /403.*token lacks the seo:read ability/], [404, /404.*not found/], [422, /Invalid query/], [500, /HTTP 500/], [undefined, /Network error/]]) {
    test(`error ${status ?? 'network'} writes stderr and exits 1 without leaking secrets`, async () => {
        const result = await run('sites', undefined, { json: true }, async () => {
            throw Object.assign(new Error('Bearer secret-token'), { response: status ? { status, data: { message: 'secret-token' } } : undefined })
        })
        assert.equal(result.code, 1)
        assert.deepEqual(result.output, [])
        assert.match(result.errors[0], expected)
        assert.doesNotMatch(result.errors[0], /secret-token/)
    })
}

test('unknown alias fails before requesting an SEO resource', async () => {
    const result = await run('links', 'unknown', {}, async path => {
        assert.equal(path, '/sites')
        return { data: { data: [] } }
    })
    assert.equal(result.code, 1)
    assert.match(result.errors[0], /Unknown site alias/)
})

test('Commander dispatches options and aliases through the registered group', async t => {
    let Command
    try { ({ Command } = await import('commander')) } catch (error) {
        if (error.code !== 'ERR_MODULE_NOT_FOUND') throw error
        return t.skip('commander is not installed')
    }
    const { registerSeo } = await import('../src/commands/seo.js')
    const program = new Command()
    const output = [], requests = []
    registerSeo(program, {
        getClient: () => ({ async get(path, { params }) {
            requests.push([path, params])
            return { data: path === '/sites' ? { data: [{ id: 3, alias: 'Example' }] } : { data: [] } }
        } }),
        stdout: value => output.push(value), stderr: value => assert.fail(value), fail: () => assert.fail('command failed'),
    })
    await program.parseAsync(['node', 'up', 'seo', 'keywords', 'EXAMPLE', '--is-target', '1', '--per-page', '10', '--json'])
    assert.deepEqual(requests, [['/sites', { page: 1 }], ['/sites/3/tracked-keywords', { is_target: '1', per_page: '10' }]])
    assert.deepEqual(output, ['{"data":[]}'])
})
