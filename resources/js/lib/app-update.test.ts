// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { createAppUpdater, type AppUpdateDeps } from './app-update.ts'

function setup(overrides: Partial<AppUpdateDeps> = {}) {
    const state = { visible: true, focus: false, dirty: false, reloads: 0, stored: null as string | null }
    const deps: AppUpdateDeps = {
        localVersion: 'v1',
        fetchRemoteVersion: async () => 'v2',
        isVisible: () => state.visible,
        hasEditableFocus: () => state.focus,
        hasDirtyField: () => state.dirty,
        reload: () => { state.reloads++ },
        guard: {
            get: () => state.stored,
            set: (version) => { state.stored = version },
        },
        ...overrides,
    }
    return { state, updater: createAppUpdater(deps) }
}

describe('createAppUpdater', () => {
    test('same version: nothing happens', async () => {
        const { state, updater } = setup({ fetchRemoteVersion: async () => 'v1' })
        await updater.check()
        assert.equal(state.reloads, 0)
        assert.equal(state.stored, null)
    })

    test('different version at a safe moment: reloads once', async () => {
        const { state, updater } = setup()
        await updater.check()
        assert.equal(state.reloads, 1)
        assert.equal(state.stored, 'v2')
    })

    test('no local version (dev): never fetches, never reloads', async () => {
        let fetched = 0
        const { state, updater } = setup({
            localVersion: '',
            fetchRemoteVersion: async () => { fetched++; return 'v2' },
        })
        await updater.check()
        assert.equal(fetched, 0)
        assert.equal(state.reloads, 0)
    })

    test('a focused field blocks the reload until the focus leaves', async () => {
        const { state, updater } = setup()
        state.focus = true
        await updater.check()
        assert.equal(state.reloads, 0)

        updater.tryReload()
        assert.equal(state.reloads, 0)

        state.focus = false
        updater.tryReload()
        assert.equal(state.reloads, 1)
    })

    test('a dirty field blocks the reload', async () => {
        const { state, updater } = setup()
        state.dirty = true
        await updater.check()
        assert.equal(state.reloads, 0)

        state.dirty = false
        updater.tryReload()
        assert.equal(state.reloads, 1)
    })

    test('a hidden page does not reload, then does once visible', async () => {
        const { state, updater } = setup()
        state.visible = false
        await updater.check()
        assert.equal(state.reloads, 0)

        state.visible = true
        updater.tryReload()
        assert.equal(state.reloads, 1)
    })

    test('the guard stops a second reload for the same remote version', async () => {
        const { state, updater } = setup()
        state.stored = 'v2'
        await updater.check()
        updater.tryReload()
        assert.equal(state.reloads, 0)
    })

    test('a reload is not repeated by later triggers', async () => {
        const { state, updater } = setup()
        await updater.check()
        updater.tryReload()
        await updater.check()
        assert.equal(state.reloads, 1)
    })

    test('a newer remote version than the guarded one reloads again', async () => {
        let remote = 'v2'
        const { state, updater } = setup({ fetchRemoteVersion: async () => remote })
        await updater.check()
        remote = 'v3'
        await updater.check()
        assert.equal(state.reloads, 2)
        assert.equal(state.stored, 'v3')
    })

    test('a failing fetch is ignored', async () => {
        const { state, updater } = setup({ fetchRemoteVersion: async () => { throw new Error('offline') } })
        await updater.check()
        assert.equal(state.reloads, 0)
    })

    test('an unexpected answer is ignored', async () => {
        for (const answer of [null, undefined, '', 42 as unknown as string]) {
            const { state, updater } = setup({ fetchRemoteVersion: async () => answer })
            await updater.check()
            assert.equal(state.reloads, 0)
        }
    })

    test('back on the local version after a deploy rollback: nothing pending', async () => {
        let remote = 'v2'
        const { state, updater } = setup({ fetchRemoteVersion: async () => remote })
        state.focus = true
        await updater.check()
        remote = 'v1'
        await updater.check()
        state.focus = false
        updater.tryReload()
        assert.equal(state.reloads, 0)
    })
})
