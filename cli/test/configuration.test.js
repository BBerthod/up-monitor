import { test } from 'node:test'
import assert from 'node:assert/strict'
import { connectionSettings } from '../src/configuration.js'

const config = { get: (key, fallback) => ({ token: 'stored', baseUrl: 'https://stored.example/' }[key] ?? fallback) }
test('environment overrides stored settings without persisting secrets', () => {
    assert.deepEqual(connectionSettings(config, { UP_TOKEN: 'environment', UP_URL: 'https://env.example///' }), {
        token: 'environment', baseUrl: 'https://env.example',
    })
    assert.deepEqual(connectionSettings(config, {}), { token: 'stored', baseUrl: 'https://stored.example' })
    assert.equal(connectionSettings({ get: (_key, fallback) => fallback }, {}).baseUrl, 'http://localhost:8000')
})
