const SCHEME = /^[a-z][a-z0-9+.-]*:\/\//i

/**
 * Splits a URL into segments a narrow box may wrap between: after the `//` of the scheme, and before
 * every `/` and `.` of the rest. The caller renders a `<wbr>` between two segments, so a long URL
 * wraps at its natural joints instead of in the middle of a word. Joining the segments gives back
 * the URL unchanged.
 */
export function urlSegments(url: string): string[] {
    const scheme = SCHEME.exec(url)?.[0] ?? ''
    const segments: string[] = scheme ? [scheme] : []
    let current = ''
    for (const char of url.slice(scheme.length)) {
        if ((char === '/' || char === '.') && current !== '') {
            segments.push(current)
            current = ''
        }
        current += char
    }
    if (current !== '') segments.push(current)
    return segments
}

const FULL_URL = /https?:\/\/([^\s/"'<>]+)([^\s"'<>]*)/gi

/**
 * Shortens the URLs quoted in an alert title to their path ("https://example.com/guide/" reads
 * "/guide/"): the site is always written next to the title, and a long host pushed the part that
 * matters out of sight. A home page keeps its host.
 */
export function shortenUrls(text: string): string {
    return text.replace(FULL_URL, (_url, host: string, path: string) => (path.length > 1 ? path : host))
}
