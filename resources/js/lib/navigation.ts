/** The visit fields Inertia puts in `event.detail.visit` for `start` and `finish`. */
export interface VisitLike {
    method?: string
    async?: boolean
    prefetch?: boolean
    preserveState?: unknown
    preserveScroll?: unknown
    only?: readonly string[]
    except?: readonly string[]
    reset?: readonly string[]
}

/**
 * True only for a real navigation: a synchronous, non-partial, non-prefetch visit that does not
 * stay on the same page. `router.reload()` always sets `async: true`; partial reloads carry
 * `only`, `except` or `reset`. A visit with `preserveState: true`, or a non-GET action with
 * `preserveScroll: true`, comes back to the page it left. None of them may show a skeleton.
 * A function or `'errors'` is only resolved when the response arrives, so it stays a navigation.
 *
 * Evaluate it once, on `start` (see `createNavigationTracker`): Inertia rewrites the preserve
 * options on the same object before `finish`.
 */
export function isPageNavigation(visit: VisitLike | undefined): boolean {
    if (!visit) return false
    if (visit.async || visit.prefetch) return false
    if (visit.only?.length || visit.except?.length || visit.reset?.length) return false
    if (visit.preserveState === true) return false
    if (visit.preserveScroll === true && (visit.method ?? 'get').toLowerCase() !== 'get') return false
    return true
}

/**
 * Decides once, at `start`, which visits count, and remembers them by reference
 * (`start` and `finish` receive the same object, also when a request is cancelled).
 */
export function createNavigationTracker() {
    const counted = new WeakSet<object>()

    return {
        /** Returns true when the visit is a page navigation (the skeleton must show). */
        start(visit: VisitLike | undefined): boolean {
            if (!visit || !isPageNavigation(visit)) return false
            counted.add(visit)
            return true
        },
        /** Returns true only for a visit counted at `start` (the skeleton may hide). */
        finish(visit: VisitLike | undefined): boolean {
            if (!visit || !counted.has(visit)) return false
            counted.delete(visit)
            return true
        },
    }
}
