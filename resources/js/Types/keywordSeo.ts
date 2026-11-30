export interface SeoBrief {
    audience: string | null
    money_pages: { url: string; note: string | null }[] | null
    focus_topics: string[] | null
    known_competitors: { domain: string; note: string | null }[] | null
    notes_markdown: string | null
    business_name?: string | null
    brand_terms?: string[] | null
    keyword_seeding?: boolean
}

/** Keep links intact while displaying only the path on a known site. */
export function keywordPagePath(value: string): string {
    try {
        const url = new URL(value)
        return url.pathname + url.search + url.hash
    } catch {
        return value
    }
}

const INDEX_VERDICTS: Record<string, string> = {
    PASS: 'Indexed',
    NEUTRAL: 'Not indexed',
    FAIL: 'Indexing issue',
    PARTIAL: 'Partially indexed',
    VERDICT_UNSPECIFIED: 'Not inspected',
}

export function indexVerdictLabel(value: string | null | undefined): string {
    return INDEX_VERDICTS[value ?? ''] ?? (value ? 'Unknown status' : 'Not inspected')
}
