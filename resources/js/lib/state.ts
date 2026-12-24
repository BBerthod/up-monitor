// One vocabulary for "the state of a thing". Every business vocabulary of the app
// (monitor status, severity, report status, container health, heartbeat, ...) is
// converted here to a `Tone` and a label; StateDot draws the tone as a dot and the theme's
// Etiquette as a word (`etiquetteTon`).
// Pure functions, no Vue import: run with `npm test` (state.test.ts).
//
// Console rule kept from the old badges: colour signals a problem. A healthy
// state is a filled dot with calm text, only warning and danger tint the pill.
// An unknown value never throws: it falls back to a neutral tone and its raw text.

export type Tone = 'ok' | 'warning' | 'danger' | 'info' | 'neutral' | 'muted'

export interface StateView {
    tone: Tone
    label: string
}

export const TONES: readonly Tone[] = ['ok', 'warning', 'danger', 'info', 'neutral', 'muted']

/** Tones drawn as a hollow ring: the shape differs from the filled dots, not only the colour. */
export const HOLLOW_TONES: readonly Tone[] = ['neutral', 'muted']

// Presentation: design-system tokens only (charte.css), light and dark follow the
// theme. Text uses the AA-checked pairs (--alerte on --alerte-fond, --danger on
// --danger-fond); the dot is a graphic, so it takes the --etat-* colours.
// Class strings are written in full so Tailwind can find them.

export const TONE_TEXT: Record<Tone, string> = {
    ok: 'text-[var(--doux)]',
    warning: 'text-[var(--alerte)]',
    danger: 'text-[var(--danger)]',
    info: 'text-[var(--info)]',
    neutral: 'text-[var(--doux)]',
    muted: 'text-[var(--faible)]',
}

export const TONE_DOT: Record<Tone, string> = {
    ok: 'bg-[var(--etat-ok)]',
    warning: 'bg-[var(--etat-avert)]',
    danger: 'bg-[var(--etat-erreur)]',
    info: 'bg-[var(--info)]',
    neutral: 'border-[1.5px] border-[var(--doux)] bg-transparent',
    muted: 'border-[1.5px] border-[var(--faible)] bg-transparent',
}

/** The tone of the theme's Etiquette for each tone of the vocabulary: ok is succes, warning alerte, neutral neutre, muted attenue. */
export type EtiquetteTon = 'succes' | 'alerte' | 'danger' | 'info' | 'neutre' | 'attenue'

export const ETIQUETTE_TON: Record<Tone, EtiquetteTon> = {
    ok: 'succes',
    warning: 'alerte',
    danger: 'danger',
    info: 'info',
    neutral: 'neutre',
    muted: 'attenue',
}

export const etiquetteTon = (tone: Tone): EtiquetteTon => ETIQUETTE_TON[tone]

/** A card or row tinted by its state: border and fill. Only warning and danger tint; the rest stays plain. */
export const TONE_CARD: Record<Tone, string> = {
    ok: 'border-bord bg-surface/70',
    warning: 'border-[var(--etat-avert)] bg-[var(--alerte-fond)]',
    danger: 'border-[var(--etat-erreur)] bg-[var(--danger-fond)]',
    info: 'border-bord bg-surface/70',
    neutral: 'border-bord bg-surface/70',
    muted: 'border-bord bg-surface/70',
}

/** Same tints as TONE_CARD, for a card sitting directly on the page background: the plain tones take the glass `carte`. */
export const TONE_PANEL: Record<Tone, string> = {
    ...TONE_CARD,
    ok: 'carte',
    info: 'carte',
    neutral: 'carte',
    muted: 'carte',
}

/**
 * The chosen option of a segmented picker, on the solid surface. The fill is the theme's selected pair
 * (--accent-fond with --accent, as in the account menu's segments); in dark the fill alone sits too
 * close to the surface, so a 1px inset edge in --accent-trait (at least 3:1 on the surface in both
 * themes) carries the difference. An inset shadow, not a border: the segment keeps its size.
 */
export const SEGMENT_ACTIVE = 'bg-[var(--accent-fond)] text-[var(--accent)] shadow-[inset_0_0_0_1px_var(--accent-trait)]'

// ─── Helpers ─────────────────────────────────────────────────────────────────

type Table = Record<string, StateView>

const unknown = (raw: unknown): StateView => {
    const text = typeof raw === 'string' ? raw.trim() : ''
    return { tone: 'neutral', label: text || 'Unknown' }
}

// `Object.hasOwn` keeps keys such as "constructor" out of the lookup.
const pick = (table: Table, raw: string | null | undefined): StateView => {
    const key = typeof raw === 'string' ? raw.trim().toLowerCase() : ''
    return Object.hasOwn(table, key) ? table[key] : unknown(raw)
}

