// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { splitName } from './truncate.ts'

describe('splitName', () => {
    test('a short name stays whole in the tail', () => {
        assert.deepEqual(splitName('db'), { head: '', tail: 'db' })
        assert.deepEqual(splitName('app-01'), { head: '', tail: 'app-01' })
    })

    test('the tail starts after the last separator within reach', () => {
        assert.deepEqual(splitName('app-example-29'), { head: 'app-', tail: 'example-29' })
        assert.deepEqual(splitName('dokploy-example-1'), { head: 'dokploy-', tail: 'example-1' })
    })

    test('a random suffix is kept whole, the shared prefix is the head', () => {
        assert.deepEqual(splitName('app-example-x7k2pq'), { head: 'app-example-', tail: 'x7k2pq' })
    })

    test('no separator in reach: the last characters', () => {
        assert.deepEqual(splitName('abcdefghijklmnopqrst'), { head: 'abcdefghijklmn', tail: 'opqrst' })
    })

    test('head and tail always rebuild the name', () => {
        for (const name of ['a', 'swarm-app.web.1', 'x'.repeat(40), 'compose_shop-example_web_3', '-', '--a--']) {
            const { head, tail } = splitName(name)
            assert.equal(head + tail, name)
            assert.ok(tail.length > 0)
        }
    })
})
