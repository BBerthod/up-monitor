// Run with `npm test` (node:test, no dependency).
import assert from 'node:assert/strict'
import { describe, test } from 'node:test'
import { urlSegments } from './urlBreaks.ts'

describe('urlSegments', () => {
    test('breaks after the scheme, then before each dot and slash', () => {
        assert.deepEqual(urlSegments('https://api.offline.in/valid'), ['https://', 'api', '.offline', '.in', '/valid'])
    })

    test('keeps path words whole and breaks between path parts', () => {
        assert.deepEqual(urlSegments('https://example.com/a/b-c/d.html'), [
            'https://',
            'example',
            '.com',
            '/a',
            '/b-c',
            '/d',
            '.html',
        ])
    })

    test('a URL without a scheme has no leading empty segment', () => {
        assert.deepEqual(urlSegments('example.com/path'), ['example', '.com', '/path'])
        assert.deepEqual(urlSegments('/path/to'), ['/path', '/to'])
    })

    test('empty input gives no segment, a host alone gives one after the scheme', () => {
        assert.deepEqual(urlSegments(''), [])
        assert.deepEqual(urlSegments('http://localhost'), ['http://', 'localhost'])
    })

    test('joining the segments gives back the URL', () => {
        for (const url of ['https://a.b.c/d//e..f/', 'ftp://x', 'tcp://10.0.0.1:5432', '...', '']) {
            assert.equal(urlSegments(url).join(''), url)
        }
    })
})