const tableState = (table: Table, raw: string | null | undefined): StateView => ({ ...pick(table, raw) })

// ─── Monitor and site status ─────────────────────────────────────────────────

const MONITOR: Table = {
    up: { tone: 'ok', label: 'Up' },
    down: { tone: 'danger', label: 'Down' },
    paused: { tone: 'muted', label: 'Paused' },
    pending: { tone: 'neutral', label: 'Pending' },
}

/** Monitor or site status: up, down, paused, pending. */
export const monitorState = (status: string | null | undefined): StateView => tableState(MONITOR, status)

// ─── Severity (incidents and insights) ───────────────────────────────────────

const SEVERITY: Table = {
    critical: { tone: 'danger', label: 'Critical' },
    major: { tone: 'warning', label: 'Major' },
    minor: { tone: 'warning', label: 'Minor' },
    warning: { tone: 'warning', label: 'Warning' },
    opportunity: { tone: 'neutral', label: 'Opportunity' },
    info: { tone: 'neutral', label: 'Info' },
}

/** Incident severity (critical, major, minor, warning) and insight severity (critical, warning, opportunity, info). */
export const severityState = (severity: string | null | undefined): StateView => tableState(SEVERITY, severity)

const SUMMARY: Table = {
    ok: { tone: 'ok', label: 'OK' },
    warning: { tone: 'warning', label: 'Warning' },
    critical: { tone: 'danger', label: 'Critical' },
}

/** Global level of the dashboard headline: ok, warning, critical. */
export const summaryState = (level: string | null | undefined): StateView => tableState(SUMMARY, level)

// ─── /monitor report status ──────────────────────────────────────────────────

const REPORT: Table = {
    crit: { tone: 'danger', label: 'Critical' },
    high: { tone: 'warning', label: 'High' },
    warn: { tone: 'warning', label: 'Warning' },
    ok: { tone: 'ok', label: 'OK' },
}

/** Status of a site in a /monitor report: crit, high, warn, ok. */
export const reportState = (status: string | null | undefined): StateView => tableState(REPORT, status)

// ─── Containers ──────────────────────────────────────────────────────────────

const CONTAINER: Table = {
    critical: { tone: 'danger', label: 'Critical' },
    warning: { tone: 'warning', label: 'Warning' },
    ok: { tone: 'ok', label: 'Healthy' },
    stopped: { tone: 'muted', label: 'Stopped' },
    stale: { tone: 'neutral', label: 'Stale' },
}

/**
 * Container health. A container that is not running reads as stopped, unless it
 * is already critical or warning: an alert outranks the lifecycle state.
 */
export const containerState = (status: string | null | undefined, runState?: string | null): StateView => {
    const view = tableState(CONTAINER, status)
    if (view.tone === 'ok' && runState != null && runState !== 'running') return { ...CONTAINER.stopped }
    return view
}

/** One alert rule of a container: not triggered is ok, a triggered critical rule is danger, any other triggered rule is a warning. */
export const ruleState = (status: string | null | undefined, severity?: string | null): StateView => {
    if (status !== 'triggered') return { tone: 'ok', label: 'OK' }
    return { tone: severity === 'critical' ? 'danger' : 'warning', label: 'Triggered' }
}

// ─── Heartbeats ──────────────────────────────────────────────────────────────

const HEARTBEAT: Table = {
    healthy: { tone: 'ok', label: 'Healthy' },
    late: { tone: 'warning', label: 'Late' },
    failed: { tone: 'danger', label: 'Failed' },
    never: { tone: 'neutral', label: 'Never pinged' },
    paused: { tone: 'muted', label: 'Paused' },
}

export const heartbeatState = (state: string | null | undefined): StateView => tableState(HEARTBEAT, state)

const HEARTBEAT_PING: Table = {
    success: { tone: 'ok', label: 'Success' },
    fail: { tone: 'danger', label: 'Failed' },
    start: { tone: 'neutral', label: 'Started' },
}

/** Outcome of one heartbeat ping: success, fail, start. */
export const heartbeatPingState = (status: string | null | undefined): StateView => tableState(HEARTBEAT_PING, status)

// ─── Checks (functional checks, smoke tests) ─────────────────────────────────

const CHECK: Table = {
    passed: { tone: 'ok', label: 'Passed' },
    failed: { tone: 'danger', label: 'Failed' },
    pending: { tone: 'neutral', label: 'Pending' },
}

/** Last status of a functional check or of a deployment smoke test: passed, failed, pending. */
export const checkState = (status: string | null | undefined): StateView => tableState(CHECK, status)

