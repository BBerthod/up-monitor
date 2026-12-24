// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { createNavigationTracker, isPageNavigation, type VisitLike } from './navigation.ts'

describe('isPageNavigation', () => {
    test('a normal visit is a navigation', () => {
        assert.equal(isPageNavigation({ method: 'get', async: false, prefetch: false, only: [], except: [], reset: [] }), true)
    })

    test('router.reload() (async) is not', () => {
        assert.equal(isPageNavigation({ async: true, only: [], except: [], reset: [] }), false)
    })

    test('a partial reload with only / except / reset is not', () => {
        assert.equal(isPageNavigation({ async: false, only: ['triage'], except: [], reset: [] }), false)
        assert.equal(isPageNavigation({ async: false, only: [], except: ['x'], reset: [] }), false)
        assert.equal(isPageNavigation({ async: false, only: [], except: [], reset: ['y'] }), false)
    })

    test('a prefetch is not, even with an empty only', () => {
        assert.equal(isPageNavigation({ async: false, prefetch: true, only: [] }), false)
    })

    test('a missing visit is not', () => {
        assert.equal(isPageNavigation(undefined), false)
    })

    test('preserveState: true stays on the page', () => {
        assert.equal(isPageNavigation({ method: 'get', preserveState: true }), false)
        assert.equal(isPageNavigation({ method: 'post', preserveState: true }), false)
    })

    test('a non-GET action with preserveScroll: true comes back to the page', () => {
        assert.equal(isPageNavigation({ method: 'post', preserveScroll: true, preserveState: false }), false)
        assert.equal(isPageNavigation({ method: 'DELETE', preserveScroll: true }), false)
    })

    test('a GET with only preserveScroll: true is still a navigation (site selector)', () => {
        assert.equal(isPageNavigation({ method: 'get', preserveScroll: true, preserveState: false }), true)
        assert.equal(isPageNavigation({ preserveScroll: true }), true)
    })

    test("'errors' and a function are resolved later: still navigations", () => {
        assert.equal(isPageNavigation({ method: 'get', preserveState: 'errors' }), true)
        assert.equal(isPageNavigation({ method: 'post', preserveScroll: () => true }), true)
        assert.equal(isPageNavigation({ method: 'get', preserveState: () => true }), true)
    })
})

describe('createNavigationTracker', () => {
    test('a counted visit lights then clears, even when preserveState is rewritten before finish', () => {
        const tracker = createNavigationTracker()
        const visit: VisitLike = { method: 'get', preserveState: 'errors' }
        assert.equal(tracker.start(visit), true)
        // Inertia resolves the option on the same object when the response arrives.
        visit.preserveState = true
        assert.equal(isPageNavigation(visit), false)
        assert.equal(tracker.finish(visit), true)
    })

    test('a cancelled visit finishes with the same object and clears', () => {
        const tracker = createNavigationTracker()
        const visit: VisitLike = { method: 'get' }
        tracker.start(visit)
        assert.equal(tracker.finish(visit), true)
        assert.equal(tracker.finish(visit), false)
    })

    test('the finish of an uncounted visit does not clear a counted one', () => {
        const tracker = createNavigationTracker()
        const navigation: VisitLike = { method: 'get' }
        const background: VisitLike = { async: true, only: ['triage'] }
        assert.equal(tracker.start(navigation), true)
        assert.equal(tracker.start(background), false)
        assert.equal(tracker.finish(background), false)
        assert.equal(tracker.finish(navigation), true)
    })

    test('a finish without a start, or without a visit, clears nothing', () => {
        const tracker = createNavigationTracker()
        assert.equal(tracker.finish({ method: 'get' }), false)
        assert.equal(tracker.finish(undefined), false)
        assert.equal(tracker.start(undefined), false)
    })
})
