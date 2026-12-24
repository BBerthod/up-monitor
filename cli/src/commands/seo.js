// This module deliberately has no runtime dependencies: HTTP and output are injected.
const pagination = ['page', 'per-page']
const dates = ['from', 'to']
const metrics = ['url', 'latest', ...pagination]
export const commands = [
    { name: 'sites', path: '/sites', options: ['tracking', ...pagination], columns: ['id', 'alias', 'primary_domain'] },
    { name: 'keywords', argument: 'site', path: '/sites/:id/tracked-keywords', options: ['market', 'tier', 'active', 'is-target', 'q', ...pagination], columns: ['id', 'keyword', 'market', 'tier', 'is_target', 'last_position'] },
    { name: 'history', argument: 'keywordId', path: '/tracked-keywords/:id/history', options: dates },
    { name: 'serp', argument: 'keywordId', path: '/tracked-keywords/:id/serp/latest', options: [] },
    { name: 'competitors', argument: 'site', path: '/sites/:id/serp/competitors', options: ['days', 'limit'] },
    { name: 'ai-overviews', argument: 'site', path: '/sites/:id/serp/ai-overviews', options: ['days', 'limit'] },
    { name: 'insights', argument: 'site', path: '/sites/:id/seo-insights', options: ['days', 'include-acknowledged', ...pagination], columns: ['id', 'type', 'severity', 'title', 'detected_at'] },
    { name: 'brief', argument: 'site', path: '/sites/:id/seo-brief', options: [] },
    { name: 'updates', path: '/search-engine-updates', options: dates },
    { name: 'index', argument: 'site', path: '/sites/:id/index-states', options: metrics },
    { name: 'crux', argument: 'site', path: '/sites/:id/url-crux', options: metrics },
    { name: 'links', argument: 'site', path: '/sites/:id/backlinks', options: metrics },
    { name: 'ai-traffic', argument: 'site', path: '/sites/:id/ai-referrals', options: [...dates, 'group'] },
    { name: 'revenue', argument: 'site', path: '/sites/:id/page-revenue', options: [...dates, 'limit'] },
    { name: 'daily', argument: 'site', path: '/sites/:id/seo-daily', options: [...dates, 'engine'] },
]

const descriptions = {
    page: 'Page number (1 or greater)', 'per-page': 'Rows per page (API limits apply)',
    from: 'Start date (YYYY-MM-DD)', to: 'End date (YYYY-MM-DD)',
    tier: 'Check frequency: daily, weekly, monthly, paused', market: 'Configured market key',
    active: 'Active keywords: 0 or 1', 'is-target': 'Target keywords: 0 or 1', q: 'Keyword substring',
    days: 'Lookback in days (API limits apply)', limit: 'Maximum rows (ignored by ai-overviews)',
    'include-acknowledged': 'Include acknowledged insights: 0 or 1',
    url: 'Filter by page URL', latest: '0 or 1 (accepted by API; latest per URL is automatic without --url)',
    group: 'Group by day or source', engine: 'Search engine: google or bing',
    tracking: 'Tracking status: tracked, paused, dropped',
}
const optionKey = name => name.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase())

class SeoError extends Error {}

export async function resolveSite(client, site) {
    if (/^\d+$/.test(String(site))) return String(site)
    const matches = []
    let page = 1
    let lastPage
    do {
        const { data: body } = await client.get('/sites', { params: { page } })
        matches.push(...body.data.filter(row => String(row.alias).toLowerCase() === String(site).toLowerCase()))
        lastPage = Number(body.meta?.last_page ?? body.last_page ?? 1)
        page++
    } while (page <= lastPage)
    if (!matches.length) throw new SeoError('Unknown site alias. Run: up seo sites')
    if (matches.length > 1) throw new SeoError('Ambiguous site alias. Use the numeric site ID.')
    return String(matches[0].id)
}

// Never render Axios errors or response messages: they may contain credentials.
export function errorMessage(error) {
    if (error instanceof SeoError) return error.message
    const status = error.response?.status
    if (status === 401) return '401: Not authenticated. Run: up login <token> or set UP_TOKEN.'
    if (status === 403) return '403: token lacks the seo:read ability, or access to this resource is denied.'
    if (status === 404) return '404: Resource not found.'
    if (status === 422) return '422: Invalid query parameters. Check the command help and API limits.'
    if (status) return `HTTP ${status}: SEO request failed.`
    return 'Network error: Unable to reach Up. Check UP_URL and your connection.'
}

const cell = value => {
    const text = value == null ? '-' : typeof value === 'object' ? JSON.stringify(value) : String(value)
    const line = text.replace(/[\x00-\x1f\x7f-\x9f]/g, ' ')
    return line.length > 64 ? `${line.slice(0, 61)}...` : line
}
function table(rows, columns) {
    if (!rows.length) return '(empty)'
    const keys = columns ?? [...new Set(rows.flatMap(row => Object.keys(row ?? {})))]
    const values = rows.map(row => keys.map(key => cell(row?.[key])))
    const widths = keys.map((key, index) => Math.max(key.length, ...values.map(row => row[index].length)))
    return [keys, ...values].map(row => row.map((value, index) => value.padEnd(widths[index])).join('  ').trimEnd()).join('\n')
}
function render(value, columns) {
    if (Array.isArray(value)) {
        if (value.every(row => row && typeof row === 'object' && !Array.isArray(row))) return table(value, columns)
        return value.length ? value.map(cell).join('\n') : '(empty)'
    }
    if (value && typeof value === 'object') {
        return Object.entries(value).map(([key, item]) => item && typeof item === 'object'
            ? `${key}:\n${render(item)}` : `${key}: ${cell(item)}`).join('\n') || '(empty)'
    }
    return cell(value)
}
export function formatText(body, columns) {
    const content = render(body && Object.hasOwn(body, 'data') ? body.data : body, columns)
    const pagination = body?.meta ?? body
    return pagination?.current_page != null
        ? `${content}\nPage ${pagination.current_page}/${pagination.last_page} (${pagination.total} total)`
        : content
}

export async function executeSeo(spec, argument, options, { getClient, stdout, stderr, fail }) {
    try {
        const client = await getClient()
        const id = spec.argument === 'site' ? await resolveSite(client, argument) : argument
        const params = {}
        for (const name of spec.options) {
            const value = options[optionKey(name)]
            if (value !== undefined) params[name.replaceAll('-', '_')] = value
        }
        const { data } = await client.get(spec.path.replace(':id', encodeURIComponent(id)), { params })
        stdout(options.json ? JSON.stringify(data) : formatText(data, spec.columns))
    } catch (error) {
        stderr(errorMessage(error))
        fail()
    }
}

export function registerSeo(program, dependencies) {
    const seo = program.command('seo').description('Read-only SEO API commands')
    for (const spec of commands) {
        const command = seo.command(`${spec.name}${spec.argument ? ` <${spec.argument}>` : ''}`)
            .description(`GET /api${spec.path.replace(':id', `{${spec.argument}}`)}`)
            .option('--json', 'Print the full API JSON response without decoration')
        for (const name of spec.options) command.option(`--${name} <value>`, descriptions[name])
        command.action((...args) => executeSeo(spec, spec.argument ? args[0] : undefined, args[spec.argument ? 1 : 0], dependencies))
    }
    return seo
}
