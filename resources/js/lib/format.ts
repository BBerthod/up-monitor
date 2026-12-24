// Shared display formatters. Pure functions, English / en-US output.
// Run the unit tests with `npm test`.

// ─── Relative time ───────────────────────────────────────────────────────────

/** "just now" / "5m ago" / "3h ago" / "2d ago" at minute granularity; `empty` when there is no date. */
export function timeAgo(
    iso: string | null | undefined,
    { empty = '', justNow = 'just now' }: { empty?: string; justNow?: string } = {},
): string {
    if (!iso) return empty
    const m = Math.floor((Date.now() - new Date(iso).getTime()) / 60_000)
    if (m < 1) return justNow
    if (m < 60) return `${m}m ago`
    if (m < 1440) return `${Math.floor(m / 60)}h ago`
    return `${Math.floor(m / 1440)}d ago`
}

/** "12s ago" / "5m ago" / "3h ago" (never days) at second granularity; empty string when there is no date. */
export function timeAgoSeconds(iso: string | null): string {
    if (!iso) return ''
    const diff = Math.floor((Date.now() - new Date(iso).getTime()) / 1000)
    if (diff < 60) return `${diff}s ago`
    if (diff < 3600) return `${Math.floor(diff / 60)}m ago`
    return `${Math.floor(diff / 3600)}h ago`
}

// ─── Durations ───────────────────────────────────────────────────────────────

/** Rounded span: "42s", "5 min", "2h 5m", "3d 4h" (at least 1s). */
export function formatDuration(seconds: number): string {
    if (seconds < 60) return `${Math.max(1, Math.round(seconds))}s`
    const minutes = Math.round(seconds / 60)
    if (minutes < 60) return `${minutes} min`
    const hours = Math.floor(minutes / 60)
    if (hours < 24) return minutes % 60 ? `${hours}h ${minutes % 60}m` : `${hours}h`
    const days = Math.floor(hours / 24)
    return hours % 24 ? `${days}d ${hours % 24}h` : `${days}d`
}

/** Elapsed span: "45s", "5m 3s", "2h 5m" (hours never roll over to days); empty string for null. */
export function formatElapsed(seconds: number | null): string {
    if (seconds === null) return ''
    if (seconds < 60) return `${seconds}s`
    if (seconds < 3600) return `${Math.floor(seconds / 60)}m ${seconds % 60}s`
    return `${Math.floor(seconds / 3600)}h ${Math.floor((seconds % 3600) / 60)}m`
}

// ─── Numbers and units ───────────────────────────────────────────────────────

/** Locale-grouped number followed by an optional suffix; "—" for null/undefined. */
export function formatNumber(n: number | null | undefined, suffix = ''): string {
    if (n == null) return '—'
    return n.toLocaleString() + suffix
}

/** One-decimal percentage ("12.3%"); "—" for null/undefined. */
export function formatPercent(n: number | null | undefined): string {
    if (n == null) return '—'
    return n.toFixed(1) + '%'
}

/** Rounded milliseconds ("123 ms"); "—" for null/undefined. */
export function formatMs(n: number | null | undefined): string {
    if (n == null) return '—'
    return Math.round(n) + ' ms'
}

/** Megabytes to gigabytes with one decimal, unit-less ("1.5"). */
export function mbToGb(mb: number): string {
    return (mb / 1024).toFixed(1)
}

/** Memory in MiB, switching to GiB from 1024 ("512 MiB", "1.5 GiB"); non-finite or negative input reads "0 MiB". */
export function formatMemMb(mb: number): string {
    if (!Number.isFinite(mb) || mb < 0) return '0 MiB'
    if (mb >= 1024) {
        const gb = mb / 1024
        const value = gb.toFixed(1).replace(/\.0$/, '')
        return `${value} GiB`
    }
    return `${Math.round(mb)} MiB`
}

/** CPU percentage, no decimal from 10 up ("42%", "3.5%"). */
export function formatCpuPercent(cpu: number): string {
    const n = Number.isFinite(cpu) ? cpu : 0
    const value = Math.abs(n) >= 10 ? n.toFixed(0) : n.toFixed(1)
    return `${value.replace(/\.0$/, '')}%`
}

// ─── Dates ───────────────────────────────────────────────────────────────────

/** "Jan 5, 2026". */
export function formatDate(iso: string): string {
    return new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
}

/** "Jan 5". */
export function formatMonthDay(iso: string): string {
    return new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
}

/** "Jan 5, 02:30 PM"; `empty` when there is no date. */
export function formatDateTime(iso: string | null | undefined, empty = ''): string {
    if (!iso) return empty
    return new Date(iso).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })
}

/** "Jan 5, 2026, 02:30 PM"; `empty` when there is no date. */
export function formatDateTimeYear(iso: string | null | undefined, empty = ''): string {
    if (!iso) return empty
    return new Date(iso).toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

/** Browser-default date and time (no locale, no options). */
export function formatLocalDateTime(iso: string): string {
    return new Date(iso).toLocaleString()
}