/** One smoke-test assertion. */
export const passFailState = (passed: boolean): StateView =>
    passed ? { tone: 'ok', label: 'PASS' } : { tone: 'danger', label: 'FAIL' }

// ─── Active / inactive ───────────────────────────────────────────────────────

export const activeState = (isActive: boolean | null | undefined): StateView =>
    isActive ? { tone: 'ok', label: 'Active' } : { tone: 'muted', label: 'Inactive' }

// ─── Site tracking status ────────────────────────────────────────────────────

const TRACKING: Table = {
    tracked: { tone: 'ok', label: 'Tracked' },
    paused: { tone: 'neutral', label: 'Paused' },
    dropped: { tone: 'muted', label: 'Dropped' },
}

/** Whether a site is collected and alerted on: tracked, paused (set aside for now), dropped (set aside for good). */
export const trackingState = (status: string | null | undefined): StateView => tableState(TRACKING, status)

// ─── Incidents ───────────────────────────────────────────────────────────────

export const incidentState = (resolved: boolean | string | null | undefined): StateView =>
    resolved ? { tone: 'muted', label: 'Resolved' } : { tone: 'danger', label: 'Ongoing' }

// ─── Cache warming ───────────────────────────────────────────────────────────

const WARM_RUN: Table = {
    completed: { tone: 'ok', label: 'Completed' },
    running: { tone: 'warning', label: 'Running' },
    failed: { tone: 'danger', label: 'Failed' },
}

export const warmRunState = (status: string | null | undefined): StateView => tableState(WARM_RUN, status)

const CACHE: Table = {
    hit: { tone: 'ok', label: 'HIT' },
    miss: { tone: 'warning', label: 'MISS' },
    bypass: { tone: 'danger', label: 'BYPASS' },
}

/** Cache header seen while warming. An unknown value keeps its text in capitals, like the known ones. */
export const cacheState = (status: string | null | undefined): StateView => {
    const view = tableState(CACHE, status)
    return view.tone === 'neutral' ? { tone: 'neutral', label: view.label.toUpperCase() } : view
}

/** HTTP status code of a warmed URL: 0 is a transport error, 2xx ok, 3xx info, the rest danger. */
export const httpCodeState = (code: number | null | undefined): StateView => {
    if (typeof code !== 'number' || Number.isNaN(code)) return { tone: 'neutral', label: 'Unknown' }
    if (code === 0) return { tone: 'danger', label: 'ERR' }
    if (code >= 200 && code < 300) return { tone: 'ok', label: String(code) }
    if (code >= 300 && code < 400) return { tone: 'info', label: String(code) }
    return { tone: 'danger', label: String(code) }
}

/** Hit ratio of a warming run, 0 to 1: 80 % and above ok, 50 % and above warning, below that danger. */
export const hitRatioState = (ratio: number | null | undefined): StateView => {
    if (typeof ratio !== 'number' || Number.isNaN(ratio)) return { tone: 'neutral', label: 'No data' }
    const pct = Math.round(ratio * 100)
    const tone: Tone = pct >= 80 ? 'ok' : pct >= 50 ? 'warning' : 'danger'
    return { tone, label: `${pct}% hit` }
}

/**
 * Health score, 0 to 100: 80 and above ok, 60 and above warning, below that danger. The one rule
 * for every screen that colours a health score; no score is neutral.
 */
export const healthScoreTone = (score: number | null | undefined): Tone => {
    if (typeof score !== 'number' || Number.isNaN(score)) return 'neutral'
    return score >= 80 ? 'ok' : score >= 60 ? 'warning' : 'danger'
}

/**
 * Uptime percentage, 0 to 100: 99.9 and above ok, 99 and above warning, below that danger. The one
 * rule for every screen that colours an uptime figure; no figure is neutral.
 */
export const uptimeTone = (pct: number | null | undefined): Tone => {
    if (typeof pct !== 'number' || Number.isNaN(pct)) return 'neutral'
    return pct >= 99.9 ? 'ok' : pct >= 99 ? 'warning' : 'danger'
}

// ─── Event log ───────────────────────────────────────────────────────────────

const EVENT_LEVEL: Table = {
    debug: { tone: 'muted', label: 'Debug' },
    info: { tone: 'info', label: 'Info' },
    warning: { tone: 'warning', label: 'Warning' },
    error: { tone: 'danger', label: 'Error' },
    critical: { tone: 'danger', label: 'Critical' },
    emergency: { tone: 'danger', label: 'Emergency' },
}

export const eventLevelState = (level: string | null | undefined): StateView => tableState(EVENT_LEVEL, level)
