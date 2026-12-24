// Reloads an open tab once a newer build is deployed, at a moment where nothing is lost.
// The server publishes its asset version on /asset-version (the value Inertia stamps on every
// page); a tab that never navigates would otherwise keep its old assets forever.
// Pure factory with injected dependencies (run with `npm test`, node:test); the browser
// wiring is startAppUpdate() at the bottom.

export interface AppUpdateDeps {
    /** Version of the assets this tab loaded. Empty or null (dev): nothing is checked. */
    localVersion: string | null | undefined
    /** Version currently deployed, or null when it cannot be read. May reject. */
    fetchRemoteVersion: () => Promise<string | null | undefined>
    isVisible: () => boolean
    hasEditableFocus: () => boolean
    hasDirtyField: () => boolean
    reload: () => void
    /** One reload per remote version: survives the reload itself. */
    guard: {
        get: () => string | null
        set: (version: string) => void
    }
}

export interface AppUpdater {
    /** Reads the remote version and reloads at once if it differs and the moment is safe. */
    check: () => Promise<void>
    /** Reloads if a newer version was seen earlier and the moment is now safe. */
    tryReload: () => void
}

export function createAppUpdater(deps: AppUpdateDeps): AppUpdater {
    let pending: string | null = null

    function tryReload(): void {
        if (!pending) return
        if (deps.guard.get() === pending) return
        if (!deps.isVisible() || deps.hasEditableFocus() || deps.hasDirtyField()) return

        deps.guard.set(pending)
        deps.reload()
    }

    async function check(): Promise<void> {
        if (!deps.localVersion) return

        let remote: string | null | undefined
        try {
            remote = await deps.fetchRemoteVersion()
        } catch {
            return // network down: try again at the next trigger
        }
        if (typeof remote !== 'string' || remote === '') return

        pending = remote === deps.localVersion ? null : remote
        tryReload()
    }

    return { check, tryReload }
}

const VISIBILITY_THROTTLE_MS = 60_000
const POLL_INTERVAL_MS = 15 * 60_000
const GUARD_KEY = 'app-update:reloaded-for'
// Inputs whose value is not text typed by the user.
const NON_TEXT_INPUTS = new Set(['checkbox', 'radio', 'button', 'submit', 'reset', 'hidden', 'image', 'file', 'range', 'color'])

function hasEditableFocus(): boolean {
    const el = document.activeElement
    if (!el || el === document.body) return false
    if (el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement) return true
    return el instanceof HTMLElement && el.isContentEditable
}

function hasDirtyField(): boolean {
    const fields = document.querySelectorAll<HTMLInputElement | HTMLTextAreaElement>('input, textarea')
    for (const field of fields) {
        if (field instanceof HTMLInputElement && NON_TEXT_INPUTS.has(field.type)) continue
        if (field.value !== field.defaultValue) return true
    }
    return false
}

async function fetchRemoteVersion(): Promise<string | null> {
    const response = await fetch('/asset-version', {
        cache: 'no-store',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
    })
    if (!response.ok) return null
    const body: unknown = await response.json()
    const version = (body as { version?: unknown } | null)?.version
    return typeof version === 'string' ? version : null
}

const guard: AppUpdateDeps['guard'] = {
    get() {
        try {
            return sessionStorage.getItem(GUARD_KEY)
        } catch {
            return null
        }
    },
    set(version) {
        try {
            sessionStorage.setItem(GUARD_KEY, version)
        } catch {
            // storage unavailable: the check still works, without the one-reload guard
        }
    },
}

/** Wires the checks to the page; returns the function that removes them. */
export function startAppUpdate(localVersion: string | null | undefined): () => void {
    if (!localVersion) return () => {}

    const updater = createAppUpdater({
        localVersion,
        fetchRemoteVersion,
        isVisible: () => document.visibilityState === 'visible',
        hasEditableFocus,
        hasDirtyField,
        reload: () => location.reload(),
        guard,
    })

    let lastVisibleCheck = 0
    const onVisibility = () => {
        if (document.visibilityState !== 'visible') return
        updater.tryReload()
        const now = Date.now()
        if (now - lastVisibleCheck < VISIBILITY_THROTTLE_MS) return
        lastVisibleCheck = now
        void updater.check()
    }
    // The field has just lost focus: let the browser settle activeElement first.
    const onFocusOut = () => {
        setTimeout(() => updater.tryReload(), 0)
    }
    const timer = setInterval(() => {
        if (document.visibilityState === 'visible') void updater.check()
    }, POLL_INTERVAL_MS)

    document.addEventListener('visibilitychange', onVisibility)
    document.addEventListener('focusout', onFocusOut)
    lastVisibleCheck = Date.now()
    void updater.check()

    return () => {
        clearInterval(timer)
        document.removeEventListener('visibilitychange', onVisibility)
        document.removeEventListener('focusout', onFocusOut)
    }
}
