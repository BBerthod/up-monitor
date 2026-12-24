import assert from 'node:assert/strict'
import { test } from 'node:test'
import { pageUrl } from './pageUrl.ts'

test('keeps the filters the paginator put in its links', () => {
    const links = [{ url: null }, { url: 'https://up.example.com/inbox?severity=critical&page=1' }]
    assert.equal(pageUrl(links, 3, '/inbox'), '/inbox?severity=critical&page=3')
})

test('falls back to the plain path without a link', () => {
    assert.equal(pageUrl([], 2, '/inbox'), '/inbox?page=2')
    assert.equal(pageUrl(null, 2, '/inbox'), '/inbox?page=2')
})
