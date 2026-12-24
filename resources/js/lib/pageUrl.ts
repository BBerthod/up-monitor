/**
 * URL of one page of a Laravel paginator, built from the links it sent so the active filters stay in
 * the query string. `fallback` is used when no link carries a URL.
 */
export function pageUrl(
    links: Array<{ url: string | null }> | null | undefined,
    page: number,
    fallback: string,
): string {
    const url = new URL(links?.find((l) => l.url)?.url ?? fallback, 'http://localhost')
    url.searchParams.set('page', String(page))
    return url.pathname + url.search
}
